// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/network"
)

func boolPointer(value bool) *bool {
	return &value
}

// fakeDocker writes a docker shell script that records every argv in the file
// named by FAKE_DOCKER_LOG and then runs body. Tests inject it through
// cfg.DockerBinary so no daemon and no real docker binary are needed.
func fakeDocker(t *testing.T, body string) (string, string) {
	t.Helper()
	dir := t.TempDir()
	logPath := filepath.Join(dir, "argv.log")
	scriptPath := filepath.Join(dir, "docker")
	script := "#!/bin/sh\nprintf '%s\\n' \"$*\" >> \"$FAKE_DOCKER_LOG\"\n" + body + "\n"
	if err := os.WriteFile(scriptPath, []byte(script), 0o755); err != nil {
		t.Fatalf("write fake docker: %v", err)
	}
	t.Setenv("FAKE_DOCKER_LOG", logPath)

	return scriptPath, logPath
}

func dockerCalls(t *testing.T, path string) []string {
	t.Helper()
	data, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		t.Fatalf("read fake docker log: %v", err)
	}
	lines := strings.Split(strings.TrimSpace(string(data)), "\n")
	if len(lines) == 1 && lines[0] == "" {
		return nil
	}

	return lines
}

func callsContain(calls []string, want string) bool {
	for _, call := range calls {
		if call == want || strings.HasPrefix(call, want+" ") {
			return true
		}
	}

	return false
}

func newDockerTestManager(t *testing.T, binary string) *Manager {
	t.Helper()

	return newDockerTestManagerWithLogger(
		t,
		binary,
		slog.New(slog.NewTextHandler(io.Discard, nil)),
	)
}

func newDockerTestManagerWithLogger(t *testing.T, binary string, logger *slog.Logger) *Manager {
	t.Helper()
	cfg := config.Config{
		RunDir:         t.TempDir(),
		StateDir:       t.TempDir(),
		ImagesDir:      t.TempDir(),
		CgroupRoot:     t.TempDir(),
		DisableCgroups: true,
		NetworkBackend: network.BackendLinux,
		VMUser:         "teralab-vm",
		DockerBinary:   binary,
		AllowRootVM:    true,
	}
	manager := NewManager(cfg, logger)
	manager.net.SysClassNet = t.TempDir()
	manager.net.Run = func(name string, args ...string) ([]byte, error) { return nil, nil }
	// Close console clients and stop fake containers before TempDir cleanup.
	t.Cleanup(manager.Shutdown)

	return manager
}

func captureNetworkRun(manager *Manager) *[]string {
	calls := []string{}
	manager.net.Run = func(name string, args ...string) ([]byte, error) {
		calls = append(calls, strings.TrimSpace(name+" "+strings.Join(args, " ")))

		return nil, nil
	}

	return &calls
}

func dockerTestSpec(t *testing.T) Spec {
	t.Helper()
	bridge := network.BridgeName("lab-1", "net-1")
	spec := Spec{
		ID:            "node-1",
		LabID:         "lab-1",
		Name:          "R1",
		Engine:        "docker",
		Image:         "frrouting/frr:10.0.1",
		TemplateImage: "frrouting/frr:10.0.1",
		Ethernet:      2,
		Networks:      []string{bridge, ""},
		Docker: &DockerOptions{
			ConsoleCommand: "/usr/bin/vtysh",
			CapAdd:         []string{"NET_ADMIN"},
		},
	}
	spec.Normalize()
	if err := spec.Validate(nil); err != nil {
		t.Fatalf("docker spec does not validate: %v", err)
	}

	return spec
}

// shortDockerReadyPoll shortens the production 100 ms cadence for a unit
// test and restores it when the test ends.
func shortDockerReadyPoll(t *testing.T, interval time.Duration) {
	t.Helper()
	previous := dockerReadyPollInterval
	dockerReadyPollInterval = interval
	t.Cleanup(func() { dockerReadyPollInterval = previous })
}

func dockerReadyProbeSpec(t *testing.T, timeout int) Spec {
	t.Helper()
	spec := dockerTestSpec(t)
	spec.Docker.Daemons = []string{"zebra", "ospfd"}
	spec.Docker.ReadyCommand = []string{"/usr/bin/vtysh", "-c", "show daemons"}
	spec.Docker.ReadyTimeoutSeconds = timeout
	spec.Normalize()
	if err := spec.Validate(nil); err != nil {
		t.Fatalf("ready probe spec does not validate: %v", err)
	}

	return spec
}

func TestDockerDaemonsReadyUsesExactStdoutFields(t *testing.T) {
	cases := []struct {
		name    string
		daemons []string
		output  string
		want    bool
	}{
		{name: "no selection accepts any successful probe", output: "", want: true},
		{name: "full list", daemons: []string{"zebra", "ospfd"}, output: "mgmtd zebra ospfd staticd watchfrr\n", want: true},
		{name: "partial list", daemons: []string{"zebra", "ospfd"}, output: "mgmtd zebra watchfrr\n", want: false},
		{name: "substring is not a daemon", daemons: []string{"ospfd"}, output: "notospfd here\n", want: false},
		{name: "empty output", daemons: []string{"zebra"}, output: "", want: false},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			if got := dockerDaemonsReady(testCase.daemons, testCase.output); got != testCase.want {
				t.Fatalf("dockerDaemonsReady(%v, %q) = %v, want %v", testCase.daemons, testCase.output, got, testCase.want)
			}
		})
	}
}

func TestDockerWaitReadyProbeOutcomes(t *testing.T) {
	cases := []struct {
		name      string
		daemons   []string
		timeout   int
		responses []struct {
			output string
			err    error
		}
		wantCalls int32
	}{
		{
			name:    "full daemon list on the first call",
			daemons: []string{"zebra", "ospfd"},
			timeout: 2,
			responses: []struct {
				output string
				err    error
			}{{output: "mgmtd zebra ospfd staticd watchfrr\n"}},
			wantCalls: 1,
		},
		{
			name:    "partial list polls until every daemon appears",
			daemons: []string{"zebra", "ospfd"},
			timeout: 2,
			responses: []struct {
				output string
				err    error
			}{
				{output: "mgmtd watchfrr\n"},
				{output: "mgmtd zebra ospfd staticd watchfrr\n"},
			},
			wantCalls: 2,
		},
		{
			name:    "probe without daemons only needs exit code zero",
			timeout: 2,
			responses: []struct {
				output string
				err    error
			}{{output: "ok\n"}},
			wantCalls: 1,
		},
		{
			name:    "a failed probe is retried",
			timeout: 2,
			responses: []struct {
				output string
				err    error
			}{
				{output: "starting\n", err: errors.New("exit status 1")},
				{output: "ok\n"},
			},
			wantCalls: 2,
		},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			shortDockerReadyPoll(t, time.Millisecond)
			manager := newDockerTestManager(t, "/bin/true")
			spec := dockerReadyProbeSpec(t, testCase.timeout)
			spec.Docker.Daemons = testCase.daemons
			var calls atomic.Int32
			manager.docker.run = func(_ context.Context, args ...string) ([]byte, error) {
				if got, want := strings.Join(args, " "), "exec cid /usr/bin/vtysh -c show daemons"; got != want {
					t.Errorf("probe argv = %q, want %q", got, want)
				}
				index := int(calls.Add(1)) - 1
				if index >= len(testCase.responses) {
					index = len(testCase.responses) - 1
				}
				response := testCase.responses[index]

				return []byte(response.output), response.err
			}

			if err := manager.waitDockerReady(spec, "cid"); err != nil {
				t.Fatalf("wait docker ready: %v", err)
			}
			if got := calls.Load(); got != testCase.wantCalls {
				t.Fatalf("probe calls = %d, want %d", got, testCase.wantCalls)
			}
		})
	}
}

