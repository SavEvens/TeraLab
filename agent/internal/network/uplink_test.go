// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package network

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

// uplinkState is a stateful fake for iproute2/OVS commands and sysfs. It never
// executes a command or touches a real interface: every operation is recorded
// and applied to a temporary sysfs tree so idempotence and cleanup can be
// asserted precisely.
type uplinkState struct {
	sys      string
	links    map[string]bool
	linuxBr  map[string]bool
	ovsBr    map[string]bool
	ports    map[string]map[string]bool // Linux bridge -> enslaved links
	ovsPorts map[string]string          // link -> OVS bridge
	pairs    map[string]string          // lab end -> host end
	macs     map[string]string
	calls    []recorded
}

func newUplinkManager(t *testing.T, backend string, uplinks ...string) (*Manager, *uplinkState) {
	t.Helper()
	state := &uplinkState{
		sys:      t.TempDir(),
		links:    map[string]bool{},
		linuxBr:  map[string]bool{},
		ovsBr:    map[string]bool{},
		ports:    map[string]map[string]bool{},
		ovsPorts: map[string]string{},
		pairs:    map[string]string{},
		macs:     map[string]string{},
	}
	manager := New("teralab-vm", backend)
	manager.SysClassNet = state.sys
	manager.HostUplinks = map[string]bool{}
	for _, name := range uplinks {
		manager.HostUplinks[name] = true
	}
	manager.Run = state.run

	return manager, state
}

func (st *uplinkState) run(name string, args ...string) ([]byte, error) {
	st.calls = append(st.calls, recorded{name: name, args: append([]string(nil), args...)})
	switch {
	case name == "ip" && len(args) == 6 && args[0] == "link" && args[1] == "add" &&
		args[2] == "name" && args[4] == "type" && args[5] == "bridge":
		st.links[args[3]] = true
		st.linuxBr[args[3]] = true
		st.ports[args[3]] = map[string]bool{}
		st.sync()
	case name == "ip" && len(args) == 8 && args[0] == "link" && args[1] == "add" &&
		args[3] == "type" && args[4] == "veth" && args[5] == "peer" && args[6] == "name":
		labEnd, hostEnd := args[2], args[7]
		st.links[labEnd] = true
		st.links[hostEnd] = true
		st.pairs[labEnd] = hostEnd
		st.sync()
	case name == "ip" && len(args) == 3 && args[0] == "link" && args[1] == "delete":
		st.deleteLink(args[2])
	case name == "ip" && len(args) == 6 && args[0] == "link" && args[1] == "set" &&
		args[2] == "dev" && args[4] == "master":
		link, bridge := args[3], args[5]
		if st.ports[bridge] == nil {
			st.ports[bridge] = map[string]bool{}
		}
		st.ports[bridge][link] = true
		st.sync()
	case name == "ip" && len(args) == 6 && args[0] == "link" && args[1] == "set" &&
		args[2] == "dev" && args[4] == "address":
		st.macs[args[3]] = args[5]
	case name == "ovs-vsctl" && len(args) == 3 && args[0] == "--may-exist" && args[1] == "add-br":
		st.links[args[2]] = true
		st.ovsBr[args[2]] = true
		st.sync()
	case name == "ovs-vsctl" && len(args) == 4 && args[0] == "--may-exist" && args[1] == "add-port":
		st.ovsPorts[args[3]] = args[2]
		st.links[args[3]] = true
		st.sync()
	case name == "ovs-vsctl" && len(args) == 2 && args[0] == "port-to-br":
		bridge, ok := st.ovsPorts[args[1]]
		if !ok {
			return nil, fmt.Errorf("port %s is not an OVS port", args[1])
		}
		return []byte(bridge), nil
	case name == "ovs-vsctl" && len(args) == 3 && args[0] == "--if-exists" && args[1] == "del-port":
		delete(st.ovsPorts, args[2])
	case name == "ovs-vsctl" && len(args) == 3 && args[0] == "--if-exists" && args[1] == "del-br":
		delete(st.ovsBr, args[2])
	}

	return nil, nil
}

// sync materialises the fake state under SysClassNet. Existing files (for
// example bridge forwarding attributes written by EnsureBridge) are preserved.
func (st *uplinkState) sync() {
	for name := range st.links {
		path := filepath.Join(st.sys, name)
		_ = os.MkdirAll(path, 0o755)
		if st.linuxBr[name] {
			_ = os.MkdirAll(filepath.Join(path, "bridge"), 0o755)
			_ = os.MkdirAll(filepath.Join(path, "brif"), 0o755)
		}
	}
	for bridge, ports := range st.ports {
		for port := range ports {
			_ = os.MkdirAll(filepath.Join(st.sys, bridge, "brif", port), 0o755)
		}
	}
}

