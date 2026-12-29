// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/creack/pty"
)

const (
	dockerContainerPrefix = "teralab-"
	// dockerNodeLabel and dockerLabLabel are the only selectors reconcile
	// trusts. A container without the node label is never touched.
	dockerNodeLabel = "teralab.node"
	dockerLabLabel  = "teralab.lab"
	// dockerPSFormat is parsed by reconcileDockerContainers. Labels are
	// restricted to the node/lab id grammar, so "|" cannot appear in a value.
	dockerPSFormat = `{{.ID}}|{{.Names}}|{{.Label "teralab.node"}}|{{.Label "teralab.lab"}}`

	defaultDockerCommand = "/bin/sh"

	// dockerPullTimeout leaves headroom below the API's 60 s agent timeout.
	dockerPullTimeout    = 45 * time.Second
	dockerStartTimeout   = 5 * time.Second
	dockerCommandTimeout = 10 * time.Second
	dockerStopTimeout    = 20 * time.Second
	dockerInspectTimeout = 5 * time.Second
	dockerLogTail        = 20
)

// dockerReadyPollInterval is the production probe cadence. It is a package
// variable so unit tests can shorten it; tests that replace it must restore it.
var dockerReadyPollInterval = 100 * time.Millisecond

// errDockerNotFound marks an inspect that found no matching object.
var errDockerNotFound = errors.New("docker container not found")

// dockerClient runs the docker CLI. Tests substitute the binary with a fake
// script and can also replace run directly; the agent never links a Docker SDK.
type dockerClient struct {
	binary string
	run    func(ctx context.Context, args ...string) ([]byte, error)
}

func newDockerClient(binary string) *dockerClient {
	return &dockerClient{binary: binary}
}

// execute runs one docker command and returns stdout. Stderr is folded into
// the wrapped error so callers can distinguish "no such object" from a daemon
// failure without parsing stdout.
func (c *dockerClient) execute(ctx context.Context, args ...string) ([]byte, error) {
	return c.executeWithInput(ctx, nil, args...)
}

// executeWithInput runs one docker command, optionally streaming stdin to it.
// Copy input comes from memory so no lab-writable host path is ever handed to
// the privileged docker CLI.
func (c *dockerClient) executeWithInput(ctx context.Context, input io.Reader, args ...string) ([]byte, error) {
	if c == nil {
		return nil, errors.New("docker client is not configured")
	}
	if c.run != nil {
		return c.run(ctx, args...)
	}
	command := exec.CommandContext(ctx, c.binary, args...)
	if input != nil {
		command.Stdin = input
	}
	var stderr bytes.Buffer
	command.Stderr = &stderr
	output, err := command.Output()
	if err != nil {
		message := strings.TrimSpace(stderr.String())
		if message == "" {
			message = err.Error()
		}

		return output, fmt.Errorf("docker %s: %s: %w", strings.Join(args, " "), message, err)
	}

	return output, nil
}

func dockerContainerName(nodeID string) string {
	return dockerContainerPrefix + nodeID
}

// dockerBinaryAvailable accepts an absolute path or a bare name resolved on
// PATH, and requires the executable bit.
func dockerBinaryAvailable(binary string) bool {
	if binary == "" {
		return false
	}
	_, err := exec.LookPath(binary)

	return err == nil
}

// dockerBaselineCaps is Docker's default capability set. Containers are
// created with --cap-drop=ALL and this fixed baseline is added back, so images
// behave as they do under a normal container while the effective set stays
// explicit. The baseline is never template-controlled.
var dockerBaselineCaps = []string{
	"CHOWN",
	"DAC_OVERRIDE",
	"FSETID",
	"FOWNER",
	"MKNOD",
	"NET_RAW",
	"SETGID",
	"SETUID",
	"SETFCAP",
	"SETPCAP",
	"NET_BIND_SERVICE",
	"SYS_CHROOT",
	"KILL",
	"AUDIT_WRITE",
}

// dockerCreateArgs renders the hardened `docker create` argv. There is no
// mount, device, host network, privileged flag, entrypoint override or
// arbitrary extra argument: capabilities are the fixed Docker baseline plus
// the validated template cap_add allowlist, and the image's own default
// command is kept.
func dockerCreateArgs(spec Spec) ([]string, error) {
	if err := validateDockerImage(spec.Image); err != nil {
		return nil, err
	}
	if spec.CPU < 1 || spec.CPU > 64 {
		return nil, errors.New("invalid cpu count for a docker node")
	}
	if spec.RAM < 64 || spec.RAM > 131072 {
		return nil, errors.New("invalid memory size for a docker node")
	}

	// -i -t keeps shell-default images (for example alpine) alive without
	// overriding their entrypoint: the image's shell keeps a stdin and a tty.
	// Daemon-style images such as FRR ignore the extra tty and behave as before.
	args := []string{
		"create",
		"-i", "-t",
		"--name", dockerContainerName(spec.ID),
		"--label", dockerNodeLabel + "=" + spec.ID,
	}
	if spec.LabID != "" {
		args = append(args, "--label", dockerLabLabel+"="+spec.LabID)
	}
	args = append(args, "--network=none", "--cap-drop=ALL")
	// Restore Docker's default set explicitly after the drop. Template caps
	// are additions on top of this baseline.
	for _, capability := range dockerBaselineCaps {
		args = append(args, "--cap-add", capability)
	}
	for _, capability := range dockerCapAdd(spec.Docker) {
		args = append(args, "--cap-add", capability)
	}
	// No seccomp override: the image keeps docker's default profile.
	args = append(
		args,
		"--security-opt=no-new-privileges",
		"--pids-limit=1024",
		"--memory="+strconv.Itoa(spec.RAM)+"m",
		"--cpus="+strconv.Itoa(spec.CPU),
		"--restart=no",
		spec.Image,
	)

	return args, nil
}

// dockerCapAdd returns template-requested capabilities that are not already
// part of the baseline, deduplicated. Validation runs before start; the
// allowlist is repeated here so a future caller cannot bypass it.
func dockerCapAdd(options *DockerOptions) []string {
	if options == nil {
		return nil
	}
	baseline := make(map[string]bool, len(dockerBaselineCaps))
	for _, capability := range dockerBaselineCaps {
		baseline[capability] = true
	}
	result := make([]string, 0, len(options.CapAdd))
	seen := map[string]bool{}
	for _, capability := range options.CapAdd {
		if !dockerCapabilities[capability] || baseline[capability] || seen[capability] {
			continue
		}
		seen[capability] = true
		result = append(result, capability)
	}

	return result
}

// Docker file names inside the node run directory. They are rewritten before
// every start, so their names are part of the engine's own contract and never
// template-controlled.
const (
	dockerDaemonsRunFile = "daemons"
	dockerConfigRunFile  = "config"
)

const dockerDaemonsHeader = "# Generated by TeraLab from the node template.\n" +
	"# Rewritten at every start; local edits are lost.\n\n"

