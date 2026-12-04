// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"bytes"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"syscall"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
)

// TestMain lets the test binary stand in for the agent's hidden exec wrapper.
// wrapperCommand points at os.Executable(), so a spawned child re-enters here
// with ExecSubcommand and RunExec execs the harmless fake capture program.
func TestMain(m *testing.M) {
	if len(os.Args) > 1 && os.Args[1] == ExecSubcommand {
		if err := RunExec(os.Args[2:]); err != nil {
			os.Exit(1)
		}
		os.Exit(0)
	}
	os.Exit(m.Run())
}

func TestDumpcapArgvAndEnvironment(t *testing.T) {
	options := Options{
		CaptureFilter: "icmp and host 10.0.0.1",
		Snaplen:       1500,
		MaxPackets:    100,
		MaxBytes:      1 << 20,
		MaxSeconds:    60,
	}
	var stdout, stderr bytes.Buffer
	spec := buildDumpcapSpec("/usr/bin/dumpcap", fakeTarget(), options, "/tmp/work", &stdout, &stderr)

	if spec.Path != "/usr/bin/dumpcap" {
		t.Fatalf("binary = %q", spec.Path)
	}
	want := []string{
		"-i", "tl1234tabcdef00", "-w", "-", "-F", "pcapng", "-q",
		"-s", "1500", "-f", "icmp and host 10.0.0.1",
		"-a", "packets:100", "-a", "duration:60", "-a", "filesize:1024",
	}
	if !slices.Equal(spec.Args, want) {
		t.Fatalf("argv = %#v, want %#v", spec.Args, want)
	}
	joined := strings.Join(spec.Args, " ")
	for _, forbidden := range []string{"-V", "-T", "-d", "-O", "sh ", ";", "|"} {
		if strings.Contains(joined, forbidden) {
			t.Fatalf("dumpcap argv contains dissector/shell fragment %q: %s", forbidden, joined)
		}
	}
	if !slices.Contains(spec.Args, "-w") || spec.Args[slices.Index(spec.Args, "-w")+1] != "-" {
		t.Fatal("dumpcap must write pcapng to stdout only")
	}
	if spec.Env == nil || !slices.Contains(spec.Env, "PATH=/usr/local/bin:/usr/bin:/bin") {
		t.Fatalf("environment is not minimal: %#v", spec.Env)
	}
	for _, variable := range spec.Env {
		if strings.Contains(strings.ToUpper(variable), "SECRET") ||
			strings.Contains(strings.ToUpper(variable), "PROXY") ||
			strings.Contains(variable, options.CaptureFilter) {
			t.Fatalf("sensitive or caller data in environment: %q", variable)
		}
	}
	if spec.Dir != "/tmp/work" || spec.UID != 0 || spec.GID != 0 || len(spec.Groups) != 0 {
		t.Fatalf("unexpected dumpcap context: %#v", spec)
	}
	if !spec.Setpgid || spec.Pdeathsig != syscall.SIGKILL || !spec.NoNewPrivileges || spec.UnshareNet {
		t.Fatalf("dumpcap process controls are wrong: %#v", spec)
	}
	if spec.Limits.CPU != 70 || spec.Limits.AS != dumpcapASLimit ||
		spec.Limits.FSIZE == 0 || spec.Limits.NOFILE != 64 {
		t.Fatalf("dumpcap rlimits are wrong: %#v", spec.Limits)
	}
}

func TestDumpcapSnaplenZeroHasNoSnaplenArg(t *testing.T) {
	options := Options{Snaplen: 0, MaxPackets: 1, MaxBytes: 1, MaxSeconds: 1}
	spec := buildDumpcapSpec("/usr/bin/dumpcap", fakeTarget(), options, "/tmp/work", io.Discard, io.Discard)
	if slices.Contains(spec.Args, "-s") {
		t.Fatalf("full-packet capture must not pass -s: %#v", spec.Args)
	}
	if slices.Contains(spec.Args, "-f") {
		t.Fatalf("empty filter must not pass -f: %#v", spec.Args)
	}
}