// deleteLink models the kernel removing a veth peer together with its pair.
func (st *uplinkState) deleteLink(name string) {
	peers := []string{name}
	if peer, ok := st.pairs[name]; ok {
		peers = append(peers, peer)
	}
	for labEnd, hostEnd := range st.pairs {
		if hostEnd == name {
			peers = append(peers, labEnd)
			delete(st.pairs, labEnd)
		}
	}
	delete(st.pairs, name)
	for _, peer := range peers {
		delete(st.links, peer)
		delete(st.linuxBr, peer)
		delete(st.ovsBr, peer)
		delete(st.ports, peer)
		delete(st.ovsPorts, peer)
		delete(st.macs, peer)
		_ = os.RemoveAll(filepath.Join(st.sys, peer))
		for bridge := range st.ports {
			delete(st.ports[bridge], peer)
		}
	}
	for bridge, ports := range st.ports {
		if len(ports) == 0 {
			continue
		}
		for port := range ports {
			portPath := filepath.Join(st.sys, bridge, "brif", port)
			if _, err := os.Stat(portPath); err != nil {
				delete(ports, port)
			}
		}
	}
	st.sync()
}

func (st *uplinkState) hostBridge(name string, otherPorts ...string) {
	st.links[name] = true
	st.linuxBr[name] = true
	st.ports[name] = map[string]bool{}
	for _, port := range otherPorts {
		st.links[port] = true
		st.ports[name][port] = true
	}
	st.sync()
}

func (st *uplinkState) plainLink(name string) {
	st.links[name] = true
	st.sync()
}

func (st *uplinkState) detach(bridge, link string) {
	delete(st.ports[bridge], link)
	_ = os.RemoveAll(filepath.Join(st.sys, bridge, "brif", link))
}

func (st *uplinkState) removeLinkOnly(name string) {
	delete(st.links, name)
	_ = os.RemoveAll(filepath.Join(st.sys, name))
	for bridge := range st.ports {
		delete(st.ports[bridge], name)
	}
	delete(st.ovsPorts, name)
}

func (st *uplinkState) hasCall(name string, args ...string) bool {
	return hasCall(st.calls, name, args...)
}

func (st *uplinkState) countVethAdds() int {
	count := 0
	for _, call := range st.calls {
		if call.name == "ip" && len(call.args) == 8 && call.args[1] == "add" && call.args[4] == "veth" {
			count++
		}
	}
	return count
}

func (st *uplinkState) deletedLinks() []string {
	deleted := []string{}
	for _, call := range st.calls {
		if call.name == "ip" && len(call.args) == 3 && call.args[0] == "link" && call.args[1] == "delete" {
			deleted = append(deleted, call.args[2])
		}
	}
	return deleted
}

func uplinkSpec(uplink string) Network {
	return Network{ID: "3", Name: "Uplink", Type: NetworkTypeHost, Uplink: uplink}
}

func TestEnsureLabHostCreatesAndAttachesUplink(t *testing.T) {
	manager, state := newUplinkManager(t, BackendLinux, "br0")
	state.hostBridge("br0", "phys0")
	labBridge := BridgeName("lab-1", "3")
	labEnd := UplinkName("lab-1", "3")
	hostEnd := UplinkPeerName("lab-1", "3")
	mac := UplinkMAC("lab-1", "3")

	bridges, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")})
	if err != nil {
		t.Fatalf("ensure host uplink: %v", err)
	}
	if bridges["3"] != labBridge {
		t.Fatalf("bridge map = %v, want %q", bridges, labBridge)
	}
	for _, call := range [][]string{
		{"ip", "link", "add", labEnd, "type", "veth", "peer", "name", hostEnd},
		{"ip", "link", "set", "dev", labEnd, "master", labBridge},
		{"ip", "link", "set", "dev", hostEnd, "address", mac},
		{"ip", "link", "set", "dev", hostEnd, "master", "br0"},
		{"ip", "link", "set", "dev", hostEnd, "up"},
	} {
		if !state.hasCall(call[0], call[1:]...) {
			t.Fatalf("missing command %v in %+v", call, state.calls)
		}
	}
	if state.hasCall("ip", "link", "set", "dev", hostEnd, "master", labBridge) {
		t.Fatalf("host end must not join the lab bridge: %+v", state.calls)
	}
	if !state.ports[labBridge][labEnd] || !state.ports["br0"][hostEnd] {
		t.Fatalf("veth ends are not both enslaved: %+v", state.ports)
	}
	entries, err := os.ReadDir(filepath.Join(state.sys, "br0", "bridge"))
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 0 {
		t.Fatalf("host bridge sysfs was modified: %v", entries)
	}
	if _, err := os.Stat(filepath.Join(state.sys, "br0", "bridge", "multicast_snooping")); !os.IsNotExist(err) {
		t.Fatalf("host multicast_snooping must not be written: %v", err)
	}
}

