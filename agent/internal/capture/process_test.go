// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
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

// isolatedCaptureTempRoot points captureTempRoot at a private directory so
// every workdir test can run as an unprivileged user without touching /tmp.
func isolatedCaptureTempRoot(t *testing.T) string {
	t.Helper()
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	return captureTempRoot()
}

func sentinelDirectory(t *testing.T, parent, name string) string {
	t.Helper()
	dir := filepath.Join(parent, name)
	if err := os.Mkdir(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "keep"), []byte("untouched"), 0o644); err != nil {
		t.Fatal(err)
	}
	return dir
}

func assertSentinelUntouched(t *testing.T, dir string) {
	t.Helper()
	info, err := os.Lstat(dir)
	if err != nil {
		t.Fatalf("sentinel disappeared: %v", err)
	}
	if !info.IsDir() || info.Mode().Perm() != 0o755 {
		t.Fatalf("sentinel mode/type changed: %v %v", info.Mode(), info.IsDir())
	}
	content, err := os.ReadFile(filepath.Join(dir, "keep"))
	if err != nil || string(content) != "untouched" {
		t.Fatalf("sentinel content changed: %q, %v", content, err)
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 1 || entries[0].Name() != "keep" {
		t.Fatalf("unexpected entries created in sentinel: %v", entries)
	}
}

func testTargetForCurrentUser() engine.CaptureTarget {
	target := fakeTarget()
	if os.Geteuid() != 0 {
		target.LabUID = uint32(os.Geteuid())
		target.LabGID = uint32(os.Getegid())
	}
	return target
}

// Regression CRIT-01: a lab UID pre-creates the predictable capture temp root
// as a symlink to a victim directory. The root agent must refuse it and must
// not chmod/chown the symlink target.
func TestPrepareWorkDirRefusesSymlinkedTempRoot(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	sentinel := sentinelDirectory(t, parent, "victim")
	root := captureTempRoot()
	if err := os.Symlink(sentinel, root); err != nil {
		t.Fatal(err)
	}
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")

	if err := prepareWorkDir(path, target); err == nil {
		t.Fatal("prepareWorkDir accepted a symlinked capture temp root")
	}
	assertSentinelUntouched(t, sentinel)
}

// Regression CRIT-01: a lab UID pre-creates the per-capture entry as a symlink
// to a victim directory. Exclusive creation must refuse it and leave the
// target's owner/mode/content untouched.
func TestPrepareWorkDirRefusesPrecreatedSessionSymlink(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.Mkdir(root, 0o711); err != nil {
		t.Fatal(err)
	}
	sentinel := sentinelDirectory(t, parent, "victim")
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	if err := os.Symlink(sentinel, path); err != nil {
		t.Fatal(err)
	}

	if err := prepareWorkDir(path, target); err == nil {
		t.Fatal("prepareWorkDir accepted a pre-created session symlink")
	}
	assertSentinelUntouched(t, sentinel)
}

// Regression CRIT-01: an existing base with unsafe permissions is not silently
// adopted; validation refuses it leaving unrelated entries unchanged.
func TestPrepareWorkDirRejectsUntrustedBaseMode(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.Mkdir(root, 0o777); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(root, 0o777); err != nil {
		t.Fatal(err)
	}
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")

	if err := prepareWorkDir(path, target); err == nil {
		t.Fatal("prepareWorkDir accepted an unsafe temp root mode")
	}
	info, err := os.Lstat(root)
	if err != nil {
		t.Fatal(err)
	}
	if info.Mode().Perm() != 0o777 {
		t.Fatalf("unsafe base mode was changed to %o", info.Mode().Perm())
	}
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("session entry was created under an unsafe base: %v", err)
	}
}

