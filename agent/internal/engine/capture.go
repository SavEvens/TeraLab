// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"strings"

	"github.com/SavEvens/TeraLab/agent/internal/network"
)

// CaptureTarget is the trusted, read-only description of one capture point.
// It is returned only to trusted agent code: it is never part of node status,
// RPC results or any other API response. It deliberately carries no executable
// path, no command arguments and no host interface name supplied by a caller.
type CaptureTarget struct {
	NodeID string
	LabID  string
	// Tap is the agent-derived tap (QEMU/VPCS/Dynamips/IOL) or the host end of
	// the Docker veth. Both use Spec.TapName(index).
	Tap string
	// Bridge is the canonical lab-owned bridge the interface is attached to.
	Bridge string
	// LabUID/LabGID are the numeric identity the lab's engines run as.
	LabUID uint32
	LabGID uint32
	// RunDir is the node run directory; PrivateDir is the lab's private tmp.
	// A capture process never writes capture files into either directory.
	RunDir     string
	PrivateDir string
	// Engine is the canonical engine name; Docker shares the tap naming path.
	Engine string
}

var (
	// ErrCaptureTargetNotFound covers unknown and stopped nodes. The agent
	// maps both to generic safe errors at the RPC boundary.
	ErrCaptureTargetNotFound = errors.New("capture target node is not running")
	// ErrCaptureTargetInterface covers bad indices and disconnected links.
	ErrCaptureTargetInterface = errors.New("capture target interface is unavailable")
)

// CaptureTarget resolves one canonical interface of a running node. Every
// value is derived from trusted in-memory engine state: no caller-supplied
// tap, ifname, bridge or executable path is ever accepted. It revalidates the
// running state, the interface position, the deterministic tap name and the
// lab ownership of both tap and bridge, so a foreign "tl*" link cannot be
// captured even if a caller guessed its name.
func (m *Manager) CaptureTarget(nodeID string, index int) (CaptureTarget, error) {
	if nodeID == "" || !idPattern.MatchString(nodeID) || index < 0 {
		return CaptureTarget{}, ErrCaptureTargetNotFound
	}
	m.mu.Lock()
	node, ok := m.nodes[nodeID]
	if !ok || node.State != "running" {
		m.mu.Unlock()
		return CaptureTarget{}, ErrCaptureTargetNotFound
	}
	spec := node.Spec
	taps := append([]string(nil), node.Taps...)
	runDir := node.RunDir
	labUID, labGID := node.LabUID, node.LabGID
	m.mu.Unlock()

	if index >= len(spec.Networks) || index >= len(taps) {
		return CaptureTarget{}, ErrCaptureTargetInterface
	}
	bridge := spec.Networks[index]
	if bridge == "" {
		return CaptureTarget{}, ErrCaptureTargetInterface
	}
	// The engine validated lab ownership at start time; repeat it here so a
	// stale record or a foreign tl-prefixed link can never be a target.
	if !network.OwnsLinkName(bridge) || !strings.HasPrefix(bridge, "tl"+network.LabTag(spec.LabID)) {
		return CaptureTarget{}, ErrCaptureTargetInterface
	}
	tap := spec.TapName(index)
	if taps[index] != tap || !network.OwnsLinkName(tap) {
		return CaptureTarget{}, ErrCaptureTargetInterface
	}

	return CaptureTarget{
		NodeID:     nodeID,
		LabID:      spec.LabID,
		Tap:        tap,
		Bridge:     bridge,
		LabUID:     labUID,
		LabGID:     labGID,
		RunDir:     runDir,
		PrivateDir: m.privateTmpDir(spec),
		Engine:     spec.Engine,
	}, nil
}

// TouchCaptureActivity refreshes the node's activity clock while a capture is
// connected, so the idle sweeper never wipes an actively watched lab. Hard
// guest expiry and the capture duration limit still apply.
func (m *Manager) TouchCaptureActivity(nodeID string) {
	m.touchActivity(nodeID)
}

// CaptureLifecycle is notified when the engine invalidates a node. The
// composition root registers the capture manager here; the engine package
// never imports the capture package, so there is no dependency cycle.
type CaptureLifecycle interface {
	OnCaptureInvalidated(nodeID string)
}

func (m *Manager) RegisterCaptureLifecycle(hook CaptureLifecycle) {
	m.mu.Lock()
	m.captureHook = hook
	m.mu.Unlock()
}

// notifyCaptureInvalidated is idempotent from the engine's point of view: the
// capture manager owns deduplication and cleanup. It runs before taps are
// removed on stop/wipe and whenever exit or reconciliation invalidates a node.
func (m *Manager) notifyCaptureInvalidated(nodeID string) {
	if nodeID == "" {
		return
	}
	m.mu.Lock()
	hook := m.captureHook
	m.mu.Unlock()
	if hook != nil {
		hook.OnCaptureInvalidated(nodeID)
	}
}

// CaptureTargetError maps a target resolution error to a stable agent error
// code without exposing the underlying reason to a remote caller.
func CaptureTargetError(err error) string {
	switch {
	case errors.Is(err, ErrCaptureTargetNotFound):
		return "not_running"
	case errors.Is(err, ErrCaptureTargetInterface):
		return "interface_unavailable"
	default:
		return "capture_failed"
	}
}

// captureTargetErr wraps an error with a stable prefix for agent logs. It
// never includes a caller-supplied tap or filter string.
func captureTargetErr(err error) error {
	return fmt.Errorf("capture target: %w", err)
}