func TestEnsureLabHostUplinkIsIdempotent(t *testing.T) {
	manager, state := newUplinkManager(t, BackendLinux, "br0")
	state.hostBridge("br0")

	for attempt := 0; attempt < 2; attempt++ {
		if _, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")}); err != nil {
			t.Fatalf("ensure attempt %d: %v", attempt, err)
		}
	}
	if got := state.countVethAdds(); got != 1 {
		t.Fatalf("veth pair created %d times, want 1", got)
	}
	if deleted := state.deletedLinks(); len(deleted) != 0 {
		t.Fatalf("healthy pair was deleted: %v", deleted)
	}
	hostEnd := UplinkPeerName("lab-1", "3")
	if state.macs[hostEnd] != UplinkMAC("lab-1", "3") {
		t.Fatalf("stable MAC was not refreshed: %q", state.macs[hostEnd])
	}
}

func TestEnsureLabHostUplinkRecreatesPartialOrMisattachedPair(t *testing.T) {
	tests := []struct {
		name string
		fix  func(*uplinkState, string, string, string)
	}{
		{name: "host end missing", fix: func(st *uplinkState, _, _, hostEnd string) { st.removeLinkOnly(hostEnd) }},
		{name: "lab end missing", fix: func(st *uplinkState, labEnd, _, _ string) { st.removeLinkOnly(labEnd) }},
		{name: "lab end moved", fix: func(st *uplinkState, labEnd, labBridge, _ string) { st.detach(labBridge, labEnd) }},
		{name: "host end moved", fix: func(st *uplinkState, _, _, hostEnd string) { st.detach("br0", hostEnd) }},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			manager, state := newUplinkManager(t, BackendLinux, "br0")
			state.hostBridge("br0")
			labBridge := BridgeName("lab-1", "3")
			labEnd := UplinkName("lab-1", "3")
			hostEnd := UplinkPeerName("lab-1", "3")
			if _, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")}); err != nil {
				t.Fatalf("first ensure: %v", err)
			}
			test.fix(state, labEnd, labBridge, hostEnd)

			if _, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")}); err != nil {
				t.Fatalf("repair ensure: %v", err)
			}
			if got := state.countVethAdds(); got != 2 {
				t.Fatalf("pair was not recreated (adds = %d)", got)
			}
			if !containsString(state.deletedLinks(), labEnd) {
				t.Fatalf("TeraLab-owned end was not deleted: %v", state.deletedLinks())
			}
			if !state.ports[labBridge][labEnd] || !state.ports["br0"][hostEnd] {
				t.Fatalf("recreated pair is not attached: %+v", state.ports)
			}
		})
	}
}

func TestEnsureLabHostUplinkFailsClosed(t *testing.T) {
	tests := []struct {
		name    string
		uplink  string
		prepare func(*uplinkState, *Manager)
		want    string
	}{
		{
			name: "missing host bridge", uplink: "br0", want: "is not an existing Linux bridge",
			prepare: func(_ *uplinkState, _ *Manager) {},
		},
		{
			name: "plain NIC is not a bridge", uplink: "eth0", want: "is not an existing Linux bridge",
			prepare: func(st *uplinkState, _ *Manager) { st.plainLink("eth0") },
		},
		{
			name: "OVS host bridge", uplink: "pnet0", want: "is not an existing Linux bridge",
			prepare: func(st *uplinkState, _ *Manager) { st.plainLink("pnet0") },
		},
		{
			name: "not allowlisted", uplink: "br0", want: "is not configured",
			prepare: func(st *uplinkState, manager *Manager) {
				st.hostBridge("br0")
				manager.HostUplinks = nil
			},
		},
		{
			name: "loopback", uplink: "lo", want: "is invalid",
			prepare: func(st *uplinkState, _ *Manager) { st.hostBridge("lo") },
		},
		{
			name: "TeraLab-owned link", uplink: "tlabcd0000000", want: "is invalid",
			prepare: func(st *uplinkState, _ *Manager) { st.hostBridge("tlabcd0000000") },
		},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			manager, state := newUplinkManager(t, BackendLinux, test.uplink)
			test.prepare(state, manager)

			_, err := manager.EnsureLab("lab-1", []Network{uplinkSpec(test.uplink)})
			if err == nil {
				t.Fatal("host uplink was accepted")
			}
			for _, wanted := range []string{"network \"3\"", test.uplink, test.want} {
				if !strings.Contains(err.Error(), wanted) {
					t.Fatalf("error %q does not contain %q", err, wanted)
				}
			}
			var validation *HostUplinkError
			if !errors.As(err, &validation) || !errors.Is(err, ErrInvalidHostUplink) {
				t.Fatalf("validation failure must be a typed HostUplinkError: %v", err)
			}
			if validation.NetworkID != "3" || validation.Uplink != test.uplink {
				t.Fatalf("typed error has wrong identity: %+v", validation)
			}
			if strings.Contains(err.Error(), state.sys) || strings.Contains(err.Error(), "/sys/") {
				t.Fatalf("error leaks host sysfs paths: %v", err)
			}
			if state.countVethAdds() != 0 {
				t.Fatalf("a veth was created for an invalid uplink: %+v", state.calls)
			}
		})
	}
}

