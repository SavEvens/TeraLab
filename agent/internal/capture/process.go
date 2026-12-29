// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"sync"
	"syscall"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"golang.org/x/sys/unix"
)

// ExecSubcommand is the hidden agent mode used to apply no_new_privileges and
// resource limits before exec'ing a capture program. It is not a public RPC.
const ExecSubcommand = "__teralab_capture_exec"

const (
	execPathEnv   = "TERALAB_CAPTURE_EXEC_PATH"
	execNNPEnv    = "TERALAB_CAPTURE_EXEC_NNP"
	execCPUEnv    = "TERALAB_CAPTURE_EXEC_CPU"
	execASEnv     = "TERALAB_CAPTURE_EXEC_AS"
	execFSizeEnv  = "TERALAB_CAPTURE_EXEC_FSIZE"
	execNoFileEnv = "TERALAB_CAPTURE_EXEC_NOFILE"

	captureWorkMode  = 0o700
	maxProgramStderr = 64 << 10
)

// RLimitSpec are the hard resource bounds applied to both capture programs.
// Zero means "inherit"; non-zero values are interpreted by the exec wrapper.
type RLimitSpec struct {
	CPU    uint64 // seconds
	AS     uint64 // bytes
	FSIZE  uint64 // bytes
	NOFILE uint64 // descriptors
}

// ProcessSpec is the complete, inspectable description of one capture child.
// Builders produce it from trusted agent-derived values only; tests assert on
// it without needing root or real Wireshark.
type ProcessSpec struct {
	Path            string
	Args            []string
	Env             []string
	Dir             string
	UID             uint32
	GID             uint32
	Groups          []uint32
	Setpgid         bool
	Pdeathsig       syscall.Signal
	UnshareNet      bool
	NoNewPrivileges bool
	Limits          RLimitSpec
	Stdin           io.Reader
	Stdout          io.Writer
	Stderr          io.Writer
}

// processStarter is replaceable in tests so argv, credentials and cleanup can
// be exercised without launching real privileged programs.
type processStarter func(ProcessSpec) (*managedProcess, error)

const (
	// dumpcapASLimit bounds the raw capture process, which does no dissection.
	dumpcapASLimit uint64 = 512 << 20
	// analyzerASLimit is the separate address-space bound for TShark. The
	// dumpcap-sized 512 MiB limit aborts GLib ("failed to allocate 8388608
	// bytes") before any EK record is emitted; 1, 2 and 4 GiB were verified
	// with the agent's exact exec wrapper and privilege context against a
	// 10-packet pcapng (full 52,560-byte EK output). 2 GiB keeps a margin.
	analyzerASLimit uint64 = 2 << 30
)

// captureLimits returns conservative bounds for a capture of maxSeconds.
func captureLimits(maxSeconds int) RLimitSpec {
	seconds := uint64(maxSeconds)
	if seconds < 1 {
		seconds = 300
	}
	return RLimitSpec{
		CPU:    seconds + 10,
		AS:     dumpcapASLimit,
		FSIZE:  1 << 20,
		NOFILE: 64,
	}
}

// analyzerLimits keeps every capture bound except the address space, which
// TShark/GLib needs at the tested larger value.
func analyzerLimits(maxSeconds int) RLimitSpec {
	limits := captureLimits(maxSeconds)
	limits.AS = analyzerASLimit
	return limits
}

// minimalEnv is the complete environment a capture child receives. The agent
// secret, proxy variables and caller data are never inherited.
func minimalEnv(workDir string, extra ...string) []string {
	env := []string{
		"PATH=/usr/local/bin:/usr/bin:/bin",
		"HOME=" + workDir,
		"TMPDIR=" + workDir,
		"LC_ALL=C",
	}
	return append(env, extra...)
}

// captureTempRoot is the agent's private temp root. The systemd unit sets
// PrivateTmp=yes, so it is agent-private and inherited by its children.
func captureTempRoot() string {
	return filepath.Join(os.TempDir(), captureRootName)
}

// workDirFor derives the per-capture empty context. The lab's PrivateDir is
// deliberately NOT used: /var/lib/teralab is 0750 teralab-api:teralab, which a
// bare lab uid with no supplementary groups cannot traverse, so exec.Cmd would
// fail its chdir before TShark starts. The private temp root is root-owned and
// traversable while each per-capture directory is lab-owned and private.
// It is never supplied by a caller and holds no capture files.
func workDirFor(_ engine.CaptureTarget, id string) string {
	return filepath.Join(captureTempRoot(), "capture-"+id)
}

