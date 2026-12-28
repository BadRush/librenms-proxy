package updater

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"os"
	"os/exec"
	"runtime"
	"strconv"
	"strings"
	"time"
)

// Config controls opt-in remote self-update behavior with mandatory SHA-256 verification.
type Config struct {
	Enabled        bool
	Repo           string
	CentralBaseURL string
	BinaryPath     string
	CurrentVersion string
	HTTPClient     *http.Client
	VerifyBinaryFn func(ctx context.Context, candidatePath string) error
	// Optional custom download base URL (primarily for deterministic testing).
	DownloadBaseURL string
	// JitterMax adds a random stagger delay [0, JitterMax) before downloading/swapping
	// so large branch fleets do not download and restart simultaneously.
	JitterMax time.Duration
}

// PendingUpdate tracks a newly swapped binary awaiting post-restart heartbeat confirmation.
type PendingUpdate struct {
	FromVersion string `json:"from_version"`
	ToVersion   string `json:"to_version"`
	SwappedAt   int64  `json:"swapped_at"`
	Attempts    int    `json:"attempts"`
}

// UpdateEvent reports the outcome of a self-update attempt to Central on the next heartbeat.
type UpdateEvent struct {
	Status      string `json:"status"`
	FromVersion string `json:"from_version"`
	ToVersion   string `json:"to_version"`
	Reason      string `json:"reason,omitempty"`
}

// NeedsUpdate returns true strictly when target is a newer SemVer than current.
func NeedsUpdate(current, target string) bool {
	cMaj, cMin, cPat, okC := parseSemver(current)
	tMaj, tMin, tPat, okT := parseSemver(target)
	if !okC || !okT {
		return false
	}
	if tMaj != cMaj {
		return tMaj > cMaj
	}
	if tMin != cMin {
		return tMin > cMin
	}
	return tPat > cPat
}

func parseSemver(raw string) (int, int, int, bool) {
	s := strings.TrimSpace(strings.TrimLeft(raw, "vV"))
	if s == "" {
		return 0, 0, 0, false
	}
	// Strip prerelease/build suffix if present
	if idx := strings.IndexAny(s, "-+"); idx != -1 {
		s = s[:idx]
	}
	parts := strings.Split(s, ".")
	if len(parts) != 3 {
		return 0, 0, 0, false
	}
	maj, err1 := strconv.Atoi(parts[0])
	min, err2 := strconv.Atoi(parts[1])
	pat, err3 := strconv.Atoi(parts[2])
	if err1 != nil || err2 != nil || err3 != nil || maj < 0 || min < 0 || pat < 0 {
		return 0, 0, 0, false
	}
	return maj, min, pat, true
}

