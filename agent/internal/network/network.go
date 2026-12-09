// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package network

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
)

// Backends supported for lab networks.
const (
	BackendLinux = "linux"
	BackendOVS   = "ovs"
	BackendAuto  = "auto"
)

// DefaultBridgeGroupFwdMask forwards STP (bit 0) and LACP (bit 2) frames.
// Per-port masks on Linux >= 4.15 only reject MAC pause frames, so this lets
// the lab switches run STP and LACP without a patched kernel.
const DefaultBridgeGroupFwdMask uint16 = 0x5

// Network types accepted by EnsureLab. An empty Type is treated as "bridge"
// so older API callers that send only id and name keep working.
const (
	NetworkTypeBridge = "bridge"
	NetworkTypeOVS    = "ovs"
	NetworkTypeHost   = "host"
)

// Network is one lab network to ensure. Type selects the lab segment type and
// Uplink is the operator-owned host bridge for host networks; it is ignored
// for every other type.
type Network struct {
	ID     string
	Name   string
	Type   string
	Uplink string
}

// ErrInvalidHostUplink marks a rejected host-uplink binding. It is deliberately
// distinct from operational failures so the agent can report a caller error
// (HTTP 422) without mislabelling an ip/sysfs failure as a client mistake.
var ErrInvalidHostUplink = errors.New("invalid host uplink")

// HostUplinkError is a validation failure for a host network's uplink name or
// bridge state. It carries only the network id, the uplink name and a short
// reason: no host paths, sysfs details or unrelated interface data.
type HostUplinkError struct {
	NetworkID string
	Uplink    string
	Reason    string
}

func (e *HostUplinkError) Error() string {
	if e.NetworkID == "" {
		return fmt.Sprintf("host uplink %q %s", e.Uplink, e.Reason)
	}
	return fmt.Sprintf("network %q: host uplink %q %s", e.NetworkID, e.Uplink, e.Reason)
}

func (e *HostUplinkError) Unwrap() error {
	return ErrInvalidHostUplink
}

// CommandRunner executes an external command and returns combined output.
type CommandRunner func(name string, args ...string) ([]byte, error)

type Manager struct {
	VMUser      string
	SysClassNet string
	Backend     string
	// BridgeGroupFwdMask is written to every bridge port's group_fwd_mask;
	// 0 disables the per-port write. The bridge-level mask is kept either way.
	BridgeGroupFwdMask uint16
	// HostUplinks is the allowlist of operator-owned host bridges that host
	// networks may use. Set from the agent configuration; nil disables the
	// feature and makes every host network fail closed.
	HostUplinks map[string]bool
	// Logf receives one warning per bridge when the per-port attribute is
	// unavailable. Nil disables logging.
	Logf func(format string, args ...any)
	// WriteFile is os.WriteFile; tests replace it to inject kernel errors.
	WriteFile func(path string, data []byte, perm os.FileMode) error
	// Stat is os.Stat; tests replace it to inject sysfs IO errors. Nil uses
	// os.Stat.
	Stat func(path string) (os.FileInfo, error)
	Run  CommandRunner

	warnMu sync.Mutex
	warned map[string]bool
}

func New(vmUser, backend string) *Manager {
	manager := &Manager{
		VMUser:             vmUser,
		SysClassNet:        "/sys/class/net",
		Backend:            backend,
		BridgeGroupFwdMask: DefaultBridgeGroupFwdMask,
		WriteFile:          os.WriteFile,
		Run:                defaultRunner,
		warned:             map[string]bool{},
	}
	if manager.Backend == "" || manager.Backend == BackendAuto {
		if _, err := exec.LookPath("ovs-vsctl"); err == nil {
			manager.Backend = BackendOVS
		} else {
			manager.Backend = BackendLinux
		}
	}

	return manager
}

func defaultRunner(name string, args ...string) ([]byte, error) {
	return exec.Command(name, args...).CombinedOutput()
}

// LabTag is the stable four-character tag for a lab.
func LabTag(labID string) string {
	sum := sha256.Sum256([]byte("lab:" + labID))

	return hex.EncodeToString(sum[:2])
}

// BridgeName returns a deterministic, 13-character lab network bridge name.
func BridgeName(labID, networkID string) string {
	sum := sha256.Sum256([]byte("net:" + labID + ":" + networkID))

	return "tl" + LabTag(labID) + "b" + hex.EncodeToString(sum[:3])
}

