package sync

import (
	"compress/gzip"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"sync/atomic"
	"testing"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

func TestRateLimit429RetryAfterAnd422QuarantineResilience(t *testing.T) {
	const (
		proxyUUID     = "22222222-3333-4444-5555-666666666666"
		bearerToken   = "lnp_resilience_token"
		signingSecret = "resilience-secret"
	)

	var attempts atomic.Int32
	var seq2SawDiscontinuity atomic.Bool
	var rateLimitHooks atomic.Int32
	var quarantineHooks atomic.Int32

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/proxy/v1/ingest" {
			w.WriteHeader(http.StatusNotFound)
			return
		}

		var reader io.Reader = r.Body
		if r.Header.Get("Content-Encoding") == "gzip" {
			gz, err := gzip.NewReader(r.Body)
			if err != nil {
				w.WriteHeader(http.StatusBadRequest)
				return
			}
			defer gz.Close()
			reader = gz
		}

		var env map[string]any
		_ = json.NewDecoder(reader).Decode(&env)
		seq := uint64(env["seq"].(float64))

		// Simulate 429 Too Many Requests on very first attempt for seq=1
		if seq == 1 && attempts.Add(1) == 1 {
			w.Header().Set("Retry-After", "1")
			w.WriteHeader(http.StatusTooManyRequests)
			_ = json.NewEncoder(w).Encode(map[string]any{"error": "rate_limited"})
			return
		}

		// Simulate permanent 422 malformed_payload_json on seq=1 retry -> should quarantine!
		if seq == 1 {
			w.WriteHeader(http.StatusUnprocessableEntity)
			_ = json.NewEncoder(w).Encode(map[string]any{"error": "malformed_payload_json"})
			return
		}

		// seq=2 arrives cleanly with signed discontinuity checkpoint -> accepted!
		if env["discontinuity"] != nil {
			seq2SawDiscontinuity.Store(true)
		}
		_ = json.NewEncoder(w).Encode(map[string]any{
			"status":                     "applied",
			"acked_seq":                  seq,
			"discontinuity_acknowledged": env["discontinuity"] != nil,
		})
	}))
	defer srv.Close()

	dbPath := filepath.Join(t.TempDir(), "resilience.db")
	q, err := storage.Open(dbPath, proxyUUID, signingSecret, 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	ctx := context.Background()
	now := time.Now().Unix()
	if _, err := q.Enqueue(ctx, now-300, []byte(`{"samples":[]}`)); err != nil {
		t.Fatalf("enqueue seq=1: %v", err)
	}
	if _, err := q.Enqueue(ctx, now, []byte(`{"samples":[{"logical_hostname":"rtr01","ts":1766678700}]}`)); err != nil {
		t.Fatalf("enqueue seq=2: %v", err)
	}

	client := NewClient(srv.URL, proxyUUID, bearerToken, "0.4.0", q)
	client.HTTP = srv.Client()
	client.ReconnectJitterMax = 0
	client.RateLimitJitterMax = 0
	client.OnRateLimited = func() { rateLimitHooks.Add(1) }
	client.OnQuarantined = func(seq uint64, reason string) { quarantineHooks.Add(1) }

	replayed, err := client.DrainFIFO(ctx, 10)
	if err != nil {
		t.Fatalf("DrainFIFO unexpected error: %v", err)
	}
	if replayed != 1 {
		t.Fatalf("expected 1 healthy batch replayed (seq=2), got %d", replayed)
	}
	if rateLimitHooks.Load() != 1 {
		t.Fatalf("expected 1 rate-limit callback, got %d", rateLimitHooks.Load())
	}
	if quarantineHooks.Load() != 1 {
		t.Fatalf("expected 1 quarantine callback, got %d", quarantineHooks.Load())
	}
	if !seq2SawDiscontinuity.Load() {
		t.Fatalf("expected seq=2 to carry discontinuity checkpoint after seq=1 quarantine")
	}

	remaining, _ := q.Count(ctx)
	quarantined, _ := q.QuarantineCount(ctx)
	if remaining != 0 || quarantined != 1 {
		t.Fatalf("expected remaining=0 quarantined=1, got remaining=%d quarantined=%d", remaining, quarantined)
	}
}