// Regression CRIT-01: session directories are created exclusively; a
// pre-existing entry is not reused or modified.
func TestPrepareWorkDirRefusesExistingSessionDirectory(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.Mkdir(root, 0o711); err != nil {
		t.Fatal(err)
	}
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	if err := os.Mkdir(path, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(path, 0o755); err != nil {
		t.Fatal(err)
	}

	if err := prepareWorkDir(path, target); err == nil {
		t.Fatal("prepareWorkDir reused a pre-existing session directory")
	}
	info, err := os.Lstat(path)
	if err != nil {
		t.Fatal(err)
	}
	if !info.IsDir() || info.Mode().Perm() != 0o755 {
		t.Fatalf("pre-existing session entry was modified: %v", info.Mode())
	}
}

// Regression CRIT-01: cleanup must remove only owned session entries and must
// never delete an arbitrary path supplied to it.
func TestCleanupWorkDirRefusesPathOutsideBase(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	victim := sentinelDirectory(t, parent, "victim")

	cleanupWorkDir(victim)
	assertSentinelUntouched(t, victim)

	root := captureTempRoot()
	if err := os.Mkdir(root, 0o711); err != nil {
		t.Fatal(err)
	}
	traversal := filepath.Join(root, "..", "victim")
	cleanupWorkDir(traversal)
	assertSentinelUntouched(t, victim)
}

// Regression CRIT-01: cleanup refuses a symlinked session entry instead of
// treating it as an owned directory to remove.
func TestCleanupWorkDirRefusesSessionSymlink(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.Mkdir(root, 0o711); err != nil {
		t.Fatal(err)
	}
	sentinel := sentinelDirectory(t, parent, "victim")
	path := workDirFor(fakeTarget(), "0123456789abcdef0123456789abcdef")
	if err := os.Symlink(sentinel, path); err != nil {
		t.Fatal(err)
	}

	cleanupWorkDir(path)
	assertSentinelUntouched(t, sentinel)
	if info, err := os.Lstat(path); err != nil || info.Mode()&os.ModeSymlink == 0 {
		t.Fatalf("unsafe session symlink was removed or replaced: %v, %v", info, err)
	}
}

// Regression CRIT-01: the trusted base is stable across sessions; cleanup
// removes the session directory but keeps the validated base in place.
func TestPrepareWorkDirKeepsStableBaseAfterCleanup(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	root := captureTempRoot()

	if err := prepareWorkDir(path, target); err != nil {
		t.Fatalf("prepareWorkDir: %v", err)
	}
	cleanupWorkDir(path)
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("session directory was not removed: %v", err)
	}
	info, err := os.Lstat(root)
	if err != nil {
		t.Fatalf("stable capture base was removed: %v", err)
	}
	if !info.IsDir() || info.Mode().Perm() != 0o711 {
		t.Fatalf("capture base changed after cleanup: %v", info.Mode())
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
	if os.Geteuid() != 0 {
		target.LabUID = uint32(os.Geteuid())
		target.LabGID = uint32(os.Getegid())
	}
	isolatedCaptureTempRoot(t)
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

func TestPrepareWorkDirRejectsUnsafePaths(t *testing.T) {
	const id = "0123456789abcdef0123456789abcdef"
	cases := []struct {
		name string
		path func(parent string) string
	}{
		{name: "empty", path: func(string) string { return "" }},
		{name: "outside base", path: func(parent string) string {
			return filepath.Join(parent, "capture-"+id)
		}},
		{name: "traversal", path: func(string) string {
			return filepath.Join(captureTempRoot(), "..", "capture-"+id)
		}},
		{name: "unexpected prefix", path: func(string) string {
			return filepath.Join(captureTempRoot(), "other-"+id)
		}},
		{name: "invalid id", path: func(string) string {
			return filepath.Join(captureTempRoot(), "capture-not-a-valid-id")
		}},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			parent := t.TempDir()
			t.Setenv("TMPDIR", parent)
			target := testTargetForCurrentUser()
			path := testCase.path(parent)
			if err := prepareWorkDir(path, target); err == nil {
				t.Fatalf("prepareWorkDir accepted unsafe path %q", path)
			}
			if _, err := os.Lstat(captureTempRoot()); !os.IsNotExist(err) {
				t.Fatalf("unsafe path created the capture base: %v", err)
			}
			if path != "" {
				if _, err := os.Lstat(path); !os.IsNotExist(err) {
					t.Fatalf("unsafe path created an entry: %v", err)
				}
			}
		})
	}
}

func TestPrepareWorkDirRejectsUntrustedBaseType(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.WriteFile(root, []byte("not a directory"), 0o644); err != nil {
		t.Fatal(err)
	}
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	if err := prepareWorkDir(path, target); err == nil {
		t.Fatal("prepareWorkDir accepted a non-directory capture base")
	}
	content, err := os.ReadFile(root)
	if err != nil || string(content) != "not a directory" {
		t.Fatalf("untrusted base file changed: %q, %v", content, err)
	}
	if _, err := os.Lstat(path); err == nil || (!os.IsNotExist(err) && !errors.Is(err, syscall.ENOTDIR)) {
		t.Fatalf("session entry created under untrusted base: %v", err)
	}
}