// TapName returns a deterministic, 15-character node interface tap name.
func TapName(labID, nodeID string, index int) string {
	sum := sha256.Sum256([]byte("tap:" + labID + ":" + nodeID + ":" + strconv.Itoa(index)))

	return "tl" + LabTag(labID) + "t" + hex.EncodeToString(sum[:3]) + fmt.Sprintf("%02x", index)
}

// UplinkName returns the deterministic, 13-character lab-side end of a host
// network's veth pair. It is enslaved to the lab bridge (Linux master or OVS
// port) and is a tl* link, so cleanup and reconcile own it.
func UplinkName(labID, networkID string) string {
	sum := sha256.Sum256([]byte("uplink:" + labID + ":" + networkID))

	return "tl" + LabTag(labID) + "u" + hex.EncodeToString(sum[:3])
}

// UplinkPeerName returns the deterministic, 13-character host-side end of a
// host network's veth pair. It is enslaved to the operator-owned host bridge
// and is also tl*-prefixed, so the kernel removes it with its peer when the
// agent deletes the pair.
func UplinkPeerName(labID, networkID string) string {
	sum := sha256.Sum256([]byte("uplink-peer:" + labID + ":" + networkID))

	return "tl" + LabTag(labID) + "v" + hex.EncodeToString(sum[:3])
}

// UplinkMAC returns a stable, locally administered unicast MAC for the
// host-side veth end. It is the first six bytes of
// SHA-256("uplink-mac:<labID>:<networkID>") with the locally administered bit
// set (0x02) and the multicast bit cleared (0xfe). The derivation keeps DHCP
// leases stable across restarts without depending on kernel-assigned random
// MACs; it deliberately does not resemble any real hardware address.
func UplinkMAC(labID, networkID string) string {
	sum := sha256.Sum256([]byte("uplink-mac:" + labID + ":" + networkID))
	mac := sum[:6]
	mac[0] = (mac[0] | 0x02) & 0xfe

	return fmt.Sprintf("%02x:%02x:%02x:%02x:%02x:%02x",
		mac[0], mac[1], mac[2], mac[3], mac[4], mac[5])
}

// EnsureBridge creates or refreshes a lab bridge using the configured backend.
func (m *Manager) EnsureBridge(name string) error {
	if err := validateOwnedLinkName(name); err != nil {
		return err
	}
	if m.Backend == BackendOVS {
		return m.ensureOVSBridge(name)
	}

	if !m.linkExists(name) {
		if output, err := m.Run("ip", "link", "add", "name", name, "type", "bridge"); err != nil {
			return fmt.Errorf("create bridge %s: %s: %w", name, strings.TrimSpace(string(output)), err)
		}
	}
	if err := m.enableGroupForwarding(name); err != nil {
		return err
	}
	// Re-apply per-port forwarding to ports that already exist, so restarting
	// a lab refreshes taps that survived a crash.
	m.applyBridgePortForwarding(name)
	if err := m.writeSysfs(name, "bridge/multicast_snooping", "0"); err != nil {
		return err
	}
	if output, err := m.Run("ip", "link", "set", "dev", name, "up"); err != nil {
		return fmt.Errorf("bring bridge %s up: %s: %w", name, strings.TrimSpace(string(output)), err)
	}

	return nil
}

func (m *Manager) ensureOVSBridge(name string) error {
	if output, err := m.Run("ovs-vsctl", "--may-exist", "add-br", name); err != nil {
		return fmt.Errorf("create ovs bridge %s: %s: %w", name, strings.TrimSpace(string(output)), err)
	}
	// Forward reserved control frames (LLDP and LACP) instead of dropping them.
	if output, err := m.Run("ovs-vsctl", "set", "bridge", name, "other_config:forward-bpdu=true"); err != nil {
		return fmt.Errorf("enable ovs frame forwarding on %s: %s: %w", name, strings.TrimSpace(string(output)), err)
	}
	if output, err := m.Run("ip", "link", "set", "dev", name, "up"); err != nil {
		return fmt.Errorf("bring ovs bridge %s up: %s: %w", name, strings.TrimSpace(string(output)), err)
	}

	return nil
}

