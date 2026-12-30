package relay

import (
	"context"
	"fmt"
	"net"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/poller"
	"github.com/gosnmp/gosnmp"
)

const (
	oidSysDescr           = ".1.3.6.1.2.1.1.1.0"
	oidSysObjectID        = ".1.3.6.1.2.1.1.2.0"
	oidSysName            = ".1.3.6.1.2.1.1.5.0"
	oidEntPhysicalSerial  = ".1.3.6.1.2.1.47.1.1.1.1.11.1"
	oidEntPhysicalModel   = ".1.3.6.1.2.1.47.1.1.1.1.13.1"
	oidMikrotikSerial     = ".1.3.6.1.4.1.14988.1.1.7.3.0"
	oidMikrotikTemp       = ".1.3.6.1.4.1.14988.1.1.3.10.0"
	oidMikrotikVoltage    = ".1.3.6.1.4.1.14988.1.1.3.8.0"
	oidIfDescr            = ".1.3.6.1.2.1.2.2.1.2"
	oidIfType             = ".1.3.6.1.2.1.2.2.1.3"
	oidIfMtu              = ".1.3.6.1.2.1.2.2.1.4"
	oidIfSpeed            = ".1.3.6.1.2.1.2.2.1.5"
	oidIfPhysAddress      = ".1.3.6.1.2.1.2.2.1.6"
	oidIfAdminStatus      = ".1.3.6.1.2.1.2.2.1.7"
	oidIfOperStatus       = ".1.3.6.1.2.1.2.2.1.8"
	oidIfName             = ".1.3.6.1.2.1.31.1.1.1.1"
	oidIfHighSpeed        = ".1.3.6.1.2.1.31.1.1.1.15"
	oidIfAlias            = ".1.3.6.1.2.1.31.1.1.1.18"
	oidHrProcessorLoad    = ".1.3.6.1.2.1.25.3.3.1.2"
	oidHrStorageType      = ".1.3.6.1.2.1.25.2.3.1.2"
	oidHrStorageDescr     = ".1.3.6.1.2.1.25.2.3.1.3"
	oidHrStorageAllocUnit = ".1.3.6.1.2.1.25.2.3.1.4"
	oidHrStorageSize      = ".1.3.6.1.2.1.25.2.3.1.5"
	oidHrStorageUsed      = ".1.3.6.1.2.1.25.2.3.1.6"
	oidHrStorageRAM       = ".1.3.6.1.2.1.25.2.1.2"
	oidLmTempDevice       = ".1.3.6.1.4.1.2021.13.16.2.1.2"
	oidLmTempValue        = ".1.3.6.1.4.1.2021.13.16.2.1.3"

	// Standard BGP4-MIB (RFC 4273)
	oidBgpPeerIdentifier         = ".1.3.6.1.2.1.15.3.1.1"
	oidBgpPeerState              = ".1.3.6.1.2.1.15.3.1.2"
	oidBgpPeerAdminStatus        = ".1.3.6.1.2.1.15.3.1.3"
	oidBgpPeerLocalAddr          = ".1.3.6.1.2.1.15.3.1.5"
	oidBgpPeerRemoteAddr         = ".1.3.6.1.2.1.15.3.1.7"
	oidBgpPeerRemoteAs           = ".1.3.6.1.2.1.15.3.1.9"
	oidBgpPeerInUpdates          = ".1.3.6.1.2.1.15.3.1.10"
	oidBgpPeerOutUpdates         = ".1.3.6.1.2.1.15.3.1.11"
	oidBgpPeerInTotalMessages    = ".1.3.6.1.2.1.15.3.1.12"
	oidBgpPeerOutTotalMessages   = ".1.3.6.1.2.1.15.3.1.13"
	oidBgpPeerFsmEstablishedTime = ".1.3.6.1.2.1.15.3.1.16"
	oidBgpPeerInUpdateElapsed    = ".1.3.6.1.2.1.15.3.1.24"

	// Standard LLDP-MIB & CISCO-CDP-MIB
	oidLldpRemPortID   = ".1.0.8802.1.1.2.1.4.1.1.7"
	oidLldpRemSysName  = ".1.0.8802.1.1.2.1.4.1.1.9"
	oidLldpRemSysDesc  = ".1.0.8802.1.1.2.1.4.1.1.10"
	oidCdpCacheVersion = ".1.3.6.1.4.1.9.9.23.1.2.1.1.5"
	oidCdpCacheDevID   = ".1.3.6.1.4.1.9.9.23.1.2.1.1.6"
	oidCdpCacheDevPort = ".1.3.6.1.4.1.9.9.23.1.2.1.1.7"
	oidCdpCachePlatf   = ".1.3.6.1.4.1.9.9.23.1.2.1.1.8"
)