// ApplyUpdate downloads, verifies SHA-256, self-tests, and atomically swaps the agent binary.
// Never touches the SQLite WAL buffer. Preserves a `.prev` backup for automatic rollback.
func ApplyUpdate(ctx context.Context, cfg Config, targetVersion, expectedSHA256 string) (bool, error) {
	if !cfg.Enabled {
		return false, nil
	}
	if !NeedsUpdate(cfg.CurrentVersion, targetVersion) {
		return false, nil
	}
	if strings.TrimSpace(cfg.BinaryPath) == "" {
		return false, errors.New("updater: BinaryPath is required")
	}

	// Stagger fleet downloads & restarts with context-cancellable random jitter
	if cfg.JitterMax > 0 {
		delay := time.Duration(rand.Int64N(int64(cfg.JitterMax)))
		if delay > 0 {
			timer := time.NewTimer(delay)
			select {
			case <-ctx.Done():
				timer.Stop()
				return false, ctx.Err()
			case <-timer.C:
			}
		}
	}

	httpClient := buildUpdaterHTTPClient(cfg.HTTPClient)

	arch := runtime.GOARCH
	binName := fmt.Sprintf("librenms-proxy-agent-linux-%s", arch)
	tag := "v" + strings.TrimLeft(strings.TrimSpace(targetVersion), "vV")

	sources := resolveDownloadSources(cfg, tag, arch, binName)

	// 1. Download expected SHA-256 checksum & binary from first reachable mirror (Central mirror -> GitHub Releases)
	newPath := cfg.BinaryPath + ".new"
	prevPath := cfg.BinaryPath + ".prev"
	_ = os.Remove(newPath)

	expected := strings.ToLower(strings.TrimSpace(expectedSHA256))
	var lastErr error
	downloaded := false

	for _, src := range sources {
		remoteSum, err := fetchExpectedSHA256(ctx, httpClient, src.sumsURL, binName)
		if err != nil {
			lastErr = fmt.Errorf("checksum fetch failed from %s: %w", src.sumsURL, err)
			continue
		}

		if expected != "" && !strings.EqualFold(expected, remoteSum) {
			return false, fmt.Errorf("updater: target_agent_sha256 (%s) disagrees with SHA256SUMS (%s)", expected, remoteSum)
		}

		_ = os.Remove(newPath)
		actualSum, err := downloadAndHash(ctx, httpClient, src.binURL, newPath)
		if err != nil {
			_ = os.Remove(newPath)
			lastErr = fmt.Errorf("binary download failed from %s: %w", src.binURL, err)
			continue
		}

		if !strings.EqualFold(actualSum, remoteSum) {
			_ = os.Remove(newPath)
			return false, fmt.Errorf("updater: SHA-256 mismatch (expected=%s, actual=%s)", remoteSum, actualSum)
		}

		downloaded = true
		break
	}

	if !downloaded {
		return false, fmt.Errorf("updater: all download mirrors failed: %w", lastErr)
	}

	if err := os.Chmod(newPath, 0o755); err != nil {
		_ = os.Remove(newPath)
		return false, fmt.Errorf("updater: chmod new binary: %w", err)
	}

	// 3. Verify executable integrity (--version self-test) before touching active binary
	verifyFn := cfg.VerifyBinaryFn
	if verifyFn == nil {
		verifyFn = defaultVerifyBinary
	}
	if err := verifyFn(ctx, newPath); err != nil {
		_ = os.Remove(newPath)
		return false, fmt.Errorf("updater: candidate binary self-test failed: %w", err)
	}

	// 4. Atomic backup + swap with automatic rollback if swap fails
	_ = os.Remove(prevPath)
	if err := os.Rename(cfg.BinaryPath, prevPath); err != nil {
		_ = os.Remove(newPath)
		return false, fmt.Errorf("updater: backup active binary: %w", err)
	}
	if err := os.Rename(newPath, cfg.BinaryPath); err != nil {
		_ = os.Rename(prevPath, cfg.BinaryPath)
		_ = os.Remove(newPath)
		return false, fmt.Errorf("updater: atomic swap failed (rolled back): %w", err)
	}

	// 5. Record pending health-confirmation marker for the 60s post-restart rollback watchdog
	_ = writeJSONAtomic(PendingPath(cfg.BinaryPath), PendingUpdate{
		FromVersion: strings.TrimLeft(strings.TrimSpace(cfg.CurrentVersion), "vV"),
		ToVersion:   strings.TrimLeft(strings.TrimSpace(targetVersion), "vV"),
		SwappedAt:   time.Now().Unix(),
		Attempts:    0,
	})

	return true, nil
}

// PendingPath returns the path to the pending update marker beside the active binary.
func PendingPath(binaryPath string) string {
	return binaryPath + ".pending.json"
}

// EventPath returns the path to the persisted update outcome telemetry beside the active binary.
func EventPath(binaryPath string) string {
	return binaryPath + ".event.json"
}

// CheckPendingOnStartup inspects whether this process started right after a self-update.
// On the first boot (Attempts 0 -> 1), it returns the pending metadata so main() can arm
// the 60s heartbeat watchdog. If the new binary already crashed before confirming (Attempts >= 2),
// it immediately restores `.prev`, records a rollback event, and returns rolledBack=true.
func CheckPendingOnStartup(binaryPath, currentVersion string) (*PendingUpdate, bool, error) {
	if strings.TrimSpace(binaryPath) == "" {
		return nil, false, nil
	}
	raw, err := os.ReadFile(PendingPath(binaryPath))
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil, false, nil
		}
		return nil, false, err
	}

	var p PendingUpdate
	if err := json.Unmarshal(raw, &p); err != nil {
		_ = os.Remove(PendingPath(binaryPath))
		return nil, false, nil
	}

	// If the currently running binary is already the old version (e.g. external restore), clear marker
	curClean := strings.TrimLeft(strings.TrimSpace(currentVersion), "vV")
	if p.FromVersion != "" && curClean == p.FromVersion && curClean != p.ToVersion {
		_ = os.Remove(PendingPath(binaryPath))
		return nil, false, nil
	}

	p.Attempts++
	if p.Attempts >= 2 {
		rbErr := RollbackPendingUpdate(binaryPath, "startup_crash_loop")
		return &p, true, rbErr
	}

	if err := writeJSONAtomic(PendingPath(binaryPath), p); err != nil {
		return &p, false, err
	}
	return &p, false, nil
}

