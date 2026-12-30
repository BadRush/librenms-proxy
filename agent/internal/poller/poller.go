package poller

import (
	"context"
	"errors"
	"fmt"
	"log"
	"math"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gosnmp/gosnmp"
)

// Manifest models the compact polling manifest served by LibreNMS Central.
type Manifest struct {
	SchemaVersion   int            `json:"schema_version"`
	ProxyUUID       string         `json:"proxy_uuid"`
	SiteCode        string         `json:"site_code"`
	Tier            string         `json:"tier"`
	ChainGeneration uint64         `json:"chain_generation,omitempty"`
	ManifestVersion int            `json:"manifest_version"`
	PollIntervalSec int            `json:"poll_interval_sec"`
	Devices         []DeviceTarget `json:"devices"`
}

// DeviceTarget describes a single branch-local device (supports overlapping private IPs).
type DeviceTarget struct {
	DeviceMapID      int64             `json:"device_map_id"`
	DeviceID         *int64            `json:"device_id,omitempty"`
	LogicalHostname  string            `json:"logical_hostname"`
	TargetIP         string            `json:"target_ip"`
	SNMPPort         uint16            `json:"snmp_port"`
	SNMPVersion      string            `json:"snmp_version"`
	ICMPEnabled      bool              `json:"icmp_enabled"`
	OSSNProbeEnabled bool              `json:"os_sn_probe_enabled"`
	Credentials      SNMPCreds         `json:"credentials"`
	Ports            []PortTarget      `json:"ports"`
	Processors       []ProcessorTarget `json:"processors,omitempty"`
	Mempools         []MempoolTarget   `json:"mempools,omitempty"`
	Sensors          []SensorTarget    `json:"sensors,omitempty"`
	BGPPeers         []BGPPeerTarget   `json:"bgp_peers,omitempty"`
}

// SNMPCreds holds v2c or v3 parameters delivered over TLS 1.3.
type SNMPCreds struct {
	Community string `json:"community,omitempty"`
	Username  string `json:"username,omitempty"`
	AuthLevel string `json:"auth_level,omitempty"`
	AuthProto string `json:"auth_proto,omitempty"`
	AuthPass  string `json:"auth_pass,omitempty"`
	PrivProto string `json:"priv_proto,omitempty"`
	PrivPass  string `json:"priv_pass,omitempty"`
}

type PortTarget struct {
	PortID  int64 `json:"port_id"`
	IfIndex int   `json:"if_index"`
}

type ProcessorTarget struct {
	ProcessorID int64  `json:"processor_id"`
	Type        string `json:"type"`
	Index       string `json:"index"`
	OID         string `json:"oid"`
	Precision   int    `json:"precision"`
}

type MempoolTarget struct {
	MempoolID int64  `json:"mempool_id"`
	Type      string `json:"type"`
	Class     string `json:"class"`
	Index     string `json:"index"`
	UsedOID   string `json:"used_oid,omitempty"`
	FreeOID   string `json:"free_oid,omitempty"`
	TotalOID  string `json:"total_oid,omitempty"`
	Precision int    `json:"precision"`
}

type SensorTarget struct {
	SensorID   int64   `json:"sensor_id"`
	Class      string  `json:"class"`
	Type       string  `json:"type,omitempty"`
	Index      string  `json:"index,omitempty"`
	OID        string  `json:"oid"`
	Divisor    float64 `json:"divisor"`
	Multiplier float64 `json:"multiplier"`
	UserFunc   string  `json:"user_func,omitempty"`
}

type BGPPeerTarget struct {
	PeerIP     string `json:"peer_ip"`
	Identifier string `json:"identifier,omitempty"`
	RemoteAS   int64  `json:"remote_as,omitempty"`
}

// BatchPayload is the canonical JSON structure signed and uploaded to Central.
type BatchPayload struct {
	Samples []DeviceSample `json:"samples"`
	Events  []OfflineEvent `json:"events,omitempty"`
}

type DeviceSample struct {
	LogicalHostname string            `json:"logical_hostname"`
	Timestamp       int64             `json:"ts"`
	PollDurationSec float64           `json:"poll_duration_sec,omitempty"`
	SNMPReachable   *bool             `json:"snmp_reachable,omitempty"`
	ICMP            *ICMPSample       `json:"icmp,omitempty"`
	System          *SystemSample     `json:"system,omitempty"`
	Inventory       *InventoryInfo    `json:"inventory,omitempty"`
	Ports           []PortSample      `json:"ports,omitempty"`
	Processors      []ProcessorSample `json:"processors,omitempty"`
	Mempools        []MempoolSample   `json:"mempools,omitempty"`
	Sensors         []SensorSample    `json:"sensors,omitempty"`
	BGPPeers        []BGPPeerSample   `json:"bgp_peers,omitempty"`
}