func TestDockerWaitReadyTimeoutReportsOutputAndDaemons(t *testing.T) {
	shortDockerReadyPoll(t, 5*time.Millisecond)
	manager := newDockerTestManager(t, "/bin/true")
	spec := dockerReadyProbeSpec(t, 1)

	var calls atomic.Int32
	manager.docker.run = func(_ context.Context, _ ...string) ([]byte, error) {
		calls.Add(1)

		return []byte("mgmtd zebra watchfrr\n"), errors.New("exit status 1: warning: ospfd not started")
	}
	start := time.Now()
	err := manager.waitDockerReady(spec, "cid")
	if err == nil {
		t.Fatal("a probe that never sees every daemon must time out")
	}
	if elapsed := time.Since(start); elapsed > 3*time.Second {
		t.Fatalf("probe took %s despite a 1 s timeout", elapsed)
	}
	for _, want := range []string{
		"did not pass within 1s",
		"selected daemons: zebra, ospfd",
		"last stdout: mgmtd zebra watchfrr",
		"warning: ospfd not started",
		"context deadline exceeded",
	} {
		if !strings.Contains(err.Error(), want) {
			t.Fatalf("expected %q in %v", want, err)
		}
	}
	if calls.Load() < 2 {
		t.Fatalf("probe polled %d times, want at least 2", calls.Load())
	}
}

func TestDockerStartReadyProbeRunsBeforeReadyAndAttach(t *testing.T) {
	shortDockerReadyPoll(t, time.Millisecond)
	body := `case "$1" in
image) exit 0 ;;
inspect)
  if [ "$2" = "teralab-node-1" ]; then
    echo "Error: No such object: $2" >&2
    exit 1
  fi
  cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{"SandboxKey":"/var/run/docker/netns/abc"}}]
JSON
  ;;
create) echo fakeid ;;
start) exit 0 ;;
cp) cat >/dev/null; exit 0 ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, _ := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	spec := dockerReadyProbeSpec(t, 2)
	spec.Normalize()

	var mu sync.Mutex
	var netCalls []string
	manager.net.Run = func(name string, args ...string) ([]byte, error) {
		mu.Lock()
		netCalls = append(netCalls, strings.TrimSpace(name+" "+strings.Join(args, " ")))
		mu.Unlock()

		return nil, nil
	}
	realClient := *manager.docker
	realClient.run = nil
	var probeCalls atomic.Int32
	manager.docker.run = func(ctx context.Context, args ...string) ([]byte, error) {
		if len(args) > 0 && args[0] == "exec" && strings.Contains(strings.Join(args, " "), "show daemons") {
			probeCalls.Add(1)
			mu.Lock()
			attached := len(netCalls)
			mu.Unlock()
			if attached != 0 {
				t.Errorf("veth attach started before the readiness probe: %v", netCalls)
			}
			if _, registered := manager.nodes[spec.ID]; registered {
				t.Error("node was registered before the readiness probe completed")
			}
			if probeCalls.Load() == 1 {
				return []byte("mgmtd watchfrr\n"), nil
			}

			return []byte("mgmtd zebra ospfd staticd watchfrr\n"), nil
		}

		return realClient.execute(ctx, args...)
	}

	info, err := manager.startDocker(spec, t.TempDir())
	if err != nil {
		t.Fatalf("start docker with probe: %v", err)
	}
	if !info.Ready || info.State != "running" {
		t.Fatalf("node must be ready after the probe and interface attach: %+v", info)
	}
	if probeCalls.Load() < 2 {
		t.Fatalf("probe ran %d times, want a partial response then a full one", probeCalls.Load())
	}
	if len(netCalls) == 0 {
		t.Fatal("the interface attach did not run")
	}
}

func TestDockerStartWithoutProbeIsImmediatelyReady(t *testing.T) {
	body := `case "$1" in
image) exit 0 ;;
inspect) cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{}}]
JSON
  ;;
start) exit 0 ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, _ := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	spec := dockerTestSpec(t)
	spec.Ethernet = 0
	spec.Networks = nil
	manager.net.Run = func(string, ...string) ([]byte, error) { return nil, nil }
	var probeCalls atomic.Int32
	realClient := *manager.docker
	realClient.run = nil
	manager.docker.run = func(ctx context.Context, args ...string) ([]byte, error) {
		if strings.Contains(strings.Join(args, " "), "show daemons") {
			probeCalls.Add(1)
		}

		return realClient.execute(ctx, args...)
	}

	info, err := manager.startDocker(spec, t.TempDir())
	if err != nil {
		t.Fatalf("start docker without probe: %v", err)
	}
	if !info.Ready || info.State != "running" {
		t.Fatalf("a node without a probe must be ready when its container runs: %+v", info)
	}
	if probeCalls.Load() != 0 {
		t.Fatalf("a node without ready_command ran %d probes", probeCalls.Load())
	}
}