func TestTSharkPrivilegeIsolation(t *testing.T) {
	target := fakeTarget()
	options := Options{MaxSeconds: 120}
	spec := buildTSharkSpec("/usr/bin/tshark", target, options, "/tmp/work", strings.NewReader(""), io.Discard, io.Discard)

	if spec.Path != "/usr/bin/tshark" {
		t.Fatalf("binary = %q", spec.Path)
	}
	want := []string{"-n", "-T", "ek", "-P", "-V", "-x", "-l", "-i", "-"}
	if !slices.Equal(spec.Args, want) {
		t.Fatalf("argv = %#v, want %#v", spec.Args, want)
	}
	if spec.UID != target.LabUID || spec.GID != target.LabGID || len(spec.Groups) != 0 {
		t.Fatalf("TShark must run as the lab identity with no supplementary groups: %#v", spec)
	}
	if spec.UID == 0 || spec.GID == 0 {
		t.Fatal("TShark must never run as root")
	}
	if !spec.NoNewPrivileges || !spec.UnshareNet || !spec.Setpgid || spec.Pdeathsig != syscall.SIGKILL {
		t.Fatalf("TShark isolation flags are wrong: %#v", spec)
	}
	if spec.UnshareNet {
		// The flag is asserted through the spec; the real starter maps it to
		// SysProcAttr.Unshareflags = CLONE_NEWNET (see defaultProcessStarter).
		if syscall.CLONE_NEWNET == 0 {
			t.Fatal("CLONE_NEWNET is unavailable")
		}
	}
	if !slices.Contains(spec.Env, "HOME=/tmp/work") || !slices.Contains(spec.Env, "TMPDIR=/tmp/work") {
		t.Fatalf("fresh configuration path missing: %#v", spec.Env)
	}
	if !slices.Contains(spec.Env, "XDG_CONFIG_HOME=/tmp/work") {
		t.Fatalf("user plugins are not isolated: %#v", spec.Env)
	}
	for _, variable := range spec.Env {
		if strings.Contains(strings.ToUpper(variable), "SECRET") {
			t.Fatalf("secret inherited by TShark: %q", variable)
		}
	}
	if spec.Limits.CPU != 130 {
		t.Fatalf("rlimits = %#v", spec.Limits)
	}
}

// Regression: TShark/GLib aborts under the dumpcap-sized 512 MiB AS limit, so
// the analyzer has its own tested 2 GiB limit while all other bounds stay put.
func TestAnalyzerAddressSpaceLimit(t *testing.T) {
	options := Options{MaxSeconds: 120}
	dumpcap := buildDumpcapSpec("/usr/bin/dumpcap", fakeTarget(), options, "/tmp/work", io.Discard, io.Discard)
	tshark := buildTSharkSpec("/usr/bin/tshark", fakeTarget(), options, "/tmp/work", strings.NewReader(""), io.Discard, io.Discard)

	if dumpcapASLimit != 512<<20 || dumpcap.Limits.AS != dumpcapASLimit {
		t.Fatalf("dumpcap AS = %d, want 512 MiB", dumpcap.Limits.AS)
	}
	if analyzerASLimit != 2<<30 || tshark.Limits.AS != analyzerASLimit {
		t.Fatalf("TShark AS = %d, want 2 GiB", tshark.Limits.AS)
	}
	if tshark.Limits.AS <= dumpcap.Limits.AS {
		t.Fatalf("analyzer AS %d must exceed dumpcap AS %d", tshark.Limits.AS, dumpcap.Limits.AS)
	}
	for _, field := range []struct {
		name      string
		got, want uint64
	}{
		{"CPU", tshark.Limits.CPU, dumpcap.Limits.CPU},
		{"FSIZE", tshark.Limits.FSIZE, dumpcap.Limits.FSIZE},
		{"NOFILE", tshark.Limits.NOFILE, dumpcap.Limits.NOFILE},
	} {
		if field.got != field.want {
			t.Fatalf("TShark %s = %d, want dumpcap's %d", field.name, field.got, field.want)
		}
	}
	if tshark.UID == 0 || tshark.GID == 0 || len(tshark.Groups) != 0 ||
		!tshark.NoNewPrivileges || !tshark.UnshareNet || !tshark.Setpgid ||
		tshark.Pdeathsig != syscall.SIGKILL {
		t.Fatalf("privilege controls changed with the AS limit: %#v", tshark)
	}
}