// buildDumpcapSpec prepares the only privileged capture program. The tapped
// interface is agent-derived, the BPF filter is one argv value, output is the
// pcapng stdout stream, and no caller-supplied output path or extra argument
// is possible. Dumpcap runs no protocol dissectors: it is given no -V/-T/-O
// arguments and TShark performs all dissection in a separate process.
func buildDumpcapSpec(binary string, target engine.CaptureTarget, options Options, workDir string, stdout, stderr io.Writer) ProcessSpec {
	args := []string{
		"-i", target.Tap,
		"-w", "-",
		"-F", "pcapng",
		"-q",
	}
	if options.Snaplen > 0 {
		args = append(args, "-s", strconv.Itoa(options.Snaplen))
	}
	if options.CaptureFilter != "" {
		args = append(args, "-f", options.CaptureFilter)
	}
	args = append(args,
		"-a", "packets:"+strconv.Itoa(options.MaxPackets),
		"-a", "duration:"+strconv.Itoa(options.MaxSeconds),
		"-a", "filesize:"+strconv.Itoa((options.MaxBytes+1023)/1024),
	)
	return ProcessSpec{
		Path:            binary,
		Args:            args,
		Env:             minimalEnv(workDir),
		Dir:             workDir,
		Setpgid:         true,
		Pdeathsig:       syscall.SIGKILL,
		NoNewPrivileges: true,
		Limits:          captureLimits(options.MaxSeconds),
		Stdout:          stdout,
		Stderr:          stderr,
	}
}

// buildTSharkSpec prepares the unprivileged analyzer. It never runs as root:
// the target's numeric lab uid/gid are applied with no supplementary groups,
// no-new-privileges, a fresh empty user configuration in a private temp dir,
// and a new empty network namespace so captured addresses cause no DNS or
// other outbound traffic. -n disables name resolution explicitly.
func buildTSharkSpec(binary string, target engine.CaptureTarget, options Options, workDir string, stdin io.Reader, stdout, stderr io.Writer) ProcessSpec {
	args := []string{"-n", "-T", "ek", "-P", "-V", "-x", "-l", "-i", "-"}
	env := minimalEnv(workDir,
		"XDG_CONFIG_HOME="+workDir,
		"XDG_DATA_HOME="+workDir,
	)
	return ProcessSpec{
		Path:            binary,
		Args:            args,
		Env:             env,
		Dir:             workDir,
		UID:             target.LabUID,
		GID:             target.LabGID,
		Groups:          nil,
		Setpgid:         true,
		Pdeathsig:       syscall.SIGKILL,
		UnshareNet:      true,
		NoNewPrivileges: true,
		Limits:          analyzerLimits(options.MaxSeconds),
		Stdin:           stdin,
		Stdout:          stdout,
		Stderr:          stderr,
	}
}

// managedProcess owns one started child and its pipes. Wait() has a single
// owner via waitOnce, while reaped() reflects actual child completion so
// cleanup can still signal a running child.
type managedProcess struct {
	cmd *exec.Cmd

	mu       sync.Mutex
	waitOnce sync.Once
	waitDone chan struct{}
	waitErr  error
	finished bool
}

func defaultProcessStarter(spec ProcessSpec) (*managedProcess, error) {
	command, err := wrapperCommand(spec)
	if err != nil {
		return nil, err
	}
	if err := command.Start(); err != nil {
		return nil, fmt.Errorf("start capture program: %w", err)
	}
	return &managedProcess{cmd: command}, nil
}

// wrapperCommand builds the hidden exec wrapper command. Keeping construction
// separate from Start lets tests assert credentials, namespace flags, the
// single argv path and the minimal environment without spawning root children.
func wrapperCommand(spec ProcessSpec) (*exec.Cmd, error) {
	self, err := os.Executable()
	if err != nil {
		return nil, fmt.Errorf("resolve agent executable: %w", err)
	}
	// The wrapper applies rlimits and no_new_privileges, then execs the
	// configured program directly. exec preserves pid, process group, credential
	// and network namespace, so all attributes are tested on ProcessSpec.
	args := append([]string{ExecSubcommand, spec.Path}, spec.Args...)
	env := append([]string(nil), spec.Env...)
	env = append(env,
		execPathEnv+"="+spec.Path,
		formatNNP(spec.NoNewPrivileges),
		formatLimit(execCPUEnv, spec.Limits.CPU),
		formatLimit(execASEnv, spec.Limits.AS),
		formatLimit(execFSizeEnv, spec.Limits.FSIZE),
		formatLimit(execNoFileEnv, spec.Limits.NOFILE),
	)
	command := exec.Command(self, args...)
	command.Env = env
	command.Dir = spec.Dir
	command.Stdin = spec.Stdin
	command.Stdout = spec.Stdout
	command.Stderr = spec.Stderr
	// Noctty is deliberately NOT set. It makes the child call
	// ioctl(0, TIOCNOTTY); capture children have no stdin (fd 0 is /dev/null),
	// so that ioctl fails with ENOTTY and Cmd.Start aborts before dumpcap or
	// TShark can run. Setpgid and Pdeathsig give the owned process group and
	// parent-death cleanup without needing a controlling terminal.
	attribute := &syscall.SysProcAttr{
		Setpgid:   spec.Setpgid,
		Pdeathsig: spec.Pdeathsig,
	}
	if spec.UID > 0 || spec.GID > 0 {
		attribute.Credential = &syscall.Credential{
			Uid:    spec.UID,
			Gid:    spec.GID,
			Groups: append([]uint32(nil), spec.Groups...),
		}
	}
	if spec.UnshareNet {
		attribute.Unshareflags = syscall.CLONE_NEWNET
	}
	command.SysProcAttr = attribute
	return command, nil
}