// enableGroupForwarding enables LLDP and other reserved multicast groups.
//
// Newer kernels reject bits 0-2 (STP, 802.3x, LACP); the highest accepted mask
// keeps LLDP and every other group working. STP and LACP are forwarded per port
// instead (see applyPortForwarding), where only MAC pause is reserved.
func (m *Manager) enableGroupForwarding(name string) error {
	var lastErr error
	for _, value := range []string{"65535", "65528", "16384"} {
		err := m.writeSysfs(name, "bridge/group_fwd_mask", value)
		if err == nil {
			return nil
		}
		lastErr = err
		if !strings.Contains(err.Error(), "invalid argument") {
			return err
		}
	}

	return lastErr
}

// applyBridgePortForwarding refreshes the per-port mask on every existing port
// of a bridge. A missing bridge directory is normal on first creation.
func (m *Manager) applyBridgePortForwarding(bridge string) {
	if m.BridgeGroupFwdMask == 0 {
		return
	}
	entries, err := os.ReadDir(filepath.Join(m.SysClassNet, bridge, "brif"))
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return
		}
		m.warnOnce("bridge:"+bridge, "bridge %s: cannot list ports for group_fwd_mask: %v", bridge, err)
		return
	}
	for _, entry := range entries {
		m.applyPortForwarding(bridge, entry.Name())
	}
}

// applyPortForwarding forwards STP and LACP frames arriving on one tap.
// Kernels older than 4.15 and the OVS backend have no per-port attribute;
// that degrades to a single warning so a lab always starts.
func (m *Manager) applyPortForwarding(bridge, tap string) {
	if m.BridgeGroupFwdMask == 0 {
		return
	}
	write := m.WriteFile
	if write == nil {
		write = os.WriteFile
	}
	path := filepath.Join(m.SysClassNet, bridge, "brif", tap, "group_fwd_mask")
	value := fmt.Sprintf("0x%x", m.BridgeGroupFwdMask)
	if err := write(path, []byte(value), 0o644); err != nil {
		m.warnOnce("port:"+bridge, "bridge %s: per-port group_fwd_mask unavailable: %v", bridge, err)
	}
}

// warnOnce logs the first failure for a key; repeated taps on the same bridge
// must not flood the log.
func (m *Manager) warnOnce(key, format string, args ...any) {
	if m.Logf == nil {
		return
	}
	m.warnMu.Lock()
	if m.warned == nil {
		m.warned = map[string]bool{}
	}
	if m.warned[key] {
		m.warnMu.Unlock()
		return
	}
	m.warned[key] = true
	m.warnMu.Unlock()

	m.Logf(format, args...)
}

// EnsureLab creates every bridge for a lab and returns bridge names by network
// id. Host networks additionally get one deterministic veth pair between the
// lab bridge and the allowlisted operator-owned host bridge.
func (m *Manager) EnsureLab(labID string, networks []Network) (map[string]string, error) {
	bridges := make(map[string]string, len(networks))
	for _, spec := range networks {
		name := BridgeName(labID, spec.ID)
		if err := m.EnsureBridge(name); err != nil {
			return nil, err
		}
		if spec.Type == NetworkTypeHost {
			if err := m.ensureHostUplink(labID, spec, name); err != nil {
				return nil, err
			}
		}
		bridges[spec.ID] = name
	}

	return bridges, nil
}

// hostUplinkError reports only the network id and the uplink name. Host paths,
// sysfs details and unrelated interfaces never reach the API caller.
func hostUplinkError(id, uplink, reason string) error {
	return &HostUplinkError{NetworkID: id, Uplink: uplink, Reason: reason}
}

func (m *Manager) hostUplinkAllowed(name string) bool {
	return name != "" && m.HostUplinks[name]
}

// linuxBridgeState reports whether name exists in sysfs and is a Linux bridge.
// A missing bridge directory (including an OVS bridge, which has no sysfs
// bridge directory) is a validation result; a real IO error is operational and
// must not be reported as a bad client binding.
func (m *Manager) linuxBridgeState(name string) (bool, error) {
	if ValidateHostUplinkName(name) != nil {
		return false, nil
	}
	info, err := m.stat(filepath.Join(m.SysClassNet, name, "bridge"))
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return false, nil
		}
		return false, err
	}

	return info.IsDir(), nil
}