func TestDockerStartProbeTimeoutCleansUp(t *testing.T) {
	cases := []struct {
		name          string
		inspectBody   string
		wantCleanup   string
		forbiddenCall string
	}{
		{
			name: "fresh container is removed",
			inspectBody: `if [ "$2" = "teralab-node-1" ]; then
    echo "Error: No such object: $2" >&2
    exit 1
  fi
  cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{}}]
JSON`,
			wantCleanup:   "rm -f fakeid",
			forbiddenCall: "stop fakeid",
		},
		{
			name: "reused container is stopped",
			inspectBody: `cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{}}]
JSON`,
			wantCleanup:   "stop fakeid",
			forbiddenCall: "rm -f fakeid",
		},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			shortDockerReadyPoll(t, 10*time.Millisecond)
			body := `case "$1" in
image) exit 0 ;;
inspect)
  ` + testCase.inspectBody + `
  ;;
create) echo fakeid ;;
start) exit 0 ;;
cp) cat >/dev/null; exit 0 ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
			binary, logPath := fakeDocker(t, body)
			manager := newDockerTestManager(t, binary)
			spec := dockerReadyProbeSpec(t, 1)
			spec.Ethernet = 0
			spec.Networks = nil
			manager.net.Run = func(string, ...string) ([]byte, error) { return nil, nil }
			realClient := *manager.docker
			realClient.run = nil
			manager.docker.run = func(ctx context.Context, args ...string) ([]byte, error) {
				if len(args) > 0 && args[0] == "exec" && strings.Contains(strings.Join(args, " "), "show daemons") {
					return []byte("mgmtd zebra watchfrr\n"), errors.New("exit status 1: ospfd not started")
				}

				return realClient.execute(ctx, args...)
			}

			start := time.Now()
			_, err := manager.startDocker(spec, t.TempDir())
			if err == nil {
				t.Fatal("a probe timeout must fail the start")
			}
			if elapsed := time.Since(start); elapsed > 3*time.Second {
				t.Fatalf("probe took %s despite a 1 s timeout", elapsed)
			}
			for _, want := range []string{"mgmtd zebra watchfrr", "ospfd not started", "zebra, ospfd"} {
				if !strings.Contains(err.Error(), want) {
					t.Fatalf("expected %q in %v", want, err)
				}
			}
			calls := dockerCalls(t, logPath)
			if !callsContain(calls, testCase.wantCleanup) {
				t.Fatalf("expected cleanup %q in %v", testCase.wantCleanup, calls)
			}
			if callsContain(calls, testCase.forbiddenCall) {
				t.Fatalf("forbidden cleanup call %q in %v", testCase.forbiddenCall, calls)
			}
			if _, registered := manager.nodes[spec.ID]; registered {
				t.Fatal("a node whose probe timed out must not be registered")
			}
		})
	}
}

func TestDockerCreateArgsHardenedDefaults(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Docker = nil // no template-provided capabilities
	args, err := dockerCreateArgs(spec)
	if err != nil {
		t.Fatalf("create args: %v", err)
	}
	joined := strings.Join(args, " ")
	for _, expected := range []string{
		"create -i -t --name teralab-node-1",
		"--label teralab.node=node-1",
		"--label teralab.lab=lab-1",
		"--network=none",
		"--cap-drop=ALL",
		"--security-opt=no-new-privileges",
		"--pids-limit=1024",
		"--memory=512m",
		"--cpus=1",
		"--restart=no",
		spec.Image,
	} {
		if !strings.Contains(joined, expected) {
			t.Fatalf("expected %q in %s", expected, joined)
		}
	}
	for _, forbidden := range []string{
		"--privileged",
		"--mount",
		"--device",
		"--network=bridge",
		"--network=host",
		"--pid=host",
		"--entrypoint",
	} {
		if strings.Contains(joined, forbidden) {
			t.Fatalf("forbidden docker flag %q in %s", forbidden, joined)
		}
	}
	if args[len(args)-1] != spec.Image {
		t.Fatalf("image must be the last argument, got %v", args)
	}
	for _, capability := range dockerBaselineCaps {
		if !strings.Contains(joined, "--cap-add "+capability) {
			t.Fatalf("expected baseline capability %s in %s", capability, joined)
		}
	}
	for _, capability := range []string{"NET_ADMIN", "SYS_ADMIN"} {
		if strings.Contains(joined, "--cap-add "+capability) {
			t.Fatalf("template capability %s must not be granted by default: %s", capability, joined)
		}
	}
	if got := strings.Count(joined, "--cap-add"); got != len(dockerBaselineCaps) {
		t.Fatalf("expected exactly the %d baseline cap-add flags, got %d in %s", len(dockerBaselineCaps), got, joined)
	}
}

func TestDockerCreateArgsWithoutOptions(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Docker = &DockerOptions{}
	args, err := dockerCreateArgs(spec)
	if err != nil {
		t.Fatalf("create args: %v", err)
	}
	joined := strings.Join(args, " ")
	if got := strings.Count(joined, "--cap-add"); got != len(dockerBaselineCaps) {
		t.Fatalf("expected the %d baseline capabilities, got %d in %s", len(dockerBaselineCaps), got, joined)
	}
	for _, capability := range []string{"NET_ADMIN", "SYS_ADMIN"} {
		if strings.Contains(joined, "--cap-add "+capability) {
			t.Fatalf("template capability %s must not be granted without cap_add: %s", capability, joined)
		}
	}
	if !strings.Contains(joined, "--cap-drop=ALL") {
		t.Fatalf("cap-drop must always be present: %s", joined)
	}
}

func TestDockerCreateArgsDedupesCaps(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Docker = &DockerOptions{CapAdd: []string{"NET_ADMIN", "NET_ADMIN", "NET_RAW"}}
	spec.Normalize()
	args, err := dockerCreateArgs(spec)
	if err != nil {
		t.Fatalf("create args: %v", err)
	}
	joined := strings.Join(args, " ")
	if strings.Count(joined, "--cap-add NET_ADMIN") != 1 || strings.Count(joined, "--cap-add NET_RAW") != 1 {
		t.Fatalf("capabilities not deduplicated: %s", joined)
	}
	if got := strings.Count(joined, "--cap-add"); got != len(dockerBaselineCaps)+1 {
		t.Fatalf("expected baseline plus NET_ADMIN only, got %d cap-add flags in %s", got, joined)
	}
}

func TestDockerCreateArgsTemplateCapsAndBaseline(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Docker = &DockerOptions{CapAdd: []string{"NET_ADMIN", "SYS_ADMIN", "NET_RAW"}}
	spec.Normalize()
	args, err := dockerCreateArgs(spec)
	if err != nil {
		t.Fatalf("create args: %v", err)
	}
	joined := strings.Join(args, " ")
	for _, capability := range []string{"NET_ADMIN", "SYS_ADMIN"} {
		if strings.Count(joined, "--cap-add "+capability) != 1 {
			t.Fatalf("expected one --cap-add %s in %s", capability, joined)
		}
	}
	// NET_RAW is already in the baseline and must not be emitted twice.
	for _, capability := range dockerBaselineCaps {
		if got := strings.Count(joined, "--cap-add "+capability); got != 1 {
			t.Fatalf("baseline capability %s emitted %d times in %s", capability, got, joined)
		}
	}
	if got := strings.Count(joined, "--cap-add"); got != len(dockerBaselineCaps)+2 {
		t.Fatalf("expected baseline plus NET_ADMIN/SYS_ADMIN, got %d cap-add flags in %s", got, joined)
	}
}

func TestDockerPullPolicy(t *testing.T) {
	cases := []struct {
		name        string
		inspectExit int
		pullExit    int
		pull        *bool
		wantPull    bool
		wantErr     string
	}{
		{name: "local image needs no pull", inspectExit: 0},
		{name: "missing image is pulled by default", inspectExit: 1, pullExit: 0, wantPull: true},
		{name: "pull disabled reports the manual command", inspectExit: 1, pull: boolPointer(false), wantErr: "pull it with docker pull alpine:3.20"},
		{name: "pull failure is reported", inspectExit: 1, pullExit: 1, wantPull: true, wantErr: "pull docker image"},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			body := fmt.Sprintf(`if [ "$1" = image ] && [ "$2" = inspect ]; then exit %d; fi
if [ "$1" = pull ]; then echo "pull output"; exit %d; fi
exit 0`, testCase.inspectExit, testCase.pullExit)
			binary, logPath := fakeDocker(t, body)
			// Resolve the fake through PATH, as an operator-configured bare
			// TERALAB_DOCKER would be.
			t.Setenv("PATH", filepath.Dir(binary)+string(os.PathListSeparator)+os.Getenv("PATH"))
			manager := newDockerTestManager(t, "docker")
			spec := Spec{ID: "node-pull", Name: "Pull", Engine: "docker", Image: "alpine:3.20"}
			spec.Normalize()
			spec.Docker = &DockerOptions{Pull: testCase.pull}

			err := manager.ensureDockerImage(spec)
			calls := dockerCalls(t, logPath)
			if testCase.wantErr != "" {
				if err == nil || !strings.Contains(err.Error(), testCase.wantErr) {
					t.Fatalf("expected error containing %q, got %v", testCase.wantErr, err)
				}
				if testCase.name == "pull failure is reported" && !errors.Is(err, ErrEngineUnavailable) {
					t.Fatalf("pull failure must be ErrEngineUnavailable: %v", err)
				}
			} else if err != nil {
				t.Fatalf("ensure image: %v", err)
			}
			pulled := callsContain(calls, "pull alpine:3.20")
			if pulled != testCase.wantPull {
				t.Fatalf("pull called = %v, want %v (calls %v)", pulled, testCase.wantPull, calls)
			}
			if !callsContain(calls, "image inspect alpine:3.20") {
				t.Fatalf("image inspect was not called: %v", calls)
			}
		})
	}
}

func TestDockerStartExitedContainerReportsExitAndLogs(t *testing.T) {
	body := `case "$1" in
image) exit 0 ;;
inspect)
  if [ "$2" = "teralab-node-exit" ]; then
    echo "Error: No such object: $2" >&2
    exit 1
  fi
  cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"alpine:3.20","Labels":{"teralab.node":"node-exit"}},"State":{"Status":"exited","Running":false,"ExitCode":3},"NetworkSettings":{}}]
