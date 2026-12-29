// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/network"
)

func newB2TestManager(t *testing.T, slots int) (*Manager, func() []string) {
	t.Helper()
	cfg := perLabTestConfig(t, slots)
	manager := NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
	manager.net.SysClassNet = t.TempDir()
	var mu sync.Mutex
	deleted := []string{}
	manager.net.Run = func(name string, args ...string) ([]byte, error) {
		if name == "ip" && len(args) >= 3 && args[0] == "link" && args[1] == "delete" {
			mu.Lock()
			deleted = append(deleted, args[2])
			mu.Unlock()
		}
		return nil, nil
	}
	t.Cleanup(manager.Shutdown)

	return manager, func() []string {
		mu.Lock()
		defer mu.Unlock()
		return append([]string(nil), deleted...)
	}
}

func b2StartCommand(command *exec.Cmd) error {
	command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	return command.Start()
}

func b2QEMUBlockSpec(id, labID string) Spec {
	spec := Spec{
		ID:       id,
		LabID:    labID,
		Name:     id,
		Ethernet: 1,
		Networks: []string{network.BridgeName(labID, "0")},
	}
	spec.Normalize()
	return spec
}

// TestConcurrentStartsForSameNodeIDSpawnOnce is the HIGH-06 regression:
// distinct Start calls for the same node ID must reserve the ID and reject the
// duplicate instead of launching two engines.
func TestConcurrentStartsForSameNodeIDReservation(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })

	t.Run("different labs same node id", func(t *testing.T) {
		manager, _ := newB2TestManager(t, 4)
		manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
		spawnStarted := make(chan struct{})
		release := make(chan struct{})
		var releaseOnce sync.Once
		releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
		t.Cleanup(releaseSpawn)
		var spawns atomic.Int32
		duplicateErr := errors.New("unexpected duplicate spawn")
		engineSpawn = func(command *exec.Cmd) error {
			if spawns.Add(1) > 1 {
				return duplicateErr
			}
			close(spawnStarted)
			<-release
			return b2StartCommand(command)
		}

		first := b2QEMUBlockSpec("dup-node", "lab-a")
		second := b2QEMUBlockSpec("dup-node", "lab-b")
		type result struct {
			info NodeInfo
			err  error
		}
		firstDone := make(chan result, 1)
		go func() {
			info, err := manager.Start(first)
			firstDone <- result{info, err}
		}()
		select {
		case <-spawnStarted:
		case <-time.After(3 * time.Second):
			t.Fatal("first start did not reach spawn")
		}

		secondInfo, secondErr := manager.Start(second)
		if secondErr == nil || !strings.Contains(secondErr.Error(), "already running") {
			t.Fatalf("duplicate start must be rejected as already running, got info=%+v err=%v", secondInfo, secondErr)
		}
		if got := spawns.Load(); got != 1 {
			t.Fatalf("duplicate start spawned %d engines, want 1", got)
		}
		releaseSpawn()
		firstResult := <-firstDone
		if firstResult.err != nil {
			t.Fatalf("first start failed: %v", firstResult.err)
		}
		if _, err := manager.Status(first.ID); err != nil {
			t.Fatalf("first node not registered: %v", err)
		}
	})

	t.Run("same lab same spec", func(t *testing.T) {
		manager, _ := newB2TestManager(t, 4)
		manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
		spawnStarted := make(chan struct{})
		release := make(chan struct{})
		var releaseOnce sync.Once
		releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
		t.Cleanup(releaseSpawn)
		var spawns atomic.Int32
		duplicateErr := errors.New("unexpected duplicate spawn")
		engineSpawn = func(command *exec.Cmd) error {
			if spawns.Add(1) > 1 {
				return duplicateErr
			}
			close(spawnStarted)
			<-release
			return b2StartCommand(command)
		}
		spec := b2QEMUBlockSpec("dup-same", "lab-same")
		type result struct {
			info NodeInfo
			err  error
		}
		firstDone := make(chan result, 1)
		go func() {
			info, err := manager.Start(spec)
			firstDone <- result{info, err}
		}()
		select {
		case <-spawnStarted:
		case <-time.After(3 * time.Second):
			t.Fatal("first start did not reach spawn")
		}
		secondDone := make(chan result, 1)
		go func() {
			info, err := manager.Start(spec)
			secondDone <- result{info, err}
		}()
		// Let the second Start pass its pre-lock precheck and block on the lab
		// lock while the first is still inside spawn.
		time.Sleep(100 * time.Millisecond)
		releaseSpawn()
		firstResult := <-firstDone
		secondResult := <-secondDone
		successes := 0
		already := 0
		for _, item := range []result{firstResult, secondResult} {
			switch {
			case item.err == nil:
				successes++
			case strings.Contains(item.err.Error(), "already running"):
				already++
			default:
				t.Fatalf("unexpected start error: %v", item.err)
			}
		}
		if successes != 1 || already != 1 {
			t.Fatalf("successes=%d already=%d, want 1/1 (errs %v / %v)", successes, already, firstResult.err, secondResult.err)
		}
		if got := spawns.Load(); got != 1 {
			t.Fatalf("concurrent starts spawned %d engines, want 1", got)
		}
	})
}