func TestRunExecOnlyAcceptsAuthorizedProgram(t *testing.T) {
	t.Setenv(execPathEnv, "/usr/bin/tshark")
	t.Setenv(execNNPEnv, "1")
	if err := RunExec([]string{"/bin/sh", "-c", "echo pwned"}); err == nil {
		t.Fatal("unauthorized exec path was accepted")
	}
	if err := RunExec(nil); err == nil {
		t.Fatal("empty exec args were accepted")
	}
}

func TestManagedProcessCleanupIsIdempotent(t *testing.T) {
	process := &managedProcess{}
	process.cleanup()
	process.cleanup()
	process.signal(syscall.SIGKILL)
	if err := process.wait(); err != nil {
		t.Fatalf("wait: %v", err)
	}
}

func TestWrapperCommandAppliesPrivilegeControls(t *testing.T) {
	spec := ProcessSpec{
		Path:            "/usr/bin/tshark",
		Args:            []string{"-n"},
		Env:             []string{"PATH=/usr/bin"},
		Dir:             "/tmp/work",
		UID:             200001,
		GID:             200001,
		Groups:          []uint32{33},
		Setpgid:         true,
		Pdeathsig:       syscall.SIGKILL,
		UnshareNet:      true,
		NoNewPrivileges: true,
		Limits:          RLimitSpec{CPU: 60, AS: 1 << 20, FSIZE: 1 << 10, NOFILE: 32},
		Stdin:           strings.NewReader(""),
		Stdout:          io.Discard,
		Stderr:          io.Discard,
	}
	command, err := wrapperCommand(spec)
	if err != nil {
		t.Fatalf("wrapperCommand: %v", err)
	}
	self, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	if command.Path != self || len(command.Args) < 4 || command.Args[1] != ExecSubcommand ||
		command.Args[2] != "/usr/bin/tshark" || command.Args[3] != "-n" {
		t.Fatalf("wrapper argv is not a direct exec of the fixed binary: %#v", command.Args)
	}
	if !slices.Contains(command.Env, execPathEnv+"=/usr/bin/tshark") ||
		!slices.Contains(command.Env, execNNPEnv+"=1") ||
		!slices.Contains(command.Env, execCPUEnv+"=60") {
		t.Fatalf("wrapper environment is missing exec controls: %#v", command.Env)
	}
	attribute := command.SysProcAttr
	if !attribute.Setpgid || attribute.Pdeathsig != syscall.SIGKILL ||
		attribute.Unshareflags != syscall.CLONE_NEWNET {
		t.Fatalf("SysProcAttr is wrong: %#v", attribute)
	}
	if attribute.Noctty {
		t.Fatal("Noctty must not be set: capture children have no stdin and TIOCNOTTY fails with ENOTTY")
	}
	if attribute.Credential == nil || attribute.Credential.Uid != 200001 || attribute.Credential.Gid != 200001 ||
		!slices.Equal(attribute.Credential.Groups, spec.Groups) {
		t.Fatalf("credential was not installed: %#v", attribute.Credential)
	}
	if formatNNP(true) != execNNPEnv+"=1" || formatNNP(false) != execNNPEnv+"=0" {
		t.Fatal("no_new_privileges is not encoded in the wrapper environment")
	}
	if formatLimit(execCPUEnv, 42) != execCPUEnv+"=42" {
		t.Fatal("rlimit encoding is wrong")
	}
}