JSON
  ;;
create) echo fakeid ;;
start) exit 0 ;;
logs) echo "boom: entrypoint failed" ;;
*) exit 0 ;;
esac`
	binary, logPath := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	spec := Spec{ID: "node-exit", Name: "Exit", Engine: "docker", Image: "alpine:3.20"}
	spec.Normalize()
	spec.Docker = &DockerOptions{Pull: boolPointer(false)}

	_, err := manager.startDocker(spec, t.TempDir())
	if err == nil {
		t.Fatal("expected a start failure for an exited container")
	}
	for _, expected := range []string{"exited with code 3", "boom: entrypoint failed"} {
		if !strings.Contains(err.Error(), expected) {
			t.Fatalf("expected %q in error, got %v", expected, err)
		}
	}
	calls := dockerCalls(t, logPath)
	for _, expected := range []string{"create", "start fakeid", "logs --tail 20 fakeid", "rm -f fakeid"} {
		if !callsContain(calls, expected) {
			t.Fatalf("expected docker call %q in %v", expected, calls)
		}
	}
}

func TestDockerStartReusesContainerAndBuildsVeths(t *testing.T) {
	body := `case "$1" in
image) exit 0 ;;
inspect) cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{"SandboxKey":"/var/run/docker/netns/abc"}}]
JSON
  ;;
start) exit 0 ;;
exec) printf '%s\n' "$@" > "$FAKE_DOCKER_EXEC_ARGS"; exit 0 ;;
*) exit 0 ;;
esac`
	binary, logPath := fakeDocker(t, body)
	execArgsPath := filepath.Join(t.TempDir(), "exec.argv")
	t.Setenv("FAKE_DOCKER_EXEC_ARGS", execArgsPath)
	manager := newDockerTestManager(t, binary)
	netCalls := captureNetworkRun(manager)
	spec := dockerTestSpec(t)

	info, err := manager.startDocker(spec, t.TempDir())
	if err != nil {
		t.Fatalf("start docker: %v", err)
	}
	if info.State != "running" || !info.Ready {
		t.Fatalf("unexpected node info: %+v", info)
	}
	calls := dockerCalls(t, logPath)
	if callsContain(calls, "create") {
		t.Fatalf("a labelled container with a matching image must be reused: %v", calls)
	}
	if !callsContain(calls, "start fakeid") {
		t.Fatalf("expected docker start for the reused container: %v", calls)
	}

	// The console must be one docker exec argv with the command as a single
	// token, never a shell command line.
	deadline := time.Now().Add(2 * time.Second)
	var execPayload []byte
	for {
		execPayload, err = os.ReadFile(execArgsPath)
		if err == nil {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("docker exec argv was not recorded: %v", err)
		}
		time.Sleep(10 * time.Millisecond)
	}
	execArgs := strings.Split(strings.TrimSpace(string(execPayload)), "\n")
	wantExec := []string{"exec", "-i", "-t", "fakeid", "/usr/bin/vtysh"}
	if len(execArgs) != len(wantExec) {
		t.Fatalf("docker exec argv = %v, want %v", execArgs, wantExec)
	}
	for index := range wantExec {
		if execArgs[index] != wantExec[index] {
			t.Fatalf("docker exec argv = %v, want %v", execArgs, wantExec)
		}
	}

	host := spec.TapName(0)
	peer := dockerPeerName(spec.LabID, spec.ID, 0)
	bridge := spec.Networks[0]
	expected := []string{
		"ip link add " + host + " type veth peer name " + peer,
		"ip link set dev " + host + " master " + bridge,
		"ip link set dev " + host + " up",
		"ip link set " + peer + " netns /var/run/docker/netns/abc",
		"nsenter --net=/var/run/docker/netns/abc ip link set " + peer + " name eth0",
		"nsenter --net=/var/run/docker/netns/abc ip link set dev eth0 address " + spec.MAC(0),
		"nsenter --net=/var/run/docker/netns/abc ip link set dev eth0 up",
	}
	for _, call := range expected {
		if !callsContain(*netCalls, call) {
			t.Fatalf("expected %q in %v", call, *netCalls)
		}
	}
	manager.Shutdown()
}

func TestDockerVethFallsBackToInitPID(t *testing.T) {
	manager := newDockerTestManager(t, "/bin/true")
	netCalls := captureNetworkRun(manager)
	spec := dockerTestSpec(t)
	spec.Ethernet = 1
	spec.Networks = []string{""}
	spec.Normalize()
	inspect := &dockerInspect{ID: "cid"}
	inspect.State.Pid = 99

	if err := manager.attachDockerInterface(spec, 0, spec.TapName(0), inspect); err != nil {
		t.Fatalf("attach interface: %v", err)
	}
	peer := dockerPeerName(spec.LabID, spec.ID, 0)
	for _, expected := range []string{
		"ip link add " + spec.TapName(0),
		"ip link set dev " + spec.TapName(0) + " up",
		"ip link set " + peer + " netns 99",
		"nsenter -t 99 -n ip link set " + peer + " name eth0",
	} {
		if !callsContain(*netCalls, expected) {
			t.Fatalf("expected %q in %v", expected, *netCalls)
		}
	}
	if callsContain(*netCalls, "master") {
		t.Fatalf("an unlinked interface must not be attached to a bridge: %v", *netCalls)
	}
}

func TestDockerStopPreservesContainerAndWipeRemovesIt(t *testing.T) {
	body := `case "$1" in
