// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"encoding/json"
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
	"syscall"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/network"
)

// TestEngineResourceHelper is the child process used by fake VPCS fixtures. It binds
// the requested UDP port and stays alive so production listener-ownership
// verification sees the intended engine process.
func TestEngineResourceHelper(t *testing.T) {
	if os.Getenv("ENGINE_RESOURCE_HELPER") != "1" {
		return
	}
	port := ""
	for index, arg := range os.Args {
		if arg == "--" && index+1 < len(os.Args) {
			port = os.Args[index+1]
		}
	}
	if port == "" {
		fmt.Fprintln(os.Stderr, "missing helper port")
		os.Exit(2)
	}
	conn, err := net.ListenPacket("udp4", "0.0.0.0:"+port)
	if err != nil {
		fmt.Fprintf(os.Stderr, "bind helper udp %s: %v\n", port, err)
		os.Exit(2)
	}
	defer conn.Close()
	time.Sleep(60 * time.Second)
}

func fixtureVPCSBinary(t *testing.T) string {
	t.Helper()
	helper, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	escaped := strings.ReplaceAll(helper, "'", "'\\''")
	script := "#!/bin/sh\n" +
		"port=\"\"\n" +
		"while [ $# -gt 0 ]; do\n" +
		"  case \"$1\" in\n" +
		"    -s) port=\"$2\"; shift 2 ;;\n" +
		"    *) shift ;;\n" +
		"  esac\n" +
		"done\n" +
		"ENGINE_RESOURCE_HELPER=1 exec '" + escaped + "' -test.run=TestEngineResourceHelper -- \"$port\"\n"
	path := filepath.Join(t.TempDir(), "vpcs-helper")
	if err := os.WriteFile(path, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}

	return path
}

func fixtureFastEngineScript(t *testing.T, dir, name string) string {
	t.Helper()
	body := "if [ \"$1\" = \"-h\" ]; then\n" +
		"  if [ \"$ENGINE_FIXTURE_ANNOUNCE_L1\" = \"1\" ]; then echo '-l layer 1 keepalive'; fi\n" +
		"  exit 0\n" +
		"fi\n" +
		"exec sleep 30\n"
	return writeFakeExecutable(t, dir, name, body)
}

func fixtureFakeTap(t *testing.T) {
	t.Helper()
	original := openTapFile
	t.Cleanup(func() { openTapFile = original })
	openTapFile = func(string) (*os.File, error) {
		return os.OpenFile(os.DevNull, os.O_RDWR, 0)
	}
}

func fixtureLegacyManager(t *testing.T) *Manager {
	t.Helper()
	cfg := config.Config{
		RunDir:         t.TempDir(),
		StateDir:       t.TempDir(),
		ImagesDir:      t.TempDir(),
		CgroupRoot:     t.TempDir(),
		DisableCgroups: true,
		DisableKVM:     true,
		NetworkBackend: network.BackendLinux,
		VMUser:         "teralab-vm",
		VMUID:          997,
		VMGID:          989,
		AllowRootVM:    true,
	}
	manager := NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
	manager.net.SysClassNet = t.TempDir()
	manager.net.Run = func(string, ...string) ([]byte, error) { return nil, nil }
	t.Cleanup(manager.Shutdown)

	return manager
}

func fixtureIOLSpec(id, lab, image string) Spec {
	spec := Spec{
		ID:       id,
		LabID:    lab,
		Name:     id,
		Engine:   "iol",
		Ethernet: 1,
		Networks: []string{network.BridgeName(lab, "0")},
		Image:    image,
	}
	spec.Normalize()

	return spec
}

func fixtureFindIOLCollisionSameLab(t *testing.T, lab string) (string, string) {
	t.Helper()
	seen := map[int]string{}
	for index := 0; index < 20000; index++ {
		id := fmt.Sprintf("node%d", index)
		app := iolAppID(Spec{ID: id, LabID: lab})
		if first, ok := seen[app]; ok {
			return first, id
		}
		seen[app] = id
	}
	t.Fatal("could not find colliding IOL app IDs")

	return "", ""
}

func fixtureFindIOLCollisionCrossLab(t *testing.T, firstLab, secondLab string) (string, string) {
	t.Helper()
	seen := map[int]string{}
	for index := 0; index < 10000; index++ {
		id := fmt.Sprintf("a%d", index)
		seen[iolAppID(Spec{ID: id, LabID: firstLab})] = id
	}
	for index := 0; index < 10000; index++ {
		id := fmt.Sprintf("b%d", index)
		if first, ok := seen[iolAppID(Spec{ID: id, LabID: secondLab})]; ok {
			return first, id
		}
	}
	t.Fatal("could not find colliding cross-lab IOL app IDs")

	return "", ""
}

func fixtureIOLStartCaptor(t *testing.T, manager *Manager) (*[]int, func()) {
	t.Helper()
	original := engineSpawn
	var mu sync.Mutex
	apps := []int{}
	engineSpawn = func(command *exec.Cmd) error {
		app, _ := strconv.Atoi(command.Args[len(command.Args)-1])
		mu.Lock()
		apps = append(apps, app)
		mu.Unlock()
		command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
		return command.Start()
	}
	restore := func() { engineSpawn = original }
	t.Cleanup(restore)

	return &apps, restore
}