type WalkPlanItem struct {
	ID      string `json:"id"`
	Kind    string `json:"kind"`
	Class   string `json:"class"`
	OID     string `json:"oid"`
	MaxRows int    `json:"max_rows"`
}

type WalkEntry struct {
	OID   string `json:"oid"`
	Index string `json:"index"`
	Value any    `json:"value"`
}

type DiscoveryJob struct {
	JobID             int64            `json:"job_id"`
	DeviceMapID       int64            `json:"device_map_id"`
	DeviceID          *int64           `json:"device_id,omitempty"`
	LogicalHostname   string           `json:"logical_hostname"`
	TargetIP          string           `json:"target_ip"`
	SNMPPort          uint16           `json:"snmp_port"`
	SNMPVersion       string           `json:"snmp_version"`
	Credentials       poller.SNMPCreds `json:"credentials"`
	TimeoutSec        int              `json:"timeout_sec"`
	MaxInterfaces     int              `json:"max_interfaces"`
	WalkPlan          []WalkPlanItem   `json:"walk_plan,omitempty"`
	DiscoverBGP       bool             `json:"discover_bgp,omitempty"`
	DiscoverNeighbors bool             `json:"discover_neighbors,omitempty"`
}

type DiscoveredSystem struct {
	SysName     string `json:"sys_name,omitempty"`
	SysDescr    string `json:"sys_descr,omitempty"`
	SysObjectID string `json:"sys_object_id,omitempty"`
	OS          string `json:"os,omitempty"`
	Hardware    string `json:"hardware,omitempty"`
	Serial      string `json:"serial,omitempty"`
}

type DiscoveredPort struct {
	IfIndex     int    `json:"if_index"`
	IfDescr     string `json:"if_descr"`
	IfName      string `json:"if_name"`
	IfAlias     string `json:"if_alias,omitempty"`
	IfType      string `json:"if_type,omitempty"`
	IfSpeed     uint64 `json:"if_speed"`
	IfMtu       int    `json:"if_mtu"`
	AdminStatus int    `json:"admin_status"`
	OperStatus  int    `json:"oper_status"`
	PhysAddress string `json:"phys_address,omitempty"`
}

type DiscoveredProcessor struct {
	Type      string `json:"type"`
	Index     string `json:"index"`
	OID       string `json:"oid"`
	Descr     string `json:"descr"`
	Usage     int    `json:"usage"`
	Precision int    `json:"precision"`
}

type DiscoveredMempool struct {
	Type      string `json:"type"`
	Class     string `json:"class"`
	Index     string `json:"index"`
	Descr     string `json:"descr"`
	Precision int    `json:"precision"`
	Total     uint64 `json:"total"`
	Used      uint64 `json:"used"`
	Free      uint64 `json:"free"`
}

type DiscoveredSensor struct {
	Class      string  `json:"class"`
	Type       string  `json:"type"`
	Index      string  `json:"index"`
	OID        string  `json:"oid"`
	Descr      string  `json:"descr"`
	Value      float64 `json:"value"`
	Divisor    float64 `json:"divisor"`
	Multiplier float64 `json:"multiplier"`
}

type DiscoveredBGPPeer struct {
	PeerIP              string `json:"peer_ip"`
	Identifier          string `json:"identifier"`
	LocalAddr           string `json:"local_addr,omitempty"`
	RemoteAS            int64  `json:"remote_as"`
	State               string `json:"state"`
	AdminStatus         string `json:"admin_status"`
	InUpdates           uint64 `json:"in_updates"`
	OutUpdates          uint64 `json:"out_updates"`
	InTotalMessages     uint64 `json:"in_total_messages"`
	OutTotalMessages    uint64 `json:"out_total_messages"`
	EstablishedTime     uint64 `json:"established_time"`
	InUpdateElapsedTime uint64 `json:"in_update_elapsed_time"`
}

type DiscoveredNeighbor struct {
	Protocol       string `json:"protocol"`
	LocalIfIndex   int    `json:"local_if_index"`
	RemoteHostname string `json:"remote_hostname"`
	RemotePort     string `json:"remote_port"`
	RemotePlatform string `json:"remote_platform,omitempty"`
	RemoteVersion  string `json:"remote_version,omitempty"`
}

