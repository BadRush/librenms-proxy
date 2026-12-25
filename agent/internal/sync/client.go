package sync

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

// Client manages outbound-only HTTPS/TLS 1.3 communication with Central LibreNMS Plugin API.
type Client struct {
	BaseURL      string
	ProxyUUID    string
	BearerToken  string
	AgentVersion string
	HTTP         *http.Client
	Queue        *storage.Queue
}

type HeartbeatResponse struct {
	Status          string `json:"status"`
	ServerEpoch     int64  `json:"server_epoch"`
	ClockSkewSec    int    `json:"clock_skew_sec"`
	ClockStatus     string `json:"clock_status"`
	Recovered       bool   `json:"recovered"`
	ManifestVersion int    `json:"manifest_version"`
	LastAckedSeq    uint64 `json:"last_acked_seq"`
	LastChainHash   string `json:"last_chain_hash"`
}

type IngestResponse struct {
	Status        string `json:"status"`
	AckedSeq      uint64 `json:"acked_seq"`
	LastChainHash string `json:"last_chain_hash"`
	Error         string `json:"error,omitempty"`
}

// NewClient constructs a TLS 1.3 hardened outbound HTTP client.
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
		BaseURL:      strings.TrimRight(baseURL, "/"),
		ProxyUUID:    proxyUUID,
		BearerToken:  bearerToken,
		AgentVersion: version,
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
		return nil, err
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
		return nil, fmt.Errorf("heartbeat HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(raw)))
	}

	var hb HeartbeatResponse
	if err := json.NewDecoder(resp.Body).Decode(&hb); err != nil {
		return nil, err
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
// or Central becomes unreachable. Never skips ahead of an unacknowledged batch!
func (c *Client) DrainFIFO(ctx context.Context, maxPerPass int) (int, error) {
	if maxPerPass <= 0 {
		maxPerPass = 100
	}

	replayed := 0
	for replayed < maxPerPass {
		batches, err := c.Queue.PeekFIFO(ctx, 20)
		if err != nil {
			return replayed, err
		}
		if len(batches) == 0 {
			return replayed, nil
		}

		for _, b := range batches {
			ackedSeq, err := c.pushBatch(ctx, b)
			if err != nil {
				return replayed, err
			}
			if err := c.Queue.Ack(ctx, ackedSeq); err != nil {
				return replayed, err
			}
			replayed++
			if replayed >= maxPerPass {
				return replayed, nil
			}
		}
	}

	return replayed, nil
}

func (c *Client) pushBatch(ctx context.Context, b storage.Batch) (uint64, error) {
	envelope, err := json.Marshal(map[string]any{
		"seq":          b.Seq,
		"collected_at": b.CollectedAt,
		"prev_hash":    b.PrevHash,
		"chain_hash":   b.ChainHash,
		"payload_raw":  b.PayloadRaw,
	})
	if err != nil {
		return 0, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+"/api/proxy/v1/ingest", bytes.NewReader(envelope))
	if err != nil {
		return 0, err
	}
	c.setCommonHeaders(req)
	req.Header.Set("X-Proxy-Timestamp", strconv.FormatInt(time.Now().Unix(), 10))
	req.Header.Set("X-Proxy-Seq", strconv.FormatUint(b.Seq, 10))
	req.Header.Set("X-Proxy-Signature", b.Signature)

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()

	var ir IngestResponse
	_ = json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&ir)

	if resp.StatusCode != http.StatusOK {
		return 0, fmt.Errorf("ingest seq=%d HTTP %d (%s)", b.Seq, resp.StatusCode, ir.Error)
	}

	if ir.AckedSeq == 0 {
		return b.Seq, nil
	}
	return ir.AckedSeq, nil
}

func (c *Client) setCommonHeaders(req *http.Request) {
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("Authorization", "Bearer "+c.BearerToken)
	req.Header.Set("X-Proxy-Id", c.ProxyUUID)
}
