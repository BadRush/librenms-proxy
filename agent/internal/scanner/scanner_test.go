package scanner

import (
	"context"
	"testing"
	"time"
)

func TestValidateRFC1918CIDRBlocksNonPrivateAndOversizedSubnets(t *testing.T) {
	invalid := []string{
		"8.8.8.0/24",
		"169.254.169.0/24",
		"127.0.0.0/24",
		"10.0.0.0/16",
		"192.168.0.0/23",
		"172.32.0.0/24",
		"not-a-cidr",
	}
	for _, cidr := range invalid {
		if _, err := ValidateRFC1918CIDR(cidr); err == nil {
			t.Fatalf("expected ValidateRFC1918CIDR(%q) to fail", cidr)
		}
	}

	hosts24, err := ValidateRFC1918CIDR("192.168.10.0/24")
	if err != nil || len(hosts24) != 254 {
		t.Fatalf("expected 254 hosts for /24, got len=%d err=%v", len(hosts24), err)
	}

	hosts30, err := ValidateRFC1918CIDR("10.20.30.0/30")
	if err != nil || len(hosts30) != 2 || hosts30[0] != "10.20.30.1" || hosts30[1] != "10.20.30.2" {
		t.Fatalf("unexpected /30 hosts: %+v err=%v", hosts30, err)
	}
}

func TestScannerExecutesBoundedConcurrentProbes(t *testing.T) {
	s := NewScanner()
	s.probeFn = func(ctx context.Context, ip string, job ScanJob, timeout time.Duration) (Candidate, bool) {
		if ip == "10.20.30.2" || ip == "10.20.30.1" {
			return Candidate{IP: ip, SysName: "rtr-" + ip, OS: "routeros"}, true
		}
		return Candidate{}, false
	}

	res := s.Execute(context.Background(), ScanJob{
		ScanID:     7,
		CIDR:       "10.20.30.0/30",
		MaxWorkers: 4,
		TimeoutMs:  1000,
	})
	if res.Status != "ok" || len(res.Candidates) != 2 {
		t.Fatalf("expected 2 sorted candidates, got %+v", res)
	}
	if res.Candidates[0].IP != "10.20.30.1" || res.Candidates[1].IP != "10.20.30.2" {
		t.Fatalf("expected sorted candidates, got %+v", res.Candidates)
	}
}
