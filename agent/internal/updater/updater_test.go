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