// ConfirmPendingUpdate clears the pending marker after a healthy post-update heartbeat
// and persists a `succeeded` UpdateEvent until Central acknowledges it.
func ConfirmPendingUpdate(binaryPath string) (*UpdateEvent, error) {
	if strings.TrimSpace(binaryPath) == "" {
		return nil, nil
	}
	raw, err := os.ReadFile(PendingPath(binaryPath))
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil, nil
		}
		return nil, err
	}

	var p PendingUpdate
	if err := json.Unmarshal(raw, &p); err != nil {
		_ = os.Remove(PendingPath(binaryPath))
		return nil, nil
	}

	_ = os.Remove(PendingPath(binaryPath))
	ev := &UpdateEvent{
		Status:      "succeeded",
		FromVersion: p.FromVersion,
		ToVersion:   p.ToVersion,
	}
	_ = SavePendingEvent(binaryPath, ev)
	return ev, nil
}

// RollbackPendingUpdate restores `<binaryPath>.prev`, removes the pending marker,
// and persists a `rolled_back` UpdateEvent so the restored binary reports it on next heartbeat.
func RollbackPendingUpdate(binaryPath, reason string) error {
	var p PendingUpdate
	if raw, err := os.ReadFile(PendingPath(binaryPath)); err == nil {
		_ = json.Unmarshal(raw, &p)
	}

	rbErr := Rollback(binaryPath)
	_ = os.Remove(PendingPath(binaryPath))

	ev := &UpdateEvent{
		Status:      "rolled_back",
		FromVersion: p.FromVersion,
		ToVersion:   p.ToVersion,
		Reason:      strings.TrimSpace(reason),
	}
	_ = SavePendingEvent(binaryPath, ev)

	return rbErr
}

// SavePendingEvent persists an UpdateEvent beside the binary so it survives process restart.
func SavePendingEvent(binaryPath string, ev *UpdateEvent) error {
	if strings.TrimSpace(binaryPath) == "" || ev == nil {
		return nil
	}
	return writeJSONAtomic(EventPath(binaryPath), ev)
}

// LoadPendingEvent loads any unacknowledged UpdateEvent waiting to be reported to Central.
func LoadPendingEvent(binaryPath string) *UpdateEvent {
	if strings.TrimSpace(binaryPath) == "" {
		return nil
	}
	raw, err := os.ReadFile(EventPath(binaryPath))
	if err != nil {
		return nil
	}
	var ev UpdateEvent
	if err := json.Unmarshal(raw, &ev); err != nil || ev.Status == "" {
		_ = os.Remove(EventPath(binaryPath))
		return nil
	}
	return &ev
}

// ClearPendingEvent removes the persisted UpdateEvent once Central has acknowledged it.
func ClearPendingEvent(binaryPath string) {
	if strings.TrimSpace(binaryPath) == "" {
		return
	}
	_ = os.Remove(EventPath(binaryPath))
}

func writeJSONAtomic(path string, v any) error {
	data, err := json.Marshal(v)
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, data, 0o600); err != nil {
		return err
	}
	if err := os.Rename(tmp, path); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return nil
}

// Rollback restores `<binaryPath>.prev` back to `<binaryPath>`.
func Rollback(binaryPath string) error {
	prevPath := binaryPath + ".prev"
	if _, err := os.Stat(prevPath); err != nil {
		return fmt.Errorf("updater: no rollback backup at %s: %w", prevPath, err)
	}
	if err := os.Rename(prevPath, binaryPath); err != nil {
		return fmt.Errorf("updater: rollback rename failed: %w", err)
	}
	return nil
}

type downloadSource struct {
	binURL  string
	sumsURL string
}

const minUpdaterTimeout = 180 * time.Second

