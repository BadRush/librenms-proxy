package sync

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"os"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/relay"
	"github.com/BadRush/librenms-proxy/agent/internal/scanner"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
	"github.com/BadRush/librenms-proxy/agent/internal/updater"
)

// Client manages outbound-only HTTPS/TLS 1.3 communication with Central LibreNMS Plugin API.
type Client struct {
	BaseURL            string
	ProxyUUID          string
	BearerToken        string
	SigningSecret      string
	AgentVersion       string
	UseGzip            bool
	ReconnectJitterMax time.Duration
	RateLimitJitterMax time.Duration
	OnRateLimited      func()
	OnQuarantined      func(seq uint64, reason string)
	OnUpdateEventSent  func()
	HTTP               *http.Client
	Queue              *storage.Queue

	wasOffline         bool
	updateEventMu      sync.Mutex
	pendingUpdateE     *updater.UpdateEvent
	lastPollDurationMs atomic.Int64
	lastCycleDeltaSec  atomic.Int64
}

// SetCycleTelemetry stores the most recent poll cycle duration (ms) and wall-clock delta (sec)
// so Heartbeat can report RRD heartbeat-risk telemetry to Central.
func (c *Client) SetCycleTelemetry(pollDurationMs, cycleDeltaSec int64) {
	if pollDurationMs >= 0 {
		c.lastPollDurationMs.Store(pollDurationMs)
	}
	if cycleDeltaSec >= 0 {
		c.lastCycleDeltaSec.Store(cycleDeltaSec)
	}
}

// SetPendingUpdateEvent attaches a self-update outcome to be delivered on the next Heartbeat.
func (c *Client) SetPendingUpdateEvent(ev *updater.UpdateEvent) {
	c.updateEventMu.Lock()
	c.pendingUpdateE = ev
	c.updateEventMu.Unlock()
}

type pushOutcome struct {
	ackedSeq   uint64
	clearDisc  bool
	retryAfter time.Duration
	quarantine string
}

type DiscoveryPollResponse struct {
	Status string              `json:"status"`
	Job    *relay.DiscoveryJob `json:"job,omitempty"`
}

type DiscoverySubmitResponse struct {
	Status          string `json:"status"`
	JobID           int64  `json:"job_id"`
	ManifestVersion int    `json:"manifest_version"`
	Error           string `json:"error,omitempty"`
}

type HeartbeatResponse struct {
	Status             string `json:"status"`
	ServerEpoch        int64  `json:"server_epoch"`
	ClockSkewSec       int    `json:"clock_skew_sec"`
	ClockStatus        string `json:"clock_status"`
	Recovered          bool   `json:"recovered"`
	ChainGeneration    uint64 `json:"chain_generation"`
	ManifestVersion    int    `json:"manifest_version"`
	LastAckedSeq       uint64 `json:"last_acked_seq"`
	LastChainHash      string `json:"last_chain_hash"`
	TargetAgentVersion string `json:"target_agent_version,omitempty"`
	TargetAgentSHA256  string `json:"target_agent_sha256,omitempty"`
}

type SubnetScanPollResponse struct {
	Status string           `json:"status"`
	Scan   *scanner.ScanJob `json:"scan,omitempty"`
}

type SubnetScanSubmitResponse struct {
	Status         string `json:"status"`
	ScanID         int64  `json:"scan_id"`
	CandidateCount int    `json:"candidate_count"`
	Error          string `json:"error,omitempty"`
}

type IngestResponse struct {
	Status                    string `json:"status"`
	AckedSeq                  uint64 `json:"acked_seq"`
	LastChainHash             string `json:"last_chain_hash"`
	ChainGeneration           uint64 `json:"chain_generation,omitempty"`
	DiscontinuityAcknowledged bool   `json:"discontinuity_acknowledged,omitempty"`
	Error                     string `json:"error,omitempty"`
}

// TLSOptions configures optional Private/Internal CA trust and mutual TLS (mTLS) client authentication.
// TLS 1.3 minimum and strict certificate verification are always enforced.
type TLSOptions struct {
	CACertPath     string
	ClientCertPath string
	ClientKeyPath  string
}