// TestWipeDuringStartPreservesNewRunState is the HIGH-05 regression for Wipe
// while a new Start holds the node's run directory and uid reservation.
func TestWipeDuringStartPreservesNewRunState(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager, _ := newB2TestManager(t, 1)
	manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
	spec := b2QEMUBlockSpec("node-a", "lab-a")

	engineSpawn = b2StartCommand
	if _, err := manager.Start(spec); err != nil {
		t.Fatalf("initial start: %v", err)
	}
	if err := manager.Stop(spec.ID); err != nil {
		t.Fatalf("initial stop: %v", err)
	}

	spawnStarted := make(chan struct{})
	release := make(chan struct{})
	var releaseOnce sync.Once
	releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
	t.Cleanup(releaseSpawn)
	var once sync.Once
	engineSpawn = func(command *exec.Cmd) error {
		once.Do(func() { close(spawnStarted) })
		<-release
		return b2StartCommand(command)
	}
	startDone := make(chan error, 1)
	go func() {
		_, err := manager.Start(spec)
		startDone <- err
	}()
	select {
	case <-spawnStarted:
	case <-time.After(3 * time.Second):
		t.Fatal("restart did not reach spawn")
	}
	wipeDone := make(chan error, 1)
	go func() { wipeDone <- manager.Wipe(spec.ID) }()
	// Let Wipe take its snapshot and either run (bug) or serialize on the
	// in-flight Start's ownership lock.
	var wipeErr error
	wipeFinished := false
	select {
	case wipeErr = <-wipeDone:
		wipeFinished = true
	case <-time.After(300 * time.Millisecond):
	}
	releaseSpawn()
	if err := <-startDone; err != nil {
		t.Fatalf("restart failed: %v", err)
	}
	if !wipeFinished {
		wipeErr = <-wipeDone
	}
	_ = wipeErr

	runDir := manager.runDirFor(spec.ID, spec.LabID)
	if _, err := os.Stat(runDir); err != nil {
		t.Fatalf("in-flight start run directory was removed by Wipe: %v", err)
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-other", LabID: "lab-other"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("in-flight start uid reservation was released by Wipe: %v", err)
	}
}

