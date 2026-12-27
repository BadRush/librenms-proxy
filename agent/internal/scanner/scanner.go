package scanner

import (
	"context"
	"encoding/binary"
	"fmt"
	"net"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/poller"
)

const (
	oidSysDescr    = ".1.3.6.1.2.1.1.1.0"
	oidSysObjectID = ".1.3.6.1.2.1.1.2.0"
	oidSysName     = ".1.3.6.1.2.1.1.5.0"
)

type ScanJob struct {
	ScanID      int64            `json:"scan_id"`
	CIDR        string           `json:"cidr"`
	SNMPVersion string           `json:"snmp_version"`
	SNMPPort    uint16           `json:"snmp_port"`
	Credentials poller.SNMPCreds `json:"credentials"`
	MaxWorkers  int              `json:"max_workers"`
	TimeoutMs   int              `json:"timeout_ms"`
}

type Candidate struct {
	IP          string `json:"ip"`
	SysName     string `json:"sys_name,omitempty"`
	SysDescr    string `json:"sys_descr,omitempty"`
	SysObjectID string `json:"sys_object_id,omitempty"`
	OS          string `json:"os,omitempty"`
}

type ScanResult struct {
	ScanID     int64       `json:"scan_id"`
	Status     string      `json:"status"`
	Error      string      `json:"error,omitempty"`
	Candidates []Candidate `json:"candidates"`
}

type Scanner struct {
	probeFn func(ctx context.Context, ip string, job ScanJob, timeout time.Duration) (Candidate, bool)
}

func NewScanner() *Scanner {
	s := &Scanner{}
	s.probeFn = s.probeSNMPHost
	return s
}

// ValidateRFC1918CIDR enforces strict RFC1918 private-space scoping and max /24 (254 hosts).
func ValidateRFC1918CIDR(rawCIDR string) ([]string, error) {
	ip, ipNet, err := net.ParseCIDR(strings.TrimSpace(rawCIDR))
	if err != nil {
		return nil, fmt.Errorf("invalid CIDR %q: %w", rawCIDR, err)
	}
	v4 := ip.To4()
	if v4 == nil {
		return nil, fmt.Errorf("only IPv4 RFC1918 CIDRs are allowed")
	}
	ones, bits := ipNet.Mask.Size()
	if bits != 32 || ones < 24 || ones > 32 {
		return nil, fmt.Errorf("CIDR prefix /%d out of allowed bounds (/24../32)", ones)
	}

	netIP := ipNet.IP.To4()
	start := binary.BigEndian.Uint32(netIP)
	mask := binary.BigEndian.Uint32(ipNet.Mask)
	end := start | ^mask

	if !isRFC1918Uint32(start) || !isRFC1918Uint32(end) {
		return nil, fmt.Errorf("CIDR %q is outside RFC1918 private address space", rawCIDR)
	}

	var hosts []string
	if ones >= 31 {
		for cur := start; cur <= end; cur++ {
			hosts = append(hosts, uint32ToIPv4(cur))
			if cur == ^uint32(0) {
				break
			}
		}
		return hosts, nil
	}

	for cur := start + 1; cur < end; cur++ {
		hosts = append(hosts, uint32ToIPv4(cur))
	}
	return hosts, nil
}

func isRFC1918Uint32(ip uint32) bool {
	if ip >= 0x0A000000 && ip <= 0x0AFFFFFF {
		return true
	}
	if ip >= 0xAC100000 && ip <= 0xAC1FFFFF {
		return true
	}
	if ip >= 0xC0A80000 && ip <= 0xC0A8FFFF {
		return true
	}
	return false
}

func uint32ToIPv4(v uint32) string {
	var b [4]byte
	binary.BigEndian.PutUint32(b[:], v)
	return net.IP(b[:]).String()
}

func (s *Scanner) Execute(ctx context.Context, job ScanJob) ScanResult {
	res := ScanResult{
		ScanID:     job.ScanID,
		Status:     "ok",
		Candidates: []Candidate{},
	}

	hosts, err := ValidateRFC1918CIDR(job.CIDR)
	if err != nil {
		res.Status = "failed"
		res.Error = err.Error()
		return res
	}

	workers := job.MaxWorkers
	if workers <= 0 || workers > 16 {
		workers = 16
	}
	if workers > len(hosts) {
		workers = len(hosts)
	}

	timeoutMs := job.TimeoutMs
	if timeoutMs < 500 || timeoutMs > 5000 {
		timeoutMs = 1500
	}
	timeout := time.Duration(timeoutMs) * time.Millisecond

	ch := make(chan string, len(hosts))
	for _, h := range hosts {
		ch <- h
	}
	close(ch)

	var mu sync.Mutex
	var wg sync.WaitGroup
	for i := 0; i < workers; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for ip := range ch {
				if ctx.Err() != nil {
					return
				}
				if cand, ok := s.probeFn(ctx, ip, job, timeout); ok {
					mu.Lock()
					res.Candidates = append(res.Candidates, cand)
					mu.Unlock()
				}
			}
		}()
	}
	wg.Wait()

	sort.Slice(res.Candidates, func(i, j int) bool {
		return res.Candidates[i].IP < res.Candidates[j].IP
	})
	return res
}

func (s *Scanner) probeSNMPHost(ctx context.Context, ip string, job ScanJob, timeout time.Duration) (Candidate, bool) {
	dev := poller.DeviceTarget{
		TargetIP:    ip,
		SNMPPort:    job.SNMPPort,
		SNMPVersion: job.SNMPVersion,
		Credentials: job.Credentials,
	}
	client := poller.BuildSNMPClient(dev, timeout)
	client.Retries = 0
	client.Context = ctx

	if err := client.Connect(); err != nil {
		return Candidate{}, false
	}
	defer client.Conn.Close()

	pkt, err := client.Get([]string{oidSysDescr, oidSysObjectID, oidSysName})
	if err != nil || pkt == nil || len(pkt.Variables) == 0 {
		return Candidate{}, false
	}

	cand := Candidate{IP: ip}
	for _, v := range pkt.Variables {
		oid := v.Name
		if !strings.HasPrefix(oid, ".") {
			oid = "." + oid
		}
		var val string
		switch raw := v.Value.(type) {
		case string:
			val = strings.TrimSpace(raw)
		case []byte:
			val = strings.TrimSpace(string(raw))
		default:
			if raw != nil {
				val = strings.TrimSpace(fmt.Sprintf("%v", raw))
			}
		}
		switch oid {
		case oidSysDescr:
			cand.SysDescr = val
			cand.OS = poller.DetectOSFromDescr(val)
		case oidSysObjectID:
			cand.SysObjectID = val
		case oidSysName:
			cand.SysName = val
		}
	}

	if cand.SysDescr == "" && cand.SysObjectID == "" && cand.SysName == "" {
		return Candidate{}, false
	}
	return cand, true
}
