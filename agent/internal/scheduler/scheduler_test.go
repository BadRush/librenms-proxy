package scheduler

import (
	"context"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/metrics"
	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
	proxysync "github.com/BadRush/librenms-proxy/agent/internal/sync"
)

type stubCollector struct {
	fn func(ctx context.Context, manifest poller.Manifest, now int64) (poller.BatchPayload, error)
}

func (s stubCollector) PollAll(ctx context.Context, manifest poller.Manifest, now int64) (poller.BatchPayload, error) {
	return s.fn(ctx, manifest, now)
}

func TestFixedRatePollUnaffectedBySlowConcurrentDiscovery(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	q, err := storage.Open(filepath.Join(t.TempDir(), "buf.db"), "uuid-sched-1", "secret-1", 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	manifest := &poller.Manifest{
		ManifestVersion: 1,
		PollIntervalSec: 300,
		Devices: []poller.DeviceTarget{
			{DeviceMapID: 1, LogicalHostname: "core-1", TargetIP: "10.0.0.1"},
		},
	}

	var (
		mu          sync.Mutex
		pollTimes   []time.Time
		discStarted atomic.Int32
	)

	runner := New(Config{
		PollInterval:            120 * time.Millisecond,
		SyncRetryInterval:       1 * time.Hour,
		DiscoveryInterval:       40 * time.Millisecond,
		DiscoveryJobTimeout:     500 * time.Millisecond,
		MaxDiscoveryConcurrency: 1,
		GetManifest:             func() *poller.Manifest { return manifest },
		Collector: stubCollector{
			fn: func(_ context.Context, _ poller.Manifest, now int64) (poller.BatchPayload, error) {
				ok := true
				mu.Lock()
				pollTimes = append(pollTimes, time.Now())
				count := len(pollTimes)
				mu.Unlock()
				if count >= 4 {
					cancel()
				}
				return poller.BatchPayload{
					Samples: []poller.DeviceSample{
						{LogicalHostname: "core-1", Timestamp: now, SNMPReachable: &ok},
					},
				}, nil
			},
		},
		Enqueue: q.Enqueue,
		Drain:   func(_ context.Context, _ int) (int, error) { return 0, nil },
		RunDiscovery: func(dCtx context.Context) {
			discStarted.Add(1)
			// Simulate a slow 400ms failing discovery job (> 3x poll interval)
			select {
			case <-time.After(400 * time.Millisecond):
			case <-dCtx.Done():
			}
		},
		Logger: func(string, ...any) {},
	})

	runner.Run(ctx, true, true)

	if discStarted.Load() == 0 {
		t.Fatalf("expected background discovery goroutine to have started")
	}

	mu.Lock()
	defer mu.Unlock()
	if len(pollTimes) < 4 {
		t.Fatalf("expected at least 4 polls, got %d", len(pollTimes))
	}

	// Verify consecutive poll deltas stay close to 120ms (never blocked by the 400ms discovery job)
	for i := 1; i < len(pollTimes); i++ {
		delta := pollTimes[i].Sub(pollTimes[i-1])
		if delta > 220*time.Millisecond {
			t.Fatalf("poll #%d delayed by concurrent discovery: delta=%s (expected ~120ms)", i, delta)
		}
	}
}

func TestDecoupledAsyncSyncBuffersOnScheduleDuringCentral504Timeout(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	q, err := storage.Open(filepath.Join(t.TempDir(), "buf.db"), "uuid-sched-2", "secret-2", 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	// Mock Central returning slow 504 Gateway Timeout during first 2 attempts, then 200 OK
	var (
		centralOnline atomic.Bool
		ackedSeqs     []uint64
		ackedMu       sync.Mutex
	)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/proxy/v1/ingest" {
			w.WriteHeader(http.StatusOK)
			return
		}
		if !centralOnline.Load() {
			time.Sleep(250 * time.Millisecond) // slow Central 504
			w.WriteHeader(http.StatusGatewayTimeout)
			return
		}
		ackedMu.Lock()
		seq := uint64(len(ackedSeqs) + 1)
		ackedSeqs = append(ackedSeqs, seq)
		ackedMu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte(`{"status":"ok"}`))
	}))
	defer srv.Close()

	client := proxysync.NewClient(srv.URL, "uuid-sched-2", "tok", "0.9.4", q)
	client.HTTP = srv.Client()
	client.ReconnectJitterMax = 0
	client.SigningSecret = "secret-2"
	client.UseGzip = false

	manifest := &poller.Manifest{
		ManifestVersion: 1,
		Devices:         []poller.DeviceTarget{{DeviceMapID: 1, LogicalHostname: "edge-1", TargetIP: "10.0.0.1"}},
	}

	var (
		pollMu    sync.Mutex
		pollTimes []time.Time
		stats     = metrics.NewStats()
	)

	runner := New(Config{
		PollInterval:      100 * time.Millisecond,
		SyncRetryInterval: 80 * time.Millisecond,
		GetManifest:       func() *poller.Manifest { return manifest },
		Collector: stubCollector{
			fn: func(_ context.Context, _ poller.Manifest, now int64) (poller.BatchPayload, error) {
				ok := true
				pollMu.Lock()
				pollTimes = append(pollTimes, time.Now())
				n := len(pollTimes)
				pollMu.Unlock()
				if n == 3 {
					// Bring Central online after 3 cycles buffered locally during 504 outage
					centralOnline.Store(true)
				}
				return poller.BatchPayload{
					Samples: []poller.DeviceSample{{LogicalHostname: "edge-1", Timestamp: now, SNMPReachable: &ok}},
				}, nil
			},
		},
		Enqueue: q.Enqueue,
		Drain:   client.DrainFIFO,
		Stats:   stats,
		Logger:  func(string, ...any) {},
	})

	done := make(chan struct{})
	go func() {
		defer close(done)
		runner.Run(ctx, true, false)
	}()

	// Wait until all 3+ cycles are drained after Central recovers
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		if stats.SyncedCycles.Load() >= 3 {
			break
		}
		time.Sleep(25 * time.Millisecond)
	}
	cancel()
	<-done

	pollMu.Lock()
	if len(pollTimes) < 3 {
		pollMu.Unlock()
		t.Fatalf("expected >= 3 local polls buffered during Central 504 outage, got %d", len(pollTimes))
	}
	// Polls 1->2->3 must occur ~100ms apart despite 250ms Central 504 latency
	for i := 1; i < 3; i++ {
		delta := pollTimes[i].Sub(pollTimes[i-1])
		if delta > 200*time.Millisecond {
			pollMu.Unlock()
			t.Fatalf("poller blocked by Central 504 sync: poll #%d delta=%s", i, delta)
		}
	}
	pollMu.Unlock()

	if stats.SyncedCycles.Load() < 3 {
		t.Fatalf("expected buffered cycles to drain after Central recovered, synced=%d", stats.SyncedCycles.Load())
	}
}

