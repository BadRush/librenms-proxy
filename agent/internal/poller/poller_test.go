package poller

import (
	"context"
	"errors"
	"net"
	"os/exec"
	"testing"
	"time"

	"github.com/gosnmp/gosnmp"
)

func TestParsePingOutput(t *testing.T) {
	tests := []struct {
		name       string
		output     string
		wantStatus int
		wantMin    float64
		wantAvg    float64
		wantMax    float64
		wantXmt    int
		wantRcv    int
		wantLoss   float64
	}{
		{
			name: "iputils-ping linux full success",
			output: `PING 192.168.1.1 (192.168.1.1) 56(84) bytes of data.
--- 192.168.1.1 ping statistics ---
2 packets transmitted, 2 received, 0% packet loss, time 1001ms
rtt min/avg/max/mdev = 1.120/2.345/3.570/1.225 ms`,
			wantStatus: 1,
			wantMin:    1.12,
			wantAvg:    2.345,
			wantMax:    3.57,
			wantXmt:    2,
			wantRcv:    2,
			wantLoss:   0,
		},
		{
			name: "busybox alpine 50 percent packet loss",
			output: `--- 10.10.1.1 ping statistics ---
2 packets transmitted, 1 packets received, 50% packet loss
round-trip min/avg/max = 4.100/4.100/4.100 ms`,
			wantStatus: 1,
			wantMin:    4.1,
			wantAvg:    4.1,
			wantMax:    4.1,
			wantXmt:    2,
			wantRcv:    1,
			wantLoss:   50,
		},
		{
			name: "total packet loss",
			output: `--- 10.10.1.99 ping statistics ---
2 packets transmitted, 0 received, 100% packet loss`,
			wantStatus: 0,
			wantMin:    0,
			wantAvg:    0,
			wantMax:    0,
			wantXmt:    2,
			wantRcv:    0,
			wantLoss:   100,
		},
	}

	for _, tc := range tests {
		t.Run(tc.name, func(t *testing.T) {
			got := parsePingOutput(tc.output, 2)
			if got.Status != tc.wantStatus {
				t.Fatalf("status: got %d want %d", got.Status, tc.wantStatus)
			}
			if got.RTTMinMs != tc.wantMin || got.RTTAvgMs != tc.wantAvg || got.RTTMaxMs != tc.wantMax {
				t.Fatalf("rtt: got %.3f/%.3f/%.3f want %.3f/%.3f/%.3f",
					got.RTTMinMs, got.RTTAvgMs, got.RTTMaxMs, tc.wantMin, tc.wantAvg, tc.wantMax)
			}
			if got.Xmt != tc.wantXmt || got.Rcv != tc.wantRcv || got.PacketLossPct != tc.wantLoss {
				t.Fatalf("loss: got xmt=%d rcv=%d loss=%.1f want xmt=%d rcv=%d loss=%.1f",
					got.Xmt, got.Rcv, got.PacketLossPct, tc.wantXmt, tc.wantRcv, tc.wantLoss)
			}
		})
	}
}

func TestDetectOSFromDescr(t *testing.T) {
	cases := map[string]string{
		"RouterOS CCR2116-12G-4S+":                  "routeros",
		"Cisco IOS Software, C2960X":                "ios",
		"Huawei Versatile Routing Platform S5735":   "vrp",
		"Juniper Networks, Inc. ex4300-48t JUNOS":   "junos",
		"Linux edge-node 6.8.0-generic":             "linux",
		"Some Custom Embedded Appliance":            "generic",
		"":                                          "",
	}

	for descr, want := range cases {
		if got := detectOSFromDescr(descr); got != want {
			t.Fatalf("detectOSFromDescr(%q) = %q, want %q", descr, got, want)
		}
	}
}