func fixtureFirstNetioLocal(t *testing.T, manager *Manager, nodeID string) string {
	t.Helper()
	manager.mu.Lock()
	node := manager.nodes[nodeID]
	manager.mu.Unlock()
	if node == nil {
		t.Fatalf("node %s not registered", nodeID)
	}
	for _, closer := range node.Relays {
		if relay, ok := closer.(*iolNetioRelay); ok {
			return relay.local
		}
	}
	t.Fatalf("node %s has no netio relay", nodeID)

	return ""
}

// TestIOLIdentifiersAreReserved checks colliding app and
// peer IDs must not share socket paths, including shared-UID mode.
func TestIOLIdentifiersAreReserved(t *testing.T) {
	originalRoot := iolSocketRoot
	t.Cleanup(func() { iolSocketRoot = originalRoot })
	fixtureFakeTap(t)

	t.Run("same lab collision remaps second and preserves first socket", func(t *testing.T) {
		iolSocketRoot = t.TempDir()
		manager := newPerLabTestManager(t, 4)
		image := fixtureFastEngineScript(t, manager.cfg.ImagesDir, "iol.bin")
		manager.cfg.IOLIourc = filepath.Join(t.TempDir(), "iourc")
		if err := os.WriteFile(manager.cfg.IOLIourc, []byte("licence\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		apps, _ := fixtureIOLStartCaptor(t, manager)
		firstID, secondID := fixtureFindIOLCollisionSameLab(t, "lab-iol")
		if iolAppID(fixtureIOLSpec(firstID, "lab-iol", image)) != iolAppID(fixtureIOLSpec(secondID, "lab-iol", image)) {
			t.Fatal("fixture did not collide")
		}
		first := fixtureIOLSpec(firstID, "lab-iol", image)
		second := fixtureIOLSpec(secondID, "lab-iol", image)
		if _, err := manager.Start(first); err != nil {
			t.Fatalf("start first: %v", err)
		}
		local := fixtureFirstNetioLocal(t, manager, first.ID)
		before, err := os.Lstat(local)
		if err != nil {
			t.Fatalf("stat first socket: %v", err)
		}
		beforeIno := before.Sys().(*syscall.Stat_t).Ino
		if _, err := manager.Start(second); err != nil {
			t.Fatalf("start second: %v", err)
		}
		if len(*apps) != 2 {
			t.Fatalf("captured app ids = %v, want 2 entries", *apps)
		}
		if (*apps)[0] == (*apps)[1] {
			t.Fatalf("colliding nodes received the same IOL app id %d", (*apps)[0])
		}
		after, err := os.Lstat(local)
		if err != nil {
			t.Fatalf("first socket path disappeared after second start: %v", err)
		}
		if after.Sys().(*syscall.Stat_t).Ino != beforeIno {
			t.Fatal("second IOL start replaced the first node's socket inode")
		}
	})

	t.Run("shared uid collision across labs remaps", func(t *testing.T) {
		iolSocketRoot = t.TempDir()
		manager := fixtureLegacyManager(t)
		image := fixtureFastEngineScript(t, manager.cfg.ImagesDir, "iol.bin")
		manager.cfg.IOLIourc = filepath.Join(t.TempDir(), "iourc")
		if err := os.WriteFile(manager.cfg.IOLIourc, []byte("licence\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		apps, _ := fixtureIOLStartCaptor(t, manager)
		firstID, secondID := fixtureFindIOLCollisionCrossLab(t, "lab-left", "lab-right")
		first := fixtureIOLSpec(firstID, "lab-left", image)
		second := fixtureIOLSpec(secondID, "lab-right", image)
		if _, err := manager.Start(first); err != nil {
			t.Fatalf("start first: %v", err)
		}
		local := fixtureFirstNetioLocal(t, manager, first.ID)
		before, err := os.Lstat(local)
		if err != nil {
			t.Fatalf("stat first socket: %v", err)
		}
		if _, err := manager.Start(second); err != nil {
			t.Fatalf("start second: %v", err)
		}
		if len(*apps) != 2 || (*apps)[0] == (*apps)[1] {
			t.Fatalf("shared-uid collision was not remapped: apps=%v", *apps)
		}
		after, err := os.Lstat(local)
		if err != nil || after.Sys().(*syscall.Stat_t).Ino != before.Sys().(*syscall.Stat_t).Ino {
			t.Fatalf("first node socket changed after cross-lab start: err=%v", err)
		}
	})
}

func fixtureVPCSSpec(id, lab string) Spec {
	spec := Spec{
		ID:       id,
		LabID:    lab,
		Name:     id,
		Engine:   "vpcs",
		Ethernet: 1,
		Networks: []string{network.BridgeName(lab, "0")},
	}
	spec.Normalize()

	return spec
}

func fixtureFindVPCSCollision(t *testing.T, lab string) (string, string) {
	t.Helper()
	seen := map[int]string{}
	for index := 0; index < 20000; index++ {
		id := fmt.Sprintf("pc%d", index)
		offset := vpcsMACOffset(Spec{ID: id, LabID: lab})
		if first, ok := seen[offset]; ok {
			return first, id
		}
		seen[offset] = id
	}
	t.Fatal("could not find colliding VPCS offsets")

	return "", ""
}

func fixtureVPCSStartCaptor(t *testing.T) (*[]int, func()) {
	t.Helper()
	original := engineSpawn
	var mu sync.Mutex
	offsets := []int{}
	engineSpawn = func(command *exec.Cmd) error {
		offset := -1
		for index, arg := range command.Args {
			if arg == "-m" && index+1 < len(command.Args) {
				offset, _ = strconv.Atoi(command.Args[index+1])
			}
		}
		mu.Lock()
		offsets = append(offsets, offset)
		mu.Unlock()
		command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
		return command.Start()
	}
	restore := func() { engineSpawn = original }
	t.Cleanup(restore)

	return &offsets, restore
}

// TestVPCSMACOffsetsAreReserved checks colliding VPCS
// offsets in one L2 scope must not receive the same -m value.
func TestVPCSMACOffsetsAreReserved(t *testing.T) {
	fixtureFakeTap(t)
	manager := newDiskTestManager(t, "/bin/true")
	manager.cfg.VPCSBinary = fixtureVPCSBinary(t)
	offsets, _ := fixtureVPCSStartCaptor(t)
	firstID, secondID := fixtureFindVPCSCollision(t, "lab-vpcs")
	first := fixtureVPCSSpec(firstID, "lab-vpcs")
	second := fixtureVPCSSpec(secondID, "lab-vpcs")
	if vpcsMACOffset(first) != vpcsMACOffset(second) {
		t.Fatal("fixture did not collide")
	}
	preferred := vpcsMACOffset(first)
	if _, err := manager.Start(first); err != nil {
		t.Fatalf("start first VPCS: %v", err)
	}
	if _, err := manager.Start(second); err != nil {
		t.Fatalf("start second VPCS: %v", err)
	}
	if len(*offsets) != 2 {
		t.Fatalf("captured offsets = %v, want 2 entries", *offsets)
	}
	if (*offsets)[0] != preferred {
		t.Fatalf("first VPCS offset changed from preferred %d to %d", preferred, (*offsets)[0])
	}
	if (*offsets)[0] == (*offsets)[1] {
		t.Fatalf("colliding VPCS nodes received the same MAC offset %d", (*offsets)[0])
	}
}

// --- Docker reuse dimensions ---

type fixtureDockerHostConfig struct {
	Memory    int64    `json:"Memory"`
	NanoCpus  int64    `json:"NanoCpus"`
	CpuQuota  int64    `json:"CpuQuota,omitempty"`
	CpuPeriod int64    `json:"CpuPeriod,omitempty"`
	CapAdd    []string `json:"CapAdd"`
	CapDrop   []string `json:"CapDrop"`
}

func fixtureMatchingHostConfig(spec Spec) *fixtureDockerHostConfig {
	caps := append([]string{}, dockerBaselineCaps...)
	caps = append(caps, dockerCapAdd(spec.Docker)...)
	return &fixtureDockerHostConfig{
		Memory:   int64(spec.RAM) * 1024 * 1024,
		NanoCpus: int64(spec.CPU) * 1_000_000_000,
		CapAdd:   caps,
		CapDrop:  []string{"ALL"},
	}
}

func fixtureDockerInspectJSON(spec Spec, host *fixtureDockerHostConfig) string {
	inspect := map[string]any{
		"Id": "fakeid",
		"Config": map[string]any{
			"Image": spec.Image,
			"Labels": map[string]string{
				dockerNodeLabel: spec.ID,
				dockerLabLabel:  spec.LabID,
			},
		},
		"State": map[string]any{
			"Status":   "running",
			"Running":  true,
			"Pid":      4242,
			"ExitCode": 0,
		},
		"NetworkSettings": map[string]any{},
	}
	if host != nil {
		inspect["HostConfig"] = host
	}
	encoded, err := json.Marshal([]any{inspect})
	if err != nil {
		panic(err)
	}
	return string(encoded)
}

func fixtureDockerScriptFromInspectFile(t *testing.T) (string, string, string) {
	t.Helper()
	inspectFile := filepath.Join(t.TempDir(), "inspect.json")
	t.Setenv("FAKE_DOCKER_INSPECT_FILE", inspectFile)
	body := `case "$1" in
image) exit 0 ;;
inspect) cat "$FAKE_DOCKER_INSPECT_FILE" ;;
create) echo creatednew ;;
start|stop|rm|exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, logPath := fakeDocker(t, body)
	return binary, logPath, inspectFile
}

func fixtureCallNames(calls []string) []string {
	names := make([]string, 0, len(calls))
	for _, call := range calls {
		fields := strings.Fields(call)
		if len(fields) > 0 {
			names = append(names, fields[0])
		}
	}
	return names
}

func TestDockerReuseRequiresEquivalentConfiguration(t *testing.T) {
	cases := []struct {
		name      string
		mutate    func(*fixtureDockerHostConfig) *fixtureDockerHostConfig
		wantWords []string
	}{
		{
			name: "revoked template capability",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				filtered := []string{}
				for _, capability := range host.CapAdd {
					if capability != "NET_ADMIN" {
						filtered = append(filtered, capability)
					}
				}
				host.CapAdd = filtered
				return host
			},
			wantWords: []string{"cannot be reused", "NET_ADMIN", "wipe"},
		},
		{
			name: "revoked baseline capability",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				filtered := []string{}
				for _, capability := range host.CapAdd {
					if capability != "CHOWN" {
						filtered = append(filtered, capability)
					}
				}
				host.CapAdd = filtered
				return host
			},
			wantWords: []string{"cannot be reused", "CHOWN", "wipe"},
		},
		{
			name: "added capability",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				host.CapAdd = append(host.CapAdd, "SYS_ADMIN")
				return host
			},
			wantWords: []string{"cannot be reused", "SYS_ADMIN", "wipe"},
		},
		{
			name: "changed memory",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				host.Memory = 256 * 1024 * 1024
				return host
			},
			wantWords: []string{"cannot be reused", "memory", "wipe"},
		},
		{
			name: "changed cpu nano",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				host.NanoCpus = 2_000_000_000
				return host
			},
			wantWords: []string{"cannot be reused", "cpu", "wipe"},
		},
		{
			name: "changed cpu quota",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				host.NanoCpus = 0
				host.CpuQuota = 200000
				host.CpuPeriod = 100000
				return host
			},
			wantWords: []string{"cannot be reused", "cpu", "wipe"},
		},
		{
			name: "missing cap drop all",
			mutate: func(host *fixtureDockerHostConfig) *fixtureDockerHostConfig {
				host.CapDrop = nil
				return host
			},
			wantWords: []string{"cannot be reused", "cap", "wipe"},
		},
		{
			name: "missing host config",
			mutate: func(*fixtureDockerHostConfig) *fixtureDockerHostConfig {
				return nil
			},
			wantWords: []string{"cannot be reused", "HostConfig", "wipe"},
		},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			spec := dockerTestSpec(t)
			host := testCase.mutate(fixtureMatchingHostConfig(spec))
			binary, logPath, inspectFile := fixtureDockerScriptFromInspectFile(t)
			if err := os.WriteFile(inspectFile, []byte(fixtureDockerInspectJSON(spec, host)), 0o600); err != nil {
				t.Fatal(err)
			}
			manager := newDockerTestManager(t, binary)
			info, err := manager.startDocker(spec, t.TempDir())
			if err == nil {
				t.Fatalf("incompatible container was reused: %+v", info)
			}
			for _, word := range testCase.wantWords {
				if !strings.Contains(strings.ToLower(err.Error()), strings.ToLower(word)) {
					t.Fatalf("error %q does not mention %q", err, word)
				}
			}
			calls := dockerCalls(t, logPath)
			for _, name := range fixtureCallNames(calls) {
				switch name {
				case "create", "start", "stop", "rm":
					t.Fatalf("incompatible reuse attempted docker %s: %v", name, calls)
				}
			}
		})
	}
}

func TestDockerReuseEquivalentNormalizedDimensions(t *testing.T) {
	cases := []struct {
		name   string
		mutate func(*fixtureDockerHostConfig)
	}{
		{
			name: "prefixed lowercase reordered duplicate capabilities",
			mutate: func(host *fixtureDockerHostConfig) {
				normalized := []string{}
				for index := len(host.CapAdd) - 1; index >= 0; index-- {
					normalized = append(normalized, "cap_"+strings.ToLower(host.CapAdd[index]))
				}
				normalized = append(normalized, "CAP_NET_ADMIN")
				host.CapAdd = normalized
				host.CapDrop = []string{"cap_all"}
			},
		},
		{
			name: "cpu quota and period equivalent",
			mutate: func(host *fixtureDockerHostConfig) {
				host.NanoCpus = 0
				host.CpuQuota = 100000
				host.CpuPeriod = 100000
			},
		},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			spec := dockerTestSpec(t)
			host := fixtureMatchingHostConfig(spec)
			testCase.mutate(host)
			binary, logPath, inspectFile := fixtureDockerScriptFromInspectFile(t)
			if err := os.WriteFile(inspectFile, []byte(fixtureDockerInspectJSON(spec, host)), 0o600); err != nil {
				t.Fatal(err)
			}
			manager := newDockerTestManager(t, binary)
			info, err := manager.startDocker(spec, t.TempDir())
			if err != nil {
				t.Fatalf("equivalent normalized container was refused: %v", err)
			}
			if info.State != "running" {
				t.Fatalf("unexpected node info: %+v", info)
			}
			calls := dockerCalls(t, logPath)
			if callsContain(calls, "create") {
				t.Fatalf("equivalent container was recreated: %v", calls)
			}
			if !callsContain(calls, "start fakeid") {
				t.Fatalf("equivalent container was not started: %v", calls)
			}
		})
	}
}

func TestDockerLegacyMissingInspectPreservesStoppedState(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Ethernet = 0
	spec.Networks = nil
	binary, logPath, inspectFile := fixtureDockerScriptFromInspectFile(t)
	if err := os.WriteFile(inspectFile, []byte(fixtureDockerInspectJSON(spec, nil)), 0o600); err != nil {
		t.Fatal(err)
	}
	manager := newDockerTestManager(t, binary)
	runDir := manager.runDirFor(spec.ID, spec.LabID)
	if err := os.MkdirAll(runDir, 0o750); err != nil {
		t.Fatal(err)
	}
	marker := filepath.Join(runDir, "preserved-marker")
	if err := os.WriteFile(marker, []byte("keep"), 0o600); err != nil {
		t.Fatal(err)
	}
	statePath := manager.statePathFor(spec.ID, spec.LabID)
	if err := manager.writeStateFile(statePath, nodeState{
		ID:          spec.ID,
		LabID:       spec.LabID,
		Engine:      "docker",
		RunDir:      runDir,
		ContainerID: "fakeid",
		Image:       spec.Image,
		Docker:      spec.Docker,
		Spec:        &spec,
	}); err != nil {
		t.Fatalf("write state: %v", err)
	}

	if info, err := manager.Start(spec); err == nil {
		t.Fatalf("legacy container missing HostConfig was reused: %+v", info)
	}
	if _, err := os.Stat(statePath); err != nil {
		t.Fatalf("refused reuse removed state file: %v", err)
	}
	if data, err := os.ReadFile(marker); err != nil || string(data) != "keep" {
		t.Fatalf("refused reuse removed stopped run state: %q %v", data, err)
	}
	calls := dockerCalls(t, logPath)
	for _, name := range fixtureCallNames(calls) {
		switch name {
		case "create", "start", "stop", "rm":
			t.Fatalf("refused legacy reuse attempted docker %s: %v", name, calls)
		}
	}

	// A fresh manager (agent restart) reuses the same container once inspect
	// reports the equivalent normalized HostConfig.
	if err := os.WriteFile(inspectFile, []byte(fixtureDockerInspectJSON(spec, fixtureMatchingHostConfig(spec))), 0o600); err != nil {
		t.Fatal(err)
	}
	cfg := manager.cfg
	restarted := NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
	restarted.net.SysClassNet = t.TempDir()
	restarted.net.Run = func(string, ...string) ([]byte, error) { return nil, nil }
	t.Cleanup(restarted.Shutdown)
	if info, err := restarted.Start(spec); err != nil {
		t.Fatalf("matching container was not reused after agent restart: %v", err)
	} else if info.State != "running" {
		t.Fatalf("unexpected restarted node info: %+v", info)
	}
	calls = dockerCalls(t, logPath)
	if callsContain(calls, "create") {
		t.Fatalf("matching container was recreated after restart: %v", calls)
	}
}

// TestPortProbeRecognizesIPv6Loopback verifies the B2 listener probes for
// both supported address families; production engine fixtures bind IPv4.
func TestPortProbeRecognizesIPv6Loopback(t *testing.T) {
	tcpListener, err := net.Listen("tcp6", "[::1]:0")
	if err != nil {
		t.Skipf("IPv6 loopback listener unavailable: %v", err)
	}
	defer tcpListener.Close()
	tcpPort := tcpListener.Addr().(*net.TCPAddr).Port
	owned, foreign, err := probeTCPListenerOwnership(os.Getpid(), tcpPort)
	if err != nil || !owned || foreign {
		t.Fatalf("IPv6 TCP probe = owned:%v foreign:%v err=%v", owned, foreign, err)
	}
	udpListener, err := net.ListenPacket("udp6", "[::1]:0")
	if err != nil {
		t.Skipf("IPv6 UDP listener unavailable: %v", err)
	}
	defer udpListener.Close()
	udpPort := udpListener.LocalAddr().(*net.UDPAddr).Port
	owned, foreign, err = probeUDPListenerOwnership(os.Getpid(), udpPort)
	if err != nil || !owned || foreign {
		t.Fatalf("IPv6 UDP probe = owned:%v foreign:%v err=%v", owned, foreign, err)
	}
}

func TestIOLReservationsReleaseOnStopAndFailure(t *testing.T) {
	originalRoot := iolSocketRoot
	t.Cleanup(func() { iolSocketRoot = originalRoot })
	fixtureFakeTap(t)

	t.Run("stop and restart keep stable non-colliding ids", func(t *testing.T) {
		iolSocketRoot = t.TempDir()
		manager := newPerLabTestManager(t, 4)
		image := fixtureFastEngineScript(t, manager.cfg.ImagesDir, "iol.bin")
		manager.cfg.IOLIourc = filepath.Join(t.TempDir(), "iourc")
		if err := os.WriteFile(manager.cfg.IOLIourc, []byte("licence\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		apps, _ := fixtureIOLStartCaptor(t, manager)
		firstID, secondID := fixtureFindIOLCollisionSameLab(t, "lab-restart")
		first := fixtureIOLSpec(firstID, "lab-restart", image)
		second := fixtureIOLSpec(secondID, "lab-restart", image)
		preferred := iolAppID(first)
		if preferred != iolAppID(second) {
			t.Fatal("fixture did not collide")
		}
		if _, err := manager.Start(first); err != nil {
			t.Fatalf("start first: %v", err)
		}
		if _, err := manager.Start(second); err != nil {
			t.Fatalf("start second: %v", err)
		}
		if len(*apps) != 2 || (*apps)[0] != preferred || (*apps)[1] == preferred {
			t.Fatalf("initial allocation = %v, want preferred %d then alternate", *apps, preferred)
		}
		alternate := (*apps)[1]
		if err := manager.Stop(second.ID); err != nil {
			t.Fatalf("stop second: %v", err)
		}
		if _, err := manager.Start(second); err != nil {
			t.Fatalf("restart second: %v", err)
		}
		if got := (*apps)[2]; got != alternate {
			t.Fatalf("restarted second app id = %d, want stable alternate %d", got, alternate)
		}
		if err := manager.Stop(first.ID); err != nil {
			t.Fatalf("stop first: %v", err)
		}
		if _, err := manager.Start(first); err != nil {
			t.Fatalf("restart first: %v", err)
		}
		if got := (*apps)[3]; got != preferred {
			t.Fatalf("restarted first app id = %d, want preferred %d", got, preferred)
		}
	})

	t.Run("failed start releases reservation", func(t *testing.T) {
		iolSocketRoot = t.TempDir()
		manager := newPerLabTestManager(t, 4)
		image := fixtureFastEngineScript(t, manager.cfg.ImagesDir, "iol.bin")
		manager.cfg.IOLIourc = filepath.Join(t.TempDir(), "iourc")
		if err := os.WriteFile(manager.cfg.IOLIourc, []byte("licence\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		original := engineSpawn
		t.Cleanup(func() { engineSpawn = original })
		spawns := 0
		captured := 0
		engineSpawn = func(command *exec.Cmd) error {
			spawns++
			if spawns == 1 {
				return errForcedStartFailure
			}
			captured, _ = strconv.Atoi(command.Args[len(command.Args)-1])
			command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
			return command.Start()
		}
		firstID, secondID := fixtureFindIOLCollisionSameLab(t, "lab-fail-release")
		first := fixtureIOLSpec(firstID, "lab-fail-release", image)
		second := fixtureIOLSpec(secondID, "lab-fail-release", image)
		if _, err := manager.Start(first); !errors.Is(err, errForcedStartFailure) {
			t.Fatalf("first start = %v, want forced failure", err)
		}
		if _, err := manager.Start(second); err != nil {
			t.Fatalf("second start: %v", err)
		}
		if want := iolAppID(second); captured != want {
			t.Fatalf("failed start leaked reservation: second app id = %d, want preferred %d", captured, want)
		}
	})
}

func TestIOLIdentifierExhaustion(t *testing.T) {
	originalRoot := iolSocketRoot
	t.Cleanup(func() { iolSocketRoot = originalRoot })
	iolSocketRoot = t.TempDir()
	manager := newPerLabTestManager(t, 1)
	identity, err := manager.labIdentityFor(Spec{ID: "seed", LabID: "lab-exhaust"})
	if err != nil {
		t.Fatal(err)
	}
	var reservations []*iolIDReservation
	var exhausted error
	for index := 0; index < 2000; index++ {
		spec := fixtureIOLSpec(fmt.Sprintf("exhaust-%d", index), "lab-exhaust", "/bin/true")
		_, _, reservation, reserveErr := manager.reserveIOLIDs(spec, identity)
		if reserveErr != nil {
			exhausted = reserveErr
			break
		}
		reservations = append(reservations, reservation)
	}
	if exhausted == nil {
		t.Fatal("IOL identifier space did not report exhaustion")
	}
	if !errors.Is(exhausted, ErrEngineUnavailable) || !strings.Contains(strings.ToLower(exhausted.Error()), "exhausted") {
		t.Fatalf("unexpected exhaustion error: %v", exhausted)
	}
	manager.releaseIOLReservation(reservations[0])
	if _, _, _, err := manager.reserveIOLIDs(fixtureIOLSpec("after-release", "lab-exhaust", "/bin/true"), identity); err != nil {
		t.Fatalf("released identifier was not reusable: %v", err)
	}
}

func TestIOLPeerOverlapAvoided(t *testing.T) {
	originalRoot := iolSocketRoot
	t.Cleanup(func() { iolSocketRoot = originalRoot })
	iolSocketRoot = t.TempDir()
	fixtureFakeTap(t)
	manager := newPerLabTestManager(t, 4)
	image := fixtureFastEngineScript(t, manager.cfg.ImagesDir, "iol.bin")
	manager.cfg.IOLIourc = filepath.Join(t.TempDir(), "iourc")
	if err := os.WriteFile(manager.cfg.IOLIourc, []byte("licence\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	fixtureIOLStartCaptor(t, manager)

	// Find two node IDs whose preferred pair sets intersect through an app/peer
	// cross-collision while their app IDs differ.
	seen := map[int]string{}
	var firstID, secondID string
	for index := 0; index < 50000 && firstID == ""; index++ {
		id := fmt.Sprintf("peer-%d", index)
		app := iolAppID(Spec{ID: id, LabID: "lab-peer"})
		peer := iolPeerID(app)
		if prior, ok := seen[peer]; ok {
			firstID, secondID = prior, id
			break
		}
		seen[app] = id
	}
	if firstID == "" {
		t.Skip("could not find an app/peer cross-collision fixture")
	}
	first := fixtureIOLSpec(firstID, "lab-peer", image)
	second := fixtureIOLSpec(secondID, "lab-peer", image)
	if _, err := manager.Start(first); err != nil {
		t.Fatalf("start first: %v", err)
	}
	if _, err := manager.Start(second); err != nil {
		t.Fatalf("start second: %v", err)
	}
	paths := map[string]string{}
	for _, id := range []string{first.ID, second.ID} {
		manager.mu.Lock()
		node := manager.nodes[id]
		manager.mu.Unlock()
		for _, closer := range node.Relays {
			relay, ok := closer.(*iolNetioRelay)
			if !ok {
				continue
			}
			for _, path := range []string{relay.local, relay.target.Name} {
				if owner, conflict := paths[path]; conflict && owner != id {
					t.Fatalf("socket path %s shared by %s and %s", path, owner, id)
				}
				paths[path] = id
			}
		}
	}
}

func TestVPCSReservationsReleaseAndScope(t *testing.T) {
	fixtureFakeTap(t)
	manager := newDiskTestManager(t, "/bin/true")
	manager.cfg.VPCSBinary = fixtureVPCSBinary(t)
	offsets, _ := fixtureVPCSStartCaptor(t)
	firstID, secondID := fixtureFindVPCSCollision(t, "lab-vpcs-restart")
	first := fixtureVPCSSpec(firstID, "lab-vpcs-restart")
	second := fixtureVPCSSpec(secondID, "lab-vpcs-restart")
	preferred := vpcsMACOffset(first)
	if _, err := manager.Start(first); err != nil {
		t.Fatalf("start first: %v", err)
	}
	if _, err := manager.Start(second); err != nil {
		t.Fatalf("start second: %v", err)
	}
	if len(*offsets) != 2 || (*offsets)[0] != preferred || (*offsets)[1] == preferred {
		t.Fatalf("initial offsets = %v, want preferred %d then alternate", *offsets, preferred)
	}
	alternate := (*offsets)[1]
	if err := manager.Stop(second.ID); err != nil {
		t.Fatalf("stop second: %v", err)
	}
	if _, err := manager.Start(second); err != nil {
		t.Fatalf("restart second: %v", err)
	}
	if got := (*offsets)[2]; got != alternate {
		t.Fatalf("restarted second offset = %d, want stable alternate %d", got, alternate)
	}
	if err := manager.Stop(first.ID); err != nil {
		t.Fatalf("stop first: %v", err)
	}
	if _, err := manager.Start(first); err != nil {
		t.Fatalf("restart first: %v", err)
	}
	if got := (*offsets)[3]; got != preferred {
		t.Fatalf("restarted first offset = %d, want preferred %d", got, preferred)
	}

	// Exhaustion in one L2 scope fails closed and releases cleanly.
	scopeSpec := fixtureVPCSSpec("scope-seed", "lab-vpcs-exhaust")
	var reservations []*vpcsMACReservation
	var exhausted error
	for index := 0; index < 300; index++ {
		candidate := fixtureVPCSSpec(fmt.Sprintf("scope-%d", index), "lab-vpcs-exhaust")
		_, reservation, err := manager.reserveVPCSMACOffset(candidate)
		if err != nil {
			exhausted = err
			break
		}
		reservations = append(reservations, reservation)
	}
	if exhausted == nil {
		t.Fatal("VPCS offset space did not report exhaustion")
	}
	if !errors.Is(exhausted, ErrEngineUnavailable) || !strings.Contains(strings.ToLower(exhausted.Error()), "exhausted") {
		t.Fatalf("unexpected VPCS exhaustion error: %v", exhausted)
	}
	manager.releaseVPCSMACReservation(reservations[0])
	if _, _, err := manager.reserveVPCSMACOffset(scopeSpec); err != nil {
		t.Fatalf("released VPCS offset was not reusable: %v", err)
	}

	// A separate L2 bridge scope has its own offset namespace.
	otherScope := fixtureVPCSSpec(first.ID, "lab-vpcs-other-bridge")
	otherScope.Networks = []string{network.BridgeName("lab-vpcs-other", "0")}
	offset, reservation, err := manager.reserveVPCSMACOffset(otherScope)
	if err != nil || offset != vpcsMACOffset(otherScope) || reservation == nil {
		t.Fatalf("separate L2 scope did not get its preferred offset: offset=%d err=%v", offset, err)
	}
	manager.releaseVPCSMACReservation(reservation)
}

func TestVPCSFailedStartReleasesReservation(t *testing.T) {
	fixtureFakeTap(t)
	manager := newDiskTestManager(t, "/bin/true")
	manager.cfg.VPCSBinary = fixtureVPCSBinary(t)
	original := engineSpawn
	t.Cleanup(func() { engineSpawn = original })
	spawns := 0
	captured := -1
	engineSpawn = func(command *exec.Cmd) error {
		spawns++
		if spawns == 1 {
			return errForcedStartFailure
		}
		for index, arg := range command.Args {
			if arg == "-m" && index+1 < len(command.Args) {
				captured, _ = strconv.Atoi(command.Args[index+1])
			}
		}
		command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
		return command.Start()
	}
	firstID, secondID := fixtureFindVPCSCollision(t, "lab-vpcs-fail")
	first := fixtureVPCSSpec(firstID, "lab-vpcs-fail")
	second := fixtureVPCSSpec(secondID, "lab-vpcs-fail")
	if _, err := manager.Start(first); !errors.Is(err, errForcedStartFailure) {
		t.Fatalf("first start = %v, want forced failure", err)
	}
	if _, err := manager.Start(second); err != nil {
		t.Fatalf("second start: %v", err)
	}
	if want := vpcsMACOffset(second); captured != want {
		t.Fatalf("failed start leaked MAC reservation: got %d want preferred %d", captured, want)
	}
}

func TestPortProbeProductionSandboxFallback(t *testing.T) {
	originalHook := processFDInodeSet
	t.Cleanup(func() { processFDInodeSet = originalHook })

	sleepPath, err := exec.LookPath("sleep")
	if err != nil {
		t.Skip("sleep binary is required")
	}
	child := exec.Command(sleepPath, "30")
	if err := child.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_ = child.Process.Kill()
		_ = child.Wait()
	})

	t.Run("denied proc fd rejects same-uid foreign listener", func(t *testing.T) {
		processFDInodeSet = func(int) (map[string]bool, error) { return nil, os.ErrPermission }
		tcpListener, err := net.Listen("tcp4", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		defer tcpListener.Close()
		tcpPort := tcpListener.Addr().(*net.TCPAddr).Port
		owned, _, err := probeTCPListenerOwnership(child.Process.Pid, tcpPort)
		if owned || err == nil {
			t.Fatalf("same-uid foreign TCP listener accepted under denied fd visibility: owned=%v err=%v", owned, err)
		}
		udpListener, err := net.ListenPacket("udp4", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		defer udpListener.Close()
		udpPort := udpListener.LocalAddr().(*net.UDPAddr).Port
		owned, _, err = probeUDPListenerOwnership(child.Process.Pid, udpPort)
		if owned || err == nil {
			t.Fatalf("same-uid foreign UDP listener accepted under denied fd visibility: owned=%v err=%v", owned, err)
		}
	})

	t.Run("fsuid retry distinguishes same-uid foreign listener", func(t *testing.T) {
		realProbe := originalHook
		calls := 0
		processFDInodeSet = func(pid int) (map[string]bool, error) {
			calls++
			if calls == 1 {
				return nil, os.ErrPermission
			}
			return realProbe(pid)
		}
		tcpListener, err := net.Listen("tcp4", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		defer tcpListener.Close()
		tcpPort := tcpListener.Addr().(*net.TCPAddr).Port
		owned, foreign, err := probeTCPListenerOwnership(child.Process.Pid, tcpPort)
		if err != nil || owned || !foreign {
			t.Fatalf("same-uid foreign TCP retry probe = owned:%v foreign:%v err:%v", owned, foreign, err)
		}
		// Positive retry: the expected process owns its listener.
		calls = 0
		owned, foreign, err = probeTCPListenerOwnership(os.Getpid(), tcpPort)
		if err != nil || !owned || foreign {
			t.Fatalf("expected-owner TCP retry probe = owned:%v foreign:%v err:%v", owned, foreign, err)
		}
	})

	t.Run("fixture address families", func(t *testing.T) {
		foreignEntry := []socketInodeEntry{{inode: "999999999", uid: uint32(os.Geteuid() + 1)}}
		processFDInodeSet = originalHook
		if owned, foreign, err := socketEntriesOwnership(os.Getpid(), foreignEntry); err != nil || owned || !foreign {
			t.Fatalf("foreign entry probe = owned:%v foreign:%v err:%v", owned, foreign, err)
		}
		tcpFixture := "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n" +
			"   0: 00000000:1F90 00000000:0000 0A 00000000:00000000 00:00000000 00000000  200000        0 4242 1 0\n"
		entries := parseProcNetTable(tcpFixture, 8080, true, false)
		if len(entries) != 1 || entries[0].inode != "4242" || entries[0].uid != 200000 {
			t.Fatalf("IPv4 wildcard fixture parse = %+v", entries)
		}
		tcp6Fixture := "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n" +
			"   0: 00000000000000000000000001000000:1F90 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000  200000        0 4243 1 0\n"
		entries6 := parseProcNetTable(tcp6Fixture, 8080, true, true)
		if len(entries6) != 1 || entries6[0].inode != "4243" {
			t.Fatalf("IPv6 loopback fixture parse = %+v", entries6)
		}
	})
}

func TestDockerReuseEquivalentDefaults(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Docker = &DockerOptions{}
	spec.Normalize()
	host := fixtureMatchingHostConfig(spec)
	binary, logPath, inspectFile := fixtureDockerScriptFromInspectFile(t)
	if err := os.WriteFile(inspectFile, []byte(fixtureDockerInspectJSON(spec, host)), 0o600); err != nil {
		t.Fatal(err)
	}
	manager := newDockerTestManager(t, binary)
	if info, err := manager.startDocker(spec, t.TempDir()); err != nil {
		t.Fatalf("default equivalent container refused: %v", err)
	} else if info.State != "running" {
		t.Fatalf("unexpected info: %+v", info)
	}
	calls := dockerCalls(t, logPath)
	if callsContain(calls, "create") || !callsContain(calls, "start fakeid") {
		t.Fatalf("unexpected reuse calls: %v", calls)
	}
}

func TestEngineCredentialParsingUsesUint32Range(t *testing.T) {
	originalRoot := procRootPath
	t.Cleanup(func() { procRootPath = originalRoot })
	root := t.TempDir()
	procRootPath = root

	writeStatus := func(path, uidLine, gidLine string) {
		t.Helper()
		if err := os.MkdirAll(filepath.Dir(path), 0o750); err != nil {
			t.Fatal(err)
		}
		body := "Name:\tengine\n" + uidLine + gidLine
		if err := os.WriteFile(path, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
	}

	writeStatus(
		filepath.Join(root, "self", "status"),
		"Uid:\t4294967295\t4294967295\t4294967295\t4294967295\n",
		"Gid:\t2147483648\t2147483648\t2147483648\t2147483648\n",
	)
	uid, gid, ok := currentFSIDs()
	if !ok || uid != uint32(0xffffffff) || gid != uint32(0x80000000) {
		t.Fatalf("currentFSIDs = %d/%d ok=%v, want full uint32 range", uid, gid, ok)
	}
	if _, err := withEngineFSIDs(uid, gid, func() (map[string]bool, error) {
		return map[string]bool{"inode": true}, nil
	}); err != nil {
		t.Fatalf("unchanged high uint32 credentials failed: %v", err)
	}

	writeStatus(
		filepath.Join(root, "4242", "status"),
		"Uid:\t4294967295\t4294967295\t4294967295\n",
		"Gid:\t2147483648\t2147483648\t2147483648\n",
	)
	uid, gid, ok = processEngineCredential(4242)
	if !ok || uid != uint32(0xffffffff) || gid != uint32(0x80000000) {
		t.Fatalf("processEngineCredential = %d/%d ok=%v, want full uint32 range", uid, gid, ok)
	}

	writeStatus(
		filepath.Join(root, "4243", "status"),
		"Uid:\t1000\t1001\t1000\n",
		"Gid:\t1000\t1000\t1000\n",
	)
	if _, _, ok := processEngineCredential(4243); ok {
		t.Fatal("non-uniform uid status must be rejected")
	}
}