func TestCleanupAndReconcileDuringStartPreserveRunState(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })

	t.Run("cleanup lab keeps in-flight start links", func(t *testing.T) {
		manager, deleted := newB2TestManager(t, 1)
		manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
		spec := b2QEMUBlockSpec("node-clean", "lab-clean")
		bridge := network.BridgeName(spec.LabID, "0")
		tap := spec.TapName(0)
		stale := network.BridgeName(spec.LabID, "1")
		createTestLinks(t, manager.net.SysClassNet, bridge, tap, stale)

		spawnStarted := make(chan struct{})
		release := make(chan struct{})
		var releaseOnce sync.Once
		releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
		t.Cleanup(releaseSpawn)
		var once sync.Once
		engineSpawn = func(command *exec.Cmd) error {
			once.Do(func() { close(spawnStarted) })
			<-release
			return b2StartCommand(command)
		}
		startDone := make(chan error, 1)
		go func() {
			_, err := manager.Start(spec)
			startDone <- err
		}()
		select {
		case <-spawnStarted:
		case <-time.After(3 * time.Second):
			t.Fatal("start did not reach spawn")
		}
		baselineDeletes := len(deleted())
		cleanupDone := make(chan error, 1)
		go func() {
			_, err := manager.CleanupLab(spec.LabID)
			cleanupDone <- err
		}()
		var cleanupErr error
		cleanupFinished := false
		select {
		case cleanupErr = <-cleanupDone:
			cleanupFinished = true
		case <-time.After(300 * time.Millisecond):
		}
		releaseSpawn()
		if err := <-startDone; err != nil {
			t.Fatalf("start failed: %v", err)
		}
		if !cleanupFinished {
			cleanupErr = <-cleanupDone
		}
		if cleanupErr != nil {
			t.Fatalf("cleanup failed: %v", cleanupErr)
		}
		allDeletes := deleted()
		if baselineDeletes > len(allDeletes) {
			baselineDeletes = 0
		}
		calls := allDeletes[baselineDeletes:]
		for _, name := range []string{tap, bridge} {
			if contains(calls, name) {
				t.Fatalf("cleanup during start removed live link %s: %v", name, calls)
			}
		}
		if !contains(calls, stale) {
			t.Fatalf("stale lab link was not removed: %v", calls)
		}
	})

	t.Run("reconcile keeps in-flight run dir and slot", func(t *testing.T) {
		manager, _ := newB2TestManager(t, 1)
		manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
		spec := b2QEMUBlockSpec("node-rec", "lab-rec")
		spawnStarted := make(chan struct{})
		release := make(chan struct{})
		var releaseOnce sync.Once
		releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
		t.Cleanup(releaseSpawn)
		var once sync.Once
		engineSpawn = func(command *exec.Cmd) error {
			once.Do(func() { close(spawnStarted) })
			<-release
			return b2StartCommand(command)
		}
		startDone := make(chan error, 1)
		go func() {
			_, err := manager.Start(spec)
			startDone <- err
		}()
		select {
		case <-spawnStarted:
		case <-time.After(3 * time.Second):
			t.Fatal("start did not reach spawn")
		}
		reconcileDone := make(chan error, 1)
		go func() {
			_, err := manager.Reconcile([]string{})
			reconcileDone <- err
		}()
		var reconcileErr error
		reconcileFinished := false
		select {
		case reconcileErr = <-reconcileDone:
			reconcileFinished = true
		case <-time.After(300 * time.Millisecond):
		}
		releaseSpawn()
		if err := <-startDone; err != nil {
			t.Fatalf("start failed: %v", err)
		}
		if !reconcileFinished {
			reconcileErr = <-reconcileDone
		}
		if reconcileErr != nil {
			t.Fatalf("reconcile failed: %v", reconcileErr)
		}
		if _, err := os.Stat(manager.runDirFor(spec.ID, spec.LabID)); err != nil {
			t.Fatalf("reconcile removed in-flight start run directory: %v", err)
		}
		if _, err := manager.labIdentityFor(Spec{ID: "node-other", LabID: "lab-other"}); !errors.Is(err, ErrEngineUnavailable) {
			t.Fatalf("reconcile released in-flight start uid reservation: %v", err)
		}
	})
}

