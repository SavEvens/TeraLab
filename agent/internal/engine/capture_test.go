// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"io"
	"log/slog"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/network"
)

func captureTestManager(t *testing.T) *Manager {
	t.Helper()
	cfg := config.Config{
		RunDir:         t.TempDir(),
		ImagesDir:      t.TempDir(),
		StateDir:       t.TempDir(),
		NetworkBackend: network.BackendLinux,
		PerLabUID:      true,
		LabUIDFirst:    200000,
		LabUIDSlots:    8,
	}
	return NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
}

func runningCaptureNode(manager *Manager, id, labID string, engineName string, bridges ...string) *Node {
	spec := Spec{
		ID: id, LabID: labID, Name: "R1", Engine: engineName,
		Ethernet: len(bridges), Networks: append([]string(nil), bridges...),
	}
	taps := make([]string, 0, len(bridges))
	for index := range bridges {
		taps = append(taps, spec.TapName(index))
	}
	node := &Node{
		Spec: spec, Taps: taps, State: "running",
		LabUID: 200001, LabGID: 200001,
		RunDir: filepath.Join(manager.runRoot(), shortPathComponent(labID), id),
		Done:   make(chan struct{}),
	}
	manager.nodes[id] = node
	return node
}

func TestCaptureTargetEveryEngineAndDockerVeth(t *testing.T) {
	for _, engineName := range Engines {
		t.Run(engineName, func(t *testing.T) {
			manager := captureTestManager(t)
			bridge := network.BridgeName("lab-1", "net-1")
			runningCaptureNode(manager, "node-1", "lab-1", engineName, bridge)

			target, err := manager.CaptureTarget("node-1", 0)
			if err != nil {
				t.Fatalf("CaptureTarget: %v", err)
			}
			wantTap := network.TapName("lab-1", "node-1", 0)
			if target.Tap != wantTap || target.Bridge != bridge || target.LabID != "lab-1" {
				t.Fatalf("unexpected target: %#v", target)
			}
			if target.LabUID != 200001 || target.LabGID != 200001 || target.Engine != engineName {
				t.Fatalf("unexpected identity: %#v", target)
			}
			if target.PrivateDir == "" || target.RunDir == "" {
				t.Fatalf("target must carry trusted directories: %#v", target)
			}
			if !network.OwnsLinkName(target.Tap) {
				t.Fatalf("tap is not TeraLab-owned: %q", target.Tap)
			}
		})
	}
}

func TestCaptureTargetRejectsBadStateAndIndices(t *testing.T) {
	manager := captureTestManager(t)
	bridge := network.BridgeName("lab-1", "net-1")
	node := runningCaptureNode(manager, "node-1", "lab-1", "qemu", bridge, bridge)

	cases := []struct {
		name  string
		node  string
		index int
		want  error
	}{
		{name: "unknown node", node: "missing", index: 0, want: ErrCaptureTargetNotFound},
		{name: "empty node", node: "", index: 0, want: ErrCaptureTargetNotFound},
		{name: "negative index", node: "node-1", index: -1, want: ErrCaptureTargetNotFound},
		{name: "out of range", node: "node-1", index: 2, want: ErrCaptureTargetInterface},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			if _, err := manager.CaptureTarget(testCase.node, testCase.index); !errors.Is(err, testCase.want) {
				t.Fatalf("error = %v, want %v", err, testCase.want)
			}
		})
	}

	node.State = "stopped"
	if _, err := manager.CaptureTarget("node-1", 0); !errors.Is(err, ErrCaptureTargetNotFound) {
		t.Fatalf("stopped node: %v", err)
	}
	node.State = "running"
	node.Spec.Networks[0] = ""
	if _, err := manager.CaptureTarget("node-1", 0); !errors.Is(err, ErrCaptureTargetInterface) {
		t.Fatalf("disconnected interface: %v", err)
	}
	node.Spec.Networks[0] = bridge
	node.Taps[0] = "eth0"
	if _, err := manager.CaptureTarget("node-1", 0); !errors.Is(err, ErrCaptureTargetInterface) {
		t.Fatalf("tap mismatch: %v", err)
	}
}

func TestCaptureTargetRejectsForeignTLBridge(t *testing.T) {
	manager := captureTestManager(t)
	// A valid-looking tl bridge of another lab must not become this lab's
	// capture target even though it passes ValidateLinkName.
	foreign := network.BridgeName("lab-2", "net-1")
	runningCaptureNode(manager, "node-1", "lab-1", "qemu", foreign)
	if _, err := manager.CaptureTarget("node-1", 0); !errors.Is(err, ErrCaptureTargetInterface) {
		t.Fatalf("foreign tl bridge accepted: %v", err)
	}
}

func TestCaptureTargetTracksLabBinding(t *testing.T) {
	manager := captureTestManager(t)
	bridge := network.BridgeName("lab-1", "net-1")
	runningCaptureNode(manager, "node-1", "lab-1", "docker", bridge)
	target, err := manager.CaptureTarget("node-1", 0)
	if err != nil {
		t.Fatalf("CaptureTarget: %v", err)
	}
	// A caller claiming another lab must be rejected by the trusted lab id.
	if target.LabID == "lab-2" {
		t.Fatal("capture target must keep the canonical lab id")
	}
	if target.NodeID != "node-1" || target.Tap != network.TapName("lab-1", "node-1", 0) {
		t.Fatalf("cross-lab binding leaked: %#v", target)
	}
}

type recordingCaptureHook struct {
	mu    sync.Mutex
	nodes []string
}

func (r *recordingCaptureHook) OnCaptureInvalidated(nodeID string) {
	r.mu.Lock()
	r.nodes = append(r.nodes, nodeID)
	r.mu.Unlock()
}

func (r *recordingCaptureHook) calls() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return append([]string(nil), r.nodes...)
}

func TestCaptureLifecycleHookOnNodeInvalidation(t *testing.T) {
	manager := captureTestManager(t)
	hook := &recordingCaptureHook{}
	manager.RegisterCaptureLifecycle(hook)
	bridge := network.BridgeName("lab-1", "net-1")
	runningCaptureNode(manager, "node-1", "lab-1", "qemu", bridge)

	manager.notifyCaptureInvalidated("node-1")
	manager.notifyCaptureInvalidated("")
	calls := hook.calls()
	if len(calls) != 1 || calls[0] != "node-1" {
		t.Fatalf("hook calls = %v, want [node-1]", calls)
	}
}

func TestTouchCaptureActivity(t *testing.T) {
	manager := captureTestManager(t)
	bridge := network.BridgeName("lab-1", "net-1")
	node := runningCaptureNode(manager, "node-1", "lab-1", "qemu", bridge)
	previous := time.Time{}
	node.LastActivity = previous
	manager.TouchCaptureActivity("node-1")
	if !node.LastActivity.After(previous) {
		t.Fatal("capture activity was not recorded")
	}
	manager.TouchCaptureActivity("missing")
}