image) exit 0 ;;
inspect) cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{}}]
JSON
  ;;
create) echo fakeid ;;
start|stop|rm) exit 0 ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, logPath := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	spec := dockerTestSpec(t)
	runDir := manager.runDirFor(spec.ID, spec.LabID)
	if err := os.MkdirAll(runDir, 0o750); err != nil {
		t.Fatal(err)
	}

	if _, err := manager.startDocker(spec, runDir); err != nil {
		t.Fatalf("start docker: %v", err)
	}
	if err := manager.Stop(spec.ID); err != nil {
		t.Fatalf("stop docker: %v", err)
	}
	statePath := manager.statePathFor(spec.ID, spec.LabID)
	if _, err := os.Stat(statePath); err != nil {
		t.Fatalf("stop must preserve the state file: %v", err)
	}
	calls := dockerCalls(t, logPath)
	if !callsContain(calls, "stop fakeid") {
		t.Fatalf("docker stop was not called: %v", calls)
	}
	if callsContain(calls, "rm -f fakeid") {
		t.Fatalf("stop must not remove the container: %v", calls)
	}

	runDir = manager.nodes[spec.ID].RunDir
	wipeCallsStart := len(dockerCalls(t, logPath))
	if err := manager.Wipe(spec.ID); err != nil {
		t.Fatalf("wipe docker: %v", err)
	}
	calls = dockerCalls(t, logPath)[wipeCallsStart:]
	if !callsContain(calls, "rm -f fakeid") {
		t.Fatalf("wipe must remove the container: %v", calls)
	}
	if _, err := os.Stat(runDir); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("wipe must remove the run directory: %v", err)
	}
	if _, err := manager.Status(spec.ID); err == nil {
		t.Fatal("wiped node must no longer be registered")
	}
}

func writeDockerStateFile(t *testing.T, manager *Manager, labID, nodeID, containerID string) string {
	t.Helper()
	spec := Spec{
		ID:            nodeID,
		LabID:         labID,
		Name:          nodeID,
		Engine:        "docker",
		Image:         "alpine:3.20",
		TemplateImage: "alpine:3.20",
		Ethernet:      0,
		Docker:        &DockerOptions{Pull: boolPointer(false)},
	}
	spec.Normalize()
	runDir := manager.runDirFor(nodeID, labID)
	if err := os.MkdirAll(runDir, 0o750); err != nil {
		t.Fatalf("create docker run dir: %v", err)
	}
	state := nodeState{
		ID:          nodeID,
		LabID:       labID,
		Engine:      "docker",
		RunDir:      runDir,
		ContainerID: containerID,
		Image:       spec.Image,
		Docker:      spec.Docker,
		Spec:        &spec,
		Started:     time.Now().UTC().Format(time.RFC3339),
	}
	path := manager.statePathFor(nodeID, labID)
	if err := manager.writeStateFile(path, state); err != nil {
		t.Fatalf("write docker state: %v", err)
	}

	return path
}

func writeDockerInspect(t *testing.T, dir, containerID, nodeID, labID string, running bool) {
	t.Helper()
	status := "exited"
	if running {
		status = "running"
	}
	entry := fmt.Sprintf(
		`[{"Id":%q,"Config":{"Image":"alpine:3.20","Labels":{"teralab.node":%q,"teralab.lab":%q}},"State":{"Status":%q,"Running":%t,"Pid":111},"NetworkSettings":{"SandboxKey":"/var/run/docker/netns/%s"}}]`,
		containerID, nodeID, labID, status, running, containerID,
	)
	if err := os.WriteFile(filepath.Join(dir, containerID), []byte(entry), 0o640); err != nil {
		t.Fatalf("write inspect fixture: %v", err)
	}
}