type DiscoveryResult struct {
	JobID       int64                  `json:"job_id"`
	Status      string                 `json:"status"`
	Error       string                 `json:"error,omitempty"`
	System      DiscoveredSystem       `json:"system"`
	Ports       []DiscoveredPort       `json:"ports"`
	Processors  []DiscoveredProcessor  `json:"processors"`
	Mempools    []DiscoveredMempool    `json:"mempools"`
	Sensors     []DiscoveredSensor     `json:"sensors"`
	BGPPeers    []DiscoveredBGPPeer    `json:"bgp_peers,omitempty"`
	Neighbors   []DiscoveredNeighbor   `json:"neighbors,omitempty"`
	WalkResults map[string][]WalkEntry `json:"walk_results,omitempty"`
}

// Executor performs bounded local SNMPv2c/v3 discovery walks on branch devices behind NAT.
type Executor struct {
	DefaultTimeout time.Duration
}

func NewExecutor(timeout time.Duration) *Executor {
	if timeout <= 0 {
		timeout = 5 * time.Second
	}
	return &Executor{DefaultTimeout: timeout}
}

func (e *Executor) Execute(ctx context.Context, job DiscoveryJob) DiscoveryResult {
	res := DiscoveryResult{
		JobID:      job.JobID,
		Status:     "ok",
		Ports:      []DiscoveredPort{},
		Processors: []DiscoveredProcessor{},
		Mempools:   []DiscoveredMempool{},
		Sensors:    []DiscoveredSensor{},
	}

	timeout := e.DefaultTimeout
	if job.TimeoutSec > 0 && job.TimeoutSec <= 10 {
		timeout = time.Duration(job.TimeoutSec) * time.Second
	}
	maxIf := job.MaxInterfaces
	if maxIf <= 0 || maxIf > 512 {
		maxIf = 256
	}

	dev := poller.DeviceTarget{
		TargetIP:    job.TargetIP,
		SNMPPort:    job.SNMPPort,
		SNMPVersion: job.SNMPVersion,
		Credentials: job.Credentials,
	}

	// Fast-fail SNMP reachability probe (2s timeout, 1 retry => <= 4s) so ACL-blocked
	// or unreachable targets fail quickly instead of burning 20s per discovery job.
	probeClient := poller.BuildSNMPProbeClient(dev, 2*time.Second)
	probeClient.Context = ctx
	if err := probeClient.Connect(); err != nil {
		res.Status = "failed"
		res.Error = fmt.Sprintf("snmp connect failed: %v", err)
		return res
	}
	sysPkt, err := probeClient.Get([]string{oidSysDescr, oidSysObjectID, oidSysName})
	_ = probeClient.Conn.Close()
	if err != nil || sysPkt == nil {
		res.Status = "failed"
		res.Error = fmt.Sprintf("snmp system probe failed: %v", err)
		return res
	}

	client := poller.BuildSNMPClient(dev, timeout)
	client.Context = ctx

	if err := client.Connect(); err != nil {
		res.Status = "failed"
		res.Error = fmt.Sprintf("snmp connect failed: %v", err)
		return res
	}
	defer client.Conn.Close()

	for _, v := range sysPkt.Variables {
		switch normalizeOID(v.Name) {
		case oidSysDescr:
			res.System.SysDescr = pduString(v)
			res.System.OS = poller.DetectOSFromDescr(res.System.SysDescr)
		case oidSysObjectID:
			res.System.SysObjectID = pduString(v)
		case oidSysName:
			res.System.SysName = pduString(v)
		}
	}

	// Best-effort hardware & serial probe
	if invPkt, invErr := client.Get([]string{oidEntPhysicalModel, oidEntPhysicalSerial, oidMikrotikSerial}); invErr == nil && invPkt != nil {
		for _, v := range invPkt.Variables {
			if v.Type == gosnmp.NoSuchObject || v.Type == gosnmp.NoSuchInstance {
				continue
			}
			val := pduString(v)
			if val == "" {
				continue
			}
			switch normalizeOID(v.Name) {
			case oidEntPhysicalModel:
				res.System.Hardware = val
			case oidEntPhysicalSerial, oidMikrotikSerial:
				if res.System.Serial == "" {
					res.System.Serial = val
				}
			}
		}
	}

	// 2. IF-MIB Ports
	res.Ports = discoverPorts(client, maxIf)

	// 3. HOST-RESOURCES Processors (CPU)
	res.Processors = discoverProcessors(client)

	// 4. HOST-RESOURCES Mempools (RAM)
	res.Mempools = discoverMempools(client)

	// 5. Health Sensors (MikroTik & LM-SENSORS)
	res.Sensors = discoverSensors(client)

	// 6. Central-Compiled Native LibreNMS YAML Generic OID Walk Plan (500+ vendors)
	if len(job.WalkPlan) > 0 {
		res.WalkResults = executeGenericWalkPlan(client, job.WalkPlan)
	}

	// 7. Standard BGP4-MIB Peers (RFC 4273)
	if job.DiscoverBGP {
		res.BGPPeers = discoverBGPPeers(client)
	}

	// 8. LLDP / CDP Neighbors
	if job.DiscoverNeighbors {
		res.Neighbors = discoverNeighbors(client)
	}

	return res
}