// BuildTLSConfig constructs a hardened TLS 1.3 configuration with optional custom CA and mTLS certificates.
func BuildTLSConfig(opts TLSOptions) (*tls.Config, error) {
	cfg := &tls.Config{
		MinVersion: tls.VersionTLS13,
	}

	caPath := strings.TrimSpace(opts.CACertPath)
	if caPath != "" {
		pemBytes, err := os.ReadFile(caPath)
		if err != nil {
			return nil, fmt.Errorf("read custom CA cert %q: %w", caPath, err)
		}

		pool, err := x509.SystemCertPool()
		if err != nil || pool == nil {
			pool = x509.NewCertPool()
		}
		if !pool.AppendCertsFromPEM(pemBytes) {
			return nil, fmt.Errorf("parse custom CA cert %q: no valid PEM certificates found", caPath)
		}
		cfg.RootCAs = pool
	}

	certPath := strings.TrimSpace(opts.ClientCertPath)
	keyPath := strings.TrimSpace(opts.ClientKeyPath)
	if (certPath != "") != (keyPath != "") {
		return nil, fmt.Errorf("both --client-cert and --client-key must be provided together for mTLS")
	}
	if certPath != "" && keyPath != "" {
		pair, err := tls.LoadX509KeyPair(certPath, keyPath)
		if err != nil {
			return nil, fmt.Errorf("load mTLS client keypair (%q, %q): %w", certPath, keyPath, err)
		}
		cfg.Certificates = []tls.Certificate{pair}
	}

	return cfg, nil
}

// NewClient constructs a TLS 1.3 hardened outbound HTTP client with gzip ingest and reconnect jitter.
func NewClient(baseURL, proxyUUID, bearerToken, version string, queue *storage.Queue) *Client {
	client, _ := NewClientWithTLS(baseURL, proxyUUID, bearerToken, version, queue, TLSOptions{})
	return client
}

// NewClientWithTLS constructs a TLS 1.3 hardened outbound HTTP client with optional custom CA and mTLS.
func NewClientWithTLS(baseURL, proxyUUID, bearerToken, version string, queue *storage.Queue, tlsOpts TLSOptions) (*Client, error) {
	tlsCfg, err := BuildTLSConfig(tlsOpts)
	if err != nil {
		return nil, err
	}

	transport := &http.Transport{
		TLSClientConfig:     tlsCfg,
		MaxIdleConns:        10,
		IdleConnTimeout:     60 * time.Second,
		TLSHandshakeTimeout: 10 * time.Second,
	}

	return &Client{
		BaseURL:            strings.TrimRight(baseURL, "/"),
		ProxyUUID:          proxyUUID,
		BearerToken:        bearerToken,
		AgentVersion:       version,
		UseGzip:            true,
		ReconnectJitterMax: 60 * time.Second,
		RateLimitJitterMax: 5 * time.Second,
		HTTP: &http.Client{
			Transport: transport,
			Timeout:   60 * time.Second,
		},
		Queue: queue,
	}, nil
}

