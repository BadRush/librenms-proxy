package updater

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"testing"
	"time"
)

func TestNeedsUpdateSemverComparison(t *testing.T) {
	if !NeedsUpdate("0.6.0", "0.7.0") {
		t.Fatal("expected 0.6.0 -> 0.7.0 to need update")
	}
	if !NeedsUpdate("v0.6.0", "v0.6.1") {
		t.Fatal("expected v0.6.0 -> v0.6.1 to need update")
	}
	if NeedsUpdate("0.7.0", "0.7.0") {
		t.Fatal("expected equal versions not to update")
	}
	if NeedsUpdate("0.7.0", "0.6.9") {
		t.Fatal("expected downgrade not to trigger update")
	}
	if NeedsUpdate("0.7.0", "") {
		t.Fatal("expected empty target not to trigger update")
	}
}

func TestApplyUpdateVerifiesSHA256AtomicallySwapsAndRollsBack(t *testing.T) {
	dir := t.TempDir()
	activeBin := filepath.Join(dir, "librenms-proxy-agent")
	originalContent := []byte("old-binary-v0.6.0")
	if err := os.WriteFile(activeBin, originalContent, 0o755); err != nil {
		t.Fatalf("write original binary: %v", err)
	}

	newContent := []byte("new-binary-v0.7.0-verified")
	sumBytes := sha256.Sum256(newContent)
	goodSHA := hex.EncodeToString(sumBytes[:])
	binName := fmt.Sprintf("librenms-proxy-agent-linux-%s", runtime.GOARCH)

	serveBadSum := false
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/" + binName:
			_, _ = w.Write(newContent)
		case "/SHA256SUMS":
			if serveBadSum {
				_, _ = fmt.Fprintf(w, "%s  %s\n", "0000000000000000000000000000000000000000000000000000000000000000", binName)
			} else {
				_, _ = fmt.Fprintf(w, "%s  %s\n", goodSHA, binName)
			}
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()

	baseCfg := Config{
		Enabled:         false,
		BinaryPath:      activeBin,
		CurrentVersion:  "0.6.0",
		DownloadBaseURL: srv.URL,
		HTTPClient:      srv.Client(),
		VerifyBinaryFn:  func(ctx context.Context, path string) error { return nil },
	}

	// 1. Disabled opt-in must do nothing
	updated, err := ApplyUpdate(context.Background(), baseCfg, "0.7.0", goodSHA)
	if err != nil || updated {
		t.Fatalf("expected no-op when disabled, got updated=%v err=%v", updated, err)
	}

	// 2. Checksum mismatch must fail and preserve original binary
	baseCfg.Enabled = true
	serveBadSum = true
	if updated, err := ApplyUpdate(context.Background(), baseCfg, "0.7.0", ""); err == nil || updated {
		t.Fatalf("expected SHA-256 mismatch error, got updated=%v err=%v", updated, err)
	}
	serveBadSum = false

	// 3. Self-test failure must abort and preserve original binary
	failCfg := baseCfg
	failCfg.VerifyBinaryFn = func(ctx context.Context, path string) error {
		return errors.New("corrupt ELF binary")
	}
	if updated, err := ApplyUpdate(context.Background(), failCfg, "0.7.0", goodSHA); err == nil || updated {
		t.Fatalf("expected self-test failure, got updated=%v err=%v", updated, err)
	}

	// 4. Valid update atomically swaps active binary and creates `.prev` backup
	updated, err = ApplyUpdate(context.Background(), baseCfg, "0.7.0", goodSHA)
	if err != nil || !updated {
		t.Fatalf("expected successful update, got updated=%v err=%v", updated, err)
	}
	gotActive, _ := os.ReadFile(activeBin)
	if string(gotActive) != string(newContent) {
		t.Fatalf("expected swapped binary %q, got %q", newContent, gotActive)
	}

	// 5. Rollback restores original binary cleanly
	if err := Rollback(activeBin); err != nil {
		t.Fatalf("rollback failed: %v", err)
	}
	gotRolledBack, _ := os.ReadFile(activeBin)
	if string(gotRolledBack) != string(originalContent) {
		t.Fatalf("expected rolled back binary %q, got %q", originalContent, gotRolledBack)
	}
}