type ICMPSample struct {
	Status        int     `json:"status"` // 1 = up, 0 = down
	RTTMinMs      float64 `json:"rtt_min_ms,omitempty"`
	RTTAvgMs      float64 `json:"rtt_avg_ms"`
	RTTMaxMs      float64 `json:"rtt_max_ms,omitempty"`
	Xmt           int     `json:"xmt,omitempty"`
	Rcv           int     `json:"rcv,omitempty"`
	PacketLossPct float64 `json:"packet_loss_pct"`
}

type SystemSample struct {
	UptimeTicks uint64  `json:"uptime_ticks"`
	CPUPct      float64 `json:"cpu_pct,omitempty"`
	MemUsedPct  float64 `json:"mem_used_pct,omitempty"`
}

type InventoryInfo struct {
	OS       string `json:"os,omitempty"`
	Hardware string `json:"hardware,omitempty"`
	Serial   string `json:"serial,omitempty"`
}

type PortSample struct {
	PortID      int64  `json:"port_id"`
	IfIndex     int    `json:"if_index"`
	InOctets    uint64 `json:"in_octets"`
	OutOctets   uint64 `json:"out_octets"`
	InUcastPkts uint64 `json:"in_ucast_pkts,omitempty"`
	OutUcastPkt uint64 `json:"out_ucast_pkts,omitempty"`
	InErrors    uint64 `json:"in_errors,omitempty"`
	OutErrors   uint64 `json:"out_errors,omitempty"`
	OperStatus  int    `json:"oper_status,omitempty"`
}

type ProcessorSample struct {
	ProcessorID int64   `json:"processor_id"`
	Type        string  `json:"type"`
	Index       string  `json:"index"`
	Usage       float64 `json:"usage"`
}

type MempoolSample struct {
	MempoolID int64  `json:"mempool_id"`
	Type      string `json:"type"`
	Class     string `json:"class"`
	Index     string `json:"index"`
	Used      uint64 `json:"used"`
	Free      uint64 `json:"free"`
}

type SensorSample struct {
	SensorID int64   `json:"sensor_id"`
	Class    string  `json:"class"`
	Type     string  `json:"type,omitempty"`
	Index    string  `json:"index,omitempty"`
	Value    float64 `json:"value"`
}

type BGPPeerSample struct {
	PeerIP              string `json:"peer_ip"`
	Identifier          string `json:"identifier"`
	RemoteAS            int64  `json:"remote_as,omitempty"`
	State               string `json:"state"`
	AdminStatus         string `json:"admin_status"`
	InUpdates           uint64 `json:"in_updates"`
	OutUpdates          uint64 `json:"out_updates"`
	InTotalMessages     uint64 `json:"in_total_messages"`
	OutTotalMessages    uint64 `json:"out_total_messages"`
	EstablishedTime     uint64 `json:"established_time"`
	InUpdateElapsedTime uint64 `json:"in_update_elapsed_time"`
}

type OfflineEvent struct {
	DeviceMapID *int64 `json:"device_map_id,omitempty"`
	EventType   string `json:"event_type"`
	Severity    string `json:"severity"`
	OccurredAt  int64  `json:"occurred_at"`
	Message     string `json:"message"`
}

// Collector defines the branch polling engine interface.
type Collector interface {
	PollAll(ctx context.Context, manifest Manifest, now int64) (BatchPayload, error)
}

// EdgeCollector performs concurrent local ICMP and SNMPv2c/v3 polling on branch devices.
type EdgeCollector struct {
	Timeout       time.Duration
	ProbeTimeout  time.Duration
	DeviceTimeout time.Duration
	Workers       int

	mu             sync.Mutex
	lastReachable  map[string]bool
	lastBGPState   map[string]string
	lastPingErrLog time.Time
	probeDeviceFn  func(ctx context.Context, dev DeviceTarget, now int64) (DeviceSample, bool)
	icmpProbeFn    func(ctx context.Context, targetIP string) (ICMPSample, error)
	snmpPollFn     func(dev DeviceTarget, sample *DeviceSample)
	snmpPollCtxFn  func(ctx context.Context, dev DeviceTarget, sample *DeviceSample)
}

const (
	defaultPollWorkers    = 4
	maxPollWorkers        = 16
	defaultDeviceTimeout  = 45 * time.Second
	defaultSNMPProbeTimer = 2 * time.Second
)

func NewEdgeCollector(timeout time.Duration) *EdgeCollector {
	return NewEdgeCollectorWithWorkers(timeout, 0)
}

func NewEdgeCollectorWithWorkers(timeout time.Duration, workers int) *EdgeCollector {
	if timeout <= 0 {
		timeout = 3 * time.Second
	}
	c := &EdgeCollector{
		Timeout:       timeout,
		ProbeTimeout:  defaultSNMPProbeTimer,
		DeviceTimeout: defaultDeviceTimeout,
		Workers:       workers,
		lastReachable: make(map[string]bool),
		lastBGPState:  make(map[string]string),
	}
	c.probeDeviceFn = c.pollSingleDevice
	c.icmpProbeFn = c.probeICMP
	c.snmpPollCtxFn = c.pollSNMP
	return c
}

