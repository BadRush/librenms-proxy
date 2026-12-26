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

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

func TestWANOutageBufferingAndStrictChronologicalFIFOReplay(t *testing.T) {
	ctx := context.Background()
	proxyUUID := "55555555-6666-7777-8888-999999999999"
	token := "lnp_replay_test_token"
	secret := "replay_test_hmac_secret"

	var wanDown atomic.Bool
	wanDown.Store(true) // Start with WAN DOWN!

	var receivedSeqs []uint64
	var receivedTimestamps []int64
	var gzipCount int
	expectedPrevHash := crypto.GenesisHash

	central := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if wanDown.Load() {
			w.WriteHeader(http.StatusServiceUnavailable)
			_, _ = w.Write([]byte(`{"error":"wan_down_simulated"}`))
			return
		}

		if r.Header.Get("Authorization") != "Bearer "+token || r.Header.Get("X-Proxy-Id") != proxyUUID {
			w.WriteHeader(http.StatusUnauthorized)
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
			gzipCount++
		}

		var body struct {
			Seq           uint64                 `json:"seq"`
			CollectedAt   int64                  `json:"collected_at"`
			PrevHash      string                 `json:"prev_hash"`
			ChainHash     string                 `json:"chain_hash"`
			PayloadRaw    string                 `json:"payload_raw"`
			Discontinuity *storage.Discontinuity `json:"discontinuity,omitempty"`
		}
		if err := json.NewDecoder(reader).Decode(&body); err != nil {
			w.WriteHeader(http.StatusBadRequest)
			return
		}

		// Cryptographically verify HMAC hash-chain identically to PHP HmacChainVerifier
		pHash := crypto.ComputePayloadHash([]byte(body.PayloadRaw))
		cHash := crypto.ComputeChainHash(proxyUUID, body.Seq, body.CollectedAt, body.PrevHash, pHash)
		wantSig := crypto.SignatureHeader(secret, cHash)

		if body.PrevHash != expectedPrevHash || body.ChainHash != cHash || r.Header.Get("X-Proxy-Signature") != wantSig {
			w.WriteHeader(http.StatusUnauthorized)
			_, _ = w.Write([]byte(`{"error":"invalid_hmac_chain"}`))
			return
		}

		expectedPrevHash = cHash
		receivedSeqs = append(receivedSeqs, body.Seq)
		receivedTimestamps = append(receivedTimestamps, body.CollectedAt)

		_ = json.NewEncoder(w).Encode(IngestResponse{
			Status:        "applied",
			AckedSeq:      body.Seq,
			LastChainHash: cHash,
		})
	}))
	defer central.Close()

	dbPath := filepath.Join(t.TempDir(), "outage-buffer.db")
	q, err := storage.Open(dbPath, proxyUUID, secret, 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	client := NewClient(central.URL, proxyUUID, token, "0.2.0-test", q)
	client.HTTP = central.Client()
	client.ReconnectJitterMax = 0 // deterministic instant replay in tests

	// 1. Simulate 12 polling cycles (1 hour at 5-minute step) while WAN is DOWN
	t0 := time.Now().Unix() - 3600
	for i := 1; i <= 12; i++ {
		ts := t0 + int64(i*300)
		payload, _ := json.Marshal(poller.BatchPayload{
			Samples: []poller.DeviceSample{{
				LogicalHostname: "br-micro-rtr01",
				Timestamp:       ts,
				ICMP:            &poller.ICMPSample{Status: 1, RTTAvgMs: 8.5},
			}},
		})
		if _, err := q.Enqueue(ctx, ts, payload); err != nil {
			t.Fatalf("enqueue offline poll %d: %v", i, err)
		}
	}

	// Attempt drain while WAN is still DOWN -> must fail gracefully and keep all 12 batches intact
	if n, err := client.DrainFIFO(ctx, 50); err == nil || n != 0 {
		t.Fatalf("expected error & 0 drained while WAN down, got n=%d err=%v", n, err)
	}
	if cnt, _ := q.Count(ctx); cnt != 12 {
		t.Fatalf("expected 12 buffered batches preserved on disk, got %d", cnt)
	}

	// 2. WAN RECOVERS + 1 new live poll arrives at seq=13 (must NOT leap ahead of seq 1..12!)
	wanDown.Store(false)
	liveTs := t0 + int64(13*300)
	livePayload, _ := json.Marshal(poller.BatchPayload{
		Samples: []poller.DeviceSample{{LogicalHostname: "br-micro-rtr01", Timestamp: liveTs}},
	})
	if _, err := q.Enqueue(ctx, liveTs, livePayload); err != nil {
		t.Fatalf("enqueue live poll 13: %v", err)
	}

	replayed, err := client.DrainFIFO(ctx, 50)
	if err != nil {
		t.Fatalf("drain after WAN recovery failed: %v", err)
	}
	if replayed != 13 {
		t.Fatalf("expected 13 chronologically replayed batches, got %d", replayed)
	}
	if gzipCount != 13 {
		t.Fatalf("expected all 13 batches gzip-compressed, got %d", gzipCount)
	}
	if cnt, _ := q.Count(ctx); cnt != 0 {
		t.Fatalf("expected 0 remaining batches after full drain, got %d", cnt)
	}

	// Assert strict ascending chronological order (1..13) with zero gaps!
	if len(receivedSeqs) != 13 {
		t.Fatalf("expected 13 received batches, got %d", len(receivedSeqs))
	}
	for i := 0; i < 13; i++ {
		if receivedSeqs[i] != uint64(i+1) {
			t.Fatalf("out-of-order seq at index %d: got %d", i, receivedSeqs[i])
		}
		if i > 0 && receivedTimestamps[i] <= receivedTimestamps[i-1] {
			t.Fatalf("non-monotonic timestamp at index %d: %d <= %d", i, receivedTimestamps[i], receivedTimestamps[i-1])
		}
	}
}
