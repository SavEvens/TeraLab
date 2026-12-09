// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
)

var errForcedStartFailure = errors.New("forced start failure")

// TestFailedPrepareReleasesSlotWhenRunStateIsGone pins the post-allocation
// rollback: a forced ownership failure must not leak the only pool slot.
func TestFailedPrepareReleasesSlotWhenRunStateIsGone(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
	runDir := manager.runDirFor(spec.ID, spec.LabID)
	if err := os.MkdirAll(runDir, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(runDir, 0o777); err != nil {
		t.Fatal(err)
	}
	original := chmodFile
	t.Cleanup(func() { chmodFile = original })
	chmodFile = func(path string, mode os.FileMode) error {
		if filepath.Clean(path) == filepath.Clean(runDir) {
			return errForcedStartFailure
		}
		return original(path, mode)
	}

	if _, err := manager.Start(spec); !errors.Is(err, errForcedStartFailure) {
		t.Fatalf("expected the forced prepare failure, got %v", err)
	}
	identity, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"})
	if err != nil {
		t.Fatalf("failed prepare leaked the only slot: %v", err)
	}
	if identity.UID != 200000 {
		t.Fatalf("unexpected reclaimed uid: %d", identity.UID)
	}
}

// TestFailedEngineStartReleasesSlotWhenRunDirIsGone covers the engine-start
// half of the rollback: the engine-specific cleanup runs, then the slot is
// reclaimed because no run state remains.
func TestFailedEngineStartReleasesSlotWhenRunDirIsGone(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	manager.cfg.QEMUBinary = "/bin/true"
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	engineSpawn = func(*exec.Cmd) error { return errForcedStartFailure }

	spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
	if _, err := manager.Start(spec); !errors.Is(err, errForcedStartFailure) {
		t.Fatalf("expected the forced engine-start failure, got %v", err)
	}
	if _, err := os.Stat(manager.runDirFor(spec.ID, spec.LabID)); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("failed node run directory survived: %v", err)
	}
	identity, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"})
	if err != nil {
		t.Fatalf("failed engine start leaked the only slot: %v", err)
	}
	if identity.UID != 200000 {
		t.Fatalf("unexpected reclaimed uid: %d", identity.UID)
	}
}

// TestFailedStartKeepsSlotWithSiblingRunDir pins that a failing node never
// reclaims an identity while another node of the same lab still has run state.
func TestFailedStartKeepsSlotWithSiblingRunDir(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	manager.cfg.QEMUBinary = "/bin/true"
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	engineSpawn = func(*exec.Cmd) error { return errForcedStartFailure }

	sibling := manager.runDirFor("sibling", "lab-a")
	if err := os.MkdirAll(sibling, 0o750); err != nil {
		t.Fatal(err)
	}
	spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
	if _, err := manager.Start(spec); !errors.Is(err, errForcedStartFailure) {
		t.Fatalf("expected the forced engine-start failure, got %v", err)
	}
	if _, err := os.Stat(sibling); err != nil {
		t.Fatalf("sibling run directory was removed: %v", err)
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("slot was released while a sibling run directory remains: %v", err)
	}
}

// TestFailedDockerStartPreservesAssociationAndSlot pins the Docker special
// case: a preserved state file (and its container association) keeps the slot.
func TestFailedDockerStartPreservesAssociationAndSlot(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	spec := Spec{
		ID: "node-a", LabID: "lab-a", Name: "A", Engine: "docker",
		Image: "alpine:3.20", TemplateImage: "alpine:3.20",
	}
	statePath := manager.statePathFor(spec.ID, spec.LabID)
	if err := manager.writeStateFile(statePath, nodeState{
		ID: spec.ID, LabID: spec.LabID, Engine: "docker",
		RunDir:      manager.runDirFor(spec.ID, spec.LabID),
		ContainerID: dockerContainerName(spec.ID),
		Image:       spec.Image,
	}); err != nil {
		t.Fatalf("write preserved docker state: %v", err)
	}

	if _, err := manager.Start(spec); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("expected a missing docker binary to fail the start, got %v", err)
	}
	if _, err := os.Lstat(statePath); err != nil {
		t.Fatalf("preserved docker state was removed: %v", err)
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("slot was released while a docker association remains: %v", err)
	}
}

// TestFailedStartWithPlantedSymlinkFailsClosed covers a lab symlink planted by
// an engine user: neither the link nor its target may be touched, and the slot
// must stay allocated.
func TestFailedStartWithPlantedSymlinkFailsClosed(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
	labRoot := manager.labRunRoot(spec)
	target := t.TempDir()
	sentinel := filepath.Join(target, "sentinel")
	if err := os.WriteFile(sentinel, []byte("untouched"), 0o640); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, labRoot); err != nil {
		t.Fatalf("plant lab symlink: %v", err)
	}

	if _, err := manager.Start(spec); err == nil {
		t.Fatal("a symlinked lab run root must abort the start")
	}
	info, err := os.Lstat(labRoot)
	if err != nil {
		t.Fatalf("lab symlink was removed: %v", err)
	}
	if info.Mode()&os.ModeSymlink == 0 {
		t.Fatalf("lab symlink was replaced by %v", info.Mode())
	}
	data, err := os.ReadFile(sentinel)
	if err != nil || string(data) != "untouched" {
		t.Fatalf("symlink target was modified: %q %v", data, err)
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("slot was released after an unsafe symlink failure: %v", err)
	}
}