func TestBuildSNMPClientV2cAndV3(t *testing.T) {
	v3Dev := DeviceTarget{
		TargetIP:    "192.168.1.1",
		SNMPPort:    161,
		SNMPVersion: "v3",
		Credentials: SNMPCreds{
			Username:  "noc-v3",
			AuthLevel: "authPriv",
			AuthProto: "SHA256",
			AuthPass:  "auth-secret",
			PrivProto: "AES256",
			PrivPass:  "priv-secret",
		},
	}

	c3 := BuildSNMPClient(v3Dev, 2*time.Second)
	if c3.Version != gosnmp.Version3 || c3.MsgFlags != gosnmp.AuthPriv {
		t.Fatalf("expected SNMPv3 AuthPriv, got ver=%v flags=%v", c3.Version, c3.MsgFlags)
	}
	usm, ok := c3.SecurityParameters.(*gosnmp.UsmSecurityParameters)
	if !ok || usm.UserName != "noc-v3" || usm.AuthenticationProtocol != gosnmp.SHA256 || usm.PrivacyProtocol != gosnmp.AES256 {
		t.Fatalf("unexpected USM params: %+v", usm)
	}

	v2Dev := DeviceTarget{TargetIP: "10.0.0.1", SNMPVersion: "v2c", Credentials: SNMPCreds{Community: "ro-site"}}
	c2 := BuildSNMPClient(v2Dev, 0)
	if c2.Version != gosnmp.Version2c || c2.Community != "ro-site" || c2.Port != 161 {
		t.Fatalf("unexpected SNMPv2c client: ver=%v comm=%s port=%d", c2.Version, c2.Community, c2.Port)
	}
}

func TestConcurrentWorkerPoolAndStateTransitions(t *testing.T) {
	c := NewEdgeCollectorWithWorkers(2*time.Second, 4)

	reachableState := map[string]bool{
		"br-a-rtr01": true,
		"br-a-sw01":  false, // starts down
		"br-a-sw02":  true,
	}

	c.probeDeviceFn = func(_ context.Context, dev DeviceTarget, now int64) (DeviceSample, bool) {
		up := reachableState[dev.LogicalHostname]
		status := 0
		if up {
			status = 1
		}
		return DeviceSample{
			LogicalHostname: dev.LogicalHostname,
			Timestamp:       now,
			ICMP:            &ICMPSample{Status: status, RTTAvgMs: 2.5},
		}, up
	}

	manifest := Manifest{
		Tier: "micro",
		Devices: []DeviceTarget{
			{DeviceMapID: 1, LogicalHostname: "br-a-rtr01", TargetIP: "192.168.1.1", ICMPEnabled: true},
			{DeviceMapID: 2, LogicalHostname: "br-a-sw01", TargetIP: "192.168.1.2", ICMPEnabled: true},
			{DeviceMapID: 3, LogicalHostname: "br-a-sw02", TargetIP: "192.168.1.3", ICMPEnabled: true},
		},
	}

	// Cycle 1: sw01 down -> 1 device_down_offline event; deterministic sample order preserved
	p1, err := c.PollAll(context.Background(), manifest, 1000)
	if err != nil {
		t.Fatalf("poll 1: %v", err)
	}
	if len(p1.Samples) != 3 || p1.Samples[0].LogicalHostname != "br-a-rtr01" || p1.Samples[2].LogicalHostname != "br-a-sw02" {
		t.Fatalf("sample order not deterministic: %+v", p1.Samples)
	}
	if len(p1.Events) != 1 || p1.Events[0].EventType != "device_down_offline" {
		t.Fatalf("expected 1 device_down_offline, got %+v", p1.Events)
	}

	// Cycle 2: sw01 still down -> 0 duplicate events!
	p2, _ := c.PollAll(context.Background(), manifest, 1300)
	if len(p2.Events) != 0 {
		t.Fatalf("expected 0 duplicate down events, got %+v", p2.Events)
	}

	// Cycle 3: sw01 recovers -> 1 device_up_offline event!
	reachableState["br-a-sw01"] = true
	p3, _ := c.PollAll(context.Background(), manifest, 1600)
	if len(p3.Events) != 1 || p3.Events[0].EventType != "device_up_offline" {
		t.Fatalf("expected 1 device_up_offline on recovery, got %+v", p3.Events)
	}
}