func TestDockerReconcileRegistersAndRemovesOrphans(t *testing.T) {
	dataDir := t.TempDir()
	body := `case "$1" in
ps) printf '%s\n' \
  "cidkeep|teralab-keep|keep|lab-keep" \
  "cidgone|teralab-gone|gone|lab-gone" \
  "cidorphan|teralab-orphan|orphan|lab-orphan" \
  "cidunlabelled|teralab-other||lab-other" ;;
inspect)
  if [ -f "$FAKE_DOCKER_DATA/$2" ]; then cat "$FAKE_DOCKER_DATA/$2"; else echo "Error: No such object: $2" >&2; exit 1; fi ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, logPath := fakeDocker(t, body)
	t.Setenv("FAKE_DOCKER_DATA", dataDir)
	manager := newDockerTestManager(t, binary)
	manager.net = network.New("", network.BackendLinux)
	manager.net.SysClassNet = t.TempDir()
	manager.net.Run = func(name string, args ...string) ([]byte, error) { return nil, nil }

	keepState := writeDockerStateFile(t, manager, "lab-keep", "keep", "cidkeep")
	goneState := writeDockerStateFile(t, manager, "lab-gone", "gone", "cidgone")
	_ = goneState
	writeDockerInspect(t, dataDir, "cidkeep", "keep", "lab-keep", true)
	writeDockerInspect(t, dataDir, "cidgone", "gone", "lab-gone", true)

	result, err := manager.Reconcile([]string{"lab-keep"})
	if err != nil {
		t.Fatalf("reconcile: %v", err)
	}
	if _, err := os.Stat(keepState); err != nil {
		t.Fatalf("state file of a kept container was removed: %v", err)
	}
	if _, err := os.Stat(filepath.Dir(goneState)); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("removed container's state directory survived: %v", err)
	}
	if _, ok := manager.nodes["keep"]; !ok {
		t.Fatal("kept container was not re-registered")
	}
	if manager.nodes["keep"].State != "running" || !manager.nodes["keep"].Ready.Load() {
		t.Fatalf("re-registered container is not running: %+v", manager.nodes["keep"])
	}
	if _, ok := manager.nodes["gone"]; ok {
		t.Fatal("orphan container must not be re-registered")
	}
	if len(result.RemovedContainers) != 2 {
		t.Fatalf("expected two removed containers, got %v", result.RemovedContainers)
	}
	calls := dockerCalls(t, logPath)
	if !callsContain(calls, "ps -a --filter label=teralab.node") {
		t.Fatalf("reconcile must select labelled containers only: %v", calls)
	}
	for _, expected := range []string{"rm -f cidgone", "rm -f cidorphan"} {
		if !callsContain(calls, expected) {
			t.Fatalf("expected %q in %v", expected, calls)
		}
	}
	if callsContain(calls, "rm -f cidkeep") || callsContain(calls, "rm -f cidunlabelled") {
		t.Fatalf("kept or unlabelled containers were removed: %v", calls)
	}

	info, err := manager.Status("keep")
	if err != nil || info.State != "running" {
		t.Fatalf("status of a re-registered node: %+v, %v", info, err)
	}
	if err := manager.Stop("keep"); err != nil {
		t.Fatalf("stop a re-registered node: %v", err)
	}
	if !callsContain(dockerCalls(t, logPath), "stop cidkeep") {
		t.Fatal("stop did not address the container by id")
	}
	if err := manager.Wipe("keep"); err != nil {
		t.Fatalf("wipe a re-registered node: %v", err)
	}
	if !callsContain(dockerCalls(t, logPath), "rm -f cidkeep") {
		t.Fatal("wipe did not remove the preserved container")
	}
}

func TestDockerReconcileKeepsStateWithoutKeepSet(t *testing.T) {
	dataDir := t.TempDir()
	body := `case "$1" in
ps) printf '%s\n' "cidkeep|teralab-keep|keep|lab-keep" ;;
inspect) cat "$FAKE_DOCKER_DATA/$2" ;;
exec) exit 0 ;;
*) exit 0 ;;
esac`
	binary, _ := fakeDocker(t, body)
	t.Setenv("FAKE_DOCKER_DATA", dataDir)
	manager := newDockerTestManager(t, binary)
	manager.net.SysClassNet = t.TempDir()
	writeDockerStateFile(t, manager, "lab-keep", "keep", "cidkeep")
	writeDockerInspect(t, dataDir, "cidkeep", "keep", "lab-keep", true)

	if _, err := manager.Reconcile(nil); err != nil {
		t.Fatalf("reconcile: %v", err)
	}
	if _, ok := manager.nodes["keep"]; !ok {
		t.Fatal("startup reconcile must keep a labelled container with a state file")
	}
}

func TestDockerConsoleIOTouchesActivity(t *testing.T) {
	// The fake console command stays in the foreground so the docker exec pty
	// lives and accepts writes like a real container console.
	body := `case "$1" in
image) exit 0 ;;
inspect) cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{"SandboxKey":"/var/run/docker/netns/abc"}}]
JSON
  ;;
start) exit 0 ;;
exec) exec cat ;;
*) exit 0 ;;
esac`
	binary, _ := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	captureNetworkRun(manager)
	spec := dockerTestSpec(t)

	info, err := manager.startDocker(spec, t.TempDir())
	if err != nil {
		t.Fatalf("start docker: %v", err)
	}
	if info.State != "running" {
		t.Fatalf("node is not running: %+v", info)
	}

	manager.mu.Lock()
	node := manager.nodes[info.ID]
	if node.consoleStream == nil {
		manager.mu.Unlock()
		t.Fatal("docker console is not activity-wrapped")
	}
	stale := time.Now().Add(-time.Hour)
	node.LastActivity = stale
	manager.mu.Unlock()

	session, ok := manager.AttachPTY(info.ID)
	if !ok {
		t.Fatal("docker console is not attachable")
	}
	defer session.Close()

	if _, err := session.Write([]byte("show version\n")); err != nil {
		t.Fatalf("write docker console: %v", err)
	}
	if activity := nodeActivity(manager, node); !activity.After(stale) {
		t.Fatalf("docker console write did not touch activity: %v", activity)
	}
}

func TestDockerConsoleOutputDuringRegistrationTouchesActivity(t *testing.T) {
	// Console output starts as soon as the node is registered, so the pump
	// goroutine touches activity while register snapshots NodeInfo.
	body := `case "$1" in
image) exit 0 ;;
inspect) cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{"SandboxKey":"/var/run/docker/netns/abc"}}]
JSON
  ;;
start) exit 0 ;;
exec) while true; do echo hello; sleep 0.02; done ;;
*) exit 0 ;;
esac`
	binary, _ := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	captureNetworkRun(manager)
	spec := dockerTestSpec(t)

	info, err := manager.startDocker(spec, t.TempDir())
	if err != nil {
		t.Fatalf("start docker: %v", err)
	}
	if info.LastActivity.Before(info.Started) {
		t.Fatalf("running node activity %v is before its start %v", info.LastActivity, info.Started)
	}

	deadline := time.Now().Add(2 * time.Second)
	for {
		manager.mu.Lock()
		node := manager.nodes[info.ID]
		var activity time.Time
		if node != nil {
			activity = node.LastActivity
		}
		manager.mu.Unlock()
		if activity.After(info.LastActivity) {
			return
		}
		if time.Now().After(deadline) {
			t.Fatalf("console output did not touch activity after registration (stuck at %v)", info.LastActivity)
		}
		time.Sleep(10 * time.Millisecond)
	}
}

func TestDockerConsoleFailureIsNotFatal(t *testing.T) {
	body := `case "$1" in