// linuxBridgePortAttached reports whether link is enslaved to a Linux bridge
// by looking at the bridge's sysfs brif directory.
func (m *Manager) linuxBridgePortAttached(link, bridge string) bool {
	info, err := os.Lstat(filepath.Join(m.SysClassNet, bridge, "brif", link))

	return err == nil && (info.IsDir() || info.Mode()&os.ModeSymlink != 0)
}

// labUplinkAttached checks lab-side enslavement using the active backend: OVS
// ports are queried through ovs-vsctl, Linux ports through sysfs brif.
func (m *Manager) labUplinkAttached(link, labBridge string) bool {
	if m.Backend == BackendOVS {
		output, err := m.Run("ovs-vsctl", "port-to-br", link)

		return err == nil && strings.TrimSpace(string(output)) == labBridge
	}

	return m.linuxBridgePortAttached(link, labBridge)
}

// uplinkPairHealthy requires both deterministic ends to exist and be attached
// to the expected lab and host bridges. A half pair or a moved end is rebuilt.
func (m *Manager) uplinkPairHealthy(labBridge, labEnd, uplink, hostEnd string) bool {
	if !m.linkExists(labEnd) || !m.linkExists(hostEnd) {
		return false
	}
	if !m.labUplinkAttached(labEnd, labBridge) {
		return false
	}

	return m.linuxBridgePortAttached(hostEnd, uplink)
}

func (m *Manager) ensureHostUplink(labID string, spec Network, labBridge string) error {
	uplink := spec.Uplink
	if err := ValidateHostUplinkName(uplink); err != nil {
		return hostUplinkError(spec.ID, uplink, "is invalid")
	}
	if !m.hostUplinkAllowed(uplink) {
		return hostUplinkError(spec.ID, uplink, "is not configured")
	}
	isBridge, err := m.linuxBridgeState(uplink)
	if err != nil {
		// Deliberately omit the underlying sysfs error: it contains host
		// paths. This is an operational failure, not HostUplinkError.
		return fmt.Errorf("inspect host uplink %q: cannot check bridge state", uplink)
	}
	if !isBridge {
		// Covers a missing uplink, a plain NIC and an OVS host bridge.
		return hostUplinkError(spec.ID, uplink, "is not an existing Linux bridge")
	}

	labEnd := UplinkName(labID, spec.ID)
	hostEnd := UplinkPeerName(labID, spec.ID)
	mac := UplinkMAC(labID, spec.ID)
	created := false
	if !m.uplinkPairHealthy(labBridge, labEnd, uplink, hostEnd) {
		// Delete the TeraLab-owned end; the kernel removes its peer. A stray
		// owned peer that is not the kernel's peer is removed as well. A
		// genuinely fresh pair needs no delete at all.
		if m.linkExists(labEnd) || m.linkExists(hostEnd) {
			if err := m.DeleteLink(labEnd); err != nil {
				return fmt.Errorf("remove stale uplink %s: %w", labEnd, err)
			}
			if m.linkExists(hostEnd) {
				if err := m.DeleteLink(hostEnd); err != nil {
					return fmt.Errorf("remove stale uplink %s: %w", hostEnd, err)
				}
			}
		}
		output, err := m.Run("ip", "link", "add", labEnd, "type", "veth", "peer", "name", hostEnd)
		if err != nil {
			return fmt.Errorf("create uplink pair %s/%s: %s: %w",
				labEnd, hostEnd, strings.TrimSpace(string(output)), err)
		}
		created = true
	}

	fail := func(err error) error {
		if created {
			_ = m.DeleteLink(labEnd)
		}
		return err
	}
	// Refreshing an existing pair re-applies the same MAC and enslavements.
	if err := m.setUplinkMAC(hostEnd, mac); err != nil {
		return fail(err)
	}
	if err := m.AttachInterface(labEnd, labBridge); err != nil {
		return fail(err)
	}
	if err := m.AttachHostUplink(hostEnd, uplink); err != nil {
		return fail(err)
	}

	return nil
}

