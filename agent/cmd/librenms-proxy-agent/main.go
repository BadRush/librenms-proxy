package main

import (
	"context"
	"flag"
	"fmt"
	"log"
	"math"
	"os"
	"os/signal"
	"strconv"
	"sync"
	"syscall"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/metrics"
	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/relay"
	"github.com/BadRush/librenms-proxy/agent/internal/scanner"
	"github.com/BadRush/librenms-proxy/agent/internal/scheduler"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
	proxysync "github.com/BadRush/librenms-proxy/agent/internal/sync"
	"github.com/BadRush/librenms-proxy/agent/internal/updater"
)

const agentVersion = "0.9.4"

func main() {
	showVersion := flag.Bool("version", false, "Print agent version and exit")
	centralURL := flag.String("central-url", envOrDefault("LIBRENMS_PROXY_CENTRAL_URL", "https://librenms.local"), "Central LibreNMS HTTPS URL")
	proxyUUID := flag.String("proxy-uuid", envOrDefault("LIBRENMS_PROXY_UUID", ""), "Proxy UUID")
	bearerToken := flag.String("token", envOrDefault("LIBRENMS_PROXY_TOKEN", ""), "Proxy Bearer Token")
	signingSecret := flag.String("signing-secret", envOrDefault("LIBRENMS_PROXY_SIGNING_SECRET", ""), "Proxy HMAC-SHA256 Signing Secret")
	dbPath := flag.String("db", envOrDefault("LIBRENMS_PROXY_DB", "/var/lib/librenms-proxy/buffer.db"), "Local SQLite WAL buffer path")
	retentionDays := flag.Int("retention-days", 14, "Offline local buffer retention in days")
	maxDiskMB := flag.Int("max-disk-mb", 2048, "Maximum local buffer disk usage in MB")
	defaultWorkers := envIntOrDefault("LIBRENMS_PROXY_POLL_WORKERS", envIntOrDefault("LIBRENMS_PROXY_WORKERS", 4))
	workers := flag.Int("workers", defaultWorkers, "Concurrent poll workers (default 4, max 16; 0 = auto: 4 micro / 16 full)")
	deviceTimeoutSec := flag.Int("device-timeout", envIntOrDefault("LIBRENMS_PROXY_DEVICE_TIMEOUT_SEC", 45), "Hard per-device poll deadline in seconds")
	discoveryTimeoutSec := flag.Int("discovery-timeout", envIntOrDefault("LIBRENMS_PROXY_DISCOVERY_TIMEOUT_SEC", 60), "Hard per-job reverse discovery timeout in seconds")
	metricsAddr := flag.String("metrics-addr", envOrDefault("LIBRENMS_PROXY_METRICS_ADDR", ""), "Optional local HTTP bind for /metrics & /healthz (e.g. 127.0.0.1:9199)")
	caCert := flag.String("ca-cert", envOrDefault("LIBRENMS_PROXY_CA_CERT", ""), "Optional path to custom/private CA PEM certificate for Central HTTPS")
	clientCert := flag.String("client-cert", envOrDefault("LIBRENMS_PROXY_CLIENT_CERT", ""), "Optional path to mTLS client certificate PEM")
	clientKey := flag.String("client-key", envOrDefault("LIBRENMS_PROXY_CLIENT_KEY", ""), "Optional path to mTLS client private key PEM")
	autoUpdate := flag.Bool("auto-update", envOrDefault("LIBRENMS_PROXY_AUTO_UPDATE", "false") == "true", "Opt-in remote self-update when Central announces target_agent_version (verifies SHA256SUMS + atomic swap)")
	updateJitterSec := flag.Int("update-jitter-max", envIntOrDefault("LIBRENMS_PROXY_UPDATE_JITTER_SECONDS", 180), "Maximum random stagger delay in seconds before downloading/applying an auto-update")
	flag.Parse()

	if *showVersion {
		fmt.Printf("librenms-proxy-agent v%s\n", agentVersion)
		return
	}

	execPath, _ := os.Executable()
	pendingUpdate, rolledBackOnBoot, bootCheckErr := updater.CheckPendingOnStartup(execPath, agentVersion)
	if rolledBackOnBoot {
		if bootCheckErr != nil {
			log.Printf("CRITICAL: startup crash-loop rollback failed: %v", bootCheckErr)
		} else {
			log.Printf("CRITICAL: startup crash-loop detected after update to v%s; restored previous binary and exiting for supervisor restart", agentVersion)
		}
		os.Exit(1)
	}
	if bootCheckErr != nil {
		log.Printf("WARNING: unable to inspect pending update marker: %v", bootCheckErr)
	}

	if *proxyUUID == "" || *bearerToken == "" || *signingSecret == "" {
		log.Fatal("missing required credentials: --proxy-uuid, --token, and --signing-secret are mandatory")
	}

	q, err := storage.Open(*dbPath, *proxyUUID, *signingSecret, *retentionDays, *maxDiskMB)
	if err != nil {
		log.Fatalf("failed to open local WAL buffer: %v", err)
	}
	defer q.Close()

	stats := metrics.NewStats()
	client, err := proxysync.NewClientWithTLS(*centralURL, *proxyUUID, *bearerToken, agentVersion, q, proxysync.TLSOptions{
		CACertPath:     *caCert,
		ClientCertPath: *clientCert,
		ClientKeyPath:  *clientKey,
	})
	if err != nil {
		log.Fatalf("failed to initialize TLS client: %v", err)
	}
	client.SigningSecret = *signingSecret
	client.OnRateLimited = func() { stats.RateLimited.Add(1) }
	client.OnQuarantined = func(seq uint64, reason string) {
		stats.Quarantined.Add(1)
		log.Printf("WARNING: quarantined permanently invalid batch seq=%d (%s)", seq, reason)
	}
	collector := poller.NewEdgeCollectorWithWorkers(3*time.Second, *workers)
	if *deviceTimeoutSec > 0 {
		collector.DeviceTimeout = time.Duration(*deviceTimeoutSec) * time.Second
	}
	discoveryExec := relay.NewExecutor(8 * time.Second)
	subnetScanner := scanner.NewScanner()
	if persistedEv := updater.LoadPendingEvent(execPath); persistedEv != nil {
		client.SetPendingUpdateEvent(persistedEv)
	}
	client.OnUpdateEventSent = func() {
		updater.ClearPendingEvent(execPath)
	}

	jitterMax := time.Duration(0)
	if *updateJitterSec > 0 {
		jitterMax = time.Duration(*updateJitterSec) * time.Second
	}
	updateCfg := updater.Config{
		Enabled:        *autoUpdate,
		CentralBaseURL: *centralURL,
		BinaryPath:     execPath,
		CurrentVersion: agentVersion,
		HTTPClient:     client.HTTP,
		JitterMax:      jitterMax,
	}

	sigCtx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()
	ctx, cancel := context.WithCancel(sigCtx)
	defer cancel()

	// 60-second post-update rollback watchdog: if newly updated binary cannot complete
	// a healthy heartbeat to Central within 60s, automatically restore `.prev` and exit.
	var (
		confirmUpdateOnce sync.Once
		confirmUpdateCh   = make(chan struct{})
	)
	confirmUpdateIfPending := func() {
		if pendingUpdate == nil {
			return
		}
		confirmUpdateOnce.Do(func() {
			close(confirmUpdateCh)
			if ev, cErr := updater.ConfirmPendingUpdate(execPath); cErr == nil && ev != nil {
				log.Printf("auto-update confirmed healthy: v%s -> v%s", ev.FromVersion, ev.ToVersion)
				client.SetPendingUpdateEvent(ev)
				// Immediately deliver confirmation telemetry to Central (best-effort)
				if _, hbErr := client.Heartbeat(ctx); hbErr != nil {
					log.Printf("deferred update confirmation telemetry until next heartbeat: %v", hbErr)
				}
			}
		})
	}
	if pendingUpdate != nil {
		log.Printf("post-update watchdog armed (60s): awaiting healthy heartbeat for v%s -> v%s", pendingUpdate.FromVersion, pendingUpdate.ToVersion)
		go func() {
			timer := time.NewTimer(60 * time.Second)
			defer timer.Stop()
			select {
			case <-confirmUpdateCh:
				return
			case <-ctx.Done():
				return
			case <-timer.C:
				log.Printf("CRITICAL: post-update heartbeat watchdog timed out after 60s; rolling back v%s -> v%s", pendingUpdate.ToVersion, pendingUpdate.FromVersion)
				if rbErr := updater.RollbackPendingUpdate(execPath, "heartbeat_timeout_60s"); rbErr != nil {
					log.Printf("ERROR: automatic rollback failed: %v", rbErr)
				}
				cancel()
			}
		}()
	}

	if *metricsAddr != "" {
		go func() {
			log.Printf("local observability server listening on http://%s (/metrics, /healthz)", *metricsAddr)
			if sErr := metrics.Serve(ctx, *metricsAddr, *proxyUUID, agentVersion, q, stats); sErr != nil {
				log.Printf("metrics server stopped: %v", sErr)
			}
		}()
	}

	log.Printf("librenms-proxy-agent v%s started (uuid=%s, db=%s)", agentVersion, *proxyUUID, *dbPath)
	if icmpErr := poller.CheckICMPCapability(ctx); icmpErr != nil {
		log.Printf("WARNING: startup ICMP self-check failed (%v) — Docker requires `sysctls: net.ipv4.ping_group_range: \"0 65534\"`; systemd requires `AmbientCapabilities=CAP_NET_RAW`", icmpErr)
	}

	// Immediate initial check-in (non-fatal if starting offline)
	if hb, err := client.Heartbeat(ctx); err != nil {
		log.Printf("initial check-in deferred (offline mode): %v", err)
	} else {
		confirmUpdateIfPending()
		if hb.ClockStatus != "ok" {
			log.Printf("WARNING: time drift=%ds (%s) — check NTP/chronyd", hb.ClockSkewSec, hb.ClockStatus)
		}
	}

	var (
		manifestMu sync.RWMutex
		manifest   *poller.Manifest
	)

	getManifest := func() *poller.Manifest {
		manifestMu.RLock()
		defer manifestMu.RUnlock()
		return manifest
	}
	setManifest := func(m *poller.Manifest) {
		manifestMu.Lock()
		manifest = m
		manifestMu.Unlock()
	}

	pollInterval := 300 * time.Second
	if initialManifest, updated, err := client.RefreshManifest(ctx); err != nil {
		log.Printf("initial manifest fetch deferred (offline mode): %v", err)
	} else if initialManifest != nil {
		setManifest(initialManifest)
		if initialManifest.PollIntervalSec >= 60 {
			pollInterval = time.Duration(initialManifest.PollIntervalSec) * time.Second
		}
		log.Printf("loaded manifest v%d (%d devices, updated=%v)", initialManifest.ManifestVersion, len(initialManifest.Devices), updated)
	}

	discoveryJobTimeout := 60 * time.Second
	if *discoveryTimeoutSec > 0 {
		discoveryJobTimeout = time.Duration(*discoveryTimeoutSec) * time.Second
	}

	runDiscoveryPass := func(passCtx context.Context) {
		pending, cErr := q.Count(passCtx)
		if cErr != nil || pending > 0 {
			return
		}
		for i := 0; i < 5; i++ {
			if passCtx.Err() != nil {
				return
			}
			job, pErr := client.PollDiscovery(passCtx)
			if pErr != nil || job == nil {
				return
			}
			log.Printf("executing reverse SNMP discovery job #%d for %s (%s)", job.JobID, job.LogicalHostname, job.TargetIP)
			jobCtx, jobCancel := context.WithTimeout(passCtx, discoveryJobTimeout)
			res := discoveryExec.Execute(jobCtx, *job)
			jobCancel()

			newVer, sErr := client.SubmitDiscoveryResult(passCtx, res)
			if sErr != nil {
				log.Printf("failed to submit discovery job #%d: %v", job.JobID, sErr)
				return
			}
			log.Printf("completed discovery job #%d (%s): %d ports, %d cpus, %d mempools, %d sensors (manifest v%d)",
				job.JobID, res.Status, len(res.Ports), len(res.Processors), len(res.Mempools), len(res.Sensors), newVer)
			stats.DiscoveryJobs.Add(1)
			if m, _, mErr := client.RefreshManifest(passCtx); mErr == nil && m != nil {
				setManifest(m)
			}
		}

		// Also execute at most 1 outbound RFC1918 subnet scan when idle & queue empty
		if passCtx.Err() != nil {
			return
		}
		if scanJob, sErr := client.PollSubnetScan(passCtx); sErr == nil && scanJob != nil {
			log.Printf("executing RFC1918 subnet scan #%d (%s)", scanJob.ScanID, scanJob.CIDR)
			scanCtx, scanCancel := context.WithTimeout(passCtx, discoveryJobTimeout)
			scanRes := subnetScanner.Execute(scanCtx, *scanJob)
			scanCancel()
			if cnt, subErr := client.SubmitSubnetScanResult(passCtx, scanRes); subErr != nil {
				log.Printf("failed to submit subnet scan #%d: %v", scanJob.ScanID, subErr)
			} else {
				log.Printf("completed subnet scan #%d (%s): %d candidate(s) reported", scanJob.ScanID, scanRes.Status, cnt)
			}
		}
	}

	runner := scheduler.New(scheduler.Config{
		PollInterval:            pollInterval,
		SyncRetryInterval:       30 * time.Second,
		DiscoveryInterval:       15 * time.Second,
		DiscoveryJobTimeout:     discoveryJobTimeout * 2,
		MaxDiscoveryConcurrency: 2,
		GetManifest:             getManifest,
		Collector:               collector,
		Enqueue:                 q.Enqueue,
		Drain:                   client.DrainFIFO,
		RunDiscovery:            runDiscoveryPass,
		Stats:                   stats,
		OnCycleComplete: func(cm scheduler.CycleMetrics) {
			client.SetCycleTelemetry(cm.PollDuration.Milliseconds(), int64(math.Round(cm.CycleDelta.Seconds())))
		},
	})

	// Dedicated non-blocking Heartbeat goroutine decoupled from SNMP polls, sync, and discovery
	var wg sync.WaitGroup
	wg.Add(1)
	go func() {
		defer wg.Done()
		hbTicker := time.NewTicker(30 * time.Second)
		defer hbTicker.Stop()

		for {
			select {
			case <-ctx.Done():
				return
			case <-hbTicker.C:
				hb, err := client.Heartbeat(ctx)
				if err != nil {
					stats.WANErrors.Add(1)
					log.Printf("check-in failed (WAN offline?): %v", err)
					continue
				}
				confirmUpdateIfPending()
				if hb.ClockStatus != "ok" {
					log.Printf("WARNING: time drift=%ds (%s) — check NTP/chronyd", hb.ClockSkewSec, hb.ClockStatus)
				}
				if *autoUpdate && hb.TargetAgentVersion != "" && updater.NeedsUpdate(agentVersion, hb.TargetAgentVersion) {
					log.Printf("auto-update triggered: v%s -> v%s", agentVersion, hb.TargetAgentVersion)
					if swapped, uErr := updater.ApplyUpdate(ctx, updateCfg, hb.TargetAgentVersion, hb.TargetAgentSHA256); uErr != nil {
						log.Printf("auto-update aborted (active binary preserved): %v", uErr)
					} else if swapped {
						log.Printf("auto-update staged & swapped cleanly; exiting so supervisor restarts into v%s", hb.TargetAgentVersion)
						cancel()
						return
					}
				}

				current := getManifest()
				if current == nil || hb.ManifestVersion > current.ManifestVersion {
					prevDevices := make(map[string]struct{})
					if current != nil {
						for _, d := range current.Devices {
							prevDevices[d.LogicalHostname] = struct{}{}
						}
					}
					if m, _, mErr := client.RefreshManifest(ctx); mErr == nil && m != nil {
						hasNewDevice := false
						for _, d := range m.Devices {
							if _, existed := prevDevices[d.LogicalHostname]; !existed {
								hasNewDevice = true
								break
							}
						}
						setManifest(m)
						if m.PollIntervalSec >= 60 {
							runner.UpdatePollInterval(time.Duration(m.PollIntervalSec) * time.Second)
						}
						log.Printf("refreshed manifest v%d (%d devices)", m.ManifestVersion, len(m.Devices))
						if hasNewDevice {
							log.Printf("newly assigned device(s) detected in manifest v%d; triggering immediate poll cycle", m.ManifestVersion)
							runner.TriggerPoll()
						}
					}
				}

				// Wake decoupled async sync goroutine in case buffered cycles are waiting
				runner.TriggerSync()
			}
		}
	}()

	// Fast initial poll on startup (guarded by 60s SQLite cooldown to avoid rapid restart-loop spam)
	runInitialPoll := false
	if m := getManifest(); m != nil && len(m.Devices) > 0 {
		const startupPollCooldownSec = 60
		lastPoll, lpErr := q.LastPollEpoch(ctx)
		elapsed := time.Now().Unix() - lastPoll
		if lpErr != nil || lastPoll == 0 || elapsed >= startupPollCooldownSec {
			runInitialPoll = true
		} else {
			log.Printf("deferring initial startup poll (last poll %ds ago < %ds cooldown)", elapsed, startupPollCooldownSec)
		}
	}

	// Run decoupled fixed-rate poller, async sync worker, and background discovery loops until shutdown
	runner.Run(ctx, runInitialPoll, true)
	log.Println("shutting down librenms-proxy-agent cleanly")
	wg.Wait()
}

func envOrDefault(key, fallback string) string {
	if val := os.Getenv(key); val != "" {
		return val
	}
	return fallback
}

func envIntOrDefault(key string, fallback int) int {
	if val := os.Getenv(key); val != "" {
		if parsed, err := strconv.Atoi(val); err == nil {
			return parsed
		}
	}
	return fallback
}
