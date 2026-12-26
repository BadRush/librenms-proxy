package sync

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/relay"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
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
	HTTP               *http.Client
	Queue              *storage.Queue

	wasOffline bool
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
	Status          string `json:"status"`
	ServerEpoch     int64  `json:"server_epoch"`
	ClockSkewSec    int    `json:"clock_skew_sec"`
	ClockStatus     string `json:"clock_status"`
	Recovered       bool   `json:"recovered"`
	ChainGeneration uint64 `json:"chain_generation"`
	ManifestVersion int    `json:"manifest_version"`
	LastAckedSeq    uint64 `json:"last_acked_seq"`
	LastChainHash   string `json:"last_chain_hash"`
}

type IngestResponse struct {
	Status                    string `json:"status"`
	AckedSeq                  uint64 `json:"acked_seq"`
	LastChainHash             string `json:"last_chain_hash"`
	ChainGeneration           uint64 `json:"chain_generation,omitempty"`
	DiscontinuityAcknowledged bool   `json:"discontinuity_acknowledged,omitempty"`
	Error                     string `json:"error,omitempty"`
}

// NewClient constructs a TLS 1.3 hardened outbound HTTP client with gzip ingest and reconnect jitter.
func NewClient(baseURL, proxyUUID, bearerToken, version string, queue *storage.Queue) *Client {
	transport := &http.Transport{
		TLSClientConfig: &tls.Config{
			MinVersion: tls.VersionTLS13,
		},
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
		HTTP: &http.Client{
			Transport: transport,
			Timeout:   15 * time.Second,
		},
		Queue: queue,
	}
}

func (c *Client) Heartbeat(ctx context.Context) (*HeartbeatResponse, error) {
	queued, _ := c.Queue.Count(ctx)
	body, err := json.Marshal(map[string]any{
		"agent_epoch":    time.Now().Unix(),
		"queued_batches": queued,
		"sqlite_bytes":   c.Queue.SizeBytes(),
		"agent_version":  c.AgentVersion,
	})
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
			discontinuity, _ := c.Queue.PendingDiscontinuity(ctx)
			ackedSeq, clearDisc, err := c.pushBatch(ctx, b, discontinuity)
			if err != nil {
				c.wasOffline = true
				return replayed, err
			}
			c.wasOffline = false
			if err := c.Queue.Ack(ctx, ackedSeq); err != nil {
				return replayed, err
			}
			if clearDisc {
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

func (c *Client) pushBatch(ctx context.Context, b storage.Batch, discontinuity *storage.Discontinuity) (uint64, bool, error) {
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
		return 0, false, err
	}

	var reqBody []byte = envelope
	if c.UseGzip {
		var buf bytes.Buffer
		gz := gzip.NewWriter(&buf)
		if _, err := gz.Write(envelope); err != nil {
			return 0, false, err
		}
		if err := gz.Close(); err != nil {
			return 0, false, err
		}
		reqBody = buf.Bytes()
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/ingest", bytes.NewReader(reqBody))
	if err != nil {
		return 0, false, err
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
		return 0, false, err
	}
	defer resp.Body.Close()

	var ir IngestResponse
	_ = json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&ir)

	if resp.StatusCode != http.StatusOK {
		return 0, false, fmt.Errorf("ingest seq=%d HTTP %d (%s)", b.Seq, resp.StatusCode, ir.Error)
	}

	acked := ir.AckedSeq
	if acked == 0 {
		acked = b.Seq
	}
	return acked, discontinuity != nil || ir.DiscontinuityAcknowledged, nil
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

func (c *Client) setCommonHeaders(req *http.Request) {
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("Authorization", "Bearer "+c.BearerToken)
	req.Header.Set("X-Proxy-Id", c.ProxyUUID)
}