func TestUnrelatedLabProgressesWhileStartBlocked(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager, _ := newB2TestManager(t, 2)
	manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
	spawnStarted := make(chan struct{})
	release := make(chan struct{})
	var releaseOnce sync.Once
	releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
	// Defer release via cleanup so a failing assertion cannot strand the first
	// start goroutine.
	t.Cleanup(releaseSpawn)
	var spawns atomic.Int32
	engineSpawn = func(command *exec.Cmd) error {
		if spawns.Add(1) == 1 {
			close(spawnStarted)
			<-release
		}
		return b2StartCommand(command)
	}
	blocked := b2QEMUBlockSpec("node-blocked", "lab-blocked")
	blockedDone := make(chan error, 1)
	go func() {
		_, err := manager.Start(blocked)
		blockedDone <- err
	}()
	select {
	case <-spawnStarted:
	case <-time.After(3 * time.Second):
		t.Fatal("blocked start did not reach spawn")
	}
	other := b2QEMUBlockSpec("node-other", "lab-other")
	if _, err := manager.Start(other); err != nil {
		releaseSpawn()
		t.Fatalf("unrelated lab start was blocked by another lab's spawn wait: %v", err)
	}
	releaseSpawn()
	if err := <-blockedDone; err != nil {
		t.Fatalf("blocked start failed: %v", err)
	}
}

