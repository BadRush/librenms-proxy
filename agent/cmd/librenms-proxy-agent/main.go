package main

import (
	"context"
	"encoding/json"
	"flag"
	"log"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
	proxysync "github.com/BadRush/librenms-proxy/agent/internal/sync"
)

const agentVersion = "0.1.0"

func main() {
	centralURL := flag.String("central-url", envOrDefault("LIBRENMS_PROXY_CENTRAL_URL", "https://librenms.local"), "Central LibreNMS HTTPS URL")
	proxyUUID := flag.String("proxy-uuid", envOrDefault("LIBRENMS_PROXY_UUID", ""), "Branch Proxy UUID")
	bearerToken := flag.String("token", envOrDefault("LIBRENMS_PROXY_TOKEN", ""), "Branch Proxy Bearer Token")
	signingSecret := flag.String("signing-secret", envOrDefault("LIBRENMS_PROXY_SIGNING_SECRET", ""), "Branch Proxy HMAC-SHA256 Signing Secret")
	dbPath := flag.String("db", envOrDefault("LIBRENMS_PROXY_DB", "/var/lib/librenms-proxy/buffer.db"), "Local SQLite WAL buffer path")
	retentionDays := flag.Int("retention-days", 14, "Offline SQLite buffer retention in days")
	maxDiskMB := flag.Int("max-disk-mb", 2048, "Maximum SQLite buffer disk usage in MB")
	flag.Parse()

	if *proxyUUID == "" || *bearerToken == "" || *signingSecret == "" {
		log.Fatal("missing required credentials: --proxy-uuid, --token, and --signing-secret are mandatory")
	}

	q, err := storage.Open(*dbPath, *proxyUUID, *signingSecret, *retentionDays, *maxDiskMB)
	if err != nil {
		log.Fatalf("failed to open SQLite WAL queue: %v", err)
	}
	defer q.Close()

	client := proxysync.NewClient(*centralURL, *proxyUUID, *bearerToken, agentVersion, q)
	collector := poller.NewEdgeCollector(3 * time.Second)

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	log.Printf("librenms-proxy-agent v%s started (uuid=%s, db=%s)", agentVersion, *proxyUUID, *dbPath)

	pollInterval := 300 * time.Second
	manifest, updated, err := client.RefreshManifest(ctx)
	if err != nil {
		log.Printf("initial manifest fetch deferred (offline mode): %v", err)
	} else if manifest != nil {
		if manifest.PollIntervalSec >= 60 {
			pollInterval = time.Duration(manifest.PollIntervalSec) * time.Second
		}
		log.Printf("loaded manifest v%d (%d devices, updated=%v)", manifest.ManifestVersion, len(manifest.Devices), updated)
	}

	pollTicker := time.NewTicker(pollInterval)
	heartbeatTicker := time.NewTicker(30 * time.Second)
	defer pollTicker.Stop()
	defer heartbeatTicker.Stop()

	for {
		select {
		case <-ctx.Done():
			log.Println("shutting down librenms-proxy-agent cleanly")
			return

		case <-heartbeatTicker.C:
			hb, err := client.Heartbeat(ctx)
			if err != nil {
				log.Printf("heartbeat failed (WAN offline?): %v", err)
				continue
			}
			if hb.ClockStatus != "ok" {
				log.Printf("WARNING: NTP clock skew=%ds (%s) — check chrony/ntpd!", hb.ClockSkewSec, hb.ClockStatus)
			}
			if manifest == nil || hb.ManifestVersion > manifest.ManifestVersion {
				if m, _, mErr := client.RefreshManifest(ctx); mErr == nil && m != nil {
					manifest = m
					if m.PollIntervalSec >= 60 {
						newInterval := time.Duration(m.PollIntervalSec) * time.Second
						if newInterval != pollInterval {
							pollInterval = newInterval
							pollTicker.Reset(pollInterval)
							log.Printf("updated poll interval to %s", pollInterval)
						}
					}
					log.Printf("refreshed manifest v%d (%d devices)", m.ManifestVersion, len(m.Devices))
				}
			}
			if replayed, dErr := client.DrainFIFO(ctx, 50); dErr != nil {
				log.Printf("FIFO replay paused after %d batches: %v", replayed, dErr)
			} else if replayed > 0 {
				log.Printf("replayed %d chronological batches to Central", replayed)
			}

		case <-pollTicker.C:
			if manifest == nil || len(manifest.Devices) == 0 {
				continue
			}
			now := time.Now().Unix()
			batchPayload, err := collector.PollAll(ctx, *manifest, now)
			if err != nil {
				log.Printf("local poll error: %v", err)
				continue
			}
			raw, err := json.Marshal(batchPayload)
			if err != nil {
				log.Printf("marshal payload error: %v", err)
				continue
			}
			queued, err := q.Enqueue(ctx, now, raw)
			if err != nil {
				log.Printf("sqlite WAL enqueue error: %v", err)
				continue
			}
			log.Printf("buffered local poll seq=%d (%d devices)", queued.Seq, len(batchPayload.Samples))

			if replayed, dErr := client.DrainFIFO(ctx, 50); dErr != nil {
				log.Printf("central unreachable; batch seq=%d safely persisted in SQLite WAL (%v)", queued.Seq, dErr)
			} else if replayed > 0 {
				log.Printf("synced %d batches to Central (latest seq=%d)", replayed, queued.Seq)
			}
		}
	}
}

func envOrDefault(key, fallback string) string {
	if val := os.Getenv(key); val != "" {
		return val
	}
	return fallback
}