// dockerDaemonOptions holds the stock FRR argv defaults for every allowlisted
// daemon, copied verbatim from the image's /etc/frr/daemons file (FRR 10.7.1)
// and kept fixed here so the rendered file does not drift with the image
// default or the FRR version. Spacing is part of the value.
var dockerDaemonOptions = map[string]string{
	"zebra":   "  -A 127.0.0.1 -s 90000000",
	"bgpd":    "   -A 127.0.0.1",
	"ospfd":   "  -A 127.0.0.1",
	"ospf6d":  " -A ::1",
	"ripd":    "   -A 127.0.0.1",
	"ripngd":  " -A ::1",
	"isisd":   "  -A 127.0.0.1",
	"pimd":    "   -A 127.0.0.1",
	"pim6d":   "  -A ::1",
	"ldpd":    "   -A 127.0.0.1",
	"nhrpd":   "  -A 127.0.0.1",
	"eigrpd":  " -A 127.0.0.1",
	"babeld":  " -A 127.0.0.1",
	"sharpd":  " -A 127.0.0.1",
	"pbrd":    "   -A 127.0.0.1",
	"bfdd":    "   -A 127.0.0.1",
	"fabricd": "-A 127.0.0.1",
	"vrrpd":   "  -A 127.0.0.1",
	"pathd":   "  -A 127.0.0.1",
}

// dockerFixedDaemonOptions covers the daemons the image always starts but a
// template cannot select (watchfrr starts mgmtd and staticd unconditionally).
// They are emitted after the allowlisted options, with the same stock values,
// so replacing the file does not drop their loopback binding.
var dockerFixedDaemonOptions = []struct {
	name    string
	options string
}{
	{name: "mgmtd", options: "  -A 127.0.0.1"},
	{name: "staticd", options: "-A 127.0.0.1"},
}

// renderDockerDaemons returns a complete /etc/frr/daemons file for the
// selected daemons. Every allowlisted daemon is emitted as yes or no in the
// fixed allowlist order, followed by its stock options line and the stock
// options of the always-started mgmtd/staticd daemons: the result is
// independent of the image's defaults and of the template's list order.
func renderDockerDaemons(daemons []string) string {
	selected := make(map[string]bool, len(daemons))
	for _, daemon := range daemons {
		selected[daemon] = true
	}

	var builder strings.Builder
	builder.WriteString(dockerDaemonsHeader)
	builder.WriteString("vtysh_enable=yes\n")
	for _, daemon := range dockerDaemonAllowlist {
		if selected[daemon] {
			builder.WriteString(daemon + "=yes\n")

			continue
		}
		builder.WriteString(daemon + "=no\n")
	}
	builder.WriteString("\n")
	for _, daemon := range dockerDaemonAllowlist {
		builder.WriteString(daemon + "_options=\"" + dockerDaemonOptions[daemon] + "\"\n")
	}
	for _, daemon := range dockerFixedDaemonOptions {
		builder.WriteString(daemon.name + "_options=\"" + daemon.options + "\"\n")
	}

	return builder.String()
}

// needsDockerInjection reports whether a start must copy node files into the
// container. A generic template with none of the new options stays untouched.
func needsDockerInjection(spec Spec) bool {
	if spec.Docker == nil {
		return false
	}

	return len(spec.Docker.Daemons) > 0 || (spec.Docker.ConfigPath != "" && spec.Config != "")
}

// injectDockerFiles writes the rendered daemons file and, when configured, the
// node startup configuration into the run directory, then copies both into the
// created or stopped container. The returned bool reports whether a
// configuration was copied so the caller can fix its ownership after start.
func (m *Manager) injectDockerFiles(
	ctx context.Context,
	spec Spec,
	containerID string,
	runDir string,
) (bool, error) {
	handle, err := openRunDirHandle(m.runRoot(), runDir)
	if err != nil {
		return false, err
	}
	defer handle.close()

	return m.injectDockerFilesIn(ctx, spec, containerID, handle, nil)
}

func (m *Manager) injectDockerFilesIn(
	ctx context.Context,
	spec Spec,
	containerID string,
	handle *runDirHandle,
	attempt *startAttempt,
) (bool, error) {
	if !needsDockerInjection(spec) {
		return false, nil
	}
	// Start already validates the spec; repeating the checks here keeps the
	// injection path safe for any future caller.
	if err := validateDockerOptions(spec.Docker); err != nil {
		return false, err
	}
	if len(spec.Config) > maxDockerConfigLen || strings.ContainsRune(spec.Config, 0) {
		return false, errors.New("invalid startup configuration")
	}

	if len(spec.Docker.Daemons) > 0 {
		rendered := []byte(renderDockerDaemons(spec.Docker.Daemons))
		if err := handle.writeFile(
			dockerDaemonsRunFile,
			rendered,
			0o644,
			labIdentity{},
			attempt,
		); err != nil {
			return false, fmt.Errorf("write docker daemons file: %w", err)
		}
		if err := m.dockerCopyContent(ctx, containerID, dockerDaemonsPath, rendered); err != nil {
			return false, err
		}
	}

	copied := false
	if spec.Docker.ConfigPath != "" && spec.Config != "" {
		config := []byte(spec.Config)
		if err := handle.writeFile(
			dockerConfigRunFile,
			config,
			0o644,
			labIdentity{},
			attempt,
		); err != nil {
			return false, fmt.Errorf("write docker startup configuration: %w", err)
		}
		if err := m.dockerCopyContent(ctx, containerID, spec.Docker.ConfigPath, config); err != nil {
			return false, err
		}
		copied = true
	}

	return copied, nil
}

// writeDockerRunFile writes an injected file with a fixed mode through a
// pinned parent descriptor. The explicit mode keeps it independent of umask;
// symlinks, non-regular entries and hard links are refused before truncation.
func writeDockerRunFile(path string, data []byte) error {
	clean := filepath.Clean(path)
	parent, err := openPinnedDirPath(filepath.Dir(clean))
	if err != nil {
		return err
	}
	handle := &runDirHandle{dir: parent, path: filepath.Dir(clean)}
	defer handle.close()

	return handle.writeFile(filepath.Base(clean), data, 0o644, labIdentity{}, nil)
}

// buildDockerCopyArchive renders a single-file tar archive for `docker cp -`.
// The entry name comes from the validated container destination basename and
// the archive is extracted into its validated parent directory.
func buildDockerCopyArchive(destination string, data []byte) ([]byte, string, error) {
	clean := path.Clean(destination)
	if !dockerConfigPathAllowlist[clean] {
		return nil, "", fmt.Errorf("refusing docker copy destination %q", destination)
	}
	name := path.Base(clean)
	directory := path.Dir(clean)
	if name == "" || name == "." || name == ".." || name == "/" || directory == "." {
		return nil, "", fmt.Errorf("refusing docker copy destination %q", destination)
	}
	var buffer bytes.Buffer
	writer := tar.NewWriter(&buffer)
	header := &tar.Header{
		Name:     name,
		Mode:     0o644,
		Size:     int64(len(data)),
		Typeflag: tar.TypeReg,
		Format:   tar.FormatUSTAR,
		ModTime:  time.Unix(0, 0).UTC(),
	}
	if err := writer.WriteHeader(header); err != nil {
		return nil, "", fmt.Errorf("build docker copy archive: %w", err)
	}
	if _, err := writer.Write(data); err != nil {
		return nil, "", fmt.Errorf("build docker copy archive: %w", err)
	}
	if err := writer.Close(); err != nil {
		return nil, "", fmt.Errorf("build docker copy archive: %w", err)
	}

	return buffer.Bytes(), directory, nil
}