func TestScaleSensorValue(t *testing.T) {
	if got := ScaleSensorValue(425, 1, 10); got != 42.5 {
		t.Fatalf("expected 42.5, got %v", got)
	}
	if got := ScaleSensorValue(10, 0, 0); got != 10 {
		t.Fatalf("expected zero divisor/multiplier fallback to 10, got %v", got)
	}
	if got := ScaleSensorValueWithFunc(500, 1, 1, "uw_to_dbm"); got != -3.01 {
		t.Fatalf("expected uw_to_dbm(500) = -3.01, got %v", got)
	}
	if got := ScaleSensorValueWithFunc(1, 1, 1, "mw_to_dbm"); got != 0 {
		t.Fatalf("expected mw_to_dbm(1) = 0, got %v", got)
	}
	if got := ScaleSensorValueWithFunc(0, 1, 1, "uw_to_dbm"); got != -40.0 {
		t.Fatalf("expected uw_to_dbm(0) = -40.0, got %v", got)
	}
}

func TestBGPStateTransitionsEmitOfflineEventsWithoutSpam(t *testing.T) {
	c := NewEdgeCollectorWithWorkers(1*time.Second, 2)
	dev := DeviceTarget{DeviceMapID: 42, LogicalHostname: "pop-sby-core01", TargetIP: "10.10.0.1"}

	// First seen established -> baseline, no event
	if evt := c.evaluateBGPTransition(dev, BGPPeerSample{PeerIP: "203.0.113.1", RemoteAS: 64512, State: "established"}, 1000); evt != nil {
		t.Fatalf("expected nil on baseline established, got %+v", evt)
	}
	// Transition established -> active -> critical bgp_peer_down_offline
	evtDown := c.evaluateBGPTransition(dev, BGPPeerSample{PeerIP: "203.0.113.1", RemoteAS: 64512, State: "active"}, 1300)
	if evtDown == nil || evtDown.EventType != "bgp_peer_down_offline" || evtDown.Severity != "critical" {
		t.Fatalf("expected bgp_peer_down_offline, got %+v", evtDown)
	}
	// Repeated down poll -> 0 duplicate events
	if evtDup := c.evaluateBGPTransition(dev, BGPPeerSample{PeerIP: "203.0.113.1", RemoteAS: 64512, State: "idle"}, 1600); evtDup != nil {
		t.Fatalf("expected 0 duplicate down events, got %+v", evtDup)
	}
	// Recovery idle -> established -> info bgp_peer_up_offline
	evtUp := c.evaluateBGPTransition(dev, BGPPeerSample{PeerIP: "203.0.113.1", RemoteAS: 64512, State: "established"}, 1900)
	if evtUp == nil || evtUp.EventType != "bgp_peer_up_offline" || evtUp.Severity != "info" {
		t.Fatalf("expected bgp_peer_up_offline, got %+v", evtUp)
	}
}

func TestIsLocalPingExecErrorDistinguishesPermissionFromNetworkTimeout(t *testing.T) {
	if !isLocalPingExecError("ping: socktype: SOCK_RAW\nping: socket: Operation not permitted\nping: => missing cap_net_raw+p capability or setuid?", errors.New("exit status 2")) {
		t.Fatalf("expected Operation not permitted / cap_net_raw output to be detected as local ping exec error")
	}
	if !isLocalPingExecError("", exec.ErrNotFound) {
		t.Fatalf("expected exec.ErrNotFound to be detected as local ping exec error")
	}
	if isLocalPingExecError("--- 198.51.100.10 ping statistics ---\n2 packets transmitted, 0 received, 100% packet loss", errors.New("exit status 1")) {
		t.Fatalf("normal 100%% packet loss timeout must NOT be classified as local ping exec error")
	}
	if isLocalPingExecError("", nil) {
		t.Fatalf("nil error must return false")
	}
}

