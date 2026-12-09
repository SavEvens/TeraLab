// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package network

import (
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

// TERALAB_TEST_HOST_UPLINK_BRIDGE opts into the real-ip integration test. It
// is empty by default: ordinary unit suites never create a bridge, run ip, or
// touch a host interface.
const hostUplinkIntegrationEnv = "TERALAB_TEST_HOST_UPLINK_BRIDGE"

// defaultRouteInterface reports the interface that carries the host's default
// route. The integration test refuses it even when an operator sets the env
// variable, so the production management NIC can never be bridged by mistake.
func defaultRouteInterface() string {
	data, err := os.ReadFile("/proc/net/route")
	if err != nil {
		return ""
	}
	for _, line := range strings.Split(string(data), "\n") {
		fields := strings.Fields(line)
		if len(fields) < 3 || fields[1] != "00000000" || fields[2] == "00000000" {
			continue
		}
		return fields[0]
	}

	return ""
}

// TestHostUplinkIntegration exercises real iproute2 commands against a fresh,
// temporary Linux bridge. Run it only in a disposable VM with CAP_NET_ADMIN:
//
//	TERALAB_TEST_HOST_UPLINK_BRIDGE=hostbr0 go test ./internal/network \
//	    -run TestHostUplinkIntegration -v
//
// The named bridge must not already exist, must not be lo or tl*, and must
// not be the default-route (management) interface. The test never attaches a
// physical NIC and removes only its own tl* veth pair and temporary bridge.
func TestHostUplinkIntegration(t *testing.T) {
	bridge := os.Getenv(hostUplinkIntegrationEnv)
	if bridge == "" {
		t.Skipf("set %s to a fresh bridge name in a disposable VM to run", hostUplinkIntegrationEnv)
	}
	if runtime.GOOS != "linux" {
		t.Skip("Linux bridges require Linux")
	}
	if err := ValidateHostUplinkName(bridge); err != nil {
		t.Fatalf("refusing test bridge %q: %v", bridge, err)
	}
	if management := defaultRouteInterface(); management == bridge {
		t.Fatalf("refusing to use the management interface %q as a test bridge", bridge)
	}
	if _, err := os.Stat(filepath.Join("/sys/class/net", bridge)); err == nil {
		t.Fatalf("test bridge %q already exists; use a fresh name in a disposable VM", bridge)
	}
	if _, err := exec.LookPath("ip"); err != nil {
		t.Skip("iproute2 is required for the integration test")
	}

	runIP := func(args ...string) {
		t.Helper()
		if output, err := exec.Command("ip", args...).CombinedOutput(); err != nil {
			t.Fatalf("ip %s: %s: %v", strings.Join(args, " "), strings.TrimSpace(string(output)), err)
		}
	}
	runIP("link", "add", "name", bridge, "type", "bridge")
	t.Cleanup(func() { _ = exec.Command("ip", "link", "delete", bridge).Run() })

	// An operator-owned extra port verifies that cleanup never sweeps the
	// host bridge's other ports.
	otherPort := "up" + bridge
	if len(otherPort) > 15 {
		otherPort = otherPort[:15]
	}
	runIP("link", "add", "name", otherPort, "type", "dummy")
	t.Cleanup(func() { _ = exec.Command("ip", "link", "delete", otherPort).Run() })
	runIP("link", "set", "dev", otherPort, "master", bridge)

	manager := New("teralab-vm", BackendLinux)
	manager.HostUplinks = map[string]bool{bridge: true}
	const labID = "uplink-integration"
	spec := Network{ID: "1", Name: "Uplink", Type: NetworkTypeHost, Uplink: bridge}

	bridges, err := manager.EnsureLab(labID, []Network{spec})
	if err != nil {
		t.Fatalf("ensure host uplink: %v", err)
	}
	labBridge := bridges["1"]
	labEnd := UplinkName(labID, "1")
	hostEnd := UplinkPeerName(labID, "1")
	wantMAC := UplinkMAC(labID, "1")

	for _, path := range []string{
		filepath.Join("/sys/class/net", labBridge, "brif", labEnd),
		filepath.Join("/sys/class/net", bridge, "brif", hostEnd),
		filepath.Join("/sys/class/net", bridge, "brif", otherPort),
	} {
		if _, err := os.Stat(path); err != nil {
			t.Fatalf("L2 plumbing is missing at %s: %v", path, err)
		}
	}
	address, err := os.ReadFile(filepath.Join("/sys/class/net", hostEnd, "address"))
	if err != nil {
		t.Fatalf("read host-end MAC: %v", err)
	}
	if got := strings.TrimSpace(string(address)); got != wantMAC {
		t.Fatalf("host-end MAC = %s, want %s", got, wantMAC)
	}

	// A second ensure must refresh, not create another pair.
	if _, err := manager.EnsureLab(labID, []Network{spec}); err != nil {
		t.Fatalf("idempotent ensure: %v", err)
	}
	entries, err := os.ReadDir(filepath.Join("/sys/class/net", bridge, "brif"))
	if err != nil {
		t.Fatal(err)
	}
	ownedPorts := 0
	for _, entry := range entries {
		if strings.HasPrefix(entry.Name(), "tl") {
			ownedPorts++
		}
	}
	if ownedPorts != 1 {
		t.Fatalf("host bridge has %d TeraLab ports, want 1", ownedPorts)
	}

	removed, err := manager.CleanupLab(labID, nil)
	if err != nil {
		t.Fatalf("cleanup: %v", err)
	}
	if !containsString(removed, labEnd) || !containsString(removed, hostEnd) {
		t.Fatalf("uplink veths were not removed: %v", removed)
	}
	if _, err := os.Stat(filepath.Join("/sys/class/net", bridge)); err != nil {
		t.Fatalf("host bridge disappeared after cleanup: %v", err)
	}
	if _, err := os.Stat(filepath.Join("/sys/class/net", bridge, "brif", otherPort)); err != nil {
		t.Fatalf("host bridge's other port was removed: %v", err)
	}
	if _, err := os.Stat(filepath.Join("/sys/class/net", bridge, "brif", hostEnd)); !os.IsNotExist(err) {
		t.Fatalf("uplink port survived cleanup: %v", err)
	}
}