func discoverPorts(client *gosnmp.GoSNMP, maxIf int) []DiscoveredPort {
	byIdx := make(map[int]*DiscoveredPort)
	ensure := func(idx int) *DiscoveredPort {
		if idx <= 0 {
			return nil
		}
		if p, ok := byIdx[idx]; ok {
			return p
		}
		if len(byIdx) >= maxIf {
			return nil
		}
		p := &DiscoveredPort{IfIndex: idx, IfMtu: 1500, AdminStatus: 1, OperStatus: 1}
		byIdx[idx] = p
		return p
	}

	walkColumn := func(baseOID string, apply func(p *DiscoveredPort, pdu gosnmp.SnmpPDU)) {
		_ = client.BulkWalk(baseOID, func(pdu gosnmp.SnmpPDU) error {
			idx, ok := suffixInt(pdu.Name, baseOID)
			if !ok {
				return nil
			}
			p := ensure(idx)
			if p != nil {
				apply(p, pdu)
			}
			return nil
		})
	}

	walkColumn(oidIfDescr, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.IfDescr = pduString(pdu) })
	walkColumn(oidIfName, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.IfName = pduString(pdu) })
	walkColumn(oidIfAlias, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.IfAlias = pduString(pdu) })
	walkColumn(oidIfType, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.IfType = ifTypeName(int(pduUint64(pdu))) })
	walkColumn(oidIfMtu, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.IfMtu = int(pduUint64(pdu)) })
	walkColumn(oidIfSpeed, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) {
		if p.IfSpeed == 0 {
			p.IfSpeed = pduUint64(pdu)
		}
	})
	walkColumn(oidIfHighSpeed, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) {
		hs := pduUint64(pdu)
		if hs > 0 {
			p.IfSpeed = hs * 1_000_000
		}
	})
	walkColumn(oidIfAdminStatus, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.AdminStatus = int(pduUint64(pdu)) })
	walkColumn(oidIfOperStatus, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.OperStatus = int(pduUint64(pdu)) })
	walkColumn(oidIfPhysAddress, func(p *DiscoveredPort, pdu gosnmp.SnmpPDU) { p.PhysAddress = formatMAC(pdu) })

	indices := make([]int, 0, len(byIdx))
	for idx := range byIdx {
		indices = append(indices, idx)
	}
	sort.Ints(indices)

	out := make([]DiscoveredPort, 0, len(indices))
	for _, idx := range indices {
		p := byIdx[idx]
		if p.IfDescr == "" && p.IfName == "" {
			continue
		}
		if p.IfName == "" {
			p.IfName = p.IfDescr
		}
		if p.IfDescr == "" {
			p.IfDescr = p.IfName
		}
		out = append(out, *p)
	}
	return out
}

func discoverProcessors(client *gosnmp.GoSNMP) []DiscoveredProcessor {
	out := make([]DiscoveredProcessor, 0)
	_ = client.BulkWalk(oidHrProcessorLoad, func(pdu gosnmp.SnmpPDU) error {
		suffix, ok := suffixString(pdu.Name, oidHrProcessorLoad)
		if !ok {
			return nil
		}
		out = append(out, DiscoveredProcessor{
			Type:      "hr",
			Index:     suffix,
			OID:       oidHrProcessorLoad + "." + suffix,
			Descr:     "CPU " + suffix,
			Usage:     int(pduUint64(pdu)),
			Precision: 1,
		})
		return nil
	})
	return out
}