// TestEnsureLabHostUplinkSysfsIOErrorIsOperational pins the boundary between a
// rejected binding (422) and a host-side IO failure (500): only the former is
// a HostUplinkError, and neither leaks sysfs paths to the caller.
func TestEnsureLabHostUplinkSysfsIOErrorIsOperational(t *testing.T) {
	manager, state := newUplinkManager(t, BackendLinux, "br0")
	state.hostBridge("br0")
	labBridge := BridgeName("lab-1", "3")
	if err := os.MkdirAll(filepath.Join(state.sys, labBridge, "bridge"), 0o755); err != nil {
		t.Fatal(err)
	}
	manager.Stat = func(path string) (os.FileInfo, error) {
		if strings.Contains(path, filepath.Join("br0", "bridge")) {
			return nil, fmt.Errorf("read %s: permission denied", path)
		}
		return os.Stat(path)
	}

	_, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")})
	if err == nil {
		t.Fatal("sysfs IO error was ignored")
	}
	var validation *HostUplinkError
	if errors.As(err, &validation) || errors.Is(err, ErrInvalidHostUplink) {
		t.Fatalf("operational IO failure must not be a validation error: %v", err)
	}
	if !strings.Contains(err.Error(), `host uplink "br0"`) {
		t.Fatalf("operational error does not name the uplink: %v", err)
	}
	if strings.Contains(err.Error(), state.sys) || strings.Contains(err.Error(), "/sys/") {
		t.Fatalf("operational error leaks host sysfs paths: %v", err)
	}
	if state.countVethAdds() != 0 {
		t.Fatalf("veth was created despite an IO failure: %+v", state.calls)
	}
}

func TestEnsureLabOVSLabBridgeWithLinuxHostBridge(t *testing.T) {
	manager, state := newUplinkManager(t, BackendOVS, "br0")
	state.hostBridge("br0")
	labBridge := BridgeName("lab-1", "3")
	labEnd := UplinkName("lab-1", "3")
	hostEnd := UplinkPeerName("lab-1", "3")

	if _, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")}); err != nil {
		t.Fatalf("ensure ovs lab with linux host bridge: %v", err)
	}
	if !state.hasCall("ovs-vsctl", "--may-exist", "add-br", labBridge) {
		t.Fatalf("ovs lab bridge not created: %+v", state.calls)
	}
	if !state.hasCall("ovs-vsctl", "--may-exist", "add-port", labBridge, labEnd) {
		t.Fatalf("lab end not added as an ovs port: %+v", state.calls)
	}
	if !state.hasCall("ip", "link", "set", "dev", hostEnd, "master", "br0") {
		t.Fatalf("host end not enslaved to the linux host bridge: %+v", state.calls)
	}
	if state.hasCall("ip", "link", "set", "dev", labEnd, "master", labBridge) {
		t.Fatalf("ovs lab end must not use the linux master: %+v", state.calls)
	}
	entries, err := os.ReadDir(filepath.Join(state.sys, "br0", "bridge"))
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 0 {
		t.Fatalf("host bridge sysfs was modified: %v", entries)
	}
}