func TestPrepareWorkDirRefusesWrongBaseOwner(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.Mkdir(root, 0o711); err != nil {
		t.Fatal(err)
	}
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	ops := fakeWorkDirOwnershipOps()
	ops.owner = func(*os.File) (uint32, uint32, error) {
		return uint32(os.Geteuid()) + 1, uint32(os.Getegid()) + 1, nil
	}
	if err := prepareWorkDirWithOps(path, target, ops); err == nil {
		t.Fatal("prepareWorkDir accepted a base owned by a foreign identity")
	}
	info, err := os.Lstat(root)
	if err != nil {
		t.Fatal(err)
	}
	if !info.IsDir() || info.Mode().Perm() != 0o711 {
		t.Fatalf("base changed after owner refusal: %v", info.Mode())
	}
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("session entry created under foreign-owned base: %v", err)
	}
}

func TestPrepareWorkDirRefusesWrongChildOwner(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	root := captureTempRoot()
	if err := os.Mkdir(root, 0o711); err != nil {
		t.Fatal(err)
	}
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	real := defaultWorkDirOwnershipOps()
	calls := 0
	ops := fakeWorkDirOwnershipOps()
	ops.owner = func(file *os.File) (uint32, uint32, error) {
		calls++
		if calls == 1 {
			return real.owner(file)
		}
		return 424242, 424242, nil
	}
	if err := prepareWorkDirWithOps(path, target, ops); err == nil {
		t.Fatal("prepareWorkDir accepted a child with the wrong owner")
	}
	if calls != 2 {
		t.Fatalf("owner verification calls = %d, want base and child", calls)
	}
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("child directory was not removed after owner refusal: %v", err)
	}
	if info, err := os.Lstat(root); err != nil || !info.IsDir() || info.Mode().Perm() != 0o711 {
		t.Fatalf("base changed after child owner refusal: %v, %v", info, err)
	}
}

func TestPrepareWorkDirFailsClosedOnOwnershipChangeError(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	ops := fakeWorkDirOwnershipOps()
	ops.chown = func(*os.File, int, int) error {
		return errors.New("injected ownership failure")
	}
	if err := prepareWorkDirWithOps(path, target, ops); err == nil {
		t.Fatal("prepareWorkDir ignored an ownership failure")
	}
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("failed session directory was not removed: %v", err)
	}
	if info, err := os.Lstat(captureTempRoot()); err != nil || !info.IsDir() || info.Mode().Perm() != 0o711 {
		t.Fatalf("base not usable after ownership failure: %v, %v", info, err)
	}
	if err := prepareWorkDir(path, target); err != nil {
		t.Fatalf("retry after ownership failure: %v", err)
	}
	cleanupWorkDir(path)
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("retry session directory was not removed: %v", err)
	}
}

func TestPrepareWorkDirFailsClosedOnChmodError(t *testing.T) {
	t.Run("existing base keeps child cleaned", func(t *testing.T) {
		parent := t.TempDir()
		t.Setenv("TMPDIR", parent)
		root := captureTempRoot()
		if err := os.Mkdir(root, 0o711); err != nil {
			t.Fatal(err)
		}
		target := testTargetForCurrentUser()
		path := workDirFor(target, "0123456789abcdef0123456789abcdef")
		ops := defaultWorkDirOwnershipOps()
		ops.chmod = func(*os.File, os.FileMode) error {
			return errors.New("injected mode failure")
		}
		if err := prepareWorkDirWithOps(path, target, ops); err == nil {
			t.Fatal("prepareWorkDir ignored a mode failure")
		}
		if _, err := os.Lstat(path); !os.IsNotExist(err) {
			t.Fatalf("failed session directory was not removed: %v", err)
		}
		if info, err := os.Lstat(root); err != nil || info.Mode().Perm() != 0o711 {
			t.Fatalf("base changed after mode failure: %v, %v", info, err)
		}
	})

	t.Run("fresh base removed and retry works", func(t *testing.T) {
		parent := t.TempDir()
		t.Setenv("TMPDIR", parent)
		target := testTargetForCurrentUser()
		path := workDirFor(target, "0123456789abcdef0123456789abcdef")
		ops := defaultWorkDirOwnershipOps()
		ops.chmod = func(*os.File, os.FileMode) error {
			return errors.New("injected base mode failure")
		}
		if err := prepareWorkDirWithOps(path, target, ops); err == nil {
			t.Fatal("prepareWorkDir ignored a base mode failure")
		}
		if _, err := os.Lstat(captureTempRoot()); !os.IsNotExist(err) {
			t.Fatalf("partially created base was left behind: %v", err)
		}
		if err := prepareWorkDir(path, target); err != nil {
			t.Fatalf("retry after mode failure: %v", err)
		}
		cleanupWorkDir(path)
	})
}