func (c *EdgeCollector) effectiveWorkers(manifest Manifest) int {
	if c.Workers > 0 {
		if c.Workers > maxPollWorkers {
			return maxPollWorkers
		}
		return c.Workers
	}
	if strings.EqualFold(manifest.Tier, "full") {
		return maxPollWorkers
	}
	return defaultPollWorkers
}

func (c *EdgeCollector) effectiveDeviceTimeout() time.Duration {
	if c.DeviceTimeout > 0 {
		return c.DeviceTimeout
	}
	return defaultDeviceTimeout
}

func (c *EdgeCollector) effectiveProbeTimeout() time.Duration {
	if c.ProbeTimeout > 0 {
		return c.ProbeTimeout
	}
	return defaultSNMPProbeTimer
}

// PollAll polls all devices in the manifest using a bounded worker pool while preserving
// deterministic sample ordering and stateful up/down transition event deduplication.
func (c *EdgeCollector) PollAll(ctx context.Context, manifest Manifest, now int64) (BatchPayload, error) {
	n := len(manifest.Devices)
	if n == 0 {
		return BatchPayload{Samples: []DeviceSample{}}, nil
	}

	workers := c.effectiveWorkers(manifest)
	if workers > n {
		workers = n
	}

	type job struct {
		idx int
		dev DeviceTarget
	}
	type result struct {
		idx       int
		dev       DeviceTarget
		sample    DeviceSample
		reachable bool
	}

	jobs := make(chan job, n)
	results := make(chan result, n)

	deviceTimeout := c.effectiveDeviceTimeout()
	var wg sync.WaitGroup
	for i := 0; i < workers; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for j := range jobs {
				devCtx, devCancel := context.WithTimeout(ctx, deviceTimeout)
				sample, reachable := c.probeDeviceFn(devCtx, j.dev, now)
				devCancel()
				results <- result{
					idx:       j.idx,
					dev:       j.dev,
					sample:    sample,
					reachable: reachable,
				}
			}
		}()
	}

	for idx, dev := range manifest.Devices {
		jobs <- job{idx: idx, dev: dev}
	}
	close(jobs)

	go func() {
		wg.Wait()
		close(results)
	}()

	ordered := make([]result, n)
	for res := range results {
		ordered[res.idx] = res
	}

	payload := BatchPayload{
		Samples: make([]DeviceSample, 0, n),
	}

	for _, res := range ordered {
		payload.Samples = append(payload.Samples, res.sample)
		if evt := c.evaluateStateTransition(res.dev, res.reachable, now); evt != nil {
			payload.Events = append(payload.Events, *evt)
		}
		for _, peer := range res.sample.BGPPeers {
			if evt := c.evaluateBGPTransition(res.dev, peer, now); evt != nil {
				payload.Events = append(payload.Events, *evt)
			}
		}
	}

	return payload, nil
}

// evaluateStateTransition emits device_down_offline on up->down (or first-seen down)
// and device_up_offline on down->up so repeated offline polls do not spam duplicate events.
func (c *EdgeCollector) evaluateStateTransition(dev DeviceTarget, reachable bool, now int64) *OfflineEvent {
	c.mu.Lock()
	prev, seen := c.lastReachable[dev.LogicalHostname]
	c.lastReachable[dev.LogicalHostname] = reachable
	c.mu.Unlock()

	if !reachable && (!seen || prev) {
		idCopy := dev.DeviceMapID
		return &OfflineEvent{
			DeviceMapID: &idCopy,
			EventType:   "device_down_offline",
			Severity:    "critical",
			OccurredAt:  now,
			Message:     fmt.Sprintf("%s (%s) unreachable locally from proxy", dev.LogicalHostname, dev.TargetIP),
		}
	}

	if reachable && seen && !prev {
		idCopy := dev.DeviceMapID
		return &OfflineEvent{
			DeviceMapID: &idCopy,
			EventType:   "device_up_offline",
			Severity:    "info",
			OccurredAt:  now,
			Message:     fmt.Sprintf("%s (%s) reachable again locally from proxy", dev.LogicalHostname, dev.TargetIP),
		}
	}

	return nil
}

func (c *EdgeCollector) pollSingleDevice(ctx context.Context, dev DeviceTarget, now int64) (DeviceSample, bool) {
	startedAt := time.Now()
	sample := DeviceSample{
		LogicalHostname: dev.LogicalHostname,
		Timestamp:       now,
	}

	icmpLocalErr := false
	if dev.ICMPEnabled {
		probeICMP := c.icmpProbeFn
		if probeICMP == nil {
			probeICMP = c.probeICMP
		}
		icmp, localErr := probeICMP(ctx, dev.TargetIP)
		if localErr != nil {
			icmpLocalErr = true
			c.logLocalPingError(localErr)
		} else {
			sample.ICMP = &icmp
			if icmp.Status == 0 {
				sample.PollDurationSec = math.Round(time.Since(startedAt).Seconds()*100) / 100
				return sample, false
			}
		}
	}

	if c.snmpPollFn != nil {
		c.snmpPollFn(dev, &sample)
	} else {
		pollSNMP := c.snmpPollCtxFn
		if pollSNMP == nil {
			pollSNMP = c.pollSNMP
		}
		pollSNMP(ctx, dev, &sample)
	}
	sample.PollDurationSec = math.Round(time.Since(startedAt).Seconds()*100) / 100

	snmpOK := hasSNMPData(sample)
	sample.SNMPReachable = &snmpOK
	if !dev.ICMPEnabled || icmpLocalErr {
		return sample, snmpOK
	}
	return sample, true
}

