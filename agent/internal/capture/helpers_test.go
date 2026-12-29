// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
)

type fakeResolver struct {
	mu      sync.Mutex
	target  engine.CaptureTarget
	err     error
	touches int
	calls   []string
}

func (f *fakeResolver) CaptureTarget(nodeID string, index int) (engine.CaptureTarget, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls = append(f.calls, nodeID)
	if f.err != nil {
		return engine.CaptureTarget{}, f.err
	}
	target := f.target
	target.NodeID = nodeID
	return target, nil
}

func (f *fakeResolver) TouchCaptureActivity(nodeID string) {
	f.mu.Lock()
	f.touches++
	f.mu.Unlock()
}

func (f *fakeResolver) activityTouches() int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.touches
}

func fakeTarget() engine.CaptureTarget {
	return engine.CaptureTarget{
		NodeID:     "node-1",
		LabID:      "lab-1",
		Tap:        "tl1234tabcdef00",
		Bridge:     "tl1234babcdef",
		LabUID:     200001,
		LabGID:     200001,
		RunDir:     "/var/lib/teralab/run/lab-1/node-1",
		PrivateDir: "/var/lib/teralab/run/lab-1/tmp",
		Engine:     "qemu",
	}
}

func fakeProgram(t *testing.T, name string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), name)
	if err := os.WriteFile(path, []byte("#!/bin/sh\nexit 0\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	return path
}

// fakeWorkDirOwnershipOps records the requested ownership per opened child
// handle without requiring root, so unprivileged tests exercise the same
// fail-closed preparation path against the fake lab identity.
func fakeWorkDirOwnershipOps() workDirOwnershipOps {
	real := defaultWorkDirOwnershipOps()
	var mu sync.Mutex
	owners := map[*os.File][2]uint32{}
	return workDirOwnershipOps{
		chmod: real.chmod,
		chown: func(file *os.File, uid, gid int) error {
			mu.Lock()
			owners[file] = [2]uint32{uint32(uid), uint32(gid)}
			mu.Unlock()
			return nil
		},
		owner: func(file *os.File) (uint32, uint32, error) {
			mu.Lock()
			ids, ok := owners[file]
			if ok {
				delete(owners, file)
			}
			mu.Unlock()
			if ok {
				return ids[0], ids[1], nil
			}
			return real.owner(file)
		},
	}
}

func newTestManager(t *testing.T) (*Manager, *fakeResolver) {
	t.Helper()
	t.Setenv("TMPDIR", t.TempDir())
	resolver := &fakeResolver{target: fakeTarget()}
	resolver.target.PrivateDir = filepath.Join(t.TempDir(), "lab-tmp")
	manager := NewManager(Config{
		Dumpcap:  fakeProgram(t, "dumpcap"),
		TShark:   fakeProgram(t, "tshark"),
		Resolver: resolver,
		Logger:   slog.New(slog.NewTextHandler(io.Discard, nil)),
	})
	manager.workDirOps = fakeWorkDirOwnershipOps()
	t.Cleanup(manager.Shutdown)
	return manager, resolver
}

func validOpenRequest() OpenRequest {
	return OpenRequest{
		LabID:          "lab-1",
		NodeID:         "node-1",
		InterfaceIndex: 0,
		UserID:         "user-1",
	}
}

// recordingStarter captures the process specs the manager would launch.
type recordingStarter struct {
	mu    sync.Mutex
	specs []ProcessSpec
	start int
	err   error
}

func (r *recordingStarter) startProcess(spec ProcessSpec) (*managedProcess, error) {
	r.mu.Lock()
	r.specs = append(r.specs, spec)
	r.start++
	err := r.err
	r.mu.Unlock()
	if err != nil {
		return nil, err
	}
	return &managedProcess{}, nil
}

func (r *recordingStarter) snapshot() []ProcessSpec {
	r.mu.Lock()
	defer r.mu.Unlock()
	return append([]ProcessSpec(nil), r.specs...)
}

func (r *recordingStarter) starts() int {
	r.mu.Lock()
	defer r.mu.Unlock()
	return r.start
}

func globalPending(manager *Manager) int {
	global, _, _ := manager.store.counts("", "", 0)
	return global
}

func waitFor(t *testing.T, condition func() bool) {
	t.Helper()
	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		if condition() {
			return
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatal("condition was not met before the deadline")
}