func TestApplyUpdateUsesCentralMirrorFirstWith180sClientTimeout(t *testing.T) {
	dir := t.TempDir()
	activeBin := filepath.Join(dir, "librenms-proxy-agent")
	if err := os.WriteFile(activeBin, []byte("old-v0.8.1"), 0o755); err != nil {
		t.Fatalf("write original binary: %v", err)
	}

	newContent := []byte("central-mirror-binary-v0.8.2")
	sumBytes := sha256.Sum256(newContent)
	goodSHA := hex.EncodeToString(sumBytes[:])
	arch := runtime.GOARCH

	centralHits := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case fmt.Sprintf("/api/proxy/v1/agent-binary/%s", arch):
			centralHits++
			_, _ = w.Write(newContent)
		case fmt.Sprintf("/api/proxy/v1/agent-binary/%s.sha256", arch):
			centralHits++
			_, _ = fmt.Fprintf(w, "%s\n", goodSHA)
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()

	// Verify buildUpdaterHTTPClient upgrades short API timeouts to >= 180s while preserving transport
	shortClient := srv.Client()
	shortClient.Timeout = 15 * 1e9
	upClient := buildUpdaterHTTPClient(shortClient)
	if upClient.Timeout < minUpdaterTimeout {
		t.Fatalf("expected updater client timeout >= %s, got %s", minUpdaterTimeout, upClient.Timeout)
	}

	cfg := Config{
		Enabled:        true,
		CentralBaseURL: srv.URL,
		BinaryPath:     activeBin,
		CurrentVersion: "0.8.1",
		HTTPClient:     shortClient,
		VerifyBinaryFn: func(ctx context.Context, path string) error { return nil },
	}

	updated, err := ApplyUpdate(context.Background(), cfg, "0.8.2", goodSHA)
	if err != nil || !updated {
		t.Fatalf("expected Central mirror update to succeed, got updated=%v err=%v", updated, err)
	}
	if centralHits != 2 {
		t.Fatalf("expected 2 requests to Central mirror (sha256 + binary), got %d", centralHits)
	}
	got, _ := os.ReadFile(activeBin)
	if string(got) != string(newContent) {
		t.Fatalf("expected binary %q, got %q", newContent, got)
	}
}