func discoverMempools(client *gosnmp.GoSNMP) []DiscoveredMempool {
	type storageRow struct {
		storageType string
		descr       string
		allocUnit   uint64
		size        uint64
		used        uint64
	}
	rows := make(map[string]*storageRow)
	ensure := func(idx string) *storageRow {
		if r, ok := rows[idx]; ok {
			return r
		}
		r := &storageRow{allocUnit: 1}
		rows[idx] = r
		return r
	}

	_ = client.BulkWalk(oidHrStorageType, func(pdu gosnmp.SnmpPDU) error {
		if idx, ok := suffixString(pdu.Name, oidHrStorageType); ok {
			ensure(idx).storageType = normalizeOID(pduString(pdu))
		}
		return nil
	})
	_ = client.BulkWalk(oidHrStorageDescr, func(pdu gosnmp.SnmpPDU) error {
		if idx, ok := suffixString(pdu.Name, oidHrStorageDescr); ok {
			ensure(idx).descr = pduString(pdu)
		}
		return nil
	})
	_ = client.BulkWalk(oidHrStorageAllocUnit, func(pdu gosnmp.SnmpPDU) error {
		if idx, ok := suffixString(pdu.Name, oidHrStorageAllocUnit); ok {
			if u := pduUint64(pdu); u > 0 {
				ensure(idx).allocUnit = u
			}
		}
		return nil
	})
	_ = client.BulkWalk(oidHrStorageSize, func(pdu gosnmp.SnmpPDU) error {
		if idx, ok := suffixString(pdu.Name, oidHrStorageSize); ok {
			ensure(idx).size = pduUint64(pdu)
		}
		return nil
	})
	_ = client.BulkWalk(oidHrStorageUsed, func(pdu gosnmp.SnmpPDU) error {
		if idx, ok := suffixString(pdu.Name, oidHrStorageUsed); ok {
			ensure(idx).used = pduUint64(pdu)
		}
		return nil
	})

	keys := make([]string, 0, len(rows))
	for k := range rows {
		keys = append(keys, k)
	}
	sort.Strings(keys)

	out := make([]DiscoveredMempool, 0)
	for _, idx := range keys {
		r := rows[idx]
		lowerDescr := strings.ToLower(r.descr)
		isRAM := r.storageType == oidHrStorageRAM ||
			strings.Contains(lowerDescr, "physical memory") ||
			strings.Contains(lowerDescr, "main memory") ||
			strings.Contains(lowerDescr, "real memory")
		if !isRAM || r.size == 0 {
			continue
		}
		total := r.size * r.allocUnit
		used := r.used * r.allocUnit
		var free uint64
		if total > used {
			free = total - used
		}
		descr := r.descr
		if descr == "" {
			descr = "Physical memory"
		}
		out = append(out, DiscoveredMempool{
			Type:      "hrstorage",
			Class:     "system",
			Index:     idx,
			Descr:     descr,
			Precision: int(r.allocUnit),
			Total:     total,
			Used:      used,
			Free:      free,
		})
	}
	return out
}