// setUplinkMAC assigns the stable host-side MAC before the link is enslaved.
func (m *Manager) setUplinkMAC(link, mac string) error {
	if err := validateOwnedLinkName(link); err != nil {
		return err
	}
	if output, err := m.Run("ip", "link", "set", "dev", link, "address", mac); err != nil {
		return fmt.Errorf("set uplink %s address: %s: %w", link, strings.TrimSpace(string(output)), err)
	}

	return nil
}

// CreateTap creates a tap owned by the unprivileged VM user and attaches it.
func (m *Manager) CreateTap(tap, bridge string) error {
	return m.CreateTapAs(tap, bridge, m.VMUser)
}

// CreateTapAs creates a tap owned by owner and attaches it. owner may be a
// user name or a numeric uid: iproute2 resolves a missing account name as an
// integer, which lets the agent bind a tap to a per-lab uid without a passwd
// entry.
func (m *Manager) CreateTapAs(tap, bridge, owner string) error {
	if err := validateOwnedLinkName(tap); err != nil {
		return err
	}
	if bridge != "" {
		if err := validateOwnedLinkName(bridge); err != nil {
			return err
		}
	}
	m.DeleteLink(tap)

	args := []string{"tuntap", "add", "dev", tap, "mode", "tap"}
	if owner != "" {
		args = append(args, "user", owner)
	}
	if output, err := m.Run("ip", args...); err != nil {
		return fmt.Errorf("create tap %s: %s: %w", tap, strings.TrimSpace(string(output)), err)
	}
	if bridge != "" {
		if m.Backend == BackendOVS {
			if output, err := m.Run("ovs-vsctl", "--may-exist", "add-port", bridge, tap); err != nil {
				m.DeleteLink(tap)
				return fmt.Errorf("attach tap %s to %s: %s: %w", tap, bridge, strings.TrimSpace(string(output)), err)
			}
		} else {
			if output, err := m.Run("ip", "link", "set", "dev", tap, "master", bridge); err != nil {
				m.DeleteLink(tap)
				return fmt.Errorf("attach tap %s to %s: %s: %w", tap, bridge, strings.TrimSpace(string(output)), err)
			}
			m.applyPortForwarding(bridge, tap)
		}
	}
	if output, err := m.Run("ip", "link", "set", "dev", tap, "up"); err != nil {
		m.DeleteLink(tap)
		return fmt.Errorf("bring tap %s up: %s: %w", tap, strings.TrimSpace(string(output)), err)
	}

	return nil
}

// AttachInterface attaches an existing interface to a lab bridge using the
// configured backend, applies the same per-port forwarding mask as CreateTap,
// and brings the link up. Container nodes use it for the host end of a veth
// pair; TeraLab remains the sole owner of lab bridges.
func (m *Manager) AttachInterface(link, bridge string) error {
	if err := validateOwnedLinkName(link); err != nil {
		return err
	}
	if bridge != "" {
		if err := validateOwnedLinkName(bridge); err != nil {
			return err
		}
		if m.Backend == BackendOVS {
			if output, err := m.Run("ovs-vsctl", "--may-exist", "add-port", bridge, link); err != nil {
				return fmt.Errorf("attach %s to %s: %s: %w", link, bridge, strings.TrimSpace(string(output)), err)
			}
		} else {
			if output, err := m.Run("ip", "link", "set", "dev", link, "master", bridge); err != nil {
				return fmt.Errorf("attach %s to %s: %s: %w", link, bridge, strings.TrimSpace(string(output)), err)
			}
			m.applyPortForwarding(bridge, link)
		}
	}
	if output, err := m.Run("ip", "link", "set", "dev", link, "up"); err != nil {
		return fmt.Errorf("bring %s up: %s: %w", link, strings.TrimSpace(string(output)), err)
	}

	return nil
}