func TestPendingUpdateConfirmAndCrashLoopRollbackLifecycle(t *testing.T) {
	dir := t.TempDir()
	activeBin := filepath.Join(dir, "librenms-proxy-agent")
	prevBin := activeBin + ".prev"
	if err := os.WriteFile(prevBin, []byte("old-v0.8.2"), 0o755); err != nil {
		t.Fatalf("write prev binary: %v", err)
	}
	if err := os.WriteFile(activeBin, []byte("new-v0.9.0"), 0o755); err != nil {
		t.Fatalf("write active binary: %v", err)
	}

	// Simulate pending marker created by ApplyUpdate
	if err := writeJSONAtomic(PendingPath(activeBin), PendingUpdate{
		FromVersion: "0.8.2",
		ToVersion:   "0.9.0",
		SwappedAt:   time.Now().Unix(),
		Attempts:    0,
	}); err != nil {
		t.Fatalf("write pending marker: %v", err)
	}

	// First startup: Attempts 0 -> 1, should arm watchdog without rolling back
	pending, rolledBack, err := CheckPendingOnStartup(activeBin, "0.9.0")
	if err != nil || rolledBack || pending == nil || pending.Attempts != 1 {
		t.Fatalf("expected first boot Attempts=1 no rollback, got pending=%+v rolledBack=%v err=%v", pending, rolledBack, err)
	}

	// Healthy heartbeat confirms update -> removes .pending.json and saves `succeeded` .event.json
	ev, err := ConfirmPendingUpdate(activeBin)
	if err != nil || ev == nil || ev.Status != "succeeded" || ev.FromVersion != "0.8.2" || ev.ToVersion != "0.9.0" {
		t.Fatalf("expected succeeded confirmation event, got ev=%+v err=%v", ev, err)
	}
	if _, statErr := os.Stat(PendingPath(activeBin)); !os.IsNotExist(statErr) {
		t.Fatalf("expected pending marker to be removed after confirmation")
	}
	loaded := LoadPendingEvent(activeBin)
	if loaded == nil || loaded.Status != "succeeded" {
		t.Fatalf("expected persisted succeeded event, got %+v", loaded)
	}
	ClearPendingEvent(activeBin)
	if LoadPendingEvent(activeBin) != nil {
		t.Fatalf("expected pending event to be cleared")
	}

	// Now simulate crash loop: pending marker at Attempts=1 -> second startup triggers automatic rollback
	if err := writeJSONAtomic(PendingPath(activeBin), PendingUpdate{
		FromVersion: "0.8.2",
		ToVersion:   "0.9.0",
		SwappedAt:   time.Now().Unix(),
		Attempts:    1,
	}); err != nil {
		t.Fatalf("write crash-loop pending marker: %v", err)
	}

	_, rolledBack, err = CheckPendingOnStartup(activeBin, "0.9.0")
	if err != nil || !rolledBack {
		t.Fatalf("expected automatic rollback on second unconfirmed boot, got rolledBack=%v err=%v", rolledBack, err)
	}
	gotBin, _ := os.ReadFile(activeBin)
	if string(gotBin) != "old-v0.8.2" {
		t.Fatalf("expected restored old-v0.8.2 binary, got %q", gotBin)
	}
	rbEvent := LoadPendingEvent(activeBin)
	if rbEvent == nil || rbEvent.Status != "rolled_back" || rbEvent.Reason != "startup_crash_loop" {
		t.Fatalf("expected rolled_back event with startup_crash_loop reason, got %+v", rbEvent)
	}
}

func TestRollbackPendingUpdateTimeoutAndJitterCancellation(t *testing.T) {
	dir := t.TempDir()
	activeBin := filepath.Join(dir, "librenms-proxy-agent")
	if err := os.WriteFile(activeBin+".prev", []byte("good-v0.8.2"), 0o755); err != nil {
		t.Fatalf("write prev: %v", err)
	}
	if err := os.WriteFile(activeBin, []byte("bad-v0.9.0"), 0o755); err != nil {
		t.Fatalf("write active: %v", err)
	}
	_ = writeJSONAtomic(PendingPath(activeBin), PendingUpdate{
		FromVersion: "0.8.2",
		ToVersion:   "0.9.0",
		SwappedAt:   time.Now().Unix(),
		Attempts:    1,
	})

	if err := RollbackPendingUpdate(activeBin, "heartbeat_timeout_60s"); err != nil {
		t.Fatalf("RollbackPendingUpdate failed: %v", err)
	}
	got, _ := os.ReadFile(activeBin)
	if string(got) != "good-v0.8.2" {
		t.Fatalf("expected good-v0.8.2 after timeout rollback, got %q", got)
	}
	ev := LoadPendingEvent(activeBin)
	if ev == nil || ev.Status != "rolled_back" || ev.Reason != "heartbeat_timeout_60s" {
		t.Fatalf("expected timeout rollback event, got %+v", ev)
	}

	// Verify staggered jitter cancels immediately when context is cancelled
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	updated, err := ApplyUpdate(ctx, Config{
		Enabled:        true,
		BinaryPath:     activeBin,
		CurrentVersion: "0.8.2",
		JitterMax:      10 * time.Second,
	}, "0.9.0", "")
	if updated || !errors.Is(err, context.Canceled) {
		t.Fatalf("expected context.Canceled during jitter, got updated=%v err=%v", updated, err)
	}
}
