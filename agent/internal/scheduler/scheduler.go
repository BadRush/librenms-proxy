package scheduler

import (
	"context"
	"encoding/json"
	"log"
	"math"
	"sync"
	"sync/atomic"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/metrics"
	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

// CycleMetrics summarizes a completed local branch poll cycle.
type CycleMetrics struct {
	Seq            uint64
	OKCount        int
	FailedCount    int
	PollDuration   time.Duration
	CycleDelta     time.Duration
	HeartbeatRisk  bool
	CollectedEpoch int64
}

// Config configures the decoupled fixed-rate poller, async sync worker, and background discovery loop.
type Config struct {
	PollInterval             time.Duration
	SyncRetryInterval        time.Duration
	DiscoveryInterval        time.Duration
	DiscoveryJobTimeout      time.Duration
	MaxDiscoveryConcurrency  int
	PollDurationWarn         time.Duration
	CycleDeltaWarn           time.Duration
	GetManifest              func() *poller.Manifest
	Collector                poller.Collector
	Enqueue                  func(ctx context.Context, collectedAt int64, rawPayload []byte) (*storage.Batch, error)
	Drain                    func(ctx context.Context, maxPerPass int) (int, error)
	RunDiscovery             func(ctx context.Context)
	Stats                    *metrics.Stats
	OnCycleComplete          func(m CycleMetrics)
	OnHeartbeatDanger        func(m CycleMetrics)
	Logger                   func(format string, args ...any)
}

// Runner coordinates three independent, non-blocking loops:
//  1. Fixed-rate poll loop (wall-clock ticker + atomic.Bool non-overlapping guard)
//  2. Decoupled async sync loop (triggered immediately after enqueue + retry ticker)
//  3. Decoupled background discovery loop (bounded concurrency + strict job timeout)
type Runner struct {
	cfg Config

	pollInFlight   atomic.Bool
	lastCycleMu    sync.Mutex
	lastCycleStart time.Time

	drainMu       sync.Mutex
	syncTriggerCh chan struct{}
	pollTriggerCh chan struct{}
	intervalCh    chan time.Duration
	discSem       chan struct{}
}

// New creates a Runner with safe production defaults.
func New(cfg Config) *Runner {
	if cfg.PollInterval <= 0 {
		cfg.PollInterval = 300 * time.Second
	}
	if cfg.SyncRetryInterval <= 0 {
		cfg.SyncRetryInterval = 30 * time.Second
	}
	if cfg.DiscoveryInterval <= 0 {
		cfg.DiscoveryInterval = 15 * time.Second
	}
	if cfg.DiscoveryJobTimeout <= 0 {
		cfg.DiscoveryJobTimeout = 60 * time.Second
	}
	if cfg.MaxDiscoveryConcurrency <= 0 || cfg.MaxDiscoveryConcurrency > 2 {
		cfg.MaxDiscoveryConcurrency = 2
	}
	if cfg.PollDurationWarn <= 0 {
		cfg.PollDurationWarn = 120 * time.Second
	}
	if cfg.CycleDeltaWarn <= 0 {
		cfg.CycleDeltaWarn = 450 * time.Second
	}
	if cfg.Logger == nil {
		cfg.Logger = log.Printf
	}

	return &Runner{
		cfg:           cfg,
		syncTriggerCh: make(chan struct{}, 1),
		pollTriggerCh: make(chan struct{}, 1),
		intervalCh:    make(chan time.Duration, 1),
		discSem:       make(chan struct{}, cfg.MaxDiscoveryConcurrency),
	}
}

// TriggerPoll requests an immediate non-blocking poll cycle (e.g. newly assigned device).
func (r *Runner) TriggerPoll() {
	select {
	case r.pollTriggerCh <- struct{}{}:
	default:
	}
}

// TriggerSync wakes the decoupled async sync goroutine without blocking the caller.
func (r *Runner) TriggerSync() {
	select {
	case r.syncTriggerCh <- struct{}{}:
	default:
	}
}

// UpdatePollInterval dynamically adjusts the fixed-rate poll ticker interval.
func (r *Runner) UpdatePollInterval(d time.Duration) {
	if d <= 0 {
		return
	}
	select {
	case r.intervalCh <- d:
	default:
		// Replace stale pending interval update
		select {
		case <-r.intervalCh:
		default:
		}
		select {
		case r.intervalCh <- d:
		default:
		}
	}
}

// Run starts all three independent loops and blocks until ctx is cancelled and all workers exit.
func (r *Runner) Run(ctx context.Context, runInitialPoll bool, runInitialDiscovery bool) {
	var wg sync.WaitGroup

	// 1. Decoupled Async Sync Goroutine
	wg.Add(1)
	go func() {
		defer wg.Done()
		r.syncLoop(ctx)
	}()

	// 2. Decoupled Background Discovery Goroutine
	if r.cfg.RunDiscovery != nil {
		wg.Add(1)
		go func() {
			defer wg.Done()
			r.discoveryLoop(ctx, runInitialDiscovery)
		}()
	}

	// 3. Fixed-Rate Poll Loop (runs on caller goroutine or spawned cleanly)
	r.pollLoop(ctx, runInitialPoll)

	wg.Wait()
}

func (r *Runner) pollLoop(ctx context.Context, runInitial bool) {
	interval := r.cfg.PollInterval
	ticker := time.NewTicker(interval)
	defer ticker.Stop()

	var pollWG sync.WaitGroup
	defer pollWG.Wait()

	dispatchPoll := func() {
		if !r.pollInFlight.CompareAndSwap(false, true) {
			r.cfg.Logger("WARNING: skipping overlapping poll tick (previous poll cycle still in progress)")
			return
		}
		pollWG.Add(1)
		go func() {
			defer pollWG.Done()
			defer r.pollInFlight.Store(false)
			r.executePollCycle(ctx)
		}()
	}

	if runInitial {
		dispatchPoll()
	}

	for {
		select {
		case <-ctx.Done():
			return

		case newInterval := <-r.intervalCh:
			if newInterval > 0 && newInterval != interval {
				interval = newInterval
				ticker.Reset(interval)
				r.cfg.Logger("updated poll interval to %s", interval)
			}

		case <-r.pollTriggerCh:
			dispatchPoll()

		case <-ticker.C:
			dispatchPoll()
		}
	}
}

func (r *Runner) executePollCycle(ctx context.Context) {
	if r.cfg.GetManifest == nil || r.cfg.Collector == nil || r.cfg.Enqueue == nil {
		return
	}
	m := r.cfg.GetManifest()
	if m == nil || len(m.Devices) == 0 {
		return
	}

	startedAt := time.Now()
	nowEpoch := startedAt.Unix()

	r.lastCycleMu.Lock()
	var cycleDelta time.Duration
	if !r.lastCycleStart.IsZero() {
		cycleDelta = startedAt.Sub(r.lastCycleStart)
	}
	r.lastCycleStart = startedAt
	r.lastCycleMu.Unlock()

	batchPayload, err := r.cfg.Collector.PollAll(ctx, *m, nowEpoch)
	if err != nil {
		r.cfg.Logger("local poll error: %v", err)
		return
	}

	raw, err := json.Marshal(batchPayload)
	if err != nil {
		r.cfg.Logger("marshal payload error: %v", err)
		return
	}

	queued, err := r.cfg.Enqueue(ctx, nowEpoch, raw)
	if err != nil || queued == nil {
		r.cfg.Logger("local WAL enqueue error: %v", err)
		return
	}

	pollTook := time.Since(startedAt)
	okCount, failedCount := countSampleOutcomes(batchPayload.Samples)
	heartbeatRisk := pollTook > r.cfg.PollDurationWarn || (cycleDelta > 0 && cycleDelta > r.cfg.CycleDeltaWarn)

	if r.cfg.Stats != nil {
		r.cfg.Stats.PollCycles.Add(1)
		r.cfg.Stats.LastPollDurationMs.Store(pollTook.Milliseconds())
		r.cfg.Stats.LastCycleDeltaSec.Store(int64(math.Round(cycleDelta.Seconds())))
		if heartbeatRisk {
			r.cfg.Stats.HeartbeatDanger.Add(1)
		}
	}

	r.cfg.Logger("poll seq=%d ok=%d failed=%d poll_took=%.1fs cycle_delta=%.1fs",
		queued.Seq, okCount, failedCount, pollTook.Seconds(), cycleDelta.Seconds())

	cm := CycleMetrics{
		Seq:            queued.Seq,
		OKCount:        okCount,
		FailedCount:    failedCount,
		PollDuration:   pollTook,
		CycleDelta:     cycleDelta,
		HeartbeatRisk:  heartbeatRisk,
		CollectedEpoch: nowEpoch,
	}

	if heartbeatRisk {
		r.cfg.Logger("WARN: heartbeat danger on poll seq=%d (poll_took=%.1fs cycle_delta=%.1fs; LibreNMS RRD heartbeat=600s)",
			queued.Seq, pollTook.Seconds(), cycleDelta.Seconds())
		if r.cfg.OnHeartbeatDanger != nil {
			r.cfg.OnHeartbeatDanger(cm)
		}
	}

	if r.cfg.OnCycleComplete != nil {
		r.cfg.OnCycleComplete(cm)
	}

	// Wake decoupled async sync goroutine immediately (never blocks poller)
	r.TriggerSync()
}

func (r *Runner) syncLoop(ctx context.Context) {
	if r.cfg.Drain == nil {
		return
	}
	retryTicker := time.NewTicker(r.cfg.SyncRetryInterval)
	defer retryTicker.Stop()

	runDrain := func() {
		if !r.drainMu.TryLock() {
			return
		}
		defer r.drainMu.Unlock()

		replayed, err := r.cfg.Drain(ctx, 50)
		if err != nil {
			if ctx.Err() != nil {
				return
			}
			if r.cfg.Stats != nil {
				r.cfg.Stats.WANErrors.Add(1)
			}
			r.cfg.Logger("central unreachable; queued batches safely stored locally (%v)", err)
			return
		}
		if replayed > 0 {
			if r.cfg.Stats != nil {
				r.cfg.Stats.SyncedCycles.Add(uint64(replayed))
				r.cfg.Stats.LastSyncEpoch.Store(time.Now().Unix())
			}
			r.cfg.Logger("synced %d cycle(s) to Central", replayed)
		}
	}

	for {
		select {
		case <-ctx.Done():
			return
		case <-r.syncTriggerCh:
			runDrain()
		case <-retryTicker.C:
			runDrain()
		}
	}
}

func (r *Runner) discoveryLoop(ctx context.Context, runInitial bool) {
	ticker := time.NewTicker(r.cfg.DiscoveryInterval)
	defer ticker.Stop()

	var discWG sync.WaitGroup
	defer discWG.Wait()

	dispatchDiscovery := func() {
		select {
		case r.discSem <- struct{}{}:
		default:
			// Max concurrent discovery passes already in flight; skip without blocking
			return
		}

		discWG.Add(1)
		go func() {
			defer discWG.Done()
			defer func() { <-r.discSem }()

			jobCtx, cancel := context.WithTimeout(ctx, r.cfg.DiscoveryJobTimeout)
			defer cancel()
			r.cfg.RunDiscovery(jobCtx)
		}()
	}

	if runInitial {
		dispatchDiscovery()
	}

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			dispatchDiscovery()
		}
	}
}

func countSampleOutcomes(samples []poller.DeviceSample) (okCount, failedCount int) {
	for _, s := range samples {
		icmpDown := s.ICMP != nil && s.ICMP.Status == 0
		snmpDown := s.SNMPReachable != nil && !*s.SNMPReachable
		if icmpDown || snmpDown {
			failedCount++
		} else {
			okCount++
		}
	}
	return okCount, failedCount
}
