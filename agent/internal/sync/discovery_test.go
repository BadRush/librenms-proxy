package sync

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"testing"

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
	"github.com/BadRush/librenms-proxy/agent/internal/relay"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

func TestDiscoveryPollAndSignedResultSubmission(t *testing.T) {
	const (
		proxyUUID     = "11111111-2222-3333-4444-555555555555"
		bearerToken   = "lnp_test_discovery_token"
		signingSecret = "super-secret-signing-key"
	)

	pollCalls := 0
	var verifiedSig bool
	var receivedJobID int64

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+bearerToken || r.Header.Get("X-Proxy-Id") != proxyUUID {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}

		switch r.URL.Path {
		case "/api/proxy/v1/discovery/poll":
			pollCalls++
			if pollCalls == 1 {
				w.WriteHeader(http.StatusNoContent)
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{
				"status": "job_assigned",
				"job": map[string]any{
					"job_id":           42,
					"device_map_id":    7,
					"logical_hostname": "br-bdg-rtr01",
					"target_ip":        "172.30.10.10",
					"snmp_port":        161,
					"snmp_version":     "v2c",
					"credentials":      map[string]string{"community": "public"},
					"timeout_sec":      5,
					"max_interfaces":   128,
				},
			})

		case "/api/proxy/v1/discovery/result":
			raw, _ := io.ReadAll(r.Body)
			expectedSig := crypto.SignChainHash(signingSecret, crypto.ComputePayloadHash(raw))
			verifiedSig = r.Header.Get("X-Proxy-Signature") == expectedSig

			var res relay.DiscoveryResult
			_ = json.Unmarshal(raw, &res)
			receivedJobID = res.JobID

			_ = json.NewEncoder(w).Encode(map[string]any{
				"status":           "completed",
				"job_id":           res.JobID,
				"manifest_version": 9,
			})

		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()

	dbPath := filepath.Join(t.TempDir(), "buffer.db")
	q, err := storage.Open(dbPath, proxyUUID, signingSecret, 14, 256)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	client := NewClient(srv.URL, proxyUUID, bearerToken, "0.3.0", q)
	client.SigningSecret = signingSecret
	client.HTTP = srv.Client()

	ctx := context.Background()

	// First poll -> 204 No Content -> nil job
	job, err := client.PollDiscovery(ctx)
	if err != nil || job != nil {
		t.Fatalf("expected (nil, nil) on 204, got (%+v, %v)", job, err)
	}

	// Second poll -> job #42
	job, err = client.PollDiscovery(ctx)
	if err != nil || job == nil {
		t.Fatalf("expected job #42, got (%+v, %v)", job, err)
	}
	if job.JobID != 42 || job.Credentials.Community != "public" {
		t.Fatalf("unexpected job payload: %+v", job)
	}

	// Submit signed discovery result
	manifestVer, err := client.SubmitDiscoveryResult(ctx, relay.DiscoveryResult{
		JobID:  job.JobID,
		Status: "ok",
		System: relay.DiscoveredSystem{OS: "linux", Hardware: "Branch Router"},
		Ports:  []relay.DiscoveredPort{{IfIndex: 1, IfName: "eth0", OperStatus: 1}},
	})
	if err != nil {
		t.Fatalf("submit discovery result failed: %v", err)
	}
	if !verifiedSig {
		t.Fatalf("expected valid HMAC-SHA256 X-Proxy-Signature header on discovery result")
	}
	if receivedJobID != 42 || manifestVer != 9 {
		t.Fatalf("expected jobID=42 manifestVer=9, got jobID=%d manifestVer=%d", receivedJobID, manifestVer)
	}
}