// dockerCopyContent streams trusted in-memory content to the container through
// `docker cp - CONTAINER:DEST_DIR`. The privileged CLI never receives a
// lab-writable host path, so substituting run-directory entries cannot alter
// what is injected or make the CLI read an unrelated host file.
func (m *Manager) dockerCopyContent(ctx context.Context, containerID, destination string, data []byte) error {
	archive, directory, err := buildDockerCopyArchive(destination, data)
	if err != nil {
		return err
	}
	output, err := m.docker.executeWithInput(
		ctx,
		bytes.NewReader(archive),
		"cp",
		"-",
		containerID+":"+directory,
	)
	if err != nil {
		return fmt.Errorf(
			"copy %s into docker container %s: %s: %w",
			destination,
			containerID,
			strings.TrimSpace(string(output)),
			err,
		)
	}

	return nil
}

// chownDockerConfig fixes the ownership of an injected configuration so FRR
// can rewrite it with "write memory". It is best effort: a failure is logged
// and never fails the node.
func (m *Manager) chownDockerConfig(spec Spec, containerID string) {
	path := spec.Docker.ConfigPath
	ctx, cancel := context.WithTimeout(context.Background(), dockerCommandTimeout)
	defer cancel()
	output, err := m.docker.execute(ctx, "exec", containerID, "chown", "frr:frr", path)
	if err != nil {
		m.logger.Warn(
			"docker config ownership not applied",
			"id", spec.ID,
			"path", path,
			"output", strings.TrimSpace(string(output)),
			"error", err,
		)
	}
}

// ensureDockerImage inspects the local image store and, when allowed, pulls a
// missing reference with a bounded timeout. Digest references work unchanged.
func (m *Manager) ensureDockerImage(spec Spec) error {
	inspectCtx, cancelInspect := context.WithTimeout(context.Background(), dockerInspectTimeout)
	_, inspectErr := m.docker.execute(inspectCtx, "image", "inspect", spec.Image)
	cancelInspect()
	if inspectErr == nil {
		return nil
	}
	// The template's own pull flag and the host profile must both allow a
	// pull. The demo profile disables it so a guest-triggered start can never
	// reach a registry; operators pre-pull the allowlisted images.
	if m.cfg.DisableDockerPull || !spec.Docker.PullEnabled() {
		return fmt.Errorf(
			"docker image %s is not available locally; pull it with docker pull %s",
			spec.Image,
			spec.Image,
		)
	}

	pullCtx, cancelPull := context.WithTimeout(context.Background(), dockerPullTimeout)
	defer cancelPull()
	output, err := m.docker.execute(pullCtx, "pull", spec.Image)
	if err != nil {
		if errors.Is(pullCtx.Err(), context.DeadlineExceeded) {
			return fmt.Errorf(
				"%w: pulling docker image %s timed out after %s",
				ErrEngineUnavailable,
				spec.Image,
				dockerPullTimeout,
			)
		}

		return fmt.Errorf(
			"%w: pull docker image %s: %s",
			ErrEngineUnavailable,
			spec.Image,
			strings.TrimSpace(string(output)),
		)
	}

	return nil
}

type dockerInspectState struct {
	Status   string `json:"Status"`
	Running  bool   `json:"Running"`
	Paused   bool   `json:"Paused"`
	ExitCode int    `json:"ExitCode"`
	Pid      int    `json:"Pid"`
	Error    string `json:"Error"`
}

type dockerHostConfig struct {
	Memory    int64    `json:"Memory"`
	NanoCpus  int64    `json:"NanoCpus"`
	NanoCPUs  int64    `json:"NanoCPUs"`
	CpuQuota  int64    `json:"CpuQuota"`
	CpuPeriod int64    `json:"CpuPeriod"`
	CapAdd    []string `json:"CapAdd"`
	CapDrop   []string `json:"CapDrop"`
}

type dockerInspect struct {
	ID     string `json:"Id"`
	Name   string `json:"Name"`
	Config struct {
		Image     string            `json:"Image"`
		Labels    map[string]string `json:"Labels"`
		Tty       bool              `json:"Tty"`
		OpenStdin bool              `json:"OpenStdin"`
	} `json:"Config"`
	HostConfig      *dockerHostConfig  `json:"HostConfig"`
	State           dockerInspectState `json:"State"`
	NetworkSettings struct {
		SandboxKey string `json:"SandboxKey"`
	} `json:"NetworkSettings"`
}

func normalizeDockerCapabilities(values []string) []string {
	seen := map[string]bool{}
	normalized := make([]string, 0, len(values))
	for _, value := range values {
		capability := strings.TrimSpace(strings.ToUpper(value))
		capability = strings.TrimPrefix(capability, "CAP_")
		if capability == "" || seen[capability] {
			continue
		}
		seen[capability] = true
		normalized = append(normalized, capability)
	}
	sort.Strings(normalized)

	return normalized
}

func expectedDockerCapabilities(spec Spec) []string {
	capabilities := append([]string{}, dockerBaselineCaps...)
	capabilities = append(capabilities, dockerCapAdd(spec.Docker)...)
	return normalizeDockerCapabilities(capabilities)
}

func dockerHostCPUEquivalent(cpu int, host *dockerHostConfig) bool {
	wantNano := int64(cpu) * 1_000_000_000
	checked := false
	nano := host.NanoCpus
	if nano == 0 {
		nano = host.NanoCPUs
	}
	if nano > 0 {
		if nano != wantNano {
			return false
		}
		checked = true
	}
	if host.CpuQuota > 0 || host.CpuPeriod > 0 {
		if host.CpuQuota <= 0 || host.CpuPeriod <= 0 {
			return false
		}
		if host.CpuQuota != int64(cpu)*host.CpuPeriod {
			return false
		}
		checked = true
	}

	return checked
}