func TestPollSingleDeviceFallsBackToSNMPOnlyOnLocalPingExecError(t *testing.T) {
	dev := DeviceTarget{
		DeviceMapID:     21,
		LogicalHostname: "br-test-rtr01",
		TargetIP:        "198.51.100.10",
		ICMPEnabled:     true,
	}

	// Case 1: Local ping permission error -> omits false ICMP down sample and falls back to SNMP
	c1 := NewEdgeCollectorWithWorkers(1*time.Second, 1)
	snmpCalled := false
	c1.icmpProbeFn = func(_ context.Context, _ string) (ICMPSample, error) {
		return ICMPSample{}, errors.New("ping: socket: Operation not permitted")
	}
	c1.snmpPollFn = func(_ DeviceTarget, sample *DeviceSample) {
		snmpCalled = true
		sample.System = &SystemSample{UptimeTicks: 123456}
		sample.Ports = []PortSample{{PortID: 2413, IfIndex: 1, InOctets: 100, OutOctets: 200}}
	}

	s1, up1 := c1.pollSingleDevice(context.Background(), dev, 1700000000)
	if !snmpCalled {
		t.Fatalf("expected SNMP polling fallback when local ping fails due to capability/permission")
	}
	if s1.ICMP != nil {
		t.Fatalf("expected sample.ICMP to be omitted on local ping exec error, got %+v", s1.ICMP)
	}
	if !up1 || len(s1.Ports) != 1 {
		t.Fatalf("expected reachable=true with SNMP ports populated, got up=%v ports=%d", up1, len(s1.Ports))
	}

	// Case 2: Normal network RTO (100% packet loss, no local exec error) -> skips SNMP and marks down
	c2 := NewEdgeCollectorWithWorkers(1*time.Second, 1)
	snmpCalledRTO := false
	c2.icmpProbeFn = func(_ context.Context, _ string) (ICMPSample, error) {
		return ICMPSample{Status: 0, Xmt: 2, Rcv: 0, PacketLossPct: 100}, nil
	}
	c2.snmpPollFn = func(_ DeviceTarget, _ *DeviceSample) {
		snmpCalledRTO = true
	}

	s2, up2 := c2.pollSingleDevice(context.Background(), dev, 1700000300)
	if snmpCalledRTO {
		t.Fatalf("expected SNMP polling to be skipped when host is genuinely RTO over network")
	}
	if up2 || s2.ICMP == nil || s2.ICMP.Status != 0 {
		t.Fatalf("expected reachable=false with ICMP status=0 on network RTO, got up=%v icmp=%+v", up2, s2.ICMP)
	}
}

func TestParseSNMPFloatAndSNMPOnlyDownDetection(t *testing.T) {
	// Valid integer & OctetString float sensors
	if v, ok := ParseSNMPFloat(gosnmp.SnmpPDU{Type: gosnmp.Integer, Value: -55}); !ok || v != -55 {
		t.Fatalf("expected -55, got v=%v ok=%v", v, ok)
	}
	if v, ok := ParseSNMPFloat(gosnmp.SnmpPDU{Type: gosnmp.OctetString, Value: []byte(" -18.42 ")}); !ok || v != -18.42 {
		t.Fatalf("expected -18.42, got v=%v ok=%v", v, ok)
	}
	if v, ok := ParseSNMPFloat(gosnmp.SnmpPDU{Type: gosnmp.OctetString, Value: []byte("42.5 C")}); !ok || v != 42.5 {
		t.Fatalf("expected 42.5, got v=%v ok=%v", v, ok)
	}

	// Must reject NoSuchObject, NoSuchInstance, Null, and non-numeric strings (never emit fake 0)
	for _, bad := range []gosnmp.SnmpPDU{
		{Type: gosnmp.NoSuchObject, Value: nil},
		{Type: gosnmp.NoSuchInstance, Value: nil},
		{Type: gosnmp.Null, Value: nil},
		{Type: gosnmp.EndOfMibView, Value: nil},
		{Type: gosnmp.OctetString, Value: []byte("N/A")},
	} {
		if v, ok := ParseSNMPFloat(bad); ok {
			t.Fatalf("expected invalid PDU %+v to be rejected, got v=%v", bad, v)
		}
	}

	// SNMP-only device (ICMPEnabled=false) with total SNMP failure must report reachable=false & snmp_reachable=false
	c := NewEdgeCollectorWithWorkers(1*time.Second, 1)
	c.snmpPollFn = func(_ DeviceTarget, _ *DeviceSample) {}
	dev := DeviceTarget{
		DeviceMapID:     99,
		LogicalHostname: "snmp-only-sw01",
		TargetIP:        "10.50.0.1",
		ICMPEnabled:     false,
	}
	sample, reachable := c.pollSingleDevice(context.Background(), dev, 1700000000)
	if reachable {
		t.Fatalf("expected SNMP-only device with no SNMP response to be marked unreachable")
	}
	if sample.SNMPReachable == nil || *sample.SNMPReachable {
		t.Fatalf("expected sample.SNMPReachable=false, got %+v", sample.SNMPReachable)
	}
}