func (c *Client) Heartbeat(ctx context.Context) (*HeartbeatResponse, error) {
	queued, _ := c.Queue.Count(ctx)
	payload := map[string]any{
		"agent_epoch":    time.Now().Unix(),
		"queued_batches": queued,
		"sqlite_bytes":   c.Queue.SizeBytes(),
		"agent_version":  c.AgentVersion,
	}
	if pollMs := c.lastPollDurationMs.Load(); pollMs > 0 {
		payload["last_poll_duration_ms"] = pollMs
	}
	if deltaSec := c.lastCycleDeltaSec.Load(); deltaSec > 0 {
		payload["last_cycle_delta_sec"] = deltaSec
	}

	c.updateEventMu.Lock()
	sentEvent := c.pendingUpdateE
	c.updateEventMu.Unlock()
	if sentEvent != nil {
		payload["update_event"] = sentEvent
	}

	body, err := json.Marshal(payload)
	if err != nil {
		return nil, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/heartbeat", bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	c.setCommonHeaders(req)

	resp, err := c.HTTP.Do(req)
	if err != nil {
		c.wasOffline = true
		return nil, err
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		c.wasOffline = true
		raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
		return nil, fmt.Errorf("heartbeat HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(raw)))
	}

	var hb HeartbeatResponse
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&hb); err != nil {
		return nil, err
	}

	if sentEvent != nil {
		cleared := false
		c.updateEventMu.Lock()
		if c.pendingUpdateE == sentEvent {
			c.pendingUpdateE = nil
			cleared = true
		}
		c.updateEventMu.Unlock()
		if cleared && c.OnUpdateEventSent != nil {
			c.OnUpdateEventSent()
		}
	}

	// Automatically synchronize local chain_generation if Central admin triggered Re-sync Proxy
	if hb.ChainGeneration > 0 {
		if localGen, gErr := c.Queue.ChainGeneration(ctx); gErr == nil && hb.ChainGeneration > localGen {
			_ = c.Queue.ResetChain(ctx, hb.ChainGeneration)
		}
	}

	return &hb, nil
}

func (c *Client) RefreshManifest(ctx context.Context) (*poller.Manifest, bool, error) {
	cachedVer, cachedRaw, err := c.Queue.LoadManifest(ctx)
	if err != nil {
		return nil, false, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.BaseURL+"/api/proxy/v1/manifest", nil)
	if err != nil {
		return nil, false, err
	}
	c.setCommonHeaders(req)
	if cachedVer > 0 {
		req.Header.Set("If-None-Match", fmt.Sprintf(`"v%d"`, cachedVer))
	}

	resp, err := c.HTTP.Do(req)
	if err != nil {
		// Offline fallback: return cached manifest if present
		if cachedRaw != "" {
			var m poller.Manifest
			if uErr := json.Unmarshal([]byte(cachedRaw), &m); uErr == nil {
				return &m, false, nil
			}
		}
		return nil, false, err
	}
	defer resp.Body.Close()

	if resp.StatusCode == http.StatusNotModified && cachedRaw != "" {
		var m poller.Manifest
		if err := json.Unmarshal([]byte(cachedRaw), &m); err != nil {
			return nil, false, err
		}
		return &m, false, nil
	}

	if resp.StatusCode != http.StatusOK {
		return nil, false, fmt.Errorf("manifest HTTP %d", resp.StatusCode)
	}

	const maxManifestBytes = 16 << 20 // 16 MiB safety cap for micro-branch RAM protection
	raw, err := io.ReadAll(io.LimitReader(resp.Body, maxManifestBytes+1))
	if err != nil {
		return nil, false, err
	}
	if len(raw) > maxManifestBytes {
		return nil, false, fmt.Errorf("manifest response exceeds %d bytes safety limit", maxManifestBytes)
	}

	var m poller.Manifest
	if err := json.Unmarshal(raw, &m); err != nil {
		return nil, false, err
	}

	if err := c.Queue.SaveManifest(ctx, m.ManifestVersion, string(raw)); err != nil {
		return nil, false, err
	}
	return &m, true, nil
}

// DrainFIFO streams queued batches in strict ascending seq order until the buffer is empty
// or Central becomes unreachable. Applies reconnect jitter after WAN recovery to protect Central.
func (c *Client) DrainFIFO(ctx context.Context, maxPerPass int) (int, error) {
	if maxPerPass <= 0 {
		maxPerPass = 100
	}

	if c.wasOffline && c.ReconnectJitterMax > 0 {
		jitter := 5*time.Second + time.Duration(rand.Int64N(int64(c.ReconnectJitterMax)))
		select {
		case <-ctx.Done():
			return 0, ctx.Err()
		case <-time.After(jitter):
		}
	}

	replayed := 0
	for replayed < maxPerPass {
		batches, err := c.Queue.PeekFIFO(ctx, 20)
		if err != nil {
			return replayed, err
		}
		if len(batches) == 0 {
			c.wasOffline = false
			return replayed, nil
		}

		for _, b := range batches {
			var out pushOutcome
			var pushErr error
			for attempt := 0; attempt < 4; attempt++ {
				discontinuity, _ := c.Queue.PendingDiscontinuity(ctx)
				out, pushErr = c.pushBatch(ctx, b, discontinuity)
				if pushErr == nil && out.retryAfter > 0 {
					if c.OnRateLimited != nil {
						c.OnRateLimited()
					}
					wait := out.retryAfter
					if c.RateLimitJitterMax > 0 {
						wait += time.Duration(rand.Int64N(int64(c.RateLimitJitterMax)))
					}
					select {
					case <-ctx.Done():
						return replayed, ctx.Err()
					case <-time.After(wait):
					}
					continue
				}
				break
			}
			if pushErr != nil {
				c.wasOffline = true
				return replayed, pushErr
			}
			if out.retryAfter > 0 {
				return replayed, fmt.Errorf("ingest seq=%d rate limited after retries", b.Seq)
			}
			c.wasOffline = false

			if out.quarantine != "" {
				if err := c.Queue.Quarantine(ctx, b.Seq, out.quarantine); err != nil {
					return replayed, err
				}
				if c.OnQuarantined != nil {
					c.OnQuarantined(b.Seq, out.quarantine)
				}
				continue
			}

			if err := c.Queue.Ack(ctx, out.ackedSeq); err != nil {
				return replayed, err
			}
			if out.clearDisc {
				_ = c.Queue.ClearDiscontinuity(ctx)
			}
			replayed++
			if replayed >= maxPerPass {
				return replayed, nil
			}
		}
	}

	return replayed, nil
}

func (c *Client) pushBatch(ctx context.Context, b storage.Batch, discontinuity *storage.Discontinuity) (pushOutcome, error) {
	chainGen, _ := c.Queue.ChainGeneration(ctx)

	bodyMap := map[string]any{
		"seq":              b.Seq,
		"chain_generation": chainGen,
		"collected_at":     b.CollectedAt,
		"prev_hash":        b.PrevHash,
		"chain_hash":       b.ChainHash,
		"payload_raw":      b.PayloadRaw,
	}
	if discontinuity != nil {
		bodyMap["discontinuity"] = discontinuity
	}

	envelope, err := json.Marshal(bodyMap)
	if err != nil {
		return pushOutcome{}, err
	}

	var reqBody []byte = envelope
	if c.UseGzip {
		var buf bytes.Buffer
		gz := gzip.NewWriter(&buf)
		if _, err := gz.Write(envelope); err != nil {
			return pushOutcome{}, err
		}
		if err := gz.Close(); err != nil {
			return pushOutcome{}, err
		}
		reqBody = buf.Bytes()
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/ingest", bytes.NewReader(reqBody))
	if err != nil {
		return pushOutcome{}, err
	}
	c.setCommonHeaders(req)
	if c.UseGzip {
		req.Header.Set("Content-Encoding", "gzip")
	}
	req.Header.Set("X-Proxy-Timestamp", strconv.FormatInt(time.Now().Unix(), 10))
	req.Header.Set("X-Proxy-Seq", strconv.FormatUint(b.Seq, 10))
	req.Header.Set("X-Proxy-Chain-Gen", strconv.FormatUint(chainGen, 10))
	req.Header.Set("X-Proxy-Signature", b.Signature)

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return pushOutcome{}, err
	}
	defer resp.Body.Close()

	var ir IngestResponse
	_ = json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&ir)

	if resp.StatusCode == http.StatusTooManyRequests {
		retrySec := 5
		if ra := strings.TrimSpace(resp.Header.Get("Retry-After")); ra != "" {
			if parsed, pErr := strconv.Atoi(ra); pErr == nil && parsed > 0 {
				if parsed > 120 {
					parsed = 120
				}
				retrySec = parsed
			}
		}
		return pushOutcome{retryAfter: time.Duration(retrySec) * time.Second}, nil
	}

	// Permanent unrecoverable batch structure errors -> quarantine instead of deadlocking FIFO
	if resp.StatusCode == http.StatusRequestEntityTooLarge ||
		(resp.StatusCode == http.StatusUnprocessableEntity &&
			(ir.Error == "malformed_payload_json" || ir.Error == "invalid_batch_envelope" || ir.Error == "seq_header_mismatch")) {
		reason := ir.Error
		if reason == "" {
			reason = fmt.Sprintf("http_%d", resp.StatusCode)
		}
		return pushOutcome{quarantine: reason}, nil
	}

	if resp.StatusCode != http.StatusOK {
		return pushOutcome{}, fmt.Errorf("ingest seq=%d HTTP %d (%s)", b.Seq, resp.StatusCode, ir.Error)
	}

	acked := ir.AckedSeq
	if acked == 0 {
		acked = b.Seq
	}
	return pushOutcome{
		ackedSeq:  acked,
		clearDisc: discontinuity != nil || ir.DiscontinuityAcknowledged,
	}, nil
}

