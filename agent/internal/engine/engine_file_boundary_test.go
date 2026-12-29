// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"archive/tar"
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/network"
)

func writeBoundaryVictim(t *testing.T) (string, []byte) {
	t.Helper()
	dir := t.TempDir()
	victim := filepath.Join(dir, "victim")
	content := []byte("victim-sentinel-content\n")
	if err := os.WriteFile(victim, content, 0o600); err != nil {
		t.Fatalf("write victim: %v", err)
	}

	return victim, content
}

func assertVictimUntouched(t *testing.T, victim string, want []byte) {
	t.Helper()
	got, err := os.ReadFile(victim)
	if err != nil {
		t.Fatalf("read victim: %v", err)
	}
	if string(got) != string(want) {
		t.Fatalf("victim content changed: got %q, want %q", got, want)
	}
}

func writeFakeExecutable(t *testing.T, dir, name, body string) string {
	t.Helper()
	path := filepath.Join(dir, name)
	if err := os.WriteFile(path, []byte("#!/bin/sh\n"+body+"\n"), 0o755); err != nil {
		t.Fatalf("write fake %s: %v", name, err)
	}

	return path
}

func precreateNodeRunDir(t *testing.T, manager *Manager, spec Spec) string {
	t.Helper()
	runDir := manager.runDirFor(spec.ID, spec.LabID)
	if err := os.MkdirAll(runDir, 0o750); err != nil {
		t.Fatalf("create run dir: %v", err)
	}

	return runDir
}