func TestBuildSNMPClientTuningAndProbeClient(t *testing.T) {
	dev := DeviceTarget{TargetIP: "10.0.0.1", SNMPVersion: "v2c", Credentials: SNMPCreds{Community: "public"}}
	mainClient := BuildSNMPClient(dev, 3*time.Second)
	if mainClient.Retries != 2 || mainClient.MaxRepetitions != 10 {
		t.Fatalf("expected Retries=2 MaxRepetitions=10 on main SNMP client, got retries=%d maxRep=%d",
			mainClient.Retries, mainClient.MaxRepetitions)
	}

	probeClient := BuildSNMPProbeClient(dev, 0)
	if probeClient.Timeout != 2*time.Second || probeClient.Retries != 1 {
		t.Fatalf("expected Timeout=2s Retries=1 on probe SNMP client, got timeout=%s retries=%d",
			probeClient.Timeout, probeClient.Retries)
	}
}

func TestFastFailSNMPProbeAndParallelWorkerPool(t *testing.T) {
	// Open 2 local blackhole UDP sockets that silently drop SNMP requests (simulating ACL-blocked routers)
	blackholes := make([]*net.UDPConn, 2)
	blackholePorts := make([]uint16, 2)
	for i := 0; i < 2; i++ {
		conn, err := net.ListenUDP("udp4", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1), Port: 0})
		if err != nil {
			t.Fatalf("listen blackhole udp %d: %v", i, err)
		}
		defer conn.Close()
		blackholes[i] = conn
		blackholePorts[i] = uint16(conn.LocalAddr().(*net.UDPAddr).Port)
	}

	// Build 25 port targets per device so without fast-fail a dead device would burn 25+ SNMP timeouts
	manyPorts := make([]PortTarget, 25)
	for i := 0; i < 25; i++ {
		manyPorts[i] = PortTarget{PortID: int64(i + 1), IfIndex: i + 1}
	}

	devices := make([]DeviceTarget, 0, 7)
	for i := 1; i <= 5; i++ {
		devices = append(devices, DeviceTarget{
			DeviceMapID:     int64(i),
			LogicalHostname: "healthy-core-" + string(rune('0'+i)),
			TargetIP:        "127.0.0.1",
			SNMPPort:        161,
			SNMPVersion:     "v2c",
			ICMPEnabled:     true,
			Ports:           manyPorts,
		})
	}
	for i := 0; i < 2; i++ {
		devices = append(devices, DeviceTarget{
			DeviceMapID:     int64(10 + i),
			LogicalHostname: "acl-blocked-" + string(rune('1'+i)),
			TargetIP:        "127.0.0.1",
			SNMPPort:        blackholePorts[i],
			SNMPVersion:     "v2c",
			ICMPEnabled:     true,
			Credentials:     SNMPCreds{Community: "wrong-acl"},
			Ports:           manyPorts,
			Processors:      []ProcessorTarget{{ProcessorID: 1, Type: "hr", Index: "1", OID: ".1.3.6.1.2.1.25.3.3.1.2.1"}},
			BGPPeers:        []BGPPeerTarget{{PeerIP: "198.51.100.1"}},
		})
	}

	c := NewEdgeCollectorWithWorkers(300*time.Millisecond, 4)
	c.ProbeTimeout = 150 * time.Millisecond // 150ms * (1 + 1 retry) = ~300ms fast-fail per dead device
	c.DeviceTimeout = 5 * time.Second
	c.icmpProbeFn = func(_ context.Context, _ string) (ICMPSample, error) {
		// All 7 routers are pingable (reproducing the production scenario where ICMP works but SNMP ACL drops packets)
		return ICMPSample{Status: 1, RTTAvgMs: 1.5, Xmt: 2, Rcv: 2}, nil
	}
	c.snmpPollCtxFn = func(ctx context.Context, dev DeviceTarget, sample *DeviceSample) {
		if dev.DeviceMapID >= 10 {
			// Exercise the real pollSNMP fast-fail path against the blackhole UDP socket
			c.pollSNMP(ctx, dev, sample)
			return
		}
		// Simulate 5 healthy routers with 100ms SNMP latency
		select {
		case <-time.After(100 * time.Millisecond):
		case <-ctx.Done():
			return
		}
		sample.System = &SystemSample{UptimeTicks: 99999}
		sample.Ports = []PortSample{{PortID: 1, IfIndex: 1, InOctets: 1000, OutOctets: 2000}}
	}

	start := time.Now()
	payload, err := c.PollAll(context.Background(), Manifest{Tier: "micro", Devices: devices}, 1700000000)
	elapsed := time.Since(start)
	if err != nil {
		t.Fatalf("PollAll failed: %v", err)
	}
	if len(payload.Samples) != 7 {
		t.Fatalf("expected 7 samples, got %d", len(payload.Samples))
	}
	if elapsed > 2*time.Second {
		t.Fatalf("expected 5 healthy + 2 dead devices to complete rapidly via fast-fail + parallel pool (<2s), took %s", elapsed)
	}

	okSNMP := 0
	failedSNMP := 0
	for _, s := range payload.Samples {
		if s.SNMPReachable != nil && *s.SNMPReachable {
			okSNMP++
		} else {
			failedSNMP++
		}
	}
	if okSNMP != 5 || failedSNMP != 2 {
		t.Fatalf("expected 5 ok SNMP and 2 fast-failed SNMP samples, got ok=%d failed=%d", okSNMP, failedSNMP)
	}
}