func formatNNP(enabled bool) string {
	if enabled {
		return execNNPEnv + "=1"
	}
	return execNNPEnv + "=0"
}

func formatLimit(key string, value uint64) string {
	return key + "=" + strconv.FormatUint(value, 10)
}

// RunExec is the hidden wrapper entry point. It only execs the path the agent
// itself placed in the environment, applies bounded rlimits and (when asked)
// no_new_privileges, and never interprets caller-supplied arguments as a shell
// command.
func RunExec(args []string) error {
	if len(args) < 1 {
		return errors.New("capture exec needs a program")
	}
	expected := os.Getenv(execPathEnv)
	if expected == "" || !filepath.IsAbs(args[0]) || args[0] != expected {
		return errors.New("capture exec path is not authorized")
	}
	if err := applyExecLimit(unix.RLIMIT_CPU, execCPUEnv, func(value uint64) uint64 { return value }); err != nil {
		return err
	}
	if err := applyExecLimit(unix.RLIMIT_AS, execASEnv, func(value uint64) uint64 { return value }); err != nil {
		return err
	}
	if err := applyExecLimit(unix.RLIMIT_FSIZE, execFSizeEnv, func(value uint64) uint64 { return value }); err != nil {
		return err
	}
	if err := applyExecLimit(unix.RLIMIT_NOFILE, execNoFileEnv, func(value uint64) uint64 { return value }); err != nil {
		return err
	}
	if os.Getenv(execNNPEnv) == "1" {
		if err := unix.Prctl(unix.PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0); err != nil {
			return fmt.Errorf("set no_new_privileges: %w", err)
		}
	}
	return syscall.Exec(args[0], args, os.Environ())
}

func applyExecLimit(resource int, key string, convert func(uint64) uint64) error {
	raw := os.Getenv(key)
	if raw == "" {
		return nil
	}
	value, err := strconv.ParseUint(raw, 10, 64)
	if err != nil || value == 0 {
		return nil
	}
	return unix.Setrlimit(resource, &unix.Rlimit{Cur: convert(value), Max: convert(value)})
}

func (p *managedProcess) signal(signal syscall.Signal) {
	if p == nil || p.cmd == nil || p.cmd.Process == nil || p.reaped() {
		return
	}
	pid := p.cmd.Process.Pid
	if group, err := syscall.Getpgid(pid); err == nil && group == pid {
		_ = syscall.Kill(-pid, signal)
		return
	}
	_ = syscall.Kill(pid, signal)
}

// reaped reports whether Wait has returned for the child. A reaped process
// must not be signalled again: its PID may already have been reused.
func (p *managedProcess) reaped() bool {
	if p == nil {
		return true
	}
	if p.cmd == nil {
		return true
	}
	p.mu.Lock()
	done := p.waitDone
	p.mu.Unlock()
	if done == nil {
		return false
	}
	select {
	case <-done:
		return true
	default:
		return false
	}
}

// wait owns the single real Wait call and lets every caller observe completion
// only after the child has actually exited and been reaped.
func (p *managedProcess) wait() error {
	if p == nil || p.cmd == nil {
		return nil
	}
	p.mu.Lock()
	if p.waitDone == nil {
		p.waitDone = make(chan struct{})
	}
	done := p.waitDone
	p.mu.Unlock()
	p.waitOnce.Do(func() {
		err := p.cmd.Wait()
		p.mu.Lock()
		p.waitErr = err
		p.mu.Unlock()
		close(done)
	})
	<-done
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.waitErr
}

// cleanup stops the owned process group and reaps it. It can be called from
// several goroutines and from shutdown; only the first call signals.
func (p *managedProcess) cleanup() {
	if p == nil {
		return
	}
	p.mu.Lock()
	first := !p.finished
	p.finished = true
	p.mu.Unlock()
	if first {
		p.signal(syscall.SIGKILL)
	}
	_ = p.wait()
}

// cappedBuffer keeps stderr bounded and never exposes its contents in logs.
// Dumpcap and TShark can both write to it concurrently.
type cappedBuffer struct {
	mu     sync.Mutex
	buffer bytes.Buffer
	limit  int
}

func (b *cappedBuffer) Write(data []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	remaining := b.limit - b.buffer.Len()
	if remaining > 0 {
		if len(data) > remaining {
			_, _ = b.buffer.Write(data[:remaining])
		} else {
			_, _ = b.buffer.Write(data)
		}
	}
	return len(data), nil
}
