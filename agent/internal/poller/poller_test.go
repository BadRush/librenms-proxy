package poller

import "testing"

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