func discoverSensors(client *gosnmp.GoSNMP) []DiscoveredSensor {
	out := make([]DiscoveredSensor, 0)

	// 1. MikroTik health scalars (signed Int64 so negative outdoor temperatures are preserved)
	if pkt, err := client.Get([]string{oidMikrotikTemp, oidMikrotikVoltage}); err == nil && pkt != nil {
		for _, v := range pkt.Variables {
			if v.Type == gosnmp.NoSuchObject || v.Type == gosnmp.NoSuchInstance || v.Type == gosnmp.Null || v.Type == gosnmp.EndOfMibView {
				continue
			}
			val := float64(pduInt64(v))
			switch normalizeOID(v.Name) {
			case oidMikrotikTemp:
				if val == 0 || val < -1000 {
					continue
				}
				out = append(out, DiscoveredSensor{
					Class:      "temperature",
					Type:       "routeros",
					Index:      "1",
					OID:        oidMikrotikTemp,
					Descr:      "System Temperature",
					Value:      val / 10.0,
					Divisor:    10,
					Multiplier: 1,
				})
			case oidMikrotikVoltage:
				if val <= 0 {
					continue
				}
				out = append(out, DiscoveredSensor{
					Class:      "voltage",
					Type:       "routeros",
					Index:      "1",
					OID:        oidMikrotikVoltage,
					Descr:      "Input Voltage",
					Value:      val / 10.0,
					Divisor:    10,
					Multiplier: 1,
				})
			}
		}
	}

	// 2. LM-SENSORS temperature table (Linux / net-snmp)
	lmNames := make(map[string]string)
	_ = client.BulkWalk(oidLmTempDevice, func(pdu gosnmp.SnmpPDU) error {
		if idx, ok := suffixString(pdu.Name, oidLmTempDevice); ok {
			lmNames[idx] = pduString(pdu)
		}
		return nil
	})
	_ = client.BulkWalk(oidLmTempValue, func(pdu gosnmp.SnmpPDU) error {
		idx, ok := suffixString(pdu.Name, oidLmTempValue)
		if !ok {
			return nil
		}
		rawVal := float64(pduInt64(pdu))
		if rawVal == 0 || rawVal < -100000 {
			return nil
		}
		descr := lmNames[idx]
		if descr == "" {
			descr = "Temperature " + idx
		}
		out = append(out, DiscoveredSensor{
			Class:      "temperature",
			Type:       "lmsensors",
			Index:      idx,
			OID:        oidLmTempValue + "." + idx,
			Descr:      descr,
			Value:      rawVal / 1000.0,
			Divisor:    1000,
			Multiplier: 1,
		})
		return nil
	})

	return out
}

func normalizeOID(oid string) string {
	oid = strings.TrimSpace(oid)
	if oid != "" && !strings.HasPrefix(oid, ".") {
		return "." + oid
	}
	return oid
}

func suffixString(fullOID, baseOID string) (string, bool) {
	nFull := normalizeOID(fullOID)
	nBase := normalizeOID(baseOID) + "."
	if !strings.HasPrefix(nFull, nBase) {
		return "", false
	}
	s := strings.TrimPrefix(nFull, nBase)
	if s == "" {
		return "", false
	}
	return s, true
}

func suffixInt(fullOID, baseOID string) (int, bool) {
	s, ok := suffixString(fullOID, baseOID)
	if !ok {
		return 0, false
	}
	v, err := strconv.Atoi(s)
	if err != nil {
		return 0, false
	}
	return v, true
}

func pduString(pdu gosnmp.SnmpPDU) string {
	switch v := pdu.Value.(type) {
	case string:
		return strings.TrimSpace(v)
	case []byte:
		return strings.TrimSpace(string(v))
	default:
		if v == nil {
			return ""
		}
		return strings.TrimSpace(fmt.Sprintf("%v", v))
	}
}

func pduUint64(pdu gosnmp.SnmpPDU) uint64 {
	if pdu.Value == nil {
		return 0
	}
	return gosnmp.ToBigInt(pdu.Value).Uint64()
}

func pduInt64(pdu gosnmp.SnmpPDU) int64 {
	if pdu.Value == nil {
		return 0
	}
	return gosnmp.ToBigInt(pdu.Value).Int64()
}

func formatMAC(pdu gosnmp.SnmpPDU) string {
	raw, ok := pdu.Value.([]byte)
	if !ok || len(raw) == 0 {
		return ""
	}
	if len(raw) == 6 {
		return net.HardwareAddr(raw).String()
	}
	return ""
}

func ifTypeName(ifType int) string {
	switch ifType {
	case 6:
		return "ethernetCsmacd"
	case 24:
		return "softwareLoopback"
	case 53:
		return "propVirtual"
	case 131:
		return "tunnel"
	case 135:
		return "l2vlan"
	case 161:
		return "ieee8023adLag"
	default:
		if ifType <= 0 {
			return "other"
		}
		return fmt.Sprintf("type-%d", ifType)
	}
}