// TestActiveHostUplinksSurviveReconcileAndCleanup is the HIGH-07 regression:
// both ends of an ensured host-uplink veth pair stay in the keep-set for the
// owning active network while stale lab links are still removed.
func TestActiveHostUplinksSurviveReconcileAndCleanup(t *testing.T) {
	newUplinkFixture := func(t *testing.T) (*Manager, string, []string, func() []string) {
		t.Helper()
		manager, deleted := newCleanupTestManager(t)
		manager.cfg.StateDir = t.TempDir()
		manager.net.HostUplinks = map[string]bool{"br0": true}
		hostBridge := filepath.Join(manager.net.SysClassNet, "br0")
		if err := os.MkdirAll(filepath.Join(hostBridge, "bridge"), 0o755); err != nil {
			t.Fatal(err)
		}
		labBridge := network.BridgeName("lab-1", "3")
		if err := os.MkdirAll(filepath.Join(manager.net.SysClassNet, labBridge, "bridge"), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.MkdirAll(filepath.Join(manager.net.SysClassNet, labBridge, "brif"), 0o755); err != nil {
			t.Fatal(err)
		}
		netSpec := network.Network{ID: "3", Name: "U", Type: network.NetworkTypeHost, Uplink: "br0"}
		if _, err := manager.EnsureLab("lab-1", []network.Network{netSpec}); err != nil {
			t.Fatalf("ensure lab: %v", err)
		}
		*deleted = nil

		bridge := network.BridgeName("lab-1", "3")
		tap := network.TapName("lab-1", "node-1", 0)
		labEnd := network.UplinkName("lab-1", "3")
		hostEnd := network.UplinkPeerName("lab-1", "3")
		stale := network.BridgeName("lab-1", "9")
		createTestLinks(t, manager.net.SysClassNet, bridge, tap, labEnd, hostEnd, stale)
		spec := Spec{
			ID:       "node-1",
			LabID:    "lab-1",
			Name:     "R1",
			Engine:   "qemu",
			Ethernet: 1,
			Networks: []string{bridge},
		}
		spec.Normalize()
		manager.nodes[spec.ID] = &Node{Spec: spec, Taps: []string{tap}, State: "running"}

		return manager, stale, []string{bridge, tap, labEnd, hostEnd}, func() []string {
			return append([]string(nil), *deleted...)
		}
	}

	t.Run("reconcile", func(t *testing.T) {
		manager, stale, live, deleted := newUplinkFixture(t)
		result, err := manager.Reconcile(nil)
		if err != nil {
			t.Fatalf("reconcile: %v", err)
		}
		calls := deleted()
		for _, name := range live {
			if contains(calls, name) || contains(result.RemovedLinks, name) {
				t.Fatalf("live link %s was removed by reconcile: calls=%v result=%v", name, calls, result.RemovedLinks)
			}
		}
		if !contains(calls, stale) || !contains(result.RemovedLinks, stale) {
			t.Fatalf("stale lab link was not removed: calls=%v result=%v", calls, result.RemovedLinks)
		}
	})

	t.Run("cleanup lab", func(t *testing.T) {
		manager, _, live, deleted := newUplinkFixture(t)
		if _, err := manager.CleanupLab("lab-1"); err != nil {
			t.Fatalf("cleanup lab: %v", err)
		}
		calls := deleted()
		for _, name := range live {
			if contains(calls, name) {
				t.Fatalf("live link %s was removed by CleanupLab: %v", name, calls)
			}
		}
	})
}

// TestDynamipsRejectsMismatchedConsoleListener is the lead 9 regression:
// readiness must verify the intended engine owns the console listener, not
// merely that something accepted a loopback TCP connection.
func TestDynamipsRejectsMismatchedConsoleListener(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager := newDiskTestManager(t, "/bin/true")
	manager.cfg.DynamipsBinary = writeFakeExecutable(t, t.TempDir(), "dynamips-sleep", "exec sleep 30")
	image := filepath.Join(manager.cfg.ImagesDir, "ios.bin")
	if err := os.WriteFile(image, []byte("ios"), 0o600); err != nil {
		t.Fatal(err)
	}
	spec := Spec{
		ID:       "node-dyn",
		LabID:    "lab-dyn",
		Name:     "D",
		Engine:   "dynamips",
		Platform: "c7200",
		Image:    image,
		Ethernet: 1,
		Networks: []string{network.BridgeName("lab-dyn", "0")},
	}
	spec.Normalize()

	var listener net.Listener
	t.Cleanup(func() {
		if listener != nil {
			_ = listener.Close()
		}
	})
	engineSpawn = func(command *exec.Cmd) error {
		port := 0
		for index, arg := range command.Args {
			if arg == "-T" && index+1 < len(command.Args) {
				port, _ = strconv.Atoi(command.Args[index+1])
			}
		}
		if port == 0 {
			return errors.New("dynamips command line did not carry -T")
		}
		bound, err := net.Listen("tcp", fmt.Sprintf("127.0.0.1:%d", port))
		if err != nil {
			return fmt.Errorf("bind mismatched listener on %d: %w", port, err)
		}
		listener = bound
		return b2StartCommand(command)
	}

	if info, err := manager.Start(spec); err == nil {
		t.Fatalf("a mismatched loopback listener was accepted as the Dynamips console: %+v", info)
	}
	if _, err := manager.Status(spec.ID); err == nil {
		t.Fatal("a node with a mismatched console listener must not be registered")
	}
}

func TestSiblingWipeDuringStartIsSerialized(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager, _ := newB2TestManager(t, 1)
	manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
	sibling := b2QEMUBlockSpec("node-sibling", "lab-shared")

	engineSpawn = b2StartCommand
	if _, err := manager.Start(sibling); err != nil {
		t.Fatalf("start sibling: %v", err)
	}
	if err := manager.Stop(sibling.ID); err != nil {
		t.Fatalf("stop sibling: %v", err)
	}

	starting := b2QEMUBlockSpec("node-starting", "lab-shared")
	spawnStarted := make(chan struct{})
	release := make(chan struct{})
	var releaseOnce sync.Once
	releaseSpawn := func() { releaseOnce.Do(func() { close(release) }) }
	t.Cleanup(releaseSpawn)
	var once sync.Once
	engineSpawn = func(command *exec.Cmd) error {
		once.Do(func() { close(spawnStarted) })
		<-release
		return b2StartCommand(command)
	}
	startDone := make(chan error, 1)
	go func() {
		_, err := manager.Start(starting)
		startDone <- err
	}()
	select {
	case <-spawnStarted:
	case <-time.After(3 * time.Second):
		t.Fatal("start did not reach spawn")
	}
	wipeDone := make(chan error, 1)
	go func() { wipeDone <- manager.Wipe(sibling.ID) }()
	time.Sleep(100 * time.Millisecond)
	releaseSpawn()
	if err := <-startDone; err != nil {
		t.Fatalf("starting node failed: %v", err)
	}
	if err := <-wipeDone; err != nil {
		t.Fatalf("sibling wipe failed: %v", err)
	}
	if _, err := os.Stat(manager.runDirFor(starting.ID, starting.LabID)); err != nil {
		t.Fatalf("starting node run directory lost: %v", err)
	}
	if _, err := os.Stat(manager.runDirFor(sibling.ID, sibling.LabID)); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("sibling run directory survived wipe: %v", err)
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-other", LabID: "lab-other"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("shared lab slot was released while starting node runs: %v", err)
	}
}