// TestFailedStartWithPermissionErrorFailsClosed treats a permission failure
// as possible live run state: no unsafe removal and no release.
func TestFailedStartWithPermissionErrorFailsClosed(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
	runDir := manager.runDirFor(spec.ID, spec.LabID)
	if err := os.MkdirAll(runDir, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(runDir, 0o777); err != nil {
		t.Fatal(err)
	}
	original := chmodFile
	t.Cleanup(func() { chmodFile = original })
	chmodFile = func(path string, mode os.FileMode) error {
		if filepath.Clean(path) == filepath.Clean(runDir) {
			return &os.PathError{Op: "chmod", Path: path, Err: syscall.EACCES}
		}
		return original(path, mode)
	}

	if _, err := manager.Start(spec); err == nil {
		t.Fatal("a permission failure must abort the start")
	}
	if _, err := os.Lstat(runDir); err != nil {
		t.Fatalf("permission failure was followed by an unsafe removal: %v", err)
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("slot was released after a permission failure: %v", err)
	}
}

// TestConcurrentFailedStartsReclaimSlotsWithoutReuse runs several failing
// starts for the same lab against a one-slot pool. Every failure must reclaim
// the slot after its own cleanup; no live identity may be reused meanwhile.
func TestConcurrentFailedStartsReclaimSlotsWithoutReuse(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	manager.cfg.QEMUBinary = "/bin/true"
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	engineSpawn = func(*exec.Cmd) error { return errForcedStartFailure }

	var wait sync.WaitGroup
	for index := 0; index < 8; index++ {
		wait.Add(1)
		go func(index int) {
			defer wait.Done()
			spec := Spec{ID: fmt.Sprintf("node-%d", index), LabID: "lab-shared", Name: "N"}
			if _, err := manager.Start(spec); !errors.Is(err, errForcedStartFailure) {
				t.Errorf("start %d: expected the forced failure, got %v", index, err)
			}
		}(index)
	}
	wait.Wait()

	identity, err := manager.labIdentityFor(Spec{ID: "node-after", LabID: "lab-after"})
	if err != nil {
		t.Fatalf("concurrent failures leaked the only slot: %v", err)
	}
	if identity.UID != 200000 {
		t.Fatalf("unexpected reclaimed uid after concurrent failures: %d", identity.UID)
	}
}

// TestConcurrentSuccessAndFailureKeepsLiveIdentity checks the other half of
// the race: a failing sibling must not release the uid that a successful
// sibling still uses. Wiping that survivor must then release it.
func TestConcurrentSuccessAndFailureKeepsLiveIdentity(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	manager.cfg.QEMUBinary = "/bin/true"
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	var first int32
	engineSpawn = func(command *exec.Cmd) error {
		// The first command to launch is the surviving node; the second fails.
		if atomic.AddInt32(&first, 1) == 1 {
			// Drop the numeric lab credential: an unprivileged test process
			// cannot set it, and /bin/true exits immediately afterwards.
			command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
			return command.Start()
		}
		return errForcedStartFailure
	}

	type result struct {
		id  string
		err error
	}
	results := make(chan result, 2)
	var wait sync.WaitGroup
	for _, id := range []string{"survivor", "loser"} {
		wait.Add(1)
		go func(id string) {
			defer wait.Done()
			_, err := manager.Start(Spec{ID: id, LabID: "lab-shared", Name: id})
			results <- result{id: id, err: err}
		}(id)
	}
	wait.Wait()
	close(results)

	survivor := ""
	for item := range results {
		if item.err == nil {
			survivor = item.id
		} else if !errors.Is(item.err, errForcedStartFailure) {
			t.Fatalf("unexpected start error for %s: %v", item.id, item.err)
		}
	}
	if survivor == "" {
		t.Fatal("no node survived the concurrent starts")
	}
	if _, err := manager.labIdentityFor(Spec{ID: "node-other", LabID: "lab-other"}); !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("slot was released while a live sibling remains: %v", err)
	}
	if err := manager.Wipe(survivor); err != nil {
		t.Fatalf("wipe survivor: %v", err)
	}
	identity, err := manager.labIdentityFor(Spec{ID: "node-other", LabID: "lab-other"})
	if err != nil {
		t.Fatalf("wiping the last node did not release the slot: %v", err)
	}
	if identity.UID != 200000 {
		t.Fatalf("unexpected released uid: %d", identity.UID)
	}
}

func TestExhaustionMessageNamesCapacityAndRemedy(t *testing.T) {
	manager := newPerLabTestManager(t, 1)
	allocateForTest(t, manager, "lab-a", "node-a")
	_, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"})
	if !errors.Is(err, ErrEngineUnavailable) {
		t.Fatalf("expected exhaustion, got %v", err)
	}
	for _, want := range []string{
		"1/1",
		"per-lab runtime slots are in use",
		"wipe a stopped lab you own",
		"administrator to reconcile deleted labs",
		"Stopping alone preserves runtime state and its slot",
	} {
		if !strings.Contains(err.Error(), want) {
			t.Fatalf("exhaustion message %q does not contain %q", err, want)
		}
	}
}