func executeGenericWalkPlan(client *gosnmp.GoSNMP, plan []WalkPlanItem) map[string][]WalkEntry {
	results := make(map[string][]WalkEntry)
	seen := make(map[string]bool)

	for i, item := range plan {
		if i >= 64 {
			break
		}
		base := normalizeOID(item.OID)
		if base == "" || seen[base] {
			continue
		}
		seen[base] = true

		maxRows := item.MaxRows
		if maxRows <= 0 || maxRows > 512 {
			maxRows = 256
		}

		var entries []WalkEntry
		prefix := base + "."
		count := 0
		_ = client.BulkWalk(base, func(pdu gosnmp.SnmpPDU) error {
			if count >= maxRows {
				return fmt.Errorf("row cap reached")
			}
			full := normalizeOID(pdu.Name)
			if full != base && !strings.HasPrefix(full, prefix) {
				return nil
			}
			idx := "0"
			if strings.HasPrefix(full, prefix) {
				idx = strings.TrimPrefix(full, prefix)
			}
			entries = append(entries, WalkEntry{
				OID:   full,
				Index: idx,
				Value: pduWalkValue(pdu),
			})
			count++
			return nil
		})

		// Fallback to direct SNMP GET when BulkWalk returns empty (captures scalar `.0` OIDs from YAML)
		if len(entries) == 0 {
			getOIDs := []string{base}
			if !strings.HasSuffix(base, ".0") {
				getOIDs = append(getOIDs, base+".0")
			}
			if pkt, gErr := client.Get(getOIDs); gErr == nil && pkt != nil {
				for _, pdu := range pkt.Variables {
					if pdu.Value == nil || pdu.Type == gosnmp.NoSuchObject || pdu.Type == gosnmp.NoSuchInstance || pdu.Type == gosnmp.Null || pdu.Type == gosnmp.EndOfMibView {
						continue
					}
					full := normalizeOID(pdu.Name)
					idx := "0"
					if strings.HasPrefix(full, prefix) {
						idx = strings.TrimPrefix(full, prefix)
					}
					entries = append(entries, WalkEntry{
						OID:   full,
						Index: idx,
						Value: pduWalkValue(pdu),
					})
					break
				}
			}
		}

		if len(entries) > 0 {
			results[base] = entries
		}
	}

	return results
}

func pduWalkValue(pdu gosnmp.SnmpPDU) any {
	switch pdu.Type {
	case gosnmp.Integer, gosnmp.Counter32, gosnmp.Gauge32, gosnmp.TimeTicks, gosnmp.Counter64, gosnmp.Uinteger32:
		return gosnmp.ToBigInt(pdu.Value).Int64()
	default:
		return pduString(pdu)
	}
}

func discoverBGPPeers(client *gosnmp.GoSNMP) []DiscoveredBGPPeer {
	peers := make(map[string]*DiscoveredBGPPeer)
	ensure := func(peerIP string) *DiscoveredBGPPeer {
		if peerIP == "" {
			return nil
		}
		p, ok := peers[peerIP]
		if !ok {
			if len(peers) >= 256 {
				return nil
			}
			p = &DiscoveredBGPPeer{PeerIP: peerIP, Identifier: peerIP}
			peers[peerIP] = p
		}
		return p
	}

	walkPeer := func(base string, fn func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU)) {
		prefix := base + "."
		_ = client.BulkWalk(base, func(pdu gosnmp.SnmpPDU) error {
			oid := normalizeOID(pdu.Name)
			if !strings.HasPrefix(oid, prefix) {
				return nil
			}
			peerIP := strings.TrimPrefix(oid, prefix)
			if p := ensure(peerIP); p != nil {
				fn(p, pdu)
			}
			return nil
		})
	}

	walkPeer(oidBgpPeerIdentifier, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		if s := pduString(pdu); s != "" {
			p.Identifier = s
		}
	})
	walkPeer(oidBgpPeerState, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.State = BGPStateName(int(pduUint64(pdu)))
	})
	walkPeer(oidBgpPeerAdminStatus, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.AdminStatus = BGPAdminStatusName(int(pduUint64(pdu)))
	})
	walkPeer(oidBgpPeerLocalAddr, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.LocalAddr = pduString(pdu)
	})
	walkPeer(oidBgpPeerRemoteAddr, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		if s := pduString(pdu); s != "" {
			p.PeerIP = s
		}
	})
	walkPeer(oidBgpPeerRemoteAs, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.RemoteAS = gosnmp.ToBigInt(pdu.Value).Int64()
	})
	walkPeer(oidBgpPeerInUpdates, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.InUpdates = pduUint64(pdu)
	})
	walkPeer(oidBgpPeerOutUpdates, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.OutUpdates = pduUint64(pdu)
	})
	walkPeer(oidBgpPeerInTotalMessages, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.InTotalMessages = pduUint64(pdu)
	})
	walkPeer(oidBgpPeerOutTotalMessages, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.OutTotalMessages = pduUint64(pdu)
	})
	walkPeer(oidBgpPeerFsmEstablishedTime, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.EstablishedTime = pduUint64(pdu)
	})
	walkPeer(oidBgpPeerInUpdateElapsed, func(p *DiscoveredBGPPeer, pdu gosnmp.SnmpPDU) {
		p.InUpdateElapsedTime = pduUint64(pdu)
	})

	out := make([]DiscoveredBGPPeer, 0, len(peers))
	for _, p := range peers {
		out = append(out, *p)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].PeerIP < out[j].PeerIP })
	return out
}

