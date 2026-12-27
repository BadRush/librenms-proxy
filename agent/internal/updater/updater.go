package updater

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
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

	httpClient := cfg.HTTPClient
	if httpClient == nil {
		httpClient = &http.Client{Timeout: 60 * time.Second}
	}

	arch := runtime.GOARCH
	binName := fmt.Sprintf("librenms-proxy-agent-linux-%s", arch)
	tag := "v" + strings.TrimLeft(strings.TrimSpace(targetVersion), "vV")

	binURL, sumsURL := resolveDownloadURLs(cfg, tag, arch, binName)

	// 1. Download expected SHA-256 checksum (mandatory!)
	remoteSum, err := fetchExpectedSHA256(ctx, httpClient, sumsURL, binName)
	if err != nil {
		return false, fmt.Errorf("updater: checksum fetch failed (update aborted): %w", err)
	}

	expected := strings.ToLower(strings.TrimSpace(expectedSHA256))
	if expected != "" && !strings.EqualFold(expected, remoteSum) {
		return false, fmt.Errorf("updater: target_agent_sha256 (%s) disagrees with SHA256SUMS (%s)", expected, remoteSum)
	}

	// 2. Download binary to temporary `.new` file alongside current binary
	newPath := cfg.BinaryPath + ".new"
	prevPath := cfg.BinaryPath + ".prev"
	_ = os.Remove(newPath)

	actualSum, err := downloadAndHash(ctx, httpClient, binURL, newPath)
	if err != nil {
		_ = os.Remove(newPath)
		return false, fmt.Errorf("updater: binary download failed: %w", err)
	}

	if !strings.EqualFold(actualSum, remoteSum) {
		_ = os.Remove(newPath)
		return false, fmt.Errorf("updater: SHA-256 mismatch (expected=%s, actual=%s)", remoteSum, actualSum)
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

	return true, nil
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

func resolveDownloadURLs(cfg Config, tag, arch, binName string) (string, string) {
	if strings.TrimSpace(cfg.DownloadBaseURL) != "" {
		base := strings.TrimRight(cfg.DownloadBaseURL, "/")
		return base + "/" + binName, base + "/SHA256SUMS"
	}
	repo := strings.TrimSpace(cfg.Repo)
	if repo == "" {
		repo = "BadRush/librenms-proxy"
	}
	base := fmt.Sprintf("https://github.com/%s/releases/download/%s", repo, tag)
	_ = arch
	return base + "/" + binName, base + "/SHA256SUMS"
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
	for _, line := range strings.Split(string(raw), "\n") {
		fields := strings.Fields(strings.TrimSpace(line))
		if len(fields) >= 2 && (fields[1] == binName || strings.HasSuffix(fields[1], "/"+binName)) {
			sum := strings.ToLower(fields[0])
			if len(sum) == 64 {
				return sum, nil
			}
		}
	}
	return "", fmt.Errorf("no SHA-256 entry found for %s", binName)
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