image) exit 0 ;;
inspect) cat <<'JSON'
[{"Id":"fakeid","Config":{"Image":"frrouting/frr:10.0.1","Labels":{"teralab.node":"node-1","teralab.lab":"lab-1"}},"State":{"Status":"running","Running":true,"Pid":4242},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE","NET_ADMIN"],"CapDrop":["ALL"]},"NetworkSettings":{}}]
JSON
  ;;
create) echo fakeid ;;
start) exit 0 ;;
exec) echo "no tty" >&2; exit 1 ;;
*) exit 0 ;;
esac`
	binary, _ := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	manager.net.Run = func(name string, args ...string) ([]byte, error) { return nil, nil }
	spec := dockerTestSpec(t)

	info, err := manager.startDocker(spec, t.TempDir())
	if err != nil {
		t.Fatalf("console failure must not fail the node: %v", err)
	}
	if info.State != "running" {
		t.Fatalf("node is not running: %+v", info)
	}
	manager.Shutdown()
}

// TestDockerIntegrationLifecycle needs a live daemon and a local image whose
// default command stays in the foreground. It never pulls: set
// TERALAB_DOCKER_TEST_IMAGE to such an image and TERALAB_DOCKER_INTEGRATION=1,
// or let the test build a tiny wrapper around a local alpine base.
func TestDockerIntegrationLifecycle(t *testing.T) {
	if os.Getenv("TERALAB_DOCKER_INTEGRATION") != "1" {
		t.Skip("set TERALAB_DOCKER_INTEGRATION=1 to run docker integration tests")
	}
	binary := os.Getenv("TERALAB_DOCKER")
	if binary == "" {
		binary = "/usr/bin/docker"
	}
	if _, err := os.Stat(binary); err != nil {
		t.Skipf("docker binary not found at %s", binary)
	}
	if err := exec.Command(binary, "info").Run(); err != nil {
		t.Skipf("docker daemon is not reachable: %v", err)
	}
	image := integrationDockerImage(t, binary)

	cfg := config.Config{
		RunDir:         t.TempDir(),
		ImagesDir:      t.TempDir(),
		CgroupRoot:     t.TempDir(),
		DisableCgroups: true,
		NetworkBackend: network.BackendLinux,
		VMUser:         "teralab-vm",
		DockerBinary:   binary,
		AllowRootVM:    true,
	}
	manager := NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
	spec := Spec{
		ID:            "dockerint" + strconv.FormatInt(time.Now().UnixNano(), 10),
		Name:          "Docker integration",
		Engine:        "docker",
		Image:         image,
		TemplateImage: image,
		Ethernet:      0,
		Docker: &DockerOptions{
			ConsoleCommand: "/bin/sh",
			Pull:           boolPointer(false),
		},
	}
	spec.Normalize()
	t.Cleanup(func() { _ = manager.Wipe(spec.ID) })

	info, err := manager.Start(spec)
	if err != nil {
		t.Fatalf("start docker integration node: %v", err)
	}
	if info.State != "running" || manager.nodes[spec.ID].ContainerID == "" {
		t.Fatalf("unexpected start info: %+v", info)
	}
	containerName := dockerContainerName(spec.ID)
	inspect, err := manager.inspectContainer(context.Background(), containerName)
	if err != nil {
		t.Fatalf("inspect the started container: %v", err)
	}
	if !inspect.Config.Tty || !inspect.Config.OpenStdin {
		t.Fatalf("container must be created with -i -t: tty=%v open_stdin=%v",
			inspect.Config.Tty, inspect.Config.OpenStdin)
	}

	if err := manager.Stop(spec.ID); err != nil {
		t.Fatalf("stop: %v", err)
	}
	if err := exec.Command(binary, "inspect", containerName).Run(); err != nil {
		t.Fatalf("stop must preserve the container: %v", err)
	}
	if _, err := manager.Start(spec); err != nil {
		t.Fatalf("restart preserved container: %v", err)
	}
	if err := manager.Wipe(spec.ID); err != nil {
		t.Fatalf("wipe: %v", err)
	}
	if err := exec.Command(binary, "inspect", containerName).Run(); err == nil {
		t.Fatal("wipe must remove the container")
	}
}

func TestDockerSpecJSONShape(t *testing.T) {
	spec := Spec{
		ID:                 "node-1",
		LabID:              "lab-1",
		Name:               "R1",
		Engine:             "docker",
		Image:              "frrouting/frr:10.0.1",
		TemplateImage:      "frrouting/frr:10.0.1",
		AllowImageOverride: true,
		Ethernet:           1,
		Networks:           []string{""},
		Docker: &DockerOptions{
			ConsoleCommand: "/usr/bin/vtysh",
			CapAdd:         []string{"NET_ADMIN"},
		},
	}
	spec.Normalize()
	payload, err := json.Marshal(spec)
	if err != nil {
		t.Fatalf("marshal spec: %v", err)
	}
	var decoded map[string]any
	if err := json.Unmarshal(payload, &decoded); err != nil {
		t.Fatalf("decode spec: %v", err)
	}
	if decoded["template_image"] != "frrouting/frr:10.0.1" {
		t.Fatalf("template_image is missing from the spec JSON: %s", payload)
	}
	if decoded["allow_image_override"] != true {
		t.Fatalf("allow_image_override is missing from the spec JSON: %s", payload)
	}
	docker, ok := decoded["docker"].(map[string]any)
	if !ok {
		t.Fatalf("docker block is missing: %s", payload)
	}
	if docker["console_command"] != "/usr/bin/vtysh" {
		t.Fatalf("unexpected console_command: %v", docker["console_command"])
	}
	capabilities, ok := docker["cap_add"].([]any)
	if !ok || len(capabilities) != 1 || capabilities[0] != "NET_ADMIN" {
		t.Fatalf("unexpected cap_add: %v", docker["cap_add"])
	}
	if _, present := docker["pull"]; present {
		t.Fatalf("a nil pull must be omitted so the default is explicit: %s", payload)
	}

	spec.Docker.Pull = boolPointer(false)
	payload, err = json.Marshal(spec)
	if err != nil {
		t.Fatalf("marshal spec with pull: %v", err)
	}
	if !strings.Contains(string(payload), `"pull":false`) {
		t.Fatalf("pull=false missing from %s", payload)
	}
}

func TestDockerReconcileLeavesStateWhenDaemonFails(t *testing.T) {
	body := `case "$1" in
