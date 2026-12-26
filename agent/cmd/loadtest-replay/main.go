package main

import (
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"sort"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
)

type TargetProxy struct {
	SiteCode      string   `json:"site_code"`
	ProxyUUID     string   `json:"proxy_uuid"`
	Token         string   `json:"token"`
	SigningSecret string   `json:"signing_secret"`
	Devices       []string `json:"devices"`
}

type Report struct {
	Proxies          int     `json:"proxies"`
	DevicesTotal     int     `json:"devices_total"`
	CyclesPerProxy   int     `json:"cycles_per_proxy"`
	TotalBatches     int64   `json:"total_batches"`
	TotalSamples     int64   `json:"total_samples"`
	DurationSec      float64 `json:"duration_sec"`
	BatchesPerSec    float64 `json:"batches_per_sec"`
	SamplesPerSec    float64 `json:"samples_per_sec"`
	LatencyP50Ms     float64 `json:"latency_p50_ms"`
	LatencyP95Ms     float64 `json:"latency_p95_ms"`
	LatencyP99Ms     float64 `json:"latency_p99_ms"`
	RateLimitedCount int64   `json:"rate_limited_429_count"`
	TransientRetries int64   `json:"transient_retries"`
	Errors           int64   `json:"errors"`
}

func main() {
	centralURL := flag.String("central-url", "http://librenms:8000", "Central LibreNMS base URL")
	targetsFile := flag.String("targets-file", "", "JSON file listing provisioned loadtest proxy targets")
	cycles := flag.Int("cycles", 288, "Number of buffered cycles per proxy (288 = 24h @ 300s)")
	stepSec := flag.Int64("step-sec", 300, "Historical timestamp step between cycles in seconds")
	useGzip := flag.Bool("gzip", true, "Enable gzip Content-Encoding on /ingest")
	maxRetries := flag.Int("max-retries", 20, "Max retries per batch on 429 or transient 5xx/network errors")
	flag.Parse()

	if *targetsFile == "" {
		log.Fatal("--targets-file is required")
	}

	raw, err := os.ReadFile(*targetsFile)
	if err != nil {
		log.Fatalf("read targets file: %v", err)
	}
	var targets []TargetProxy
	if err := json.Unmarshal(raw, &targets); err != nil {
		log.Fatalf("parse targets file: %v", err)
	}
	if len(targets) == 0 {
		log.Fatal("targets list is empty")
	}

	baseURL := strings.TrimRight(*centralURL, "/")
	startEpoch := time.Now().Unix() - int64(*cycles)*(*stepSec)
	totalDevices := 0
	for _, t := range targets {
		totalDevices += len(t.Devices)
	}

	var (
		wg               sync.WaitGroup
		mu               sync.Mutex
		latenciesMs      = make([]float64, 0, len(targets)*(*cycles))
		totalBatches     atomic.Int64
		totalSamples     atomic.Int64
		rateLimitedCount atomic.Int64
		transientRetries atomic.Int64
		errorCount       atomic.Int64
	)

	httpClient := &http.Client{
		Timeout: 20 * time.Second,
		Transport: &http.Transport{
			MaxIdleConns:        len(targets) * 2,
			MaxIdleConnsPerHost: len(targets) * 2,
			IdleConnTimeout:     60 * time.Second,
		},
	}

	started := time.Now()
	ctx := context.Background()

	for _, target := range targets {
		wg.Add(1)
		go func(tp TargetProxy) {
			defer wg.Done()
			prevHash := crypto.GenesisHash
			localLats := make([]float64, 0, *cycles)

			for i := 1; i <= *cycles; i++ {
				seq := uint64(i)
				collectedAt := startEpoch + int64(i)*(*stepSec)

				samples := make([]map[string]any, 0, len(tp.Devices))
				for dIdx, host := range tp.Devices {
					samples = append(samples, map[string]any{
						"logical_hostname": host,
						"ts":               collectedAt,
						"icmp": map[string]any{
							"status":          1,
							"rtt_min_ms":      1.1,
							"rtt_avg_ms":      1.4 + float64(dIdx%5)*0.1,
							"rtt_max_ms":      1.9,
							"xmt":             2,
							"rcv":             2,
							"packet_loss_pct": 0.0,
						},
					})
				}

				payloadBytes, _ := json.Marshal(map[string]any{
					"samples": samples,
					"events":  []any{},
				})
				payloadRaw := string(payloadBytes)
				payloadSHA := crypto.ComputePayloadHash(payloadBytes)
				chainHash := crypto.ComputeChainHash(tp.ProxyUUID, seq, collectedAt, prevHash, payloadSHA)
				sig := crypto.SignChainHash(tp.SigningSecret, chainHash)

				envelopeBytes, _ := json.Marshal(map[string]any{
					"seq":              seq,
					"chain_generation": 1,
					"collected_at":     collectedAt,
					"prev_hash":        prevHash,
					"chain_hash":       chainHash,
					"payload_raw":      payloadRaw,
				})

				reqBody := envelopeBytes
				if *useGzip {
					var buf bytes.Buffer
					gz := gzip.NewWriter(&buf)
					_, _ = gz.Write(envelopeBytes)
					_ = gz.Close()
					reqBody = buf.Bytes()
				}

				delivered := false
				for attempt := 0; attempt <= *maxRetries; attempt++ {
					t0 := time.Now()
					req, _ := http.NewRequestWithContext(ctx, http.MethodPost, baseURL+"/api/proxy/v1/ingest", bytes.NewReader(reqBody))
					req.Header.Set("Content-Type", "application/json")
					req.Header.Set("Accept", "application/json")
					req.Header.Set("Authorization", "Bearer "+tp.Token)
					req.Header.Set("X-Proxy-Id", tp.ProxyUUID)
					req.Header.Set("X-Proxy-Timestamp", strconv.FormatInt(time.Now().Unix(), 10))
					req.Header.Set("X-Proxy-Seq", strconv.FormatUint(seq, 10))
					req.Header.Set("X-Proxy-Chain-Gen", "1")
					req.Header.Set("X-Proxy-Signature", sig)
					if *useGzip {
						req.Header.Set("Content-Encoding", "gzip")
					}

					resp, reqErr := httpClient.Do(req)
					elapsedMs := float64(time.Since(t0).Microseconds()) / 1000.0
					if reqErr != nil {
						transientRetries.Add(1)
						time.Sleep(500 * time.Millisecond)
						continue
					}
					_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 65536))
					resp.Body.Close()

					if resp.StatusCode == http.StatusOK {
						localLats = append(localLats, elapsedMs)
						totalBatches.Add(1)
						totalSamples.Add(int64(len(tp.Devices)))
						prevHash = chainHash
						delivered = true
						break
					}

					if resp.StatusCode == http.StatusTooManyRequests {
						rateLimitedCount.Add(1)
						waitSec := 1
						if ra := strings.TrimSpace(resp.Header.Get("Retry-After")); ra != "" {
							if v, err := strconv.Atoi(ra); err == nil && v > 0 && v <= 15 {
								waitSec = v
							}
						}
						time.Sleep(time.Duration(waitSec) * time.Second)
						continue
					}

					if resp.StatusCode >= 500 {
						transientRetries.Add(1)
						time.Sleep(500 * time.Millisecond)
						continue
					}

					log.Printf("FATAL [%s] seq=%d HTTP %d", tp.SiteCode, seq, resp.StatusCode)
					break
				}

				if !delivered {
					errorCount.Add(1)
					return
				}
			}

			mu.Lock()
			latenciesMs = append(latenciesMs, localLats...)
			mu.Unlock()
		}(target)
	}

	wg.Wait()
	durSec := time.Since(started).Seconds()
	sort.Float64s(latenciesMs)

	percentile := func(p float64) float64 {
		if len(latenciesMs) == 0 {
			return 0
		}
		idx := int(float64(len(latenciesMs)-1) * p)
		return latenciesMs[idx]
	}

	rep := Report{
		Proxies:          len(targets),
		DevicesTotal:     totalDevices,
		CyclesPerProxy:   *cycles,
		TotalBatches:     totalBatches.Load(),
		TotalSamples:     totalSamples.Load(),
		DurationSec:      round2(durSec),
		BatchesPerSec:    round2(float64(totalBatches.Load()) / maxFloat(durSec, 0.001)),
		SamplesPerSec:    round2(float64(totalSamples.Load()) / maxFloat(durSec, 0.001)),
		LatencyP50Ms:     round2(percentile(0.50)),
		LatencyP95Ms:     round2(percentile(0.95)),
		LatencyP99Ms:     round2(percentile(0.99)),
		RateLimitedCount: rateLimitedCount.Load(),
		TransientRetries: transientRetries.Load(),
		Errors:           errorCount.Load(),
	}

	out, _ := json.MarshalIndent(rep, "", "  ")
	fmt.Println(string(out))

	if rep.Errors > 0 {
		os.Exit(1)
	}
}

func round2(v float64) float64 {
	return float64(int64(v*100+0.5)) / 100
}

func maxFloat(a, b float64) float64 {
	if a > b {
		return a
	}
	return b
}