func dockerHostConfigMismatches(spec Spec, host *dockerHostConfig) []string {
	if host == nil {
		return []string{"inspect reported no HostConfig; capabilities and resources cannot be verified"}
	}
	reasons := make([]string, 0, 4)
	wantMemory := int64(spec.RAM) * 1024 * 1024
	if host.Memory != wantMemory {
		reasons = append(reasons, fmt.Sprintf("memory is %d bytes, expected %d bytes", host.Memory, wantMemory))
	}
	if !dockerHostCPUEquivalent(spec.CPU, host) {
		reasons = append(reasons, fmt.Sprintf("cpu limit is not %d", spec.CPU))
	}
	wantCaps := expectedDockerCapabilities(spec)
	gotCaps := normalizeDockerCapabilities(host.CapAdd)
	wantSet := map[string]bool{}
	for _, capability := range wantCaps {
		wantSet[capability] = true
	}
	gotSet := map[string]bool{}
	for _, capability := range gotCaps {
		gotSet[capability] = true
	}
	missing := make([]string, 0)
	for _, capability := range wantCaps {
		if !gotSet[capability] {
			missing = append(missing, capability)
		}
	}
	extra := make([]string, 0)
	for _, capability := range gotCaps {
		if !wantSet[capability] {
			extra = append(extra, capability)
		}
	}
	if len(missing) > 0 {
		reasons = append(reasons, "missing capabilities: "+strings.Join(missing, ","))
	}
	if len(extra) > 0 {
		reasons = append(reasons, "extra capabilities: "+strings.Join(extra, ","))
	}
	gotDrop := normalizeDockerCapabilities(host.CapDrop)
	if len(gotDrop) != 1 || gotDrop[0] != "ALL" {
		reasons = append(reasons, "capability drop set is ["+strings.Join(gotDrop, ",")+"], expected [ALL]")
	}

	return reasons
}

func validateDockerReuse(spec Spec, name string, existing *dockerInspect) error {
	reasons := dockerHostConfigMismatches(spec, existing.HostConfig)
	if len(reasons) == 0 {
		return nil
	}

	return fmt.Errorf(
		"docker container %s cannot be reused: %s; wipe the node to recreate it with the current template settings (stopped data is preserved until wipe)",
		name,
		strings.Join(reasons, "; "),
	)
}

func (m *Manager) inspectContainer(ctx context.Context, reference string) (*dockerInspect, error) {
	output, err := m.docker.execute(ctx, "inspect", reference)
	if err != nil {
		return nil, err
	}
	var entries []dockerInspect
	if err := json.Unmarshal(output, &entries); err != nil {
		return nil, fmt.Errorf("decode docker inspect: %w", err)
	}
	if len(entries) == 0 {
		return nil, errDockerNotFound
	}

	return &entries[0], nil
}

func isNoSuchContainer(err error) bool {
	if err == nil {
		return false
	}
	if errors.Is(err, errDockerNotFound) {
		return true
	}
	message := strings.ToLower(err.Error())

	return strings.Contains(message, "no such object") ||
		strings.Contains(message, "no such container") ||
		strings.Contains(message, "no such id")
}

func firstField(value string) string {
	fields := strings.Fields(value)
	if len(fields) == 0 {
		return ""
	}

	return fields[0]
}

func (m *Manager) waitDockerRunning(containerID string) (*dockerInspect, error) {
	deadline := time.Now().Add(dockerStartTimeout)
	for {
		ctx, cancel := context.WithTimeout(context.Background(), dockerInspectTimeout)
		inspect, err := m.inspectContainer(ctx, containerID)
		cancel()
		if err == nil {
			switch inspect.State.Status {
			case "running":
				return inspect, nil
			case "exited", "dead", "removing":
				return nil, m.dockerExitError(containerID, inspect)
			}
		} else if !isNoSuchContainer(err) {
			return nil, err
		}
		if time.Now().After(deadline) {
			break
		}
		time.Sleep(100 * time.Millisecond)
	}

	return nil, fmt.Errorf(
		"docker container %s did not reach the running state within %s",
		containerID,
		dockerStartTimeout,
	)
}

// dockerReadyTimeout returns the bounded duration of the optional readiness
// probe. Zero means the default defined with the template options.
func dockerReadyTimeout(options *DockerOptions) time.Duration {
	if options == nil || options.ReadyTimeoutSeconds == 0 {
		return time.Duration(defaultDockerReadyTimeoutSeconds) * time.Second
	}

	return time.Duration(options.ReadyTimeoutSeconds) * time.Second
}

// dockerDaemonsReady reports whether the probe output satisfies the template's
// selected daemons. With no selection, a successful exit (err == nil) is
// enough. `show daemons` prints space-separated names, so fields are exact.
func dockerDaemonsReady(daemons []string, output string) bool {
	if len(daemons) == 0 {
		return true
	}
	seen := map[string]bool{}
	for _, field := range strings.Fields(output) {
		seen[field] = true
	}
	for _, daemon := range daemons {
		if !seen[daemon] {
			return false
		}
	}

	return true
}

func dockerReadyError(spec Spec, timeout time.Duration, output []byte, lastErr, cause error) error {
	message := fmt.Sprintf(
		"docker readiness probe for node %s did not pass within %s",
		spec.ID,
		timeout,
	)
	if len(spec.Docker.Daemons) > 0 {
		message += "; selected daemons: " + strings.Join(spec.Docker.Daemons, ", ")
	}
	if text := strings.TrimSpace(string(output)); text != "" {
		message += "; last stdout: " + text
	}
	if lastErr != nil {
		// dockerClient.execute folds stderr into its error.
		message += "; last error: " + lastErr.Error()
	}
	if cause != nil {
		message += ": " + cause.Error()
	}

	return errors.New(message)
}

// waitDockerReady runs a template-declared in-container probe with docker
// exec (argv, never a shell) until the deadline. FRR templates check that
// every selected daemon appears in stdout; a generic probe only needs exit
// code 0. A spec without ready_command is immediately ready, preserving the
// old behaviour for shell images.
func (m *Manager) waitDockerReady(spec Spec, containerID string) error {
	if spec.Docker == nil || len(spec.Docker.ReadyCommand) == 0 {
		return nil
	}
	timeout := dockerReadyTimeout(spec.Docker)
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	started := time.Now()
	arguments := append([]string{"exec", containerID}, spec.Docker.ReadyCommand...)
	var lastOutput []byte
	var lastErr error
	for {
		probeCtx, probeCancel := context.WithTimeout(ctx, dockerCommandTimeout)
		output, err := m.docker.execute(probeCtx, arguments...)
		probeCancel()
		lastOutput, lastErr = output, err
		if err == nil && dockerDaemonsReady(spec.Docker.Daemons, string(output)) {
			m.logger.Info(
				"docker readiness probe passed",
				"id", spec.ID,
				"duration", time.Since(started).Round(time.Millisecond),
			)

			return nil
		}
		select {
		case <-ctx.Done():
			return dockerReadyError(spec, timeout, lastOutput, lastErr, ctx.Err())
		case <-time.After(dockerReadyPollInterval):
		}
	}
}

func (m *Manager) dockerExitError(containerID string, inspect *dockerInspect) error {
	ctx, cancel := context.WithTimeout(context.Background(), dockerInspectTimeout)
	defer cancel()
	logs, _ := m.docker.execute(ctx, "logs", "--tail", strconv.Itoa(dockerLogTail), containerID)

	message := fmt.Sprintf("docker container %s exited with code %d", containerID, inspect.State.ExitCode)
	if inspect.State.Status != "" {
		message += " (" + inspect.State.Status + ")"
	}
	if inspect.State.Error != "" {
		message += ": " + inspect.State.Error
	}
	if text := strings.TrimSpace(string(logs)); text != "" {
		message += "; last log lines:\n" + text
	}

	return errors.New(message)
}