func TestCleanupWorkDirRefusesUnsafeBaseAndChildTypes(t *testing.T) {
	const id = "0123456789abcdef0123456789abcdef"
	t.Run("symlinked base", func(t *testing.T) {
		parent := t.TempDir()
		t.Setenv("TMPDIR", parent)
		sentinel := filepath.Join(parent, "victim")
		childDir := filepath.Join(sentinel, "capture-"+id)
		if err := os.MkdirAll(childDir, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(childDir, "keep"), []byte("untouched"), 0o644); err != nil {
			t.Fatal(err)
		}
		root := captureTempRoot()
		if err := os.Symlink(sentinel, root); err != nil {
			t.Fatal(err)
		}
		cleanupWorkDir(filepath.Join(root, "capture-"+id))
		content, err := os.ReadFile(filepath.Join(childDir, "keep"))
		if err != nil || string(content) != "untouched" {
			t.Fatalf("cleanup through symlinked base touched victim: %q, %v", content, err)
		}
	})
	t.Run("regular child entry", func(t *testing.T) {
		parent := t.TempDir()
		t.Setenv("TMPDIR", parent)
		root := captureTempRoot()
		if err := os.Mkdir(root, 0o711); err != nil {
			t.Fatal(err)
		}
		path := filepath.Join(root, "capture-"+id)
		if err := os.WriteFile(path, []byte("not a directory"), 0o600); err != nil {
			t.Fatal(err)
		}
		cleanupWorkDir(path)
		content, err := os.ReadFile(path)
		if err != nil || string(content) != "not a directory" {
			t.Fatalf("cleanup removed an unexpected child type: %q, %v", content, err)
		}
	})
	t.Run("invalid child name", func(t *testing.T) {
		parent := t.TempDir()
		t.Setenv("TMPDIR", parent)
		root := captureTempRoot()
		if err := os.Mkdir(root, 0o711); err != nil {
			t.Fatal(err)
		}
		victim := filepath.Join(root, "victim")
		if err := os.Mkdir(victim, 0o755); err != nil {
			t.Fatal(err)
		}
		cleanupWorkDir(victim)
		if info, err := os.Lstat(victim); err != nil || !info.IsDir() {
			t.Fatalf("cleanup removed an unrelated base entry: %v, %v", info, err)
		}
	})
}