func TestPerDeviceDeadlineEnforcedInPollAll(t *testing.T) {
	c := NewEdgeCollectorWithWorkers(1*time.Second, 2)
	c.DeviceTimeout = 120 * time.Millisecond
	c.icmpProbeFn = func(_ context.Context, _ string) (ICMPSample, error) {
		return ICMPSample{Status: 1, RTTAvgMs: 1.0, Xmt: 2, Rcv: 2}, nil
	}
	c.snmpPollCtxFn = func(ctx context.Context, dev DeviceTarget, sample *DeviceSample) {
		if dev.LogicalHostname == "hung-router" {
			<-ctx.Done()
			return
		}
		sample.System = &SystemSample{UptimeTicks: 42}
	}

	start := time.Now()
	payload, err := c.PollAll(context.Background(), Manifest{
		Tier: "micro",
		Devices: []DeviceTarget{
			{DeviceMapID: 1, LogicalHostname: "hung-router", TargetIP: "10.0.0.1", ICMPEnabled: true},
			{DeviceMapID: 2, LogicalHostname: "fast-router", TargetIP: "10.0.0.2", ICMPEnabled: true},
		},
	}, 1700000000)
	elapsed := time.Since(start)
	if err != nil {
		t.Fatalf("PollAll failed: %v", err)
	}
	if elapsed > 600*time.Millisecond {
		t.Fatalf("expected per-device deadline to abort hung router quickly, took %s", elapsed)
	}
	if payload.Samples[0].SNMPReachable == nil || *payload.Samples[0].SNMPReachable {
		t.Fatalf("expected hung-router to report snmp_reachable=false")
	}
	if payload.Samples[1].SNMPReachable == nil || !*payload.Samples[1].SNMPReachable {
		t.Fatalf("expected fast-router to succeed unaffected")
	}
}