// startDocker creates or reuses a labelled container, starts it, moves one
// veth end per interface into its network namespace, and attaches the console
// exec client. The container keeps its filesystem between stop and start.
func (m *Manager) startDocker(spec Spec, runDir string) (NodeInfo, error) {
	return m.startDockerAttempt(spec, runDir, nil)
}

func (m *Manager) startDockerAttempt(spec Spec, runDir string, attempt *startAttempt) (NodeInfo, error) {
	if m.docker == nil || m.docker.binary == "" {
		return NodeInfo{}, fmt.Errorf("%w: docker binary is not configured", ErrEngineUnavailable)
	}
	handle, err := m.openRunDirHandle(spec, runDir)
	if err != nil {
		return NodeInfo{}, err
	}
	defer handle.close()
	runDir = handle.path
	// Docker containers are daemon-owned, so SysProcAttr does not apply and the
	// CLI/console stay root (documented exception). The lab identity is still
	// recorded and the node run directory is lab-owned.
	identity, err := m.labIdentityFor(spec)
	if err != nil {
		return NodeInfo{}, err
	}
	if !dockerBinaryAvailable(m.docker.binary) {
		return NodeInfo{}, fmt.Errorf(
			"%w: docker is not installed; install the docker engine and start its daemon",
			ErrEngineUnavailable,
		)
	}
	if err := validateDockerImage(spec.Image); err != nil {
		return NodeInfo{}, err
	}
	if err := m.ensureDockerImage(spec); err != nil {
		return NodeInfo{}, err
	}

	ctx, cancel := context.WithTimeout(context.Background(), dockerCommandTimeout)
	defer cancel()

	name := dockerContainerName(spec.ID)
	existing, err := m.inspectContainer(ctx, name)
	if err != nil && !isNoSuchContainer(err) {
		return NodeInfo{}, fmt.Errorf("inspect docker container %s: %w", name, err)
	}
	containerID := ""
	createdFresh := false
	if err == nil {
		if existing.Config.Labels[dockerNodeLabel] != spec.ID {
			return NodeInfo{}, fmt.Errorf(
				"docker container %s already exists and is not managed by TeraLab",
				name,
			)
		}
		labelsMatch := existing.Config.Labels[dockerLabLabel] == spec.LabID
		if !labelsMatch || existing.Config.Image != spec.Image {
			// The template image or the owning lab changed. This is our own
			// labelled container, so it is safe to replace; node filesystem
			// state is intentionally lost when the image itself changes.
			if _, removeErr := m.docker.execute(ctx, "rm", "-f", existing.ID); removeErr != nil {
				return NodeInfo{}, fmt.Errorf(
					"replace docker container %s: %s: %w",
					name,
					strings.TrimSpace(existing.ID),
					removeErr,
				)
			}
		} else {
			if err := validateDockerReuse(spec, name, existing); err != nil {
				return NodeInfo{}, err
			}
			containerID = existing.ID
		}
	}

	if containerID == "" {
		args, err := dockerCreateArgs(spec)
		if err != nil {
			return NodeInfo{}, err
		}
		m.logger.Info("docker create", "id", spec.ID, "command", commandLine(m.docker.binary, args))
		output, err := m.docker.execute(ctx, args...)
		if err != nil {
			return NodeInfo{}, fmt.Errorf(
				"create docker container: %s: %w",
				strings.TrimSpace(string(output)),
				err,
			)
		}
		containerID = firstField(string(output))
		if containerID == "" {
			return NodeInfo{}, errors.New("docker create returned no container id")
		}
		createdFresh = true
	}

	// Daemons and the node startup configuration are declared by the template
	// and the lab, not by the container filesystem: inject them before every
	// start so a stop/start cycle applies the current declaration. A failure
	// must not leave a half-configured node behind.
	configCopied, err := m.injectDockerFilesIn(ctx, spec, containerID, handle, attempt)
	if err != nil {
		if createdFresh {
			_ = m.removeDockerContainer(containerID)
		} else {
			m.stopDockerContainer(containerID)
		}

		return NodeInfo{}, fmt.Errorf("inject docker node files: %w", err)
	}
	// Docker itself runs containers as the daemon; the host-side run tree is
	// still lab-owned so no other lab can read the injected configuration.
	if err := m.ownLabRunTree(spec, identity); err != nil {
		if createdFresh {
			_ = m.removeDockerContainer(containerID)
		} else {
			m.stopDockerContainer(containerID)
		}

		return NodeInfo{}, err
	}

	if output, err := m.docker.execute(ctx, "start", containerID); err != nil {
		if createdFresh {
			_ = m.removeDockerContainer(containerID)
		}

		return NodeInfo{}, fmt.Errorf(
			"start docker container: %s: %w",
			strings.TrimSpace(string(output)),
			err,
		)
	}
	inspect, err := m.waitDockerRunning(containerID)
	if err != nil {
		// A freshly created container that never ran must not linger as an
		// orphan. A reused container keeps its filesystem for the next start.
		if createdFresh {
			_ = m.removeDockerContainer(containerID)
		}

		return NodeInfo{}, err
	}
	if inspect.ID != "" {
		containerID = inspect.ID
	}
	if configCopied {
		m.chownDockerConfig(spec, containerID)
	}
	// An application probe belongs after docker start and before the API
	// returns. A timeout cleans up a fresh container exactly like a failed
	// start; a reused container is stopped so it cannot be reported ready.
	if err := m.waitDockerReady(spec, containerID); err != nil {
		if createdFresh {
			_ = m.removeDockerContainer(containerID)
		} else {
			m.stopDockerContainer(containerID)
		}

		return NodeInfo{}, err
	}

	taps := make([]string, 0, spec.Ethernet)
	for index := 0; index < spec.Ethernet; index++ {
		host := spec.TapName(index)
		if err := m.attachDockerInterface(spec, index, host, inspect); err != nil {
			m.cleanupTaps(taps)
			if createdFresh {
				_ = m.removeDockerContainer(containerID)
			} else {
				m.stopDockerContainer(containerID)
			}

			return NodeInfo{}, err
		}
		taps = append(taps, host)
	}

	node := &Node{
		Spec:         spec,
		RunDir:       runDir,
		Taps:         taps,
		ContainerID:  containerID,
		ContainerPID: inspect.State.Pid,
		LabUID:       identity.UID,
		LabGID:       identity.GID,
		State:        "running",
		Started:      time.Now(),
		Done:         make(chan struct{}),
		consoleDone:  make(chan struct{}),
		subscribers:  map[chan []byte]struct{}{},
	}
	// Docker is ready only after a declared application probe has passed and
	// the interfaces have been attached. With no probe this is the historical
	// "container is running" definition.
	node.Ready.Store(true)
	if master, command := m.startDockerConsole(spec, containerID, runDir); master != nil {
		node.PTY = master
		// The docker exec pty is the container console: count its reads and
		// writes as node activity like a serial pty.
		node.consoleStream = &activityStream{
			stream: master,
			touch:  func() { m.touchActivity(spec.ID) },
		}
		node.ExecCmd = command
		go m.pumpPTY(node)
		go m.reapDockerConsole(node, command)
	}

	return m.register(node)
}

