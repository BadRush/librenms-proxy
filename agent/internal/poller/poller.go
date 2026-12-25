package poller

import (
	"context"
	"fmt"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/gosnmp/gosnmp"
)

// Manifest models the compact polling manifest served by LibreNMS Central.
type Manifest struct {
	SchemaVersion   int            `json:"schema_version"`
	ProxyUUID       string         `json:"proxy_uuid"`
	SiteCode        string         `json:"site_code"`
	Tier            string         `json:"tier"`
	ManifestVersion int            `json:"manifest_version"`
	PollIntervalSec int            `json:"poll_interval_sec"`
	Devices         []DeviceTarget `json:"devices"`
}

// DeviceTarget describes a single branch-local device (supports overlapping private IPs).
type DeviceTarget struct {
	DeviceMapID      int64         `json:"device_map_id"`
	DeviceID         *int64        `json:"device_id,omitempty"`
	LogicalHostname  string        `json:"logical_hostname"`
	TargetIP         string        `json:"target_ip"`
	SNMPPort         uint16        `json:"snmp_port"`
	SNMPVersion      string        `json:"snmp_version"`
	ICMPEnabled      bool          `json:"icmp_enabled"`
	OSSNProbeEnabled bool          `json:"os_sn_probe_enabled"`
	Credentials      SNMPCreds     `json:"credentials"`
	Ports            []PortTarget  `json:"ports"`
	Sensors          []SensorTarget `json:"sensors"`
}

// SNMPCreds holds v2c or v3 parameters delivered over TLS 1.3.
type SNMPCreds struct {
	Community string `json:"community,omitempty"`
	Username  string `json:"username,omitempty"`
	AuthProto string `json:"auth_proto,omitempty"`
	AuthPass  string `json:"auth_pass,omitempty"`
	PrivProto string `json:"priv_proto,omitempty"`
	PrivPass  string `json:"priv_pass,omitempty"`
}

type PortTarget struct {
	PortID  int64 `json:"port_id"`
	IfIndex int   `json:"if_index"`
}

type SensorTarget struct {
	SensorID   int64   `json:"sensor_id"`
	Class      string  `json:"class"`
	OID        string  `json:"oid"`
	Divisor    float64 `json:"divisor"`
	Multiplier float64 `json:"multiplier"`
}

// BatchPayload is the canonical JSON structure signed and uploaded to Central.
type BatchPayload struct {
	Samples []DeviceSample `json:"samples"`
	Events  []OfflineEvent `json:"events,omitempty"`
}

type DeviceSample struct {
	LogicalHostname string          `json:"logical_hostname"`
	Timestamp       int64           `json:"ts"`
	ICMP            *ICMPSample     `json:"icmp,omitempty"`
	System          *SystemSample   `json:"system,omitempty"`
	Inventory       *InventoryInfo  `json:"inventory,omitempty"`
	Ports           []PortSample    `json:"ports,omitempty"`
	Sensors         []SensorSample  `json:"sensors,omitempty"`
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
	PortID     int64  `json:"port_id"`
	IfIndex    int    `json:"if_index"`
	InOctets   uint64 `json:"in_octets"`
	OutOctets  uint64 `json:"out_octets"`
	OperStatus int    `json:"oper_status,omitempty"`
}