func TestEnsuredNetworksSurviveUntilCleanup(t *testing.T) {
	manager, deleted := newCleanupTestManager(t)
	manager.cfg.StateDir = t.TempDir()
	manager.net.HostUplinks = map[string]bool{"br0": true}
	if err := os.MkdirAll(filepath.Join(manager.net.SysClassNet, "br0", "bridge"), 0o755); err != nil {
		t.Fatal(err)
	}
	labBridge := network.BridgeName("lab-1", "3")
	if err := os.MkdirAll(filepath.Join(manager.net.SysClassNet, labBridge, "bridge"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(manager.net.SysClassNet, labBridge, "brif"), 0o755); err != nil {
		t.Fatal(err)
	}
	netSpec := network.Network{ID: "3", Name: "U", Type: network.NetworkTypeHost, Uplink: "br0"}
	if _, err := manager.EnsureLab("lab-1", []network.Network{netSpec}); err != nil {
		t.Fatalf("ensure lab: %v", err)
	}
	*deleted = nil
	labEnd := network.UplinkName("lab-1", "3")
	hostEnd := network.UplinkPeerName("lab-1", "3")
	stale := network.BridgeName("lab-1", "9")
	createTestLinks(t, manager.net.SysClassNet, labBridge, labEnd, hostEnd, stale)

	// Before any node registers, reconciliation must keep the ensured network
	// and both uplink ends, while still removing unrelated stale lab links.
	result, err := manager.Reconcile(nil)
	if err != nil {
		t.Fatalf("reconcile: %v", err)
	}
	for _, name := range []string{labBridge, labEnd, hostEnd} {
		if contains(result.RemovedLinks, name) || contains(*deleted, name) {
			t.Fatalf("ensured network link %s was removed before node registration: result=%v deleted=%v", name, result.RemovedLinks, *deleted)
		}
	}
	if !contains(result.RemovedLinks, stale) {
		t.Fatalf("stale lab link was not removed: %v", result.RemovedLinks)
	}

	// An explicit lab cleanup with no running node releases the active network
	// and removes its bridge and both uplink ends.
	*deleted = nil
	if _, err := manager.CleanupLab("lab-1"); err != nil {
		t.Fatalf("cleanup lab: %v", err)
	}
	for _, name := range []string{labBridge, labEnd, hostEnd} {
		if !contains(*deleted, name) {
			t.Fatalf("stopped lab cleanup left %s behind: %v", name, *deleted)
		}
	}
}

func TestQEMUVNCRejectsMismatchedConsoleListener(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager := newDiskTestManager(t, "/bin/true")
	manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-vnc-sleep", "exec sleep 30")
	spec := Spec{
		ID:       "node-vnc",
		LabID:    "lab-vnc",
		Name:     "V",
		Engine:   "qemu",
		Console:  "vnc",
		Ethernet: 1,
		Networks: []string{network.BridgeName("lab-vnc", "0")},
	}
	spec.Normalize()

	var tcpListener net.Listener
	var unixListener net.Listener
	t.Cleanup(func() {
		if tcpListener != nil {
			_ = tcpListener.Close()
		}
		if unixListener != nil {
			_ = unixListener.Close()
		}
	})
	engineSpawn = func(command *exec.Cmd) error {
		display := -1
		monitorPath := ""
		for index, arg := range command.Args {
			if arg == "-vnc" && index+1 < len(command.Args) {
				value := strings.TrimSuffix(command.Args[index+1], ",password=on")
				value = strings.TrimPrefix(value, "127.0.0.1:")
				display, _ = strconv.Atoi(value)
			}
			if arg == "-monitor" && index+1 < len(command.Args) && strings.HasPrefix(command.Args[index+1], "unix:") {
				value := strings.TrimPrefix(command.Args[index+1], "unix:")
				if cut := strings.IndexByte(value, ','); cut >= 0 {
					value = value[:cut]
				}
				monitorPath = value
			}
		}
		if display < 0 || monitorPath == "" {
			return errors.New("qemu vnc command line missing vnc or monitor")
		}
		boundTCP, err := net.Listen("tcp", fmt.Sprintf("127.0.0.1:%d", 5900+display))
		if err != nil {
			return fmt.Errorf("bind mismatched vnc listener: %w", err)
		}
		tcpListener = boundTCP
		monitor, err := net.Listen("unix", monitorPath)
		if err != nil {
			return fmt.Errorf("bind monitor socket: %w", err)
		}
		unixListener = monitor
		go func() {
			for {
				conn, acceptErr := monitor.Accept()
				if acceptErr != nil {
					return
				}
				go func(c net.Conn) {
					defer c.Close()
					_, _ = c.Write([]byte("QEMU 8.2 monitor\n"))
					buffer := make([]byte, 256)
					_, _ = c.Read(buffer)
				}(conn)
			}
		}()
		return b2StartCommand(command)
	}

	if info, err := manager.Start(spec); err == nil {
		t.Fatalf("a mismatched VNC listener was accepted as the QEMU console: %+v", info)
	}
	if _, err := manager.Status(spec.ID); err == nil {
		t.Fatal("a node with a mismatched VNC listener must not be registered")
	}
}

func TestVPCSRejectsMismatchedUDPListener(t *testing.T) {
	originalSpawn := engineSpawn
	t.Cleanup(func() { engineSpawn = originalSpawn })
	originalTap := openTapFile
	t.Cleanup(func() { openTapFile = originalTap })
	openTapFile = func(string) (*os.File, error) {
		return os.OpenFile(os.DevNull, os.O_RDWR, 0)
	}
	manager := newDiskTestManager(t, "/bin/true")
	manager.cfg.VPCSBinary = writeFakeExecutable(t, t.TempDir(), "vpcs-sleep", "exec sleep 30")
	spec := Spec{
		ID:       "node-vpcs-mismatch",
		LabID:    "lab-vpcs-mismatch",
		Name:     "V",
		Engine:   "vpcs",
		Ethernet: 1,
		Networks: []string{network.BridgeName("lab-vpcs-mismatch", "0")},
	}
	spec.Normalize()

	var udpListener net.PacketConn
	t.Cleanup(func() {
		if udpListener != nil {
			_ = udpListener.Close()
		}
	})
	engineSpawn = func(command *exec.Cmd) error {
		port := 0
		for index, arg := range command.Args {
			if arg == "-s" && index+1 < len(command.Args) {
				port, _ = strconv.Atoi(command.Args[index+1])
			}
		}
		if port == 0 {
			return errors.New("vpcs command line missing -s")
		}
		bound, err := net.ListenPacket("udp4", fmt.Sprintf("127.0.0.1:%d", port))
		if err != nil {
			return fmt.Errorf("bind mismatched udp listener: %w", err)
		}
		udpListener = bound
		return b2StartCommand(command)
	}

	if info, err := manager.Start(spec); err == nil {
		t.Fatalf("a mismatched UDP listener was accepted as the VPCS transport: %+v", info)
	}
	if _, err := manager.Status(spec.ID); err == nil {
		t.Fatal("a VPCS node with a mismatched UDP listener must not be registered")
	}
}

func TestStartRetrySucceedsAfterFailure(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager, _ := newB2TestManager(t, 1)
	manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
	spec := b2QEMUBlockSpec("node-retry", "lab-retry")
	var spawns atomic.Int32
	engineSpawn = func(command *exec.Cmd) error {
		if spawns.Add(1) == 1 {
			return errForcedStartFailure
		}
		return b2StartCommand(command)
	}
	if _, err := manager.Start(spec); !errors.Is(err, errForcedStartFailure) {
		t.Fatalf("first start = %v, want forced failure", err)
	}
	if _, err := manager.Start(spec); err != nil {
		t.Fatalf("retry after failed start: %v", err)
	}
	if got := spawns.Load(); got != 2 {
		t.Fatalf("spawn attempts = %d, want 2", got)
	}
	if _, err := manager.Status(spec.ID); err != nil {
		t.Fatalf("retried node is not registered: %v", err)
	}
}

func TestWipeRunningNodeReleasesResources(t *testing.T) {
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	manager, _ := newB2TestManager(t, 1)
	manager.cfg.QEMUBinary = writeFakeExecutable(t, t.TempDir(), "qemu-sleep", "exec sleep 30")
	spec := b2QEMUBlockSpec("node-wipe-run", "lab-wipe-run")
	engineSpawn = b2StartCommand
	if _, err := manager.Start(spec); err != nil {
		t.Fatalf("start: %v", err)
	}
	done := make(chan error, 1)
	go func() { done <- manager.Wipe(spec.ID) }()
	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("wipe running node: %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("Wipe running node deadlocked")
	}
	if _, err := os.Stat(manager.runDirFor(spec.ID, spec.LabID)); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("wiped node run directory survived: %v", err)
	}
	if _, err := manager.Status(spec.ID); err == nil {
		t.Fatal("wiped running node is still registered")
	}
	identity, err := manager.labIdentityFor(Spec{ID: "node-after", LabID: "lab-after"})
	if err != nil || identity.UID != 200000 {
		t.Fatalf("wipe did not release slot: identity=%+v err=%v", identity, err)
	}
}