// attachDockerInterface creates one veth pair, attaches the host end to the
// lab bridge with the same per-port LACP/STP mask as a tap, and moves the peer
// into the container netns as eth<index>.
func (m *Manager) attachDockerInterface(
	spec Spec,
	index int,
	host string,
	inspect *dockerInspect,
) error {
	peer := dockerPeerName(spec.LabID, spec.ID, index)
	pid := inspect.State.Pid
	if pid <= 0 {
		return fmt.Errorf("docker container %s has no init pid", inspect.ID)
	}
	sandbox := dockerSandboxKey(inspect)

	// Moving the link itself needs CAP_NET_ADMIN. Entering the container
	// namespace for nsenter/setns needs CAP_SYS_ADMIN, which the agent unit
	// grants; containers themselves are never privileged.
	//
	// Entering by PID reads /proc/<pid>/ns/net, which hosts with
	// kernel.yama.ptrace_scope=1 may deny to a root process without
	// CAP_SYS_PTRACE. TeraLab does not add CAP_SYS_PTRACE; the docker sandbox
	// key path is preferred because iproute2 can open it directly.
	nsenter := []string{"nsenter"}
	if sandbox != "" {
		nsenter = append(nsenter, "--net="+sandbox)
	} else {
		nsenter = append(nsenter, "-t", strconv.Itoa(pid), "-n")
	}
	target := "eth" + strconv.Itoa(index)
	namespaceArgs := func(args ...string) []string {
		return append(append([]string{}, nsenter...), args...)
	}
	runInNamespace := func(args ...string) error {
		full := namespaceArgs(args...)
		output, err := m.net.Run(full[0], full[1:]...)
		if err != nil {
			return fmt.Errorf(
				"configure %s in container netns: %s: %w",
				target,
				strings.TrimSpace(string(output)),
				err,
			)
		}

		return nil
	}
	// Leftovers from a failed attach may still live in either namespace. Both
	// names are TeraLab-owned; ignore a missing link.
	_ = m.net.DeleteLink(host)
	_ = m.net.DeleteLink(peer)
	for _, stale := range []string{peer, target} {
		full := namespaceArgs("ip", "link", "delete", stale)
		_, _ = m.net.Run(full[0], full[1:]...)
	}

	if output, err := m.net.Run("ip", "link", "add", host, "type", "veth", "peer", "name", peer); err != nil {
		return fmt.Errorf("create veth %s: %s: %w", host, strings.TrimSpace(string(output)), err)
	}
	cleanup := func() {
		_ = m.net.DeleteLink(host)
	}

	if spec.Networks[index] != "" {
		if err := m.net.AttachInterface(host, spec.Networks[index]); err != nil {
			cleanup()

			return err
		}
	} else if output, err := m.net.Run("ip", "link", "set", "dev", host, "up"); err != nil {
		cleanup()

		return fmt.Errorf("bring veth %s up: %s: %w", host, strings.TrimSpace(string(output)), err)
	}

	// Prefer the sandbox path: iproute2 opens an absolute netns path directly,
	// avoiding the /proc/<pid>/ns/net ptrace check that denies the move when
	// kernel.yama.ptrace_scope=1 and the agent lacks CAP_SYS_PTRACE. The PID
	// fallback is used only when Docker exposed no trusted sandbox key.
	if sandbox != "" {
		if output, err := m.net.Run("ip", "link", "set", peer, "netns", sandbox); err != nil {
			cleanup()

			return fmt.Errorf(
				"move veth %s into container netns %s: %s: %w",
				peer,
				sandbox,
				strings.TrimSpace(string(output)),
				err,
			)
		}
	} else if output, err := m.net.Run("ip", "link", "set", peer, "netns", strconv.Itoa(pid)); err != nil {
		cleanup()

		return fmt.Errorf(
			"move veth %s into container netns by pid %d: %s: %w "+
				"(if this is a ptrace denial, adjust kernel.yama.ptrace_scope; the agent does not hold CAP_SYS_PTRACE)",
			peer,
			pid,
			strings.TrimSpace(string(output)),
			err,
		)
	}
	if err := runInNamespace("ip", "link", "set", peer, "name", target); err != nil {
		cleanup()

		return err
	}
	if err := runInNamespace("ip", "link", "set", "dev", target, "address", spec.MAC(index)); err != nil {
		cleanup()

		return err
	}
	if err := runInNamespace("ip", "link", "set", "dev", target, "up"); err != nil {
		cleanup()

		return err
	}

	return nil
}

// dockerSandboxKey accepts only the netns paths docker itself manages. A
// value from container metadata is never passed to nsenter otherwise; callers
// fall back to entering by init PID.
var dockerSandboxKeyPattern = regexp.MustCompile(
	`^(/var/run/docker/netns/|/run/docker/netns/)[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`,
)

func dockerSandboxKey(inspect *dockerInspect) string {
	key := inspect.NetworkSettings.SandboxKey
	if dockerSandboxKeyPattern.MatchString(key) {
		return key
	}

	return ""
}

// dockerPeerName names the temporary host end of a veth pair. The name stays
// TeraLab-owned (tl*) so DeleteLink refuses to remove it from a stale state
// record while still allowing the engine to clean up its own leftovers.
func dockerPeerName(labID, nodeID string, index int) string {
	sum := sha256.Sum256([]byte("veth:" + labID + ":" + nodeID + ":" + strconv.Itoa(index)))

	return "tlp" + hex.EncodeToString(sum[:6])
}

// startDockerConsole runs the bounded console command through docker exec. A
// failure is logged and never fails the node; the container keeps running.
func (m *Manager) startDockerConsole(spec Spec, containerID, runDir string) (*os.File, *exec.Cmd) {
	commandPath := defaultDockerCommand
	if spec.Docker != nil && spec.Docker.ConsoleCommand != "" {
		commandPath = spec.Docker.ConsoleCommand
	}
	command := exec.Command(m.docker.binary, "exec", "-i", "-t", containerID, commandPath)
	command.Dir = runDir
	command.Env = append(os.Environ(), "TERM=vt100")
	master, err := pty.Start(command)
	if err != nil {
		m.logger.Warn("docker console unavailable", "id", spec.ID, "error", err)

		return nil, nil
	}

	return master, command
}

// reapDockerConsole waits for the console client and closes the pty so the
// pump fan-out ends. It never touches the container.
func (m *Manager) reapDockerConsole(node *Node, command *exec.Cmd) {
	_ = command.Wait()
	m.mu.Lock()
	ptyFile := node.PTY
	m.mu.Unlock()
	if ptyFile != nil {
		_ = ptyFile.Close()
	}
}