func hasSNMPData(sample DeviceSample) bool {
	return sample.System != nil ||
		sample.Inventory != nil ||
		len(sample.Ports) > 0 ||
		len(sample.Processors) > 0 ||
		len(sample.Mempools) > 0 ||
		len(sample.Sensors) > 0 ||
		len(sample.BGPPeers) > 0
}

func (c *EdgeCollector) logLocalPingError(err error) {
	c.mu.Lock()
	shouldLog := c.lastPingErrLog.IsZero() || time.Since(c.lastPingErrLog) >= 5*time.Minute
	if shouldLog {
		c.lastPingErrLog = time.Now()
	}
	c.mu.Unlock()

	if shouldLog {
		log.Printf("WARNING: local ICMP ping unavailable (%v) — falling back to SNMP polling; fix Docker with `sysctls: net.ipv4.ping_group_range: \"0 65534\"` or systemd with `AmbientCapabilities=CAP_NET_RAW`", err)
	}
}

// CheckICMPCapability performs a quick loopback ICMP self-check at agent startup
// so container/systemd capability misconfigurations are immediately visible in logs.
func CheckICMPCapability(ctx context.Context) error {
	pingCtx, cancel := context.WithTimeout(ctx, 2*time.Second)
	defer cancel()

	out, err := exec.CommandContext(pingCtx, "ping", "-c", "1", "-W", "1", "127.0.0.1").CombinedOutput()
	if err == nil {
		return nil
	}
	compact := strings.Join(strings.Fields(string(out)), " ")
	if isLocalPingExecError(string(out), err) {
		if compact != "" {
			return fmt.Errorf("ICMP ping permission/binary error: %s", compact)
		}
		return fmt.Errorf("ICMP ping permission/binary error: %w", err)
	}
	if compact != "" {
		return fmt.Errorf("ICMP loopback ping failed: %v (%s)", err, compact)
	}
	return fmt.Errorf("ICMP loopback ping failed: %w", err)
}

func isLocalPingExecError(output string, err error) bool {
	if err == nil {
		return false
	}
	if errors.Is(err, exec.ErrNotFound) {
		return true
	}
	combined := strings.ToLower(output + " " + err.Error())
	for _, needle := range []string{
		"operation not permitted",
		"permission denied",
		"cap_net_raw",
		"setuid",
		"executable file not found",
	} {
		if strings.Contains(combined, needle) {
			return true
		}
	}
	return false
}

var (
	rttRegex  = regexp.MustCompile(`(?:min/avg/max(?:/mdev)?|round-trip min/avg/max) = ([0-9.]+)/([0-9.]+)/([0-9.]+)`)
	lossRegex = regexp.MustCompile(`(\d+)\s+packets transmitted,\s+(\d+)\s+(?:packets )?received`)
)

func (c *EdgeCollector) probeICMP(ctx context.Context, targetIP string) (ICMPSample, error) {
	const count = 2
	pingCtx, cancel := context.WithTimeout(ctx, c.Timeout)
	defer cancel()

	out, err := exec.CommandContext(pingCtx, "ping", "-c", strconv.Itoa(count), "-W", "1", targetIP).CombinedOutput()
	if err != nil {
		if isLocalPingExecError(string(out), err) {
			compact := strings.Join(strings.Fields(string(out)), " ")
			if compact != "" {
				return ICMPSample{}, fmt.Errorf("%s", compact)
			}
			return ICMPSample{}, err
		}
		return ICMPSample{Status: 0, RTTAvgMs: 0, Xmt: count, Rcv: 0, PacketLossPct: 100}, nil
	}

	return parsePingOutput(string(out), count), nil
}

