package metrics

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"testing"

	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

func TestHealthzAndPrometheusMetrics(t *testing.T) {
	dbPath := filepath.Join(t.TempDir(), "metrics.db")
	q, err := storage.Open(dbPath, "uuid-metrics", "secret", 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	stats := NewStats()
	stats.PollCycles.Add(5)
	stats.SyncedCycles.Add(4)
	stats.RateLimited.Add(1)

	handler := NewHandler("uuid-metrics", "0.4.0", q, stats)

	// 1. /healthz
	rec := httptest.NewRecorder()
	handler.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("expected 200 on /healthz, got %d", rec.Code)
	}
	var health map[string]any
	if err := json.Unmarshal(rec.Body.Bytes(), &health); err != nil {
		t.Fatalf("invalid json healthz: %v", err)
	}
	if health["status"] != "ok" || health["version"] != "0.4.0" {
		t.Fatalf("unexpected healthz payload: %+v", health)
	}

	// 2. /metrics
	recM := httptest.NewRecorder()
	handler.ServeHTTP(recM, httptest.NewRequest(http.MethodGet, "/metrics", nil))
	if recM.Code != http.StatusOK {
		t.Fatalf("expected 200 on /metrics, got %d", recM.Code)
	}
	body := recM.Body.String()
	for _, want := range []string{
		`librenms_proxy_up{version="0.4.0"} 1`,
		`librenms_proxy_poll_cycles_total 5`,
		`librenms_proxy_synced_cycles_total 4`,
		`librenms_proxy_rate_limited_total 1`,
	} {
		if !strings.Contains(body, want) {
			t.Fatalf("expected %q in /metrics output:\n%s", want, body)
		}
	}
}