func TestPortOwnershipProbeReportsOwnAndForeign(t *testing.T) {
	tcpListener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer tcpListener.Close()
	tcpPort := tcpListener.Addr().(*net.TCPAddr).Port
	owned, foreign, err := probeTCPListenerOwnership(os.Getpid(), tcpPort)
	if err != nil || !owned || foreign {
		t.Fatalf("own TCP listener probe = owned:%v foreign:%v err=%v", owned, foreign, err)
	}

	udpListener, err := net.ListenPacket("udp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer udpListener.Close()
	udpPort := udpListener.LocalAddr().(*net.UDPAddr).Port
	owned, foreign, err = probeUDPListenerOwnership(os.Getpid(), udpPort)
	if err != nil || !owned || foreign {
		t.Fatalf("own UDP listener probe = owned:%v foreign:%v err=%v", owned, foreign, err)
	}

	sleepPath, err := exec.LookPath("sleep")
	if err != nil {
		t.Skip("sleep binary is required")
	}
	other := exec.Command(sleepPath, "30")
	if err := other.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_ = other.Process.Kill()
		_ = other.Wait()
	})
	owned, foreign, err = probeTCPListenerOwnership(other.Process.Pid, tcpPort)
	if err != nil || owned || !foreign {
		t.Fatalf("foreign TCP listener probe = owned:%v foreign:%v err=%v", owned, foreign, err)
	}
	owned, foreign, err = probeUDPListenerOwnership(other.Process.Pid, udpPort)
	if err != nil || owned || !foreign {
		t.Fatalf("foreign UDP listener probe = owned:%v foreign:%v err=%v", owned, foreign, err)
	}
}