func parsePingOutput(text string, defaultCount int) ICMPSample {
	minRTT, avgRTT, maxRTT := 0.0, 0.0, 0.0
	if m := rttRegex.FindStringSubmatch(text); len(m) == 4 {
		minRTT, _ = strconv.ParseFloat(m[1], 64)
		avgRTT, _ = strconv.ParseFloat(m[2], 64)
		maxRTT, _ = strconv.ParseFloat(m[3], 64)
	}

	xmt, rcv := defaultCount, defaultCount
	if m := lossRegex.FindStringSubmatch(text); len(m) == 3 {
		if parsedXmt, pErr := strconv.Atoi(m[1]); pErr == nil && parsedXmt > 0 {
			xmt = parsedXmt
		}
		if parsedRcv, pErr := strconv.Atoi(m[2]); pErr == nil && parsedRcv >= 0 {
			rcv = parsedRcv
		}
	}
	lossPct := 0.0
	if xmt > 0 {
		lossPct = float64(xmt-rcv) / float64(xmt) * 100.0
	}

	status := 1
	if rcv == 0 {
		status = 0
	}

	return ICMPSample{
		Status:        status,
		RTTMinMs:      minRTT,
		RTTAvgMs:      avgRTT,
		RTTMaxMs:      maxRTT,
		Xmt:           xmt,
		Rcv:           rcv,
		PacketLossPct: lossPct,
	}
}