// AttachHostUplink enslaves the host-side end of a TeraLab-owned veth pair to
// an allowlisted operator-owned Linux bridge and brings it up. This is the
// only path that touches a host bridge: it deliberately does not call
// AttachInterface (which applies lab-bridge forwarding masks) and writes no
// sysfs attributes on the host bridge, its ports or its addressing state.
func (m *Manager) AttachHostUplink(link, hostBridge string) error {
	if err := validateOwnedLinkName(link); err != nil {
		return err
	}
	if err := ValidateHostUplinkName(hostBridge); err != nil {
		return err
	}
	if !m.hostUplinkAllowed(hostBridge) {
		return hostUplinkError("", hostBridge, "is not configured")
	}
	isBridge, err := m.linuxBridgeState(hostBridge)
	if err != nil {
		return fmt.Errorf("inspect host uplink %q: cannot check bridge state", hostBridge)
	}
	if !isBridge {
		return hostUplinkError("", hostBridge, "is not an existing Linux bridge")
	}
	if output, err := m.Run("ip", "link", "set", "dev", link, "master", hostBridge); err != nil {
		return fmt.Errorf("attach uplink %s to %s: %s: %w", link, hostBridge, strings.TrimSpace(string(output)), err)
	}
	if output, err := m.Run("ip", "link", "set", "dev", link, "up"); err != nil {
		return fmt.Errorf("bring uplink %s up: %s: %w", link, strings.TrimSpace(string(output)), err)
	}

	return nil
}

// DeleteLink removes a TeraLab-owned link and tolerates an already-missing
// device. Host links (eth0, br0, docker0, ...) are never touched; a future
// administrative cleanup helper must be a separate, explicit function.
func (m *Manager) DeleteLink(name string) error {
	if err := validateOwnedLinkName(name); err != nil {
		return err
	}
	if m.Backend == BackendOVS {
		// Deleting a nonexistent bridge or port is a no-op with --if-exists.
		_, _ = m.Run("ovs-vsctl", "--if-exists", "del-br", name)
		_, _ = m.Run("ovs-vsctl", "--if-exists", "del-port", name)
	}
	output, err := m.Run("ip", "link", "delete", name)
	if err != nil && !strings.Contains(strings.ToLower(string(output)), "cannot find device") {
		return fmt.Errorf("delete link %s: %s: %w", name, strings.TrimSpace(string(output)), err)
	}

	return nil
}

// CleanupLab removes lab-owned links whose names start with the lab tag,
// sparing every link the caller still needs.
func (m *Manager) CleanupLab(labID string, keep map[string]bool) ([]string, error) {
	prefix := "tl" + LabTag(labID)
	return m.removeLinksByPrefix(prefix, keep)
}

// CleanupStale removes TeraLab-owned links that are not in the keep set.
func (m *Manager) CleanupStale(keep map[string]bool) ([]string, error) {
	return m.removeLinksByPrefix("tl", keep)
}

// ListOwned returns all TeraLab-owned link names.
func (m *Manager) ListOwned() ([]string, error) {
	entries, err := os.ReadDir(m.SysClassNet)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil, nil
		}
		return nil, err
	}

	names := make([]string, 0, len(entries))
	for _, entry := range entries {
		if strings.HasPrefix(entry.Name(), "tl") {
			names = append(names, entry.Name())
		}
	}
	sort.Strings(names)

	return names, nil
}

// LinkExists reports whether a network device currently exists.
func (m *Manager) LinkExists(name string) bool {
	return m.linkExists(name)
}

func (m *Manager) linkExists(name string) bool {
	if err := ValidateLinkName(name); err != nil {
		return false
	}
	_, err := m.stat(filepath.Join(m.SysClassNet, name))

	return err == nil
}

// stat is the injectable sysfs stat used by bridge detection and link checks.
func (m *Manager) stat(path string) (os.FileInfo, error) {
	if m.Stat != nil {
		return m.Stat(path)
	}
	return os.Stat(path)
}

func (m *Manager) writeSysfs(link, suffix, value string) error {
	path := filepath.Join(m.SysClassNet, link, filepath.FromSlash(suffix))
	if err := os.WriteFile(path, []byte(value), 0o644); err != nil {
		return fmt.Errorf("configure %s/%s: %w", link, suffix, err)
	}

	return nil
}

func (m *Manager) removeLinksByPrefix(prefix string, keep map[string]bool) ([]string, error) {
	owned, err := m.ListOwned()
	if err != nil {
		return nil, err
	}

	removed := make([]string, 0)
	var firstErr error
	for _, name := range owned {
		if !strings.HasPrefix(name, prefix) {
			continue
		}
		if keep != nil && keep[name] {
			continue
		}
		if err := m.DeleteLink(name); err != nil {
			if firstErr == nil {
				firstErr = err
			}
			continue
		}
		removed = append(removed, name)
	}

	return removed, firstErr
}