type SensorSample struct {
	SensorID int64   `json:"sensor_id"`
	Class    string  `json:"class"`
	Value    float64 `json:"value"`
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

// EdgeCollector performs local ICMP and SNMP polling on branch devices.
type EdgeCollector struct {
	Timeout time.Duration
}

func NewEdgeCollector(timeout time.Duration) *EdgeCollector {
	if timeout <= 0 {
		timeout = 3 * time.Second
	}
	return &EdgeCollector{Timeout: timeout}
}

func (c *EdgeCollector) PollAll(ctx context.Context, manifest Manifest, now int64) (BatchPayload, error) {
	payload := BatchPayload{
		Samples: make([]DeviceSample, 0, len(manifest.Devices)),
	}

	for _, dev := range manifest.Devices {
		sample := DeviceSample{
			LogicalHostname: dev.LogicalHostname,
			Timestamp:       now,
		}

		if dev.ICMPEnabled {
			icmp := c.probeICMP(ctx, dev.TargetIP)
			sample.ICMP = &icmp
			if icmp.Status == 0 {
				idCopy := dev.DeviceMapID
				payload.Events = append(payload.Events, OfflineEvent{
					DeviceMapID: &idCopy,
					EventType:   "device_down_offline",
					Severity:    "critical",
					OccurredAt:  now,
					Message:     fmt.Sprintf("%s (%s) unreachable via ICMP from local branch proxy", dev.LogicalHostname, dev.TargetIP),
				})
				payload.Samples = append(payload.Samples, sample)
				continue
			}
		}

		c.pollSNMP(dev, &sample)
		payload.Samples = append(payload.Samples, sample)
	}

	return payload, nil
}

var (
	rttRegex  = regexp.MustCompile(`(?:min/avg/max(?:/mdev)?|round-trip min/avg/max) = ([0-9.]+)/([0-9.]+)/([0-9.]+)`)
	lossRegex = regexp.MustCompile(`(\d+)\s+packets transmitted,\s+(\d+)\s+(?:packets )?received`)
)

func (c *EdgeCollector) probeICMP(ctx context.Context, targetIP string) ICMPSample {
	const count = 2
	pingCtx, cancel := context.WithTimeout(ctx, c.Timeout)
	defer cancel()

	out, err := exec.CommandContext(pingCtx, "ping", "-c", strconv.Itoa(count), "-W", "1", targetIP).CombinedOutput()
	if err != nil {
		return ICMPSample{Status: 0, RTTAvgMs: 0, Xmt: count, Rcv: 0, PacketLossPct: 100}
	}

	return parsePingOutput(string(out), count)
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

func (c *EdgeCollector) pollSNMP(dev DeviceTarget, sample *DeviceSample) {
	port := dev.SNMPPort
	if port == 0 {
		port = 161
	}
	community := dev.Credentials.Community
	if community == "" {
		community = "public"
	}

	client := &gosnmp.GoSNMP{
		Target:    dev.TargetIP,
		Port:      port,
		Community: community,
		Version:   gosnmp.Version2c,
		Timeout:   c.Timeout,
		Retries:   1,
	}

	if err := client.Connect(); err != nil {
		return
	}
	defer func() { _ = client.Conn.Close() }()

	// System & OS/SN inventory OIDs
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

	if res, err := client.Get(baseOIDs); err == nil {
		sys := &SystemSample{}
		inv := &InventoryInfo{}
		for _, pdu := range res.Variables {
			oid := strings.TrimPrefix(pdu.Name, ".")
			switch oid {
			case "1.3.6.1.2.1.1.3.0":
				sys.UptimeTicks = gosnmp.ToBigInt(pdu.Value).Uint64()
			case "1.3.6.1.2.1.1.1.0":
				inv.OS = detectOSFromDescr(asString(pdu.Value))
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
		sample.System = sys
		if dev.OSSNProbeEnabled && (inv.OS != "" || inv.Hardware != "" || inv.Serial != "") {
			sample.Inventory = inv
		}
	}

	// IF-MIB 64-bit counters per mapped port
	for _, p := range dev.Ports {
		inOID := fmt.Sprintf("1.3.6.1.2.1.31.1.1.1.6.%d", p.IfIndex)
		outOID := fmt.Sprintf("1.3.6.1.2.1.31.1.1.1.10.%d", p.IfIndex)
		operOID := fmt.Sprintf("1.3.6.1.2.1.2.2.1.8.%d", p.IfIndex)

		res, err := client.Get([]string{inOID, outOID, operOID})
		if err != nil || len(res.Variables) < 2 {
			continue
		}
		ps := PortSample{
			PortID:    p.PortID,
			IfIndex:   p.IfIndex,
			InOctets:  gosnmp.ToBigInt(res.Variables[0].Value).Uint64(),
			OutOctets: gosnmp.ToBigInt(res.Variables[1].Value).Uint64(),
		}
		if len(res.Variables) >= 3 {
			ps.OperStatus = int(gosnmp.ToBigInt(res.Variables[2].Value).Int64())
		}
		sample.Ports = append(sample.Ports, ps)
	}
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