func (c *EdgeCollector) pollSNMP(ctx context.Context, dev DeviceTarget, sample *DeviceSample) {
	if ctx.Err() != nil {
		return
	}

	// 0. Fast-fail SNMP reachability probe (single-OID sysUpTime.0, timeout=2s, retries=1 => <= 4s).
	// Prevents devices missing the proxy IP in their SNMP allow-list from burning ~125s+ on OID walks.
	probeClient := BuildSNMPProbeClient(dev, c.effectiveProbeTimeout())
	probeClient.Context = ctx
	if err := probeClient.Connect(); err != nil {
		return
	}
	probeRes, probeErr := probeClient.Get([]string{"1.3.6.1.2.1.1.3.0"})
	_ = probeClient.Conn.Close()
	if probeErr != nil || probeRes == nil || len(probeRes.Variables) == 0 || probeRes.Error != gosnmp.NoError {
		return
	}

	var probeUptime uint64
	gotProbeUptime := false
	if !isInvalidPDU(probeRes.Variables[0]) {
		probeUptime = gosnmp.ToBigInt(probeRes.Variables[0].Value).Uint64()
		gotProbeUptime = true
	}

	if ctx.Err() != nil {
		if gotProbeUptime {
			sample.System = &SystemSample{UptimeTicks: probeUptime}
		}
		return
	}

	client := BuildSNMPClient(dev, c.Timeout)
	client.Context = ctx
	if err := client.Connect(); err != nil {
		if gotProbeUptime {
			sample.System = &SystemSample{UptimeTicks: probeUptime}
		}
		return
	}
	defer func() { _ = client.Conn.Close() }()

	// 1. System & OS/Hardware/SN inventory OIDs
	baseOIDs := []string{
		"1.3.6.1.2.1.1.1.0", // sysDescr
		"1.3.6.1.2.1.1.2.0", // sysObjectID
		"1.3.6.1.2.1.1.3.0", // sysUpTime
	}
	if dev.OSSNProbeEnabled {
		baseOIDs = append(baseOIDs,
			"1.3.6.1.2.1.47.1.1.1.1.11.1", // entPhysicalSerialNum
			"1.3.6.1.2.1.47.1.1.1.1.13.1", // entPhysicalModelName
			"1.3.6.1.4.1.14988.1.1.7.3.0", // MikroTik RouterOS serial
		)
	}

	if res, err := client.Get(baseOIDs); err == nil && res != nil {
		sys := &SystemSample{UptimeTicks: probeUptime}
		inv := &InventoryInfo{}
		gotSystem := gotProbeUptime
		for _, pdu := range res.Variables {
			if isInvalidPDU(pdu) {
				continue
			}
			oid := strings.TrimPrefix(pdu.Name, ".")
			switch oid {
			case "1.3.6.1.2.1.1.3.0":
				sys.UptimeTicks = gosnmp.ToBigInt(pdu.Value).Uint64()
				gotSystem = true
			case "1.3.6.1.2.1.1.1.0":
				inv.OS = detectOSFromDescr(asString(pdu.Value))
				gotSystem = true
			case "1.3.6.1.2.1.1.2.0":
				gotSystem = true
			case "1.3.6.1.2.1.47.1.1.1.1.13.1":
				if s := asString(pdu.Value); s != "" {
					inv.Hardware = s
				}
			case "1.3.6.1.2.1.47.1.1.1.1.11.1", "1.3.6.1.4.1.14988.1.1.7.3.0":
				if s := asString(pdu.Value); s != "" && inv.Serial == "" {
					inv.Serial = s
				}
			}
		}
		if gotSystem {
			sample.System = sys
		}
		if dev.OSSNProbeEnabled && (inv.OS != "" || inv.Hardware != "" || inv.Serial != "") {
			sample.Inventory = inv
		}
	} else if gotProbeUptime {
		sample.System = &SystemSample{UptimeTicks: probeUptime}
	}

	const maxConsecutiveSNMPErrors = 3
	consecutiveErrors := 0
	abortDevice := func(err error) bool {
		if ctx.Err() != nil {
			return true
		}
		if err != nil {
			consecutiveErrors++
			return consecutiveErrors >= maxConsecutiveSNMPErrors
		}
		consecutiveErrors = 0
		return false
	}

	// 2. Full IF-MIB 64-bit counters with automatic 32-bit fallback & NoSuchObject guard
	for _, p := range dev.Ports {
		if ctx.Err() != nil {
			return
		}
		oids := []string{
			fmt.Sprintf("1.3.6.1.2.1.31.1.1.1.6.%d", p.IfIndex),  // ifHCInOctets
			fmt.Sprintf("1.3.6.1.2.1.31.1.1.1.10.%d", p.IfIndex), // ifHCOutOctets
			fmt.Sprintf("1.3.6.1.2.1.2.2.1.8.%d", p.IfIndex),     // ifOperStatus
			fmt.Sprintf("1.3.6.1.2.1.31.1.1.1.7.%d", p.IfIndex),  // ifHCInUcastPkts
			fmt.Sprintf("1.3.6.1.2.1.31.1.1.1.11.%d", p.IfIndex), // ifHCOutUcastPkts
			fmt.Sprintf("1.3.6.1.2.1.2.2.1.14.%d", p.IfIndex),    // ifInErrors
			fmt.Sprintf("1.3.6.1.2.1.2.2.1.20.%d", p.IfIndex),    // ifOutErrors
		}

		res, err := client.Get(oids)
		if abortDevice(err) {
			return
		}
		if err != nil || res == nil || len(res.Variables) < 2 {
			continue
		}

		inPDU := res.Variables[0]
		outPDU := res.Variables[1]
		if isInvalidPDU(inPDU) || isInvalidPDU(outPDU) {
			// Fallback to 32-bit IF-MIB counters for older/low-end devices without ifHC*
			fbRes, fbErr := client.Get([]string{
				fmt.Sprintf("1.3.6.1.2.1.2.2.1.10.%d", p.IfIndex), // ifInOctets
				fmt.Sprintf("1.3.6.1.2.1.2.2.1.16.%d", p.IfIndex), // ifOutOctets
			})
			if abortDevice(fbErr) {
				return
			}
			if fbErr != nil || fbRes == nil || len(fbRes.Variables) < 2 || isInvalidPDU(fbRes.Variables[0]) || isInvalidPDU(fbRes.Variables[1]) {
				continue
			}
			inPDU = fbRes.Variables[0]
			outPDU = fbRes.Variables[1]
		}

		ps := PortSample{
			PortID:    p.PortID,
			IfIndex:   p.IfIndex,
			InOctets:  gosnmp.ToBigInt(inPDU.Value).Uint64(),
			OutOctets: gosnmp.ToBigInt(outPDU.Value).Uint64(),
		}
		if len(res.Variables) >= 3 && !isInvalidPDU(res.Variables[2]) {
			ps.OperStatus = int(gosnmp.ToBigInt(res.Variables[2].Value).Int64())
		}
		if len(res.Variables) >= 5 {
			if !isInvalidPDU(res.Variables[3]) {
				ps.InUcastPkts = gosnmp.ToBigInt(res.Variables[3].Value).Uint64()
			}
			if !isInvalidPDU(res.Variables[4]) {
				ps.OutUcastPkt = gosnmp.ToBigInt(res.Variables[4].Value).Uint64()
			}
		}
		if len(res.Variables) >= 7 {
			if !isInvalidPDU(res.Variables[5]) {
				ps.InErrors = gosnmp.ToBigInt(res.Variables[5].Value).Uint64()
			}
			if !isInvalidPDU(res.Variables[6]) {
				ps.OutErrors = gosnmp.ToBigInt(res.Variables[6].Value).Uint64()
			}
		}
		sample.Ports = append(sample.Ports, ps)
	}

	// 3. Processors / CPU OIDs
	for _, proc := range dev.Processors {
		if ctx.Err() != nil {
			return
		}
		if proc.OID == "" {
			continue
		}
		res, err := client.Get([]string{proc.OID})
		if abortDevice(err) {
			return
		}
		if err != nil || res == nil || len(res.Variables) == 0 || isInvalidPDU(res.Variables[0]) {
			continue
		}
		rawVal, ok := ParseSNMPFloat(res.Variables[0])
		if !ok {
			continue
		}
		prec := proc.Precision
		if prec <= 0 {
			prec = 1
		}
		usage := rawVal / float64(prec)
		sample.Processors = append(sample.Processors, ProcessorSample{
			ProcessorID: proc.ProcessorID,
			Type:        proc.Type,
			Index:       proc.Index,
			Usage:       usage,
		})
	}

	// 4. Mempools / RAM OIDs (supports used+free or hrstorage used+total)
	for _, mem := range dev.Mempools {
		if ctx.Err() != nil {
			return
		}
		if mem.UsedOID == "" || (mem.FreeOID == "" && mem.TotalOID == "") {
			continue
		}
		secondOID := mem.FreeOID
		isTotal := false
		if secondOID == "" {
			secondOID = mem.TotalOID
			isTotal = true
		}
		res, err := client.Get([]string{mem.UsedOID, secondOID})
		if abortDevice(err) {
			return
		}
		if err != nil || res == nil || len(res.Variables) < 2 || isInvalidPDU(res.Variables[0]) || isInvalidPDU(res.Variables[1]) {
			continue
		}
		prec := uint64(mem.Precision)
		if prec == 0 {
			prec = 1
		}
		used := gosnmp.ToBigInt(res.Variables[0].Value).Uint64() * prec
		second := gosnmp.ToBigInt(res.Variables[1].Value).Uint64() * prec
		free := second
		if isTotal {
			if second > used {
				free = second - used
			} else {
				free = 0
			}
		}
		sample.Mempools = append(sample.Mempools, MempoolSample{
			MempoolID: mem.MempoolID,
			Type:      mem.Type,
			Class:     mem.Class,
			Index:     mem.Index,
			Used:      used,
			Free:      free,
		})
	}

	// 5. Health Sensors (temperature, optical DOM, voltage, fan, power) with scaling & OctetString float support
	for _, s := range dev.Sensors {
		if ctx.Err() != nil {
			return
		}
		if s.OID == "" {
			continue
		}
		res, err := client.Get([]string{s.OID})
		if abortDevice(err) {
			return
		}
		if err != nil || res == nil || len(res.Variables) == 0 {
			continue
		}
		rawVal, ok := ParseSNMPFloat(res.Variables[0])
		if !ok {
			continue
		}
		sample.Sensors = append(sample.Sensors, SensorSample{
			SensorID: s.SensorID,
			Class:    s.Class,
			Type:     s.Type,
			Index:    s.Index,
			Value:    ScaleSensorValueWithFunc(rawVal, s.Multiplier, s.Divisor, s.UserFunc),
		})
	}

	// 6. BGP4-MIB Peer Polling (state, updates, total messages, FSM established time)
	for _, peer := range dev.BGPPeers {
		if ctx.Err() != nil {
			return
		}
		ip := strings.TrimSpace(peer.PeerIP)
		if ip == "" {
			continue
		}
		oids := []string{
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.2.%s", ip),  // bgpPeerState
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.3.%s", ip),  // bgpPeerAdminStatus
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.10.%s", ip), // bgpPeerInUpdates
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.11.%s", ip), // bgpPeerOutUpdates
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.12.%s", ip), // bgpPeerInTotalMessages
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.13.%s", ip), // bgpPeerOutTotalMessages
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.16.%s", ip), // bgpPeerFsmEstablishedTime
			fmt.Sprintf(".1.3.6.1.2.1.15.3.1.24.%s", ip), // bgpPeerInUpdateElapsedTime
		}
		res, err := client.Get(oids)
		if abortDevice(err) {
			return
		}
		if err != nil || res == nil || len(res.Variables) < 8 {
			continue
		}
		if res.Variables[0].Type == gosnmp.NoSuchObject || res.Variables[0].Type == gosnmp.NoSuchInstance {
			continue
		}
		stateCode := int(gosnmp.ToBigInt(res.Variables[0].Value).Int64())
		adminCode := int(gosnmp.ToBigInt(res.Variables[1].Value).Int64())
		ident := strings.TrimSpace(peer.Identifier)
		if ident == "" {
			ident = ip
		}
		sample.BGPPeers = append(sample.BGPPeers, BGPPeerSample{
			PeerIP:              ip,
			Identifier:          ident,
			RemoteAS:            peer.RemoteAS,
			State:               bgpStateCodeToName(stateCode),
			AdminStatus:         bgpAdminCodeToName(adminCode),
			InUpdates:           gosnmp.ToBigInt(res.Variables[2].Value).Uint64(),
			OutUpdates:          gosnmp.ToBigInt(res.Variables[3].Value).Uint64(),
			InTotalMessages:     gosnmp.ToBigInt(res.Variables[4].Value).Uint64(),
			OutTotalMessages:    gosnmp.ToBigInt(res.Variables[5].Value).Uint64(),
			EstablishedTime:     gosnmp.ToBigInt(res.Variables[6].Value).Uint64(),
			InUpdateElapsedTime: gosnmp.ToBigInt(res.Variables[7].Value).Uint64(),
		})
	}
}