// Regression for the live 502 capture_start_failed: Noctty made the child
// call ioctl(0, TIOCNOTTY) even with stdin nil (fd 0 is /dev/null), so
// Cmd.Start failed with ENOTTY before the capture program ever ran. Start a
// harmless real child through wrapperCommand with the production attrs and
// nil stdin, then require its output to arrive.
func TestWrapperCommandStartsWithNilStdin(t *testing.T) {
	root := t.TempDir()
	program := filepath.Join(root, "fake-program")
	if err := os.WriteFile(program, []byte("#!/bin/sh\nprintf 'pcapng-header'\n"), 0o755); err != nil {
		t.Fatal(err)
	}

	var stdout, stderr bytes.Buffer
	spec := ProcessSpec{
		Path:            program,
		Env:             []string{"PATH=/usr/bin:/bin", "HOME=" + root},
		Dir:             root,
		Setpgid:         true,
		Pdeathsig:       syscall.SIGKILL,
		NoNewPrivileges: true,
		Limits:          RLimitSpec{CPU: 60, FSIZE: 1 << 20, NOFILE: 64},
		// Stdin is deliberately nil, exactly like dumpcap.
		Stdout: &stdout,
		Stderr: &stderr,
	}
	command, err := wrapperCommand(spec)
	if err != nil {
		t.Fatalf("wrapperCommand: %v", err)
	}
	if err := command.Start(); err != nil {
		t.Fatalf("start with production SysProcAttr and nil stdin: %v", err)
	}
	if err := command.Wait(); err != nil {
		t.Fatalf("wrapper child failed: %v (stderr: %s)", err, stderr.String())
	}
	if stdout.String() != "pcapng-header" {
		t.Fatalf("child output = %q, want pcapng-header", stdout.String())
	}
}

// Regression: a lab uid with no supplementary groups cannot traverse
// /var/lib/teralab (0750 teralab-api:teralab), so TShark's chdir failed and the
// analyzer WS reported startup_failed. The work dir must live under the
// agent-private, traversable temp root instead.
func TestWorkDirUsesTraversableTempRoot(t *testing.T) {
	const id = "0123456789abcdef0123456789abcdef"
	target := engine.CaptureTarget{
		PrivateDir: "/var/lib/teralab/run/lab/tmp",
		LabUID:     200001,
		LabGID:     200001,
	}
	path := workDirFor(target, id)
	root := captureTempRoot()
	if !strings.HasPrefix(path, root+string(os.PathSeparator)) {
		t.Fatalf("work dir %q is not under %q", path, root)
	}
	if strings.HasPrefix(path, "/var/lib/teralab") {
		t.Fatalf("work dir must not depend on the inaccessible lab PrivateDir: %q", path)
	}
	if err := prepareWorkDir(path, target); err != nil {
		t.Fatalf("prepareWorkDir: %v", err)
	}
	t.Cleanup(func() { cleanupWorkDir(path) })

	baseInfo, err := os.Stat(root)
	if err != nil {
		t.Fatal(err)
	}
	if baseInfo.Mode().Perm() != 0o711 {
		t.Fatalf("temp root mode = %o, want 711", baseInfo.Mode().Perm())
	}
	info, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if info.Mode().Perm() != 0o700 {
		t.Fatalf("per-capture mode = %o, want 700", info.Mode().Perm())
	}
	if os.Geteuid() == 0 {
		stat, ok := info.Sys().(*syscall.Stat_t)
		if !ok || stat.Uid != target.LabUID || stat.Gid != target.LabGID {
			t.Fatalf("per-capture ownership is not the lab identity: %#v", info.Sys())
		}
	}
	entries, err := os.ReadDir(path)
	if err != nil || len(entries) != 0 {
		t.Fatalf("per-capture context must stay empty: %v, %v", entries, err)
	}
	for _, variable := range []string{"HOME=" + path, "TMPDIR=" + path, "XDG_CONFIG_HOME=" + path} {
		if !slices.Contains(minimalEnv(path, "XDG_CONFIG_HOME="+path), variable) {
			t.Fatalf("child environment is missing %q", variable)
		}
	}

	cleanupWorkDir(path)
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Fatalf("cleanup did not remove %q: %v", path, err)
	}
}