// PollDiscovery checks Central for an outbound reverse SNMP discovery job assigned to this proxy.
// Returns (nil, nil) when no discovery job is queued (HTTP 204).
func (c *Client) PollDiscovery(ctx context.Context) (*relay.DiscoveryJob, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/discovery/poll", bytes.NewReader([]byte("{}")))
	if err != nil {
		return nil, err
	}
	c.setCommonHeaders(req)

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()

	if resp.StatusCode == http.StatusNoContent {
		return nil, nil
	}
	if resp.StatusCode != http.StatusOK {
		raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
		return nil, fmt.Errorf("discovery poll HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(raw)))
	}

	var pr DiscoveryPollResponse
	if err := json.NewDecoder(io.LimitReader(resp.Body, 2<<20)).Decode(&pr); err != nil {
		return nil, err
	}
	return pr.Job, nil
}

// SubmitDiscoveryResult signs and posts a completed reverse SNMP discovery result back to Central.
func (c *Client) SubmitDiscoveryResult(ctx context.Context, res relay.DiscoveryResult) (int, error) {
	rawBody, err := json.Marshal(res)
	if err != nil {
		return 0, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/discovery/result", bytes.NewReader(rawBody))
	if err != nil {
		return 0, err
	}
	c.setCommonHeaders(req)

	bodyHash := crypto.ComputePayloadHash(rawBody)
	req.Header.Set("X-Proxy-Signature", crypto.SignChainHash(c.SigningSecret, bodyHash))

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()

	var sr DiscoverySubmitResponse
	_ = json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&sr)

	if resp.StatusCode != http.StatusOK {
		return 0, fmt.Errorf("discovery result HTTP %d (%s)", resp.StatusCode, sr.Error)
	}
	return sr.ManifestVersion, nil
}

// PollSubnetScan checks Central for an outbound RFC1918 subnet scan job assigned to this proxy.
func (c *Client) PollSubnetScan(ctx context.Context) (*scanner.ScanJob, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/scans/poll", bytes.NewReader([]byte("{}")))
	if err != nil {
		return nil, err
	}
	c.setCommonHeaders(req)

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()

	if resp.StatusCode == http.StatusNoContent {
		return nil, nil
	}
	if resp.StatusCode != http.StatusOK {
		raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
		return nil, fmt.Errorf("subnet scan poll HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(raw)))
	}

	var pr SubnetScanPollResponse
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&pr); err != nil {
		return nil, err
	}
	return pr.Scan, nil
}

// SubmitSubnetScanResult signs and posts RFC1918 scan candidates back to Central.
func (c *Client) SubmitSubnetScanResult(ctx context.Context, res scanner.ScanResult) (int, error) {
	rawBody, err := json.Marshal(res)
	if err != nil {
		return 0, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/scans/result", bytes.NewReader(rawBody))
	if err != nil {
		return 0, err
	}
	c.setCommonHeaders(req)

	bodyHash := crypto.ComputePayloadHash(rawBody)
	req.Header.Set("X-Proxy-Signature", crypto.SignChainHash(c.SigningSecret, bodyHash))

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()

	var sr SubnetScanSubmitResponse
	_ = json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&sr)

	if resp.StatusCode != http.StatusOK {
		return 0, fmt.Errorf("subnet scan result HTTP %d (%s)", resp.StatusCode, sr.Error)
	}
	return sr.CandidateCount, nil
}

func (c *Client) setCommonHeaders(req *http.Request) {
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("Authorization", "Bearer "+c.BearerToken)
	req.Header.Set("X-Proxy-Id", c.ProxyUUID)
}