func TestEnsureLabHostUplinkCleanupSparesHostBridge(t *testing.T) {
	manager, state := newUplinkManager(t, BackendLinux, "br0")
	state.hostBridge("br0", "phys0")
	labEnd := UplinkName("lab-1", "3")
	hostEnd := UplinkPeerName("lab-1", "3")
	if _, err := manager.EnsureLab("lab-1", []Network{uplinkSpec("br0")}); err != nil {
		t.Fatalf("ensure: %v", err)
	}

	removed, err := manager.CleanupLab("lab-1", nil)
	if err != nil {
		t.Fatalf("cleanup: %v", err)
	}
	if !containsString(removed, labEnd) || !containsString(removed, hostEnd) {
		t.Fatalf("uplink veths were not removed: %v", removed)
	}
	for _, name := range []string{"br0", "phys0"} {
		if !state.links[name] {
			t.Fatalf("host link %s was removed", name)
		}
		if containsString(state.deletedLinks(), name) {
			t.Fatalf("host link %s was deleted: %v", name, state.deletedLinks())
		}
	}
	if state.ports["br0"][hostEnd] {
		t.Fatal("host bridge still holds the deleted uplink port")
	}
}

func TestAttachHostUplinkOnlySetsMasterAndUp(t *testing.T) {
	manager, state := newUplinkManager(t, BackendLinux, "br0")
	state.hostBridge("br0")
	labEnd := UplinkName("lab-1", "3")
	state.links[labEnd] = true
	state.sync()

	if err := manager.AttachHostUplink(labEnd, "br0"); err != nil {
		t.Fatalf("attach host uplink: %v", err)
	}
	if !state.hasCall("ip", "link", "set", "dev", labEnd, "master", "br0") ||
		!state.hasCall("ip", "link", "set", "dev", labEnd, "up") {
		t.Fatalf("host attach did not set master and up: %+v", state.calls)
	}
	for _, call := range state.calls {
		if call.name == "ovs-vsctl" {
			t.Fatalf("host attach must not invoke ovs-vsctl: %+v", call)
		}
		if call.name == "ip" && len(call.args) == 6 && call.args[4] == "address" {
			t.Fatalf("host attach must not set a MAC: %+v", call)
		}
	}
	entries, _ := os.ReadDir(filepath.Join(state.sys, "br0", "bridge"))
	if len(entries) != 0 {
		t.Fatalf("host bridge sysfs was modified: %v", entries)
	}
	for _, name := range []string{"eth0", "lo", "tlabcd0000000"} {
		if err := manager.AttachHostUplink(labEnd, name); err == nil {
			t.Fatalf("AttachHostUplink(%q) must be refused", name)
		}
	}
	if err := manager.AttachHostUplink("br0", "br0"); err == nil {
		t.Fatal("AttachHostUplink must refuse a host-owned link name")
	}
}

func TestUplinkNamesAreDeterministicBoundedAndUnique(t *testing.T) {
	seen := map[string]bool{}
	for index := 0; index < 50; index++ {
		labID := "lab-" + string(rune('a'+index%26))
		networkID := fmt.Sprint(index)
		for _, name := range []string{
			UplinkName(labID, networkID),
			UplinkPeerName(labID, networkID),
		} {
			if len(name) != 13 || !strings.HasPrefix(name, "tl") {
				t.Fatalf("unexpected uplink name %q", name)
			}
			if err := ValidateLinkName(name); err != nil {
				t.Fatalf("invalid uplink name %q: %v", name, err)
			}
			if seen[name] {
				t.Fatalf("duplicate uplink name %q", name)
			}
			seen[name] = true
			if name == BridgeName(labID, networkID) || name == TapName(labID, "node-1", 0) {
				t.Fatalf("uplink name collides with a lab bridge or tap: %q", name)
			}
		}
		if UplinkName(labID, networkID) == UplinkPeerName(labID, networkID) {
			t.Fatal("lab and host ends must have different names")
		}
		mac := UplinkMAC(labID, networkID)
		if len(mac) != 17 || strings.Count(mac, ":") != 5 {
			t.Fatalf("invalid MAC %q", mac)
		}
		first, err := strconv.ParseUint(mac[:2], 16, 8)
		if err != nil {
			t.Fatalf("MAC is not hex: %q", mac)
		}
		if first&0x02 == 0 || first&0x01 != 0 {
			t.Fatalf("MAC must be locally administered and unicast: %q", mac)
		}
		if mac != UplinkMAC(labID, networkID) {
			t.Fatal("MAC is not deterministic")
		}
		if mac == UplinkMAC(labID, networkID+"x") || mac == UplinkMAC(labID+"x", networkID) {
			t.Fatal("different lab/network must not share a MAC")
		}
	}
}

func containsString(values []string, want string) bool {
	for _, value := range values {
		if value == want {
			return true
		}
	}
	return false
}