func (c *EdgeCollector) evaluateBGPTransition(dev DeviceTarget, peer BGPPeerSample, now int64) *OfflineEvent {
	key := dev.LogicalHostname + "|" + peer.PeerIP
	c.mu.Lock()
	prev, seen := c.lastBGPState[key]
	c.lastBGPState[key] = peer.State
	c.mu.Unlock()

	if seen && prev == "established" && peer.State != "established" {
		idCopy := dev.DeviceMapID
		return &OfflineEvent{
			DeviceMapID: &idCopy,
			EventType:   "bgp_peer_down_offline",
			Severity:    "critical",
			OccurredAt:  now,
			Message:     fmt.Sprintf("BGP peer %s (AS%d) on %s changed %s -> %s", peer.PeerIP, peer.RemoteAS, dev.LogicalHostname, prev, peer.State),
		}
	}
	if seen && prev != "established" && peer.State == "established" {
		idCopy := dev.DeviceMapID
		return &OfflineEvent{
			DeviceMapID: &idCopy,
			EventType:   "bgp_peer_up_offline",
			Severity:    "info",
			OccurredAt:  now,
			Message:     fmt.Sprintf("BGP peer %s (AS%d) on %s recovered -> established", peer.PeerIP, peer.RemoteAS, dev.LogicalHostname),
		}
	}
	return nil
}