func BGPStateName(code int) string {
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

func BGPAdminStatusName(code int) string {
	if code == 2 {
		return "start"
	}
	return "stop"
}

func discoverNeighbors(client *gosnmp.GoSNMP) []DiscoveredNeighbor {
	// 1. LLDP-MIB: index format = <timeMark>.<localPortNum>.<remIndex>
	lldp := make(map[string]*DiscoveredNeighbor)
	ensureLldp := func(suffix string) *DiscoveredNeighbor {
		parts := strings.Split(suffix, ".")
		if len(parts) < 3 {
			return nil
		}
		localIf, _ := strconv.Atoi(parts[1])
		n, ok := lldp[suffix]
		if !ok {
			if len(lldp) >= 256 {
				return nil
			}
			n = &DiscoveredNeighbor{Protocol: "lldp", LocalIfIndex: localIf}
			lldp[suffix] = n
		}
		return n
	}

	walkLldp := func(base string, fn func(n *DiscoveredNeighbor, val string)) {
		prefix := base + "."
		_ = client.BulkWalk(base, func(pdu gosnmp.SnmpPDU) error {
			oid := normalizeOID(pdu.Name)
			if !strings.HasPrefix(oid, prefix) {
				return nil
			}
			if n := ensureLldp(strings.TrimPrefix(oid, prefix)); n != nil {
				fn(n, pduString(pdu))
			}
			return nil
		})
	}

	walkLldp(oidLldpRemSysName, func(n *DiscoveredNeighbor, val string) { n.RemoteHostname = val })
	walkLldp(oidLldpRemPortID, func(n *DiscoveredNeighbor, val string) { n.RemotePort = val })
	walkLldp(oidLldpRemSysDesc, func(n *DiscoveredNeighbor, val string) { n.RemotePlatform = val })

	// 2. CISCO-CDP-MIB: index format = <ifIndex>.<deviceIndex>
	cdp := make(map[string]*DiscoveredNeighbor)
	ensureCdp := func(suffix string) *DiscoveredNeighbor {
		parts := strings.Split(suffix, ".")
		if len(parts) < 2 {
			return nil
		}
		localIf, _ := strconv.Atoi(parts[0])
		n, ok := cdp[suffix]
		if !ok {
			if len(cdp) >= 256 {
				return nil
			}
			n = &DiscoveredNeighbor{Protocol: "cdp", LocalIfIndex: localIf}
			cdp[suffix] = n
		}
		return n
	}

	walkCdp := func(base string, fn func(n *DiscoveredNeighbor, val string)) {
		prefix := base + "."
		_ = client.BulkWalk(base, func(pdu gosnmp.SnmpPDU) error {
			oid := normalizeOID(pdu.Name)
			if !strings.HasPrefix(oid, prefix) {
				return nil
			}
			if n := ensureCdp(strings.TrimPrefix(oid, prefix)); n != nil {
				fn(n, pduString(pdu))
			}
			return nil
		})
	}

	walkCdp(oidCdpCacheDevID, func(n *DiscoveredNeighbor, val string) { n.RemoteHostname = val })
	walkCdp(oidCdpCacheDevPort, func(n *DiscoveredNeighbor, val string) { n.RemotePort = val })
	walkCdp(oidCdpCachePlatf, func(n *DiscoveredNeighbor, val string) { n.RemotePlatform = val })
	walkCdp(oidCdpCacheVersion, func(n *DiscoveredNeighbor, val string) { n.RemoteVersion = val })

	out := make([]DiscoveredNeighbor, 0, len(lldp)+len(cdp))
	for _, n := range lldp {
		if n.RemoteHostname != "" && n.RemotePort != "" {
			out = append(out, *n)
		}
	}
	for _, n := range cdp {
		if n.RemoteHostname != "" && n.RemotePort != "" {
			out = append(out, *n)
		}
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].Protocol != out[j].Protocol {
			return out[i].Protocol < out[j].Protocol
		}
		return out[i].RemoteHostname < out[j].RemoteHostname
	})
	return out
}
