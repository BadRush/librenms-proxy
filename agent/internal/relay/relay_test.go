package relay

import (
	"testing"

	"github.com/gosnmp/gosnmp"
)

func TestHelpersOIDAndFormatters(t *testing.T) {
	idx, ok := suffixInt("1.3.6.1.2.1.2.2.1.2.14", oidIfDescr)
	if !ok || idx != 14 {
		t.Fatalf("expected ifIndex 14, got %d (ok=%v)", idx, ok)
	}

	mac := formatMAC(gosnmp.SnmpPDU{Value: []byte{0x48, 0x8f, 0x5a, 0x11, 0x22, 0x33}})
	if mac != "48:8f:5a:11:22:33" {
		t.Fatalf("expected formatted MAC 48:8f:5a:11:22:33, got %q", mac)
	}

	if got := ifTypeName(6); got != "ethernetCsmacd" {
		t.Fatalf("expected ethernetCsmacd, got %q", got)
	}
	if got := ifTypeName(161); got != "ieee8023adLag" {
		t.Fatalf("expected ieee8023adLag, got %q", got)
	}
	if got := BGPStateName(6); got != "established" {
		t.Fatalf("expected established, got %q", got)
	}
	if got := BGPStateName(3); got != "active" {
		t.Fatalf("expected active, got %q", got)
	}
	if got := BGPAdminStatusName(2); got != "start" {
		t.Fatalf("expected start, got %q", got)
	}
}