func bgpStateCodeToName(code int) string {
	switch code {
	case 1:
		return "idle"
	case 2:
		return "connect"
	case 3:
		return "active"
	case 4:
		return "opensent"
	case 5:
		return "openconfirm"
	case 6:
		return "established"
	default:
		return "unknown"
	}
}

func bgpAdminCodeToName(code int) string {
	if code == 2 {
		return "start"
	}
	return "stop"
}

// ScaleSensorValue applies LibreNMS sensor multiplier/divisor scaling safely.
func ScaleSensorValue(raw, multiplier, divisor float64) float64 {
	return ScaleSensorValueWithFunc(raw, multiplier, divisor, "")
}

// ScaleSensorValueWithFunc applies LibreNMS multiplier/divisor scaling plus optical dBm conversions.
func ScaleSensorValueWithFunc(raw, multiplier, divisor float64, userFunc string) float64 {
	if multiplier == 0 {
		multiplier = 1
	}
	if divisor == 0 {
		divisor = 1
	}
	val := (raw * multiplier) / divisor

	switch strings.ToLower(strings.TrimSpace(userFunc)) {
	case "uw_to_dbm":
		if val <= 0 {
			return -40.0
		}
		return math.Round(10*math.Log10(val/1000.0)*100) / 100
	case "mw_to_dbm":
		if val <= 0 {
			return -40.0
		}
		return math.Round(10*math.Log10(val)*100) / 100
	default:
		return val
	}
}

var floatTokenRegex = regexp.MustCompile(`^[+-]?\d+(?:\.\d+)?`)

func isInvalidPDU(pdu gosnmp.SnmpPDU) bool {
	if pdu.Value == nil {
		return true
	}
	switch pdu.Type {
	case gosnmp.NoSuchObject, gosnmp.NoSuchInstance, gosnmp.Null, gosnmp.EndOfMibView:
		return true
	default:
		return false
	}
}

// ParseSNMPFloat safely extracts a numeric float64 from integer, gauge, counter, float,
// or OctetString sensor PDUs (e.g. "-18.42" or "42.5 C"), rejecting NoSuchObject/Null PDUs.
func ParseSNMPFloat(pdu gosnmp.SnmpPDU) (float64, bool) {
	if isInvalidPDU(pdu) {
		return 0, false
	}
	switch v := pdu.Value.(type) {
	case float32:
		return float64(v), true
	case float64:
		return v, true
	case []byte:
		return parseStringFloat(string(v))
	case string:
		return parseStringFloat(v)
	default:
		if pdu.Type == gosnmp.OctetString {
			return parseStringFloat(fmt.Sprintf("%v", v))
		}
		return float64(gosnmp.ToBigInt(pdu.Value).Int64()), true
	}
}

func parseStringFloat(raw string) (float64, bool) {
	s := strings.TrimSpace(raw)
	if s == "" {
		return 0, false
	}
	if f, err := strconv.ParseFloat(s, 64); err == nil && !math.IsNaN(f) && !math.IsInf(f, 0) {
		return f, true
	}
	if tok := floatTokenRegex.FindString(s); tok != "" {
		if f, err := strconv.ParseFloat(tok, 64); err == nil && !math.IsNaN(f) && !math.IsInf(f, 0) {
			return f, true
		}
	}
	return 0, false
}

func asString(v any) string {
	switch t := v.(type) {
	case []byte:
		return strings.TrimSpace(string(t))
	case string:
		return strings.TrimSpace(t)
	default:
		return ""
	}
}

// DetectOSFromDescr infers a LibreNMS OS identifier from SNMP sysDescr.
func DetectOSFromDescr(descr string) string {
	return detectOSFromDescr(descr)
}

func detectOSFromDescr(descr string) string {
	low := strings.ToLower(descr)
	switch {
	case strings.Contains(low, "routeros") || strings.Contains(low, "mikrotik"):
		return "routeros"
	case strings.Contains(low, "cisco ios"):
		return "ios"
	case strings.Contains(low, "huawei"):
		return "vrp"
	case strings.Contains(low, "juniper") || strings.Contains(low, "junos"):
		return "junos"
	case strings.Contains(low, "linux"):
		return "linux"
	default:
		if descr == "" {
			return ""
		}
		return "generic"
	}
}