// stopDockerConsole terminates the optional docker exec client. Callers must
// not hold m.mu: the console fields are swapped under the lock, but process
// signalling and the pty close happen outside it.
func (m *Manager) stopDockerConsole(node *Node) {
	m.mu.Lock()
	command := node.ExecCmd
	node.ExecCmd = nil
	ptyFile := node.PTY
	m.mu.Unlock()
	if command != nil && command.Process != nil {
		pid := command.Process.Pid
		if err := signalEngine(pid, syscall.SIGTERM); err != nil {
			_ = syscall.Kill(pid, syscall.SIGTERM)
		}
		deadline := time.Now().Add(2 * time.Second)
		for time.Now().Before(deadline) {
			if err := syscall.Kill(pid, 0); errors.Is(err, syscall.ESRCH) {
				break
			}
			time.Sleep(20 * time.Millisecond)
		}
		if err := syscall.Kill(pid, 0); err == nil {
			_ = signalEngine(pid, syscall.SIGKILL)
			_ = syscall.Kill(pid, syscall.SIGKILL)
		}
	}
	if ptyFile != nil {
		_ = ptyFile.Close()
	}
}

func (m *Manager) stopDockerContainer(reference string) {
	ctx, cancel := context.WithTimeout(context.Background(), dockerStopTimeout)
	defer cancel()
	_, _ = m.docker.execute(ctx, "stop", reference)
}

// stopDocker stops the container but preserves it so its filesystem survives
// a stop/start cycle. Only the console exec client and veths are removed.
func (m *Manager) stopDocker(id string, node *Node) error {
	m.stopDockerConsole(node)

	m.mu.Lock()
	container := node.ContainerID
	nodeID := node.Spec.ID
	taps := append([]string(nil), node.Taps...)
	m.mu.Unlock()
	if container == "" {
		container = dockerContainerName(nodeID)
	}
	ctx, cancel := context.WithTimeout(context.Background(), dockerStopTimeout)
	defer cancel()
	output, err := m.docker.execute(ctx, "stop", container)
	if err != nil && !isNoSuchContainer(err) {
		return fmt.Errorf(
			"stop docker container %s: %s: %w",
			container,
			strings.TrimSpace(string(output)),
			err,
		)
	}
	m.notifyCaptureInvalidated(nodeID)
	m.cleanupTaps(taps)

	m.mu.Lock()
	current, tracked := m.nodes[id]
	if tracked && current == node {
		node.Taps = nil
		node.State = "stopped"
		node.Ready.Store(false)
		node.ContainerPID = 0
	}
	m.mu.Unlock()
	if tracked && current == node {
		m.saveNodeState(node)
	}
	m.logger.Info("node stopped", "id", id, "engine", "docker", "container", container)

	return nil
}

// wipeDocker removes the preserved container, every veth, the state file and
// the run directory. Callers hold the reconciliation barrier and ownership
// lock; it uses the internal stop path instead of recursively calling Stop.
func (m *Manager) wipeDocker(id string, node *Node) error {
	m.mu.Lock()
	running := node.State == "running"
	m.mu.Unlock()
	if running {
		_ = m.stopDocker(id, node)
	}
	m.stopDockerConsole(node)

	m.mu.Lock()
	container := node.ContainerID
	nodeID := node.Spec.ID
	taps := append([]string(nil), node.Taps...)
	statePath := node.StatePath
	runDir := node.RunDir
	m.mu.Unlock()
	if container == "" {
		container = dockerContainerName(nodeID)
	}
	ctx, cancel := context.WithTimeout(context.Background(), dockerStopTimeout)
	defer cancel()
	output, err := m.docker.execute(ctx, "rm", "-f", container)
	if err != nil && !isNoSuchContainer(err) {
		return fmt.Errorf(
			"remove docker container %s: %s: %w",
			container,
			strings.TrimSpace(string(output)),
			err,
		)
	}
	m.cleanupTaps(taps)

	m.mu.Lock()
	if current, ok := m.nodes[id]; ok && current == node {
		delete(m.nodes, id)
	}
	m.mu.Unlock()

	m.removeStatePath(statePath)
	if !pathWithinRoot(m.runRoot(), filepath.Clean(runDir)) {
		return fmt.Errorf("refusing to remove run directory outside %s", m.runRoot())
	}
	if err := os.RemoveAll(runDir); err != nil {
		return fmt.Errorf("remove run directory: %w", err)
	}
	m.releaseNodeRunRoot(node.Spec)
	m.logger.Info("node wiped", "id", id, "engine", "docker")

	return nil
}

// refreshDockerNode updates a re-registered node from docker so Status does
// not report a container that already exited as running.
func (m *Manager) refreshDockerNode(node *Node) {
	m.mu.Lock()
	nodeID := node.Spec.ID
	snapshotContainer := node.ContainerID
	container := snapshotContainer
	state := node.State
	current, tracked := m.nodes[nodeID]
	m.mu.Unlock()
	if !tracked || current != node {
		return
	}
	if container == "" {
		container = dockerContainerName(nodeID)
	}
	ctx, cancel := context.WithTimeout(context.Background(), dockerInspectTimeout)
	defer cancel()
	inspect, err := m.inspectContainer(ctx, container)
	if err != nil {
		return
	}
	m.mu.Lock()
	// A concurrent stop or wipe must win: do not resurrect a node whose state
	// or container changed while the inspect was in flight.
	current, tracked = m.nodes[nodeID]
	if !tracked || current != node || node.State != state || node.ContainerID != snapshotContainer {
		m.mu.Unlock()
		return
	}
	node.ContainerID = inspect.ID
	node.ContainerPID = inspect.State.Pid
	if inspect.State.Running {
		node.State = "running"
		node.Ready.Store(true)
	} else {
		node.State = "stopped"
		node.Ready.Store(false)
	}
	m.mu.Unlock()
	if !inspect.State.Running {
		m.stopDockerConsole(node)
	}
}

type dockerReconcile struct {
	// handled lists state files whose container was registered or removed; the
	// generic sweep must not touch them again.
	handled      map[string]bool
	registered   map[string]string
	removed      []string
	removedDirs  []string
	removedLinks []string
	// listed is true only when docker ps completed. Without it the reconcile
	// cannot tell a missing container from a stopped daemon, so docker state
	// files must be left alone.
	listed bool
	err    error
}