func TestEngineRunFilesRejectPlantedSymlinks(t *testing.T) {
	originalSpawn := engineSpawn
	t.Cleanup(func() { engineSpawn = originalSpawn })
	originalTap := openTapFile
	t.Cleanup(func() { openTapFile = originalTap })
	originalSocketRoot := iolSocketRoot
	t.Cleanup(func() { iolSocketRoot = originalSocketRoot })
	fakeTap := func(string) (*os.File, error) {
		return os.OpenFile(os.DevNull, os.O_RDWR, 0)
	}
	openTapFile = fakeTap
	sentinel := errors.New("stop before spawn")

	t.Run("qemu log", func(t *testing.T) {
		victim, content := writeBoundaryVictim(t)
		manager := newDiskTestManager(t, "/bin/true")
		manager.cfg.QEMUBinary = "/bin/true"
		spec := Spec{
			ID:       "node-qemu",
			LabID:    "lab-qemu",
			Name:     "Q",
			Ethernet: 1,
			Networks: []string{network.BridgeName("lab-qemu", "0")},
		}
		spec.Normalize()
		runDir := precreateNodeRunDir(t, manager, spec)
		link := filepath.Join(runDir, "qemu.log")
		if err := os.Symlink(victim, link); err != nil {
			t.Fatal(err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("a planted qemu.log symlink must fail the start")
		}
		assertVictimUntouched(t, victim, content)
		if info, err := os.Lstat(link); err != nil || info.Mode()&os.ModeSymlink == 0 {
			t.Fatalf("planted symlink was removed or replaced: %v %v", info, err)
		}
	})

	t.Run("vpcs log", func(t *testing.T) {
		victim, content := writeBoundaryVictim(t)
		manager := newDiskTestManager(t, "/bin/true")
		manager.cfg.VPCSBinary = writeFakeExecutable(t, t.TempDir(), "vpcs", "exit 0")
		spec := Spec{
			ID:       "node-vpcs",
			LabID:    "lab-vpcs",
			Name:     "V",
			Engine:   "vpcs",
			Ethernet: 1,
			Networks: []string{network.BridgeName("lab-vpcs", "0")},
		}
		spec.Normalize()
		runDir := precreateNodeRunDir(t, manager, spec)
		link := filepath.Join(runDir, "engine.log")
		if err := os.Symlink(victim, link); err != nil {
			t.Fatal(err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("a planted vpcs engine.log symlink must fail the start")
		}
		assertVictimUntouched(t, victim, content)
	})

	t.Run("dynamips log", func(t *testing.T) {
		victim, content := writeBoundaryVictim(t)
		manager := newDiskTestManager(t, "/bin/true")
		manager.cfg.DynamipsBinary = writeFakeExecutable(t, t.TempDir(), "dynamips", "exit 0")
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
		runDir := precreateNodeRunDir(t, manager, spec)
		link := filepath.Join(runDir, "engine.log")
		if err := os.Symlink(victim, link); err != nil {
			t.Fatal(err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("a planted dynamips engine.log symlink must fail the start")
		}
		assertVictimUntouched(t, victim, content)
	})

	iolCase := func(t *testing.T, target, configText string) {
		t.Helper()
		victim, content := writeBoundaryVictim(t)
		manager := newDiskTestManager(t, "/bin/true")
		iolSocketRoot = t.TempDir()
		imageDir := manager.cfg.ImagesDir
		image := writeFakeExecutable(t, imageDir, "iol.bin", "exit 0")
		iourc := filepath.Join(t.TempDir(), "iourc")
		if err := os.WriteFile(iourc, []byte("licence-line\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		manager.cfg.IOLIourc = iourc
		spec := Spec{
			ID:       "node-iol",
			LabID:    "lab-iol",
			Name:     "I",
			Engine:   "iol",
			Image:    image,
			Ethernet: 1,
			Networks: []string{network.BridgeName("lab-iol", "0")},
			Config:   configText,
		}
		spec.Normalize()
		runDir := precreateNodeRunDir(t, manager, spec)
		link := filepath.Join(runDir, target)
		if err := os.Symlink(victim, link); err != nil {
			t.Fatal(err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatalf("a planted iol %s symlink must fail the start", target)
		}
		assertVictimUntouched(t, victim, content)
	}
	t.Run("iol log", func(t *testing.T) { iolCase(t, "engine.log", "") })
	t.Run("iol iourc", func(t *testing.T) { iolCase(t, "iourc", "") })
	t.Run("iol netmap", func(t *testing.T) { iolCase(t, "NETMAP", "") })
	t.Run("iol startup config", func(t *testing.T) {
		iolCase(t, "startup-config", "hostname injected\n")
	})

	for _, target := range []string{dockerDaemonsRunFile, dockerConfigRunFile} {
		t.Run("docker "+target, func(t *testing.T) {
			victim, content := writeBoundaryVictim(t)
			manager := newDockerTestManager(t, "/bin/true")
			manager.docker.run = func(context.Context, ...string) ([]byte, error) { return nil, nil }
			spec := dockerInjectionSpec(t)
			runDir := t.TempDir()
			link := filepath.Join(runDir, target)
			if err := os.Symlink(victim, link); err != nil {
				t.Fatal(err)
			}

			if _, err := manager.injectDockerFiles(context.Background(), spec, "fakeid", runDir); err == nil {
				t.Fatalf("a planted docker %s symlink must fail injection", target)
			}
			assertVictimUntouched(t, victim, content)
			if info, err := os.Lstat(link); err != nil || info.Mode()&os.ModeSymlink == 0 {
				t.Fatalf("planted docker symlink was removed or replaced: %v %v", info, err)
			}
		})
	}
}

func TestEngineRunFilesRejectMultiplyLinkedTargets(t *testing.T) {
	originalSpawn := engineSpawn
	t.Cleanup(func() { engineSpawn = originalSpawn })
	sentinel := errors.New("stop before spawn")

	t.Run("qemu log hardlink", func(t *testing.T) {
		victim, content := writeBoundaryVictim(t)
		manager := newDiskTestManager(t, "/bin/true")
		manager.cfg.QEMUBinary = "/bin/true"
		spec := Spec{
			ID:       "node-qemu-hard",
			LabID:    "lab-qemu-hard",
			Name:     "Q",
			Ethernet: 1,
			Networks: []string{network.BridgeName("lab-qemu-hard", "0")},
		}
		spec.Normalize()
		runDir := precreateNodeRunDir(t, manager, spec)
		if err := os.Link(victim, filepath.Join(runDir, "qemu.log")); err != nil {
			t.Skipf("hard links are unavailable: %v", err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("a multiply linked qemu.log must fail the start")
		}
		assertVictimUntouched(t, victim, content)
	})

	t.Run("docker config hardlink", func(t *testing.T) {
		victim, content := writeBoundaryVictim(t)
		manager := newDockerTestManager(t, "/bin/true")
		manager.docker.run = func(context.Context, ...string) ([]byte, error) { return nil, nil }
		spec := dockerInjectionSpec(t)
		runDir := t.TempDir()
		if err := os.Link(victim, filepath.Join(runDir, dockerDaemonsRunFile)); err != nil {
			t.Skipf("hard links are unavailable: %v", err)
		}

		if _, err := manager.injectDockerFiles(context.Background(), spec, "fakeid", runDir); err == nil {
			t.Fatal("a multiply linked docker file must fail injection")
		}
		assertVictimUntouched(t, victim, content)
	})
}

func TestFailedStartPreservesGeneratedDiskAndReservation(t *testing.T) {
	originalSpawn := engineSpawn
	t.Cleanup(func() { engineSpawn = originalSpawn })
	sentinel := errors.New("forced spawn failure")

	qemuManager := func(t *testing.T) *Manager {
		t.Helper()
		qemuImg, _ := fakeQEMUImg(t, fakeQEMUImgCreate)
		manager := newPerLabTestManager(t, 1)
		manager.cfg.QEMUImg = qemuImg
		manager.cfg.QEMUBinary = "/bin/true"

		return manager
	}
	diskSpec := func() Spec {
		spec := Spec{
			ID:       "node-a",
			LabID:    "lab-a",
			Name:     "A",
			Ethernet: 1,
			Networks: []string{network.BridgeName("lab-a", "0")},
			Disks:    []DiskSpec{{Slot: "virtioc", SizeGB: 2}},
		}
		spec.Normalize()

		return spec
	}

	t.Run("engine spawn failure", func(t *testing.T) {
		manager := qemuManager(t)
		spec := diskSpec()
		runDir := precreateNodeRunDir(t, manager, spec)
		disk := filepath.Join(runDir, "disk-virtioc.qcow2")
		if err := os.WriteFile(disk, []byte("preserved-disk"), 0o640); err != nil {
			t.Fatal(err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("expected the start to fail")
		}
		data, err := os.ReadFile(disk)
		if err != nil || string(data) != "preserved-disk" {
			t.Fatalf("pre-existing generated disk was removed or changed: %q %v", data, err)
		}
		if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
			t.Fatalf("failed restart released the reservation of preserved run state: %v", err)
		}
	})

	t.Run("preparation failure", func(t *testing.T) {
		manager := qemuManager(t)
		spec := diskSpec()
		runDir := precreateNodeRunDir(t, manager, spec)
		if err := os.Chmod(runDir, 0o777); err != nil {
			t.Fatal(err)
		}
		disk := filepath.Join(runDir, "disk-virtioc.qcow2")
		if err := os.WriteFile(disk, []byte("preserved-disk"), 0o640); err != nil {
			t.Fatal(err)
		}
		original := chmodFile
		t.Cleanup(func() { chmodFile = original })
		chmodFile = func(path string, mode os.FileMode) error {
			if filepath.Clean(path) == filepath.Clean(runDir) {
				return sentinel
			}
			return original(path, mode)
		}

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("expected the preparation to fail")
		}
		data, err := os.ReadFile(disk)
		if err != nil || string(data) != "preserved-disk" {
			t.Fatalf("preparation failure removed a preserved disk: %q %v", data, err)
		}
		if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
			t.Fatalf("preparation failure released the reservation of preserved run state: %v", err)
		}
	})

	t.Run("post-spawn failure", func(t *testing.T) {
		manager := qemuManager(t)
		manager.cfg.DisableCgroups = false
		notADir := filepath.Join(t.TempDir(), "cgroup-root-file")
		if err := os.WriteFile(notADir, []byte("x"), 0o600); err != nil {
			t.Fatal(err)
		}
		manager.cfg.CgroupRoot = notADir
		spec := diskSpec()
		runDir := precreateNodeRunDir(t, manager, spec)
		disk := filepath.Join(runDir, "disk-virtioc.qcow2")
		if err := os.WriteFile(disk, []byte("preserved-disk"), 0o640); err != nil {
			t.Fatal(err)
		}
		engineSpawn = func(command *exec.Cmd) error {
			command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
			return command.Start()
		}

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("expected the post-spawn cgroup failure")
		}
		data, err := os.ReadFile(disk)
		if err != nil || string(data) != "preserved-disk" {
			t.Fatalf("post-spawn failure removed a preserved disk: %q %v", data, err)
		}
		if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
			t.Fatalf("post-spawn failure released the reservation of preserved run state: %v", err)
		}
	})

	t.Run("preserved state file", func(t *testing.T) {
		manager := qemuManager(t)
		spec := diskSpec()
		spec.Disks = nil
		statePath := manager.statePathFor(spec.ID, spec.LabID)
		state := nodeState{
			ID:      spec.ID,
			LabID:   spec.LabID,
			Engine:  "qemu",
			RunDir:  manager.runDirFor(spec.ID, spec.LabID),
			Started: "2026-01-01T00:00:00Z",
		}
		if err := manager.writeStateFile(statePath, state); err != nil {
			t.Fatalf("write preserved state: %v", err)
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("expected the start to fail")
		}
		if _, err := os.Stat(statePath); err != nil {
			t.Fatalf("failed start removed a pre-existing state file: %v", err)
		}
		if _, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"}); !errors.Is(err, ErrEngineUnavailable) {
			t.Fatalf("failed start released the state association reservation: %v", err)
		}
	})

	t.Run("fresh partial run is cleaned", func(t *testing.T) {
		manager := qemuManager(t)
		spec := diskSpec()
		originalQemuImg := qemuImgRunner
		t.Cleanup(func() { qemuImgRunner = originalQemuImg })
		qemuImgRunner = func(command *exec.Cmd) ([]byte, error) {
			command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
			return command.CombinedOutput()
		}
		engineSpawn = func(*exec.Cmd) error { return sentinel }

		if _, err := manager.Start(spec); err == nil {
			t.Fatal("expected the start to fail")
		}
		runDir := manager.runDirFor(spec.ID, spec.LabID)
		if _, err := os.Stat(runDir); !errors.Is(err, os.ErrNotExist) {
			entries, _ := os.ReadDir(runDir)
			t.Fatalf("fresh failed run directory survived: %v entries=%v", err, entries)
		}
		identity, err := manager.labIdentityFor(Spec{ID: "node-b", LabID: "lab-b"})
		if err != nil {
			t.Fatalf("fresh failed run leaked the reservation: %v", err)
		}
		if identity.UID != 200000 {
			t.Fatalf("unexpected reclaimed uid: %d", identity.UID)
		}
	})
}

// TestEngineRunFileWritersUseSafePolicy is a structural guard against
// reintroducing path-based truncation or ownership changes on lab-writable run
// files.
func TestEngineRunFileWritersUseSafePolicy(t *testing.T) {
	cases := []struct {
		file   string
		banned []string
	}{
		{
			file: "manager.go",
			banned: []string{
				`os.OpenFile(filepath.Join(runDir, "qemu.log")`,
				`_ = chmodFile(path, 0o660)`,
			},
		},
		{
			file:   "vpcs.go",
			banned: []string{`os.OpenFile(filepath.Join(runDir, "engine.log")`},
		},
		{
			file:   "dynamips.go",
			banned: []string{`os.OpenFile(filepath.Join(runDir, "engine.log")`},
		},
		{
			file: "iol.go",
			banned: []string{
				`os.OpenFile(filepath.Join(runDir, "engine.log")`,
				`os.WriteFile(filepath.Join(runDir, "startup-config")`,
				`os.WriteFile(licencePath`,
				`os.WriteFile(netmapPath`,
			},
		},
		{
			file: "docker.go",
			banned: []string{
				`os.WriteFile(path, data, 0o644)`,
				`os.Chmod(path, 0o644)`,
			},
		},
	}
	for _, testCase := range cases {
		data, err := os.ReadFile(testCase.file)
		if err != nil {
			t.Fatalf("read %s: %v", testCase.file, err)
		}
		for _, pattern := range testCase.banned {
			if strings.Contains(string(data), pattern) {
				t.Errorf("%s still contains unsafe path-based run file operation %q", testCase.file, pattern)
			}
		}
	}
}

// TestDockerInjectionStreamsTrustedContentNotRunPaths pins that docker cp
// never receives a lab-writable host path. The fake docker simulates a lab uid
// replacing any path argument with a symlink to an unrelated victim just before
// the CLI would read it; stdin streamed content must be unaffected.
func TestDockerInjectionStreamsTrustedContentNotRunPaths(t *testing.T) {
	cpOut := t.TempDir()
	victim, victimContent := writeBoundaryVictim(t)
	t.Setenv("FAKE_CP_OUT", cpOut)
	t.Setenv("FAKE_VICTIM", victim)

	body := `case "$1" in
image) exit 0 ;;
inspect)
  if [ "$2" = "teralab-node-1" ]; then
    echo "Error: No such object: $2" >&2
    exit 1
  fi
  echo '[{"Id":"fakeid","Config":{"Image":"quay.io/frrouting/frr:10.7.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"NetworkSettings":{}}]'
  ;;
create) echo fakeid ;;
cp)
  counter="$FAKE_CP_OUT/counter"
  n=0
  if [ -f "$counter" ]; then n=$(cat "$counter"); fi
  n=$((n+1))
  echo "$n" > "$counter"
  printf '%s\n' "$*" > "$FAKE_CP_OUT/call-$n.args"
  if [ "$2" = "-" ]; then
    cat > "$FAKE_CP_OUT/call-$n.stdin"
  else
    rm -f "$2"
    ln -s "$FAKE_VICTIM" "$2"
    cat "$2" > "$FAKE_CP_OUT/call-$n.stdin"
  fi
  exit 0 ;;
start) exit 0 ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, logPath := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	spec := dockerInjectionSpec(t)
	runDir := t.TempDir()

	if _, err := manager.startDocker(spec, runDir); err != nil {
		t.Fatalf("start docker with streamed injection: %v", err)
	}

	argsData, err := os.ReadFile(filepath.Join(cpOut, "counter"))
	if err != nil || strings.TrimSpace(string(argsData)) != "2" {
		t.Fatalf("docker cp call count = %q, err=%v", argsData, err)
	}
	wantEntries := map[string][]byte{
		filepath.Base(dockerDaemonsPath):      []byte(renderDockerDaemons(spec.Docker.Daemons)),
		filepath.Base(spec.Docker.ConfigPath): []byte(spec.Config),
	}
	seen := map[string]bool{}
	for index := 1; index <= 2; index++ {
		args, err := os.ReadFile(filepath.Join(cpOut, "call-"+string(rune('0'+index))+".args"))
		if err != nil {
			t.Fatalf("read cp args %d: %v", index, err)
		}
		argsLine := strings.TrimSpace(string(args))
		if !strings.HasPrefix(argsLine, "cp - fakeid:/etc/frr") {
			t.Fatalf("docker cp received a mutable path or unexpected argv: %q", argsLine)
		}
		if strings.Contains(argsLine, runDir) || strings.Contains(argsLine, victim) {
			t.Fatalf("docker cp argv exposes a host path: %q", argsLine)
		}
		payload, err := os.ReadFile(filepath.Join(cpOut, "call-"+string(rune('0'+index))+".stdin"))
		if err != nil {
			t.Fatalf("read cp stdin %d: %v", index, err)
		}
		if bytes.Contains(payload, victimContent) {
			t.Fatalf("docker cp payload contains unrelated victim content: %q", payload)
		}
		reader := tar.NewReader(bytes.NewReader(payload))
		header, err := reader.Next()
		if err != nil {
			t.Fatalf("cp call %d is not a tar stream: %v", index, err)
		}
		if header.Typeflag != tar.TypeReg || header.Mode != 0o644 {
			t.Fatalf("unexpected tar header %+v", header)
		}
		content, err := io.ReadAll(reader)
		if err != nil {
			t.Fatalf("read tar content: %v", err)
		}
		if _, err := reader.Next(); !errors.Is(err, io.EOF) {
			t.Fatalf("tar stream must contain exactly one entry: %v", err)
		}
		want, ok := wantEntries[header.Name]
		if !ok {
			t.Fatalf("unexpected tar entry %q", header.Name)
		}
		if string(content) != string(want) {
			t.Fatalf("injected %s content changed: got %q want %q", header.Name, content, want)
		}
		seen[header.Name] = true
	}
	for name := range wantEntries {
		if !seen[name] {
			t.Fatalf("missing injected file %s", name)
		}
	}
	assertVictimUntouched(t, victim, victimContent)
	allCalls := dockerCalls(t, logPath)
	for _, call := range allCalls {
		if strings.HasPrefix(call, "cp ") && strings.Contains(call, runDir) {
			t.Fatalf("docker cp call contains run directory path: %q", call)
		}
	}
}

func TestRunDirectoryContainmentBoundaries(t *testing.T) {
	t.Run("failed node removal rejects prefix sibling", func(t *testing.T) {
		manager := newPerLabTestManager(t, 4)
		spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
		if err := os.MkdirAll(manager.labRunRoot(spec), 0o750); err != nil {
			t.Fatal(err)
		}
		sibling := manager.runRoot() + "-sibling"
		if err := os.MkdirAll(sibling, 0o750); err != nil {
			t.Fatal(err)
		}
		sentinel := filepath.Join(sibling, "sentinel")
		if err := os.WriteFile(sentinel, []byte("keep"), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := manager.removeFailedNodeDir(spec, sibling); !errors.Is(err, errRunStateUnsafe) {
			t.Fatalf("prefix sibling removal error = %v, want unsafe-run-state", err)
		}
		if data, err := os.ReadFile(sentinel); err != nil || string(data) != "keep" {
			t.Fatalf("prefix sibling sentinel changed: %q %v", data, err)
		}
	})

	t.Run("failed node removal removes only empty in-root dir", func(t *testing.T) {
		manager := newPerLabTestManager(t, 4)
		spec := Spec{ID: "node-a", LabID: "lab-a", Name: "A"}
		runDir := manager.runDirFor(spec.ID, spec.LabID)
		if err := os.MkdirAll(runDir, 0o750); err != nil {
			t.Fatal(err)
		}
		if err := manager.removeFailedNodeDir(spec, ""); err != nil {
			t.Fatalf("remove empty in-root run dir: %v", err)
		}
		if _, err := os.Lstat(runDir); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("empty run dir survived: %v", err)
		}
	})

	t.Run("empty lab drop rejects escaped lab component", func(t *testing.T) {
		manager := newPerLabTestManager(t, 4)
		runRoot := manager.runRoot()
		outside := filepath.Join(filepath.Dir(runRoot), "escaped-lab")
		if err := os.MkdirAll(filepath.Join(outside, "tmp"), 0o750); err != nil {
			t.Fatal(err)
		}
		sentinel := filepath.Join(outside, "tmp", "sentinel")
		if err := os.WriteFile(sentinel, []byte("keep"), 0o600); err != nil {
			t.Fatal(err)
		}
		manager.dropEmptyLabRunDir("../escaped-lab")
		if data, err := os.ReadFile(sentinel); err != nil || string(data) != "keep" {
			t.Fatalf("escaped lab subtree was modified: %q %v", data, err)
		}
	})

	t.Run("empty lab drop never removes run root", func(t *testing.T) {
		manager := newPerLabTestManager(t, 4)
		runRoot := manager.runRoot()
		sentinel := filepath.Join(runRoot, "sentinel")
		if err := os.WriteFile(sentinel, []byte("keep"), 0o600); err != nil {
			t.Fatal(err)
		}
		manager.dropEmptyLabRunDir(".")
		if data, err := os.ReadFile(sentinel); err != nil || string(data) != "keep" {
			t.Fatalf("run root was removed through dot lab component: %q %v", data, err)
		}
	})

	t.Run("empty lab drop removes only lab dir and releases slot", func(t *testing.T) {
		manager := newPerLabTestManager(t, 1)
		manager.uidProbe = func(uint32) bool { return false }
		spec := Spec{ID: "node-a", LabID: "lab-empty", Name: "A"}
		allocateForTest(t, manager, spec.LabID, spec.ID)
		labRoot := manager.labRunRoot(spec)
		if err := os.MkdirAll(filepath.Join(labRoot, "tmp"), 0o750); err != nil {
			t.Fatal(err)
		}
		manager.dropEmptyLabRunDir(spec.LabID)
		if _, err := os.Lstat(labRoot); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("empty lab root survived: %v", err)
		}
		if identity := allocateForTest(t, manager, "lab-replacement", "node-b"); identity.UID != 200000 {
			t.Fatalf("released lab slot reused UID %d, want 200000", identity.UID)
		}
	})
}

func TestStartAttemptConfinesStatePath(t *testing.T) {
	manager := newDiskTestManager(t, "/bin/true")
	stateRoot := manager.stateRoot()

	t.Run("valid state path tracks existence", func(t *testing.T) {
		spec := Spec{ID: "node-valid", LabID: "lab-valid", Name: "N"}
		if attempt := newStartAttempt(manager, spec); attempt.stateExisted {
			t.Fatal("absent in-root state path reported as existing")
		}
		statePath := manager.statePathFor(spec.ID, spec.LabID)
		if err := os.MkdirAll(filepath.Dir(statePath), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(statePath, []byte("{}"), 0o600); err != nil {
			t.Fatal(err)
		}
		if attempt := newStartAttempt(manager, spec); !attempt.stateExisted {
			t.Fatal("existing in-root state path not reported as existing")
		}
	})

	t.Run("escaped state path is conservatively existing", func(t *testing.T) {
		escapedID := "../state-escape-regression"
		escapedPath := manager.statePathFor(escapedID, "")
		if pathWithinRoot(stateRoot, escapedPath) {
			t.Fatalf("fixture state path %q did not escape %q", escapedPath, stateRoot)
		}
		if _, err := os.Lstat(escapedPath); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("escaped fixture path unexpectedly exists: %v", err)
		}
		if attempt := newStartAttempt(manager, Spec{ID: escapedID}); !attempt.stateExisted {
			t.Fatal("escaped state path was probed and reported absent")
		}
	})
}

func TestPinnedRunDirectoryBoundarySafety(t *testing.T) {
	t.Run("relative descriptor rejects traversal and symlink", func(t *testing.T) {
		root := t.TempDir()
		victim := t.TempDir()
		sentinel := filepath.Join(victim, "sentinel")
		if err := os.WriteFile(sentinel, []byte("keep"), 0o600); err != nil {
			t.Fatal(err)
		}
		if dir, err := openDirRelative(root, filepath.Join(root, "..", filepath.Base(victim))); !errors.Is(err, errRunStateUnsafe) {
			if dir != nil {
				_ = dir.Close()
			}
			t.Fatalf("traversal open error = %v, want unsafe-run-state", err)
		}
		if dir, err := openDirRelative(root, root); !errors.Is(err, errRunStateUnsafe) {
			if dir != nil {
				_ = dir.Close()
			}
			t.Fatalf("root equality open error = %v, want unsafe-run-state", err)
		}
		link := filepath.Join(root, "link")
		if err := os.Symlink(victim, link); err != nil {
			t.Fatal(err)
		}
		if _, err := openDirRelative(root, link); !errors.Is(err, errRunStateUnsafe) {
			t.Fatalf("symlink relative open error = %v, want unsafe-run-state", err)
		}
		if _, err := openPinnedDirPath(link); !errors.Is(err, errRunStateUnsafe) {
			t.Fatalf("symlink pinned open error = %v, want unsafe-run-state", err)
		}
		if data, err := os.ReadFile(sentinel); err != nil || string(data) != "keep" {
			t.Fatalf("symlink target was modified: %q %v", data, err)
		}
		nested := filepath.Join(root, "real", "child")
		if err := os.MkdirAll(nested, 0o750); err != nil {
			t.Fatal(err)
		}
		dir, err := openDirRelative(root, nested)
		if err != nil {
			t.Fatalf("valid nested directory refused: %v", err)
		}
		_ = dir.Close()
		pinned, err := openPinnedDirPath(root)
		if err != nil {
			t.Fatalf("valid pinned directory refused: %v", err)
		}
		_ = pinned.Close()
	})

	t.Run("regular run file rejects links and invalid names", func(t *testing.T) {
		root := t.TempDir()
		dir, err := openPinnedDirPath(root)
		if err != nil {
			t.Fatal(err)
		}
		defer func() { _ = dir.Close() }()
		handle := &runDirHandle{dir: dir, path: root}
		for _, name := range []string{"", ".", "..", "nested/file", "bad\x00name"} {
			if _, _, err := handle.openRegular(name, 0o600); !errors.Is(err, errRunStateUnsafe) {
				t.Fatalf("openRegular(%q) error = %v, want unsafe-run-state", name, err)
			}
		}
		file, created, err := handle.openRegular("run.log", 0o600)
		if err != nil || !created {
			t.Fatalf("create run file = created:%v err:%v", created, err)
		}
		if _, err := file.WriteString("data"); err != nil {
			t.Fatal(err)
		}
		_ = file.Close()

		victim := filepath.Join(t.TempDir(), "victim")
		if err := os.WriteFile(victim, []byte("victim"), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := os.Symlink(victim, filepath.Join(root, "link.log")); err != nil {
			t.Fatal(err)
		}
		if _, _, err := handle.openRegular("link.log", 0o600); !errors.Is(err, errRunStateUnsafe) {
			t.Fatalf("symlink run file error = %v, want unsafe-run-state", err)
		}
		if err := os.Link(victim, filepath.Join(root, "hard.log")); err != nil {
			if !errors.Is(err, os.ErrExist) {
				t.Fatalf("hard link fixture: %v", err)
			}
		}
		if _, _, err := handle.openRegular("hard.log", 0o600); !errors.Is(err, errRunStateUnsafe) {
			t.Fatalf("hard-linked run file error = %v, want unsafe-run-state", err)
		}
	})
}