func buildUpdaterHTTPClient(base *http.Client) *http.Client {
	if base == nil {
		return &http.Client{Timeout: minUpdaterTimeout}
	}
	timeout := base.Timeout
	if timeout < minUpdaterTimeout {
		timeout = minUpdaterTimeout
	}
	return &http.Client{
		Transport:     base.Transport,
		CheckRedirect: base.CheckRedirect,
		Jar:           base.Jar,
		Timeout:       timeout,
	}
}

func resolveDownloadSources(cfg Config, tag, arch, binName string) []downloadSource {
	if strings.TrimSpace(cfg.DownloadBaseURL) != "" {
		base := strings.TrimRight(cfg.DownloadBaseURL, "/")
		return []downloadSource{{binURL: base + "/" + binName, sumsURL: base + "/SHA256SUMS"}}
	}

	var sources []downloadSource
	if central := strings.TrimRight(strings.TrimSpace(cfg.CentralBaseURL), "/"); central != "" {
		centralBin := fmt.Sprintf("%s/api/proxy/v1/agent-binary/%s", central, arch)
		sources = append(sources, downloadSource{
			binURL:  centralBin,
			sumsURL: centralBin + ".sha256",
		})
	}

	repo := strings.TrimSpace(cfg.Repo)
	if repo == "" {
		repo = "BadRush/librenms-proxy"
	}
	ghBase := fmt.Sprintf("https://github.com/%s/releases/download/%s", repo, tag)
	sources = append(sources, downloadSource{
		binURL:  ghBase + "/" + binName,
		sumsURL: ghBase + "/SHA256SUMS",
	})

	return sources
}

func fetchExpectedSHA256(ctx context.Context, client *http.Client, sumsURL, binName string) (string, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, sumsURL, nil)
	if err != nil {
		return "", err
	}
	resp, err := client.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return "", fmt.Errorf("HTTP %d from %s", resp.StatusCode, sumsURL)
	}
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 64*1024))
	if err != nil {
		return "", err
	}
	lines := strings.Split(strings.TrimSpace(string(raw)), "\n")
	for _, line := range lines {
		fields := strings.Fields(strings.TrimSpace(line))
		if len(fields) >= 2 && (fields[1] == binName || strings.HasSuffix(fields[1], "/"+binName)) {
			sum := strings.ToLower(fields[0])
			if isHexSHA256(sum) {
				return sum, nil
			}
		}
	}
	// Support single-artifact `.sha256` endpoints (`<64-hex>` or `<64-hex>  <filename>`)
	if len(lines) == 1 {
		fields := strings.Fields(strings.TrimSpace(lines[0]))
		if len(fields) >= 1 && isHexSHA256(fields[0]) {
			return strings.ToLower(fields[0]), nil
		}
	}
	return "", fmt.Errorf("no SHA-256 entry found for %s", binName)
}

func isHexSHA256(s string) bool {
	if len(s) != 64 {
		return false
	}
	_, err := hex.DecodeString(s)
	return err == nil
}

func downloadAndHash(ctx context.Context, client *http.Client, binURL, destPath string) (string, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, binURL, nil)
	if err != nil {
		return "", err
	}
	resp, err := client.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return "", fmt.Errorf("HTTP %d from %s", resp.StatusCode, binURL)
	}

	f, err := os.OpenFile(destPath, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o755)
	if err != nil {
		return "", err
	}
	defer f.Close()

	h := sha256.New()
	const maxBinaryBytes = 64 << 20 // 64 MiB cap
	written, err := io.Copy(io.MultiWriter(f, h), io.LimitReader(resp.Body, maxBinaryBytes+1))
	if err != nil {
		return "", err
	}
	if written == 0 || written > maxBinaryBytes {
		return "", fmt.Errorf("unexpected binary size: %d bytes", written)
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

func defaultVerifyBinary(ctx context.Context, candidatePath string) error {
	vCtx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	out, err := exec.CommandContext(vCtx, candidatePath, "--version").CombinedOutput()
	if err != nil {
		return fmt.Errorf("%w: %s", err, strings.TrimSpace(string(out)))
	}
	if !strings.Contains(string(out), "librenms-proxy-agent") {
		return fmt.Errorf("unexpected --version output: %q", strings.TrimSpace(string(out)))
	}
	return nil
}