ps) echo "Cannot connect to the Docker daemon" >&2; exit 1 ;;
*) exit 1 ;;
esac`
	binary, _ := fakeDocker(t, body)
	manager := newDockerTestManager(t, binary)
	statePath := writeDockerStateFile(t, manager, "lab-keep", "keep", "cidkeep")

	result, err := manager.Reconcile(nil)
	if err != nil {
		t.Fatalf("reconcile must not fail when docker is unavailable: %v", err)
	}
	if _, err := os.Stat(statePath); err != nil {
		t.Fatalf("state file must survive an unavailable daemon: %v", err)
	}
	if len(result.KilledProcesses) != 0 || len(result.RemovedDirs) != 0 {
		t.Fatalf("unavailable daemon must not reclaim docker resources: %+v", result)
	}
	if _, ok := manager.nodes["keep"]; ok {
		t.Fatal("a container that could not be inspected must not be registered")
	}
}

// integrationDockerImage prefers an operator-supplied local image. When none
// is configured it builds a tiny wrapper around a present alpine base so the
// default command keeps the container alive; neither path pulls from a
// registry.
func integrationDockerImage(t *testing.T, binary string) string {
	t.Helper()
	if image := os.Getenv("TERALAB_DOCKER_TEST_IMAGE"); image != "" {
		if err := exec.Command(binary, "image", "inspect", image).Run(); err != nil {
			t.Skipf("local test image %s is not present; pull it first", image)
		}

		return image
	}

	base := ""
	for _, candidate := range []string{"alpine:3.20", "alpine:latest"} {
		if exec.Command(binary, "image", "inspect", candidate).Run() == nil {
			base = candidate
			break
		}
	}
	if base == "" {
		t.Skip("no local alpine image and no TERALAB_DOCKER_TEST_IMAGE supplied")
	}

	tag := "teralab-docker-int:" + strconv.FormatInt(time.Now().UnixNano(), 10)
	dir := t.TempDir()
	dockerfile := "FROM " + base + "\nCMD [\"sleep\",\"300\"]\n"
	if err := os.WriteFile(filepath.Join(dir, "Dockerfile"), []byte(dockerfile), 0o600); err != nil {
		t.Fatalf("write integration Dockerfile: %v", err)
	}
	output, err := exec.Command(binary, "build", "-t", tag, dir).CombinedOutput()
	if err != nil {
		t.Skipf("cannot build the local integration image: %s", strings.TrimSpace(string(output)))
	}
	t.Cleanup(func() {
		_ = exec.Command(binary, "rmi", "-f", tag).Run()
	})

	return tag
}

func TestDockerBinaryAvailableHonoursPATH(t *testing.T) {
	binary, _ := fakeDocker(t, "exit 0")
	if !dockerBinaryAvailable(binary) {
		t.Fatalf("absolute fake binary should be available: %s", binary)
	}
	t.Setenv("PATH", filepath.Dir(binary))
	if !dockerBinaryAvailable("docker") {
		t.Fatal("bare docker name should resolve on PATH")
	}
	if dockerBinaryAvailable(filepath.Join(t.TempDir(), "missing-docker")) {
		t.Fatal("a missing binary must not be reported available")
	}
}

func TestDockerSandboxKeyValidation(t *testing.T) {
	cases := []struct {
		key  string
		want string
	}{
		{key: "/var/run/docker/netns/abc", want: "/var/run/docker/netns/abc"},
		{key: "/run/docker/netns/a.b_c-1", want: "/run/docker/netns/a.b_c-1"},
		{key: ""},
		{key: "/tmp/not-docker/netns/cid"},
		{key: "/var/run/docker/netns/"},
		{key: "/var/run/docker/netns/.."},
		{key: "/var/run/docker/netns/../../etc"},
		{key: "/var/run/docker/netns/a/b"},
		{key: "/var/run/docker/netns/a b"},
	}
	for _, testCase := range cases {
		t.Run(testCase.key, func(t *testing.T) {
			inspect := &dockerInspect{ID: "cid"}
			inspect.NetworkSettings.SandboxKey = testCase.key
			if got := dockerSandboxKey(inspect); got != testCase.want {
				t.Fatalf("dockerSandboxKey(%q) = %q, want %q", testCase.key, got, testCase.want)
			}
		})
	}
}

func TestDockerVethRejectsUntrustedSandboxKey(t *testing.T) {
	keys := []string{
		"/tmp/not-docker/netns/cid",
		"/var/run/docker/netns/../../etc",
	}
	for _, key := range keys {
		t.Run(key, func(t *testing.T) {
			manager := newDockerTestManager(t, "/bin/true")
			netCalls := captureNetworkRun(manager)
			spec := dockerTestSpec(t)
			spec.Ethernet = 1
			spec.Networks = []string{""}
			spec.Normalize()
			inspect := &dockerInspect{ID: "cid"}
			inspect.State.Pid = 77
			inspect.NetworkSettings.SandboxKey = key

			if err := manager.attachDockerInterface(spec, 0, spec.TapName(0), inspect); err != nil {
				t.Fatalf("attach interface: %v", err)
			}
			peer := dockerPeerName(spec.LabID, spec.ID, 0)
			for _, expected := range []string{
				"ip link set " + peer + " netns 77",
				"nsenter -t 77 -n ip link set " + peer + " name eth0",
			} {
				if !callsContain(*netCalls, expected) {
					t.Fatalf("expected %q in %v", expected, *netCalls)
				}
			}
			for _, call := range *netCalls {
				if strings.Contains(call, key) {
					t.Fatalf("untrusted sandbox key reached the veth move or nsenter: %v", *netCalls)
				}
			}
		})
	}
}

func TestDockerVethPIDMoveReportsPtraceHint(t *testing.T) {
	manager := newDockerTestManager(t, "/bin/true")
	spec := dockerTestSpec(t)
	spec.Ethernet = 1
	spec.Networks = []string{""}
	spec.Normalize()
	inspect := &dockerInspect{ID: "cid"}
	inspect.State.Pid = 55
	peer := dockerPeerName(spec.LabID, spec.ID, 0)
	pidMove := "ip link set " + peer + " netns 55"
	manager.net.Run = func(name string, args ...string) ([]byte, error) {
		if strings.TrimSpace(name+" "+strings.Join(args, " ")) == pidMove {
			return []byte("Invalid netns value"), errors.New("exit status 1")
		}

		return nil, nil
	}

	err := manager.attachDockerInterface(spec, 0, spec.TapName(0), inspect)
	if err == nil {
		t.Fatal("expected the pid-based move to fail")
	}
	for _, expected := range []string{"Invalid netns value", "kernel.yama.ptrace_scope", "CAP_SYS_PTRACE"} {
		if !strings.Contains(err.Error(), expected) {
			t.Fatalf("expected %q in %v", expected, err)
		}
	}
}
