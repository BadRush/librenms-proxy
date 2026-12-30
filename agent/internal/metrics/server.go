package metrics

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"runtime"
	"sync/atomic"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

// Stats holds lock-free operational counters exposed via /metrics and /healthz.
type Stats struct {
	PollCycles         atomic.Uint64
	SyncedCycles       atomic.Uint64
	DiscoveryJobs      atomic.Uint64
	WANErrors          atomic.Uint64
	RateLimited        atomic.Uint64
	Quarantined        atomic.Uint64
	HeartbeatDanger    atomic.Uint64
	LastSyncEpoch      atomic.Int64
	LastPollDurationMs atomic.Int64
	LastCycleDeltaSec  atomic.Int64
	StartedEpoch       int64
}

func NewStats() *Stats {
	return &Stats{StartedEpoch: time.Now().Unix()}
}

// NewHandler constructs an HTTP mux serving Prometheus /metrics and JSON /healthz.
func NewHandler(proxyUUID, version string, q *storage.Queue, stats *Stats) http.Handler {
	mux := http.NewServeMux()

	mux.HandleFunc("/healthz", func(w http.ResponseWriter, r *http.Request) {
		ctx := r.Context()
		queued, _ := q.Count(ctx)
		quarantined, _ := q.QuarantineCount(ctx)
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"status":                "ok",
			"version":               version,
			"proxy_uuid":            proxyUUID,
			"uptime_sec":            time.Now().Unix() - stats.StartedEpoch,
			"queued_batches":        queued,
			"quarantined":           quarantined,
			"sqlite_bytes":          q.SizeBytes(),
			"last_sync_epoch":       stats.LastSyncEpoch.Load(),
			"last_poll_duration_ms": stats.LastPollDurationMs.Load(),
			"last_cycle_delta_sec":  stats.LastCycleDeltaSec.Load(),
			"heartbeat_danger":      stats.HeartbeatDanger.Load(),
		})
	})

	mux.HandleFunc("/metrics", func(w http.ResponseWriter, r *http.Request) {
		ctx := r.Context()
		queued, _ := q.Count(ctx)
		quarantined, _ := q.QuarantineCount(ctx)
		var mem runtime.MemStats
		runtime.ReadMemStats(&mem)

		w.Header().Set("Content-Type", "text/plain; version=0.0.4; charset=utf-8")
		_, _ = fmt.Fprintf(w,
			"# HELP librenms_proxy_up 1 if the proxy agent process is running.\n"+
				"# TYPE librenms_proxy_up gauge\n"+
				"librenms_proxy_up{version=%q} 1\n"+
				"# HELP librenms_proxy_queued_batches Pending cycles buffered in local SQLite WAL.\n"+
				"# TYPE librenms_proxy_queued_batches gauge\n"+
				"librenms_proxy_queued_batches %d\n"+
				"# HELP librenms_proxy_quarantined_batches Permanently rejected batches moved to quarantine.\n"+
				"# TYPE librenms_proxy_quarantined_batches gauge\n"+
				"librenms_proxy_quarantined_batches %d\n"+
				"# HELP librenms_proxy_sqlite_bytes Local SQLite WAL buffer footprint in bytes.\n"+
				"# TYPE librenms_proxy_sqlite_bytes gauge\n"+
				"librenms_proxy_sqlite_bytes %d\n"+
				"# HELP librenms_proxy_poll_cycles_total Total local branch poll cycles completed.\n"+
				"# TYPE librenms_proxy_poll_cycles_total counter\n"+
				"librenms_proxy_poll_cycles_total %d\n"+
				"# HELP librenms_proxy_synced_cycles_total Total cycles acknowledged by Central.\n"+
				"# TYPE librenms_proxy_synced_cycles_total counter\n"+
				"librenms_proxy_synced_cycles_total %d\n"+
				"# HELP librenms_proxy_discovery_jobs_total Total outbound reverse SNMP discovery jobs completed.\n"+
				"# TYPE librenms_proxy_discovery_jobs_total counter\n"+
				"librenms_proxy_discovery_jobs_total %d\n"+
				"# HELP librenms_proxy_wan_errors_total Total WAN check-in or sync failures.\n"+
				"# TYPE librenms_proxy_wan_errors_total counter\n"+
				"librenms_proxy_wan_errors_total %d\n"+
				"# HELP librenms_proxy_rate_limited_total Total HTTP 429 responses respected.\n"+
				"# TYPE librenms_proxy_rate_limited_total counter\n"+
				"librenms_proxy_rate_limited_total %d\n"+
				"# HELP librenms_proxy_last_sync_epoch Unix timestamp of last successful sync to Central.\n"+
				"# TYPE librenms_proxy_last_sync_epoch gauge\n"+
				"librenms_proxy_last_sync_epoch %d\n"+
				"# HELP librenms_proxy_last_poll_duration_ms Duration of the most recent local poll cycle in milliseconds.\n"+
				"# TYPE librenms_proxy_last_poll_duration_ms gauge\n"+
				"librenms_proxy_last_poll_duration_ms %d\n"+
				"# HELP librenms_proxy_last_cycle_delta_seconds Wall-clock seconds between the last two local poll cycles.\n"+
				"# TYPE librenms_proxy_last_cycle_delta_seconds gauge\n"+
				"librenms_proxy_last_cycle_delta_seconds %d\n"+
				"# HELP librenms_proxy_heartbeat_danger_total Total poll cycles exceeding 120s duration or 450s cycle delta.\n"+
				"# TYPE librenms_proxy_heartbeat_danger_total counter\n"+
				"librenms_proxy_heartbeat_danger_total %d\n"+
				"# HELP librenms_proxy_go_alloc_bytes Current Go heap allocation in bytes.\n"+
				"# TYPE librenms_proxy_go_alloc_bytes gauge\n"+
				"librenms_proxy_go_alloc_bytes %d\n",
			version,
			queued,
			quarantined,
			q.SizeBytes(),
			stats.PollCycles.Load(),
			stats.SyncedCycles.Load(),
			stats.DiscoveryJobs.Load(),
			stats.WANErrors.Load(),
			stats.RateLimited.Load(),
			stats.LastSyncEpoch.Load(),
			stats.LastPollDurationMs.Load(),
			stats.LastCycleDeltaSec.Load(),
			stats.HeartbeatDanger.Load(),
			mem.Alloc,
		)
	})

	return mux
}

// Serve runs the local observability HTTP server until ctx is cancelled.
func Serve(ctx context.Context, addr, proxyUUID, version string, q *storage.Queue, stats *Stats) error {
	srv := &http.Server{
		Addr:              addr,
		Handler:           NewHandler(proxyUUID, version, q, stats),
		ReadHeaderTimeout: 5 * time.Second,
	}

	go func() {
		<-ctx.Done()
		shutdownCtx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
		defer cancel()
		_ = srv.Shutdown(shutdownCtx)
	}()

	err := srv.ListenAndServe()
	if err == http.ErrServerClosed {
		return nil
	}
	return err
}