func TestCleanupWorkDirRemovesNestedContentsWithoutFollowingLinks(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	target := testTargetForCurrentUser()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	if err := prepareWorkDir(path, target); err != nil {
		t.Fatalf("prepareWorkDir: %v", err)
	}
	sentinel := sentinelDirectory(t, parent, "victim")
	if err := os.Mkdir(filepath.Join(path, "nested"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(path, "nested", "file"), []byte("data"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(sentinel, filepath.Join(path, "nested", "linkdir")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(sentinel, "keep"), filepath.Join(path, "linkfile")); err != nil {
		t.Fatal(err)
	}
	cleanupWorkDir(path)
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("session directory was not removed: %v", err)
	}
	assertSentinelUntouched(t, sentinel)
	if info, err := os.Lstat(captureTempRoot()); err != nil || !info.IsDir() || info.Mode().Perm() != 0o711 {
		t.Fatalf("stable base changed during nested cleanup: %v, %v", info, err)
	}
}

func TestPrepareWorkDirConcurrentSessionsAndCleanup(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	target := fakeTarget()
	ops := fakeWorkDirOwnershipOps()
	const count = 12
	paths := make([]string, count)
	for i := range paths {
		paths[i] = workDirFor(target, fmt.Sprintf("%032x", i+1))
	}
	var wait sync.WaitGroup
	errs := make(chan error, count)
	for _, path := range paths {
		wait.Add(1)
		go func(path string) {
			defer wait.Done()
			errs <- prepareWorkDirWithOps(path, target, ops)
		}(path)
	}
	wait.Wait()
	close(errs)
	for err := range errs {
		if err != nil {
			t.Fatalf("concurrent prepare failed: %v", err)
		}
	}
	for _, path := range paths {
		info, err := os.Lstat(path)
		if err != nil {
			t.Fatalf("missing concurrent session %q: %v", path, err)
		}
		if !info.IsDir() || info.Mode().Perm() != 0o700 {
			t.Fatalf("concurrent session mode/type = %v", info.Mode())
		}
	}
	var cleanupWait sync.WaitGroup
	for _, path := range paths {
		cleanupWait.Add(1)
		go func(path string) {
			defer cleanupWait.Done()
			cleanupWorkDir(path)
		}(path)
	}
	cleanupWait.Wait()
	for _, path := range paths {
		if _, err := os.Lstat(path); !os.IsNotExist(err) {
			t.Fatalf("concurrent cleanup left %q: %v", path, err)
		}
	}
	if info, err := os.Lstat(captureTempRoot()); err != nil || !info.IsDir() || info.Mode().Perm() != 0o711 {
		t.Fatalf("stable base changed after concurrent cleanup: %v, %v", info, err)
	}
}

func TestPrepareWorkDirExclusiveSameSessionConcurrent(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	target := fakeTarget()
	ops := fakeWorkDirOwnershipOps()
	path := workDirFor(target, "0123456789abcdef0123456789abcdef")
	type result struct {
		err error
	}
	results := make(chan result, 2)
	var wait sync.WaitGroup
	for range 2 {
		wait.Add(1)
		go func() {
			defer wait.Done()
			results <- result{err: prepareWorkDirWithOps(path, target, ops)}
		}()
	}
	wait.Wait()
	close(results)
	successes, failures := 0, 0
	for result := range results {
		if result.err == nil {
			successes++
		} else {
			failures++
		}
	}
	if successes != 1 || failures != 1 {
		t.Fatalf("same-id prepare results = %d success, %d failure; want 1/1", successes, failures)
	}
	cleanupWorkDir(path)
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("same-id session was not removed: %v", err)
	}
}

// Regression MED-29: dumpcap and TShark share one bounded stderr sink. The
// sink must be safe for concurrent writers and never grow past its limit.
func TestCappedBufferConcurrentWritesStayBounded(t *testing.T) {
	buffer := &cappedBuffer{limit: 1024}
	chunk := []byte("abcdefgh")
	const writers = 8
	const writes = 500
	var wait sync.WaitGroup
	errs := make(chan error, writers)
	for range writers {
		wait.Add(1)
		go func() {
			defer wait.Done()
			for range writes {
				n, err := buffer.Write(chunk)
				if n != len(chunk) || err != nil {
					errs <- fmt.Errorf("Write = %d, %v; want %d, nil", n, err, len(chunk))
					return
				}
			}
		}()
	}
	wait.Wait()
	close(errs)
	for err := range errs {
		t.Error(err)
	}
	if buffer.buffer.Len() > buffer.limit {
		t.Fatalf("capped buffer grew to %d bytes, limit %d", buffer.buffer.Len(), buffer.limit)
	}
	if buffer.buffer.Len() == 0 {
		t.Fatal("capped buffer discarded every concurrent write")
	}
}

func TestManagerStartStreamFailsClosedOnOwnershipError(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &recordingStarter{}
	manager.starter = starter.startProcess
	ops := defaultWorkDirOwnershipOps()
	ops.chown = func(*os.File, int, int) error {
		return errors.New("injected manager ownership failure")
	}
	manager.workDirOps = ops
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	session, err := manager.StartSession(opened.Token, ModeRaw)
	if err != nil {
		t.Fatalf("StartSession: %v", err)
	}
	defer manager.Finish(session, EndUser)
	if stream, err := manager.startStream(session); err == nil {
		closeStream(stream)
		t.Fatal("startStream ignored an ownership failure")
	}
	if starter.starts() != 0 {
		t.Fatalf("startStream launched %d processes after ownership failure", starter.starts())
	}
	if _, err := os.Lstat(session.WorkDir); !os.IsNotExist(err) {
		t.Fatalf("failed session directory was not cleaned: %v", err)
	}
}