func TestCycleTelemetryLogsAndHeartbeatDangerAlert(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	q, err := storage.Open(filepath.Join(t.TempDir(), "buf.db"), "uuid-sched-3", "secret-3", 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	manifest := &poller.Manifest{
		ManifestVersion: 1,
		Devices: []poller.DeviceTarget{
			{DeviceMapID: 1, LogicalHostname: "ok-rtr", TargetIP: "10.0.0.1"},
			{DeviceMapID: 2, LogicalHostname: "bad-rtr", TargetIP: "10.0.0.2"},
		},
	}

	var (
		logsMu     sync.Mutex
		logs       []string
		dangerHits atomic.Int32
		stats      = metrics.NewStats()
	)

	runner := New(Config{
		PollInterval:     80 * time.Millisecond,
		PollDurationWarn: 25 * time.Millisecond,
		CycleDeltaWarn:   500 * time.Millisecond,
		GetManifest:      func() *poller.Manifest { return manifest },
		Collector: stubCollector{
			fn: func(_ context.Context, _ poller.Manifest, now int64) (poller.BatchPayload, error) {
				time.Sleep(35 * time.Millisecond) // exceeds 25ms PollDurationWarn
				ok := true
				fail := false
				return poller.BatchPayload{
					Samples: []poller.DeviceSample{
						{LogicalHostname: "ok-rtr", Timestamp: now, SNMPReachable: &ok},
						{LogicalHostname: "bad-rtr", Timestamp: now, SNMPReachable: &fail},
					},
				}, nil
			},
		},
		Enqueue: q.Enqueue,
		Drain:   func(_ context.Context, _ int) (int, error) { return 0, nil },
		Stats:   stats,
		OnHeartbeatDanger: func(_ CycleMetrics) {
			dangerHits.Add(1)
			cancel()
		},
		Logger: func(format string, args ...any) {
			logsMu.Lock()
			logs = append(logs, format)
			logsMu.Unlock()
		},
	})

	runner.Run(ctx, true, false)

	if dangerHits.Load() < 1 || stats.HeartbeatDanger.Load() < 1 {
		t.Fatalf("expected heartbeat danger alert when poll_took > warn threshold")
	}
	if stats.LastPollDurationMs.Load() < 25 {
		t.Fatalf("expected LastPollDurationMs >= 25, got %d", stats.LastPollDurationMs.Load())
	}

	logsMu.Lock()
	joined := strings.Join(logs, "\n")
	logsMu.Unlock()
	if !strings.Contains(joined, "poll seq=%d ok=%d failed=%d poll_took=%.1fs cycle_delta=%.1fs") {
		t.Fatalf("expected structured cycle telemetry log line, got: %s", joined)
	}
}
