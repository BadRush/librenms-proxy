package sync

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"testing"

	"github.com/BadRush/librenms-proxy/agent/internal/storage"
	"github.com/BadRush/librenms-proxy/agent/internal/updater"
)

func TestHeartbeatDeliversAndClearsUpdateEventTelemetry(t *testing.T) {
	q, err := storage.Open(filepath.Join(t.TempDir(), "buf.db"), "uuid-1", "secret-1", 14, 256)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	var received []map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var body map[string]any
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		received = append(received, body)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"status":"ok","clock_status":"ok","manifest_version":1}`))
	}))
	defer srv.Close()

	c := NewClient(srv.URL, "uuid-1", "tok-1", "0.9.0", q)
	c.HTTP = srv.Client()

	clearedCalls := 0
	c.OnUpdateEventSent = func() { clearedCalls++ }
	c.SetPendingUpdateEvent(&updater.UpdateEvent{
		Status:      "rolled_back",
		FromVersion: "0.8.2",
		ToVersion:   "0.9.0",
		Reason:      "heartbeat_timeout_60s",
	})

	// First heartbeat sends update_event and clears it on HTTP 200
	if _, err := c.Heartbeat(context.Background()); err != nil {
		t.Fatalf("first heartbeat failed: %v", err)
	}
	if clearedCalls != 1 {
		t.Fatalf("expected OnUpdateEventSent called once, got %d", clearedCalls)
	}
	evMap, ok := received[0]["update_event"].(map[string]any)
	if !ok || evMap["status"] != "rolled_back" || evMap["reason"] != "heartbeat_timeout_60s" {
		t.Fatalf("expected update_event payload on first heartbeat, got %+v", received[0])
	}

	// Second heartbeat must NOT re-send the already acknowledged update_event
	if _, err := c.Heartbeat(context.Background()); err != nil {
		t.Fatalf("second heartbeat failed: %v", err)
	}
	if _, exists := received[1]["update_event"]; exists {
		t.Fatalf("expected update_event omitted on second heartbeat, got %+v", received[1])
	}
}

func TestHeartbeatIncludesCycleTimingTelemetry(t *testing.T) {
	q, err := storage.Open(filepath.Join(t.TempDir(), "buf.db"), "uuid-2", "secret-2", 14, 256)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	var body map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"status":"ok","clock_status":"ok","manifest_version":1}`))
	}))
	defer srv.Close()

	c := NewClient(srv.URL, "uuid-2", "tok-2", "0.9.4", q)
	c.HTTP = srv.Client()
	c.SetCycleTelemetry(4800, 300)

	if _, err := c.Heartbeat(context.Background()); err != nil {
		t.Fatalf("heartbeat failed: %v", err)
	}

	if got, ok := body["last_poll_duration_ms"].(float64); !ok || int64(got) != 4800 {
		t.Fatalf("expected last_poll_duration_ms=4800, got %+v", body["last_poll_duration_ms"])
	}
	if got, ok := body["last_cycle_delta_sec"].(float64); !ok || int64(got) != 300 {
		t.Fatalf("expected last_cycle_delta_sec=300, got %+v", body["last_cycle_delta_sec"])
	}
}