// reconcileDockerContainers reconciles labelled containers against the node
// state files. Unlabelled containers are invisible to the ps filter and are
// never touched.
func (m *Manager) reconcileDockerContainers(
	keepLabIDs []string,
	records []stateFileRecord,
) dockerReconcile {
	result := dockerReconcile{handled: map[string]bool{}, registered: map[string]string{}}
	if m.docker == nil || m.docker.binary == "" {
		return result
	}
	if !dockerBinaryAvailable(m.docker.binary) {
		return result
	}

	ctx, cancel := context.WithTimeout(context.Background(), dockerStopTimeout)
	defer cancel()
	output, err := m.docker.execute(
		ctx,
		"ps", "-a",
		"--filter", "label="+dockerNodeLabel,
		"--format", dockerPSFormat,
	)
	if err != nil {
		// The daemon may simply be stopped. Keep every state file untouched so
		// a later reconcile can still find the containers.
		m.logger.Warn("docker reconcile skipped: cannot list containers", "error", err)

		return result
	}
	result.listed = true

	states := map[string]stateFileRecord{}
	for _, record := range records {
		if record.state.Engine != "docker" {
			continue
		}
		states[record.state.ID] = record
	}
	keepLabs := map[string]bool{}
	for _, labID := range keepLabIDs {
		if labID != "" {
			keepLabs[labID] = true
		}
	}
	liveLabs := map[string]bool{}
	m.mu.Lock()
	for _, node := range m.nodes {
		if node.State == "running" && node.Spec.LabID != "" {
			liveLabs[node.Spec.LabID] = true
		}
	}
	m.mu.Unlock()

	note := func(err error) {
		if err != nil && result.err == nil {
			result.err = err
		}
	}
	for _, line := range strings.Split(strings.TrimSpace(string(output)), "\n") {
		if strings.TrimSpace(line) == "" {
			continue
		}
		fields := strings.SplitN(line, "|", 4)
		if len(fields) < 4 {
			continue
		}
		containerID := strings.TrimSpace(fields[0])
		nodeID := strings.TrimSpace(fields[2])
		labLabel := strings.TrimSpace(fields[3])
		if nodeID == "" {
			continue
		}
		if m.nodeRunning(nodeID) {
			continue
		}

		record, hasState := states[nodeID]
		if !hasState {
			if err := m.removeDockerContainer(containerID); err != nil {
				note(err)
				continue
			}
			result.removed = append(result.removed, containerID)
			continue
		}

		labID := record.state.LabID
		if labID == "" {
			labID = labLabel
		}
		if keepLabIDs != nil && labID != "" && !keepLabs[labID] && !liveLabs[labID] {
			if err := m.removeDockerContainer(containerID); err != nil {
				note(err)
				continue
			}
			links, dirs, cleanupErr := m.removeDockerNodeState(record)
			note(cleanupErr)
			result.removed = append(result.removed, containerID)
			result.removedLinks = append(result.removedLinks, links...)
			result.removedDirs = append(result.removedDirs, dirs...)
			result.handled[record.path] = true
			continue
		}

		if err := m.registerDockerRecord(record); err != nil {
			note(err)
			if !isNoSuchContainer(err) {
				// A daemon or inspect failure must not make the state file (and
				// therefore the preserved container) look like an orphan.
				result.handled[record.path] = true
			}
			continue
		}
		result.handled[record.path] = true
		result.registered[record.state.ID] = labID
	}

	return result
}

func (m *Manager) nodeRunning(id string) bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	node, ok := m.nodes[id]

	return ok && node.State == "running"
}

func (m *Manager) removeDockerContainer(reference string) error {
	ctx, cancel := context.WithTimeout(context.Background(), dockerStopTimeout)
	defer cancel()
	output, err := m.docker.execute(ctx, "rm", "-f", reference)
	if err != nil && !isNoSuchContainer(err) {
		return fmt.Errorf(
			"remove docker container %s: %s: %w",
			reference,
			strings.TrimSpace(string(output)),
			err,
		)
	}

	return nil
}

func (m *Manager) removeDockerNodeState(record stateFileRecord) ([]string, []string, error) {
	var firstErr error
	links := make([]string, 0, len(record.state.Taps))
	for _, tap := range record.state.Taps {
		if err := m.net.DeleteLink(tap); err != nil {
			if firstErr == nil {
				firstErr = err
			}
			continue
		}
		links = append(links, tap)
	}

	m.removeStatePath(record.path)
	dir := filepath.Clean(record.state.RunDir)
	if !pathWithinRoot(m.runRoot(), dir) {
		return links, nil, firstErr
	}
	if err := os.RemoveAll(dir); err != nil {
		if firstErr == nil {
			firstErr = err
		}

		return links, nil, firstErr
	}
	if parent := filepath.Dir(dir); parent != m.runRoot() && parent != m.stateRoot() {
		_ = os.Remove(parent)
	}

	return links, []string{dir}, firstErr
}

// registerDockerRecord rebuilds a node from its state file and the live
// container. It starts a fresh console exec for a running container because
// the old client died with the previous agent process.
func (m *Manager) registerDockerRecord(record stateFileRecord) error {
	ctx, cancel := context.WithTimeout(context.Background(), dockerInspectTimeout)
	defer cancel()
	reference := record.state.ContainerID
	if reference == "" {
		reference = dockerContainerName(record.state.ID)
	}
	inspect, err := m.inspectContainer(ctx, reference)
	if err != nil {
		return fmt.Errorf("inspect docker container for node %s: %w", record.state.ID, err)
	}

	spec := Spec{}
	if record.state.Spec != nil {
		spec = *record.state.Spec
	}
	if spec.ID == "" {
		spec.ID = record.state.ID
	}
	if spec.LabID == "" {
		spec.LabID = record.state.LabID
	}
	spec.Engine = "docker"
	spec.Console = "telnet"
	if spec.Image == "" {
		spec.Image = record.state.Image
	}
	if spec.Image == "" {
		spec.Image = inspect.Config.Image
	}
	if spec.Docker == nil {
		spec.Docker = record.state.Docker
	}
	spec.Normalize()
	if err := spec.Validate(m.cfg.ImageRoots()); err != nil {
		return fmt.Errorf("re-register docker node %s: %w", record.state.ID, err)
	}

	started := time.Now()
	if record.state.Started != "" {
		if parsed, parseErr := time.Parse(time.RFC3339, record.state.Started); parseErr == nil {
			started = parsed
		}
	}
	node := &Node{
		Spec:         spec,
		RunDir:       record.state.RunDir,
		Taps:         append([]string(nil), record.state.Taps...),
		ContainerID:  inspect.ID,
		ContainerPID: inspect.State.Pid,
		State:        "stopped",
		Started:      started,
		Done:         make(chan struct{}),
		consoleDone:  make(chan struct{}),
		subscribers:  map[chan []byte]struct{}{},
	}
	if node.ContainerID == "" {
		node.ContainerID = record.state.ContainerID
	}
	if node.ContainerID == "" {
		node.ContainerID = dockerContainerName(spec.ID)
	}
	if inspect.State.Running {
		node.State = "running"
		node.Ready.Store(true)
		if master, command := m.startDockerConsole(spec, node.ContainerID, node.RunDir); master != nil {
			node.PTY = master
			node.consoleStream = &activityStream{
				stream: master,
				touch:  func() { m.touchActivity(spec.ID) },
			}
			node.ExecCmd = command
			go m.pumpPTY(node)
			go m.reapDockerConsole(node, command)
		}
	}
	_, err = m.register(node)

	return err
}
