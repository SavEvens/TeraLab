// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"crypto/sha256"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/creack/pty"
)

// BuildIOLArgs renders argv for an IOL instance.
//
// IOL is a user-supplied binary; TeraLab never redistributes it. The -l flag
// enables layer-1 keepalives, which the agent answers on a separate channel
// so interface state follows the topology.
func BuildIOLArgs(spec Spec, appID int, l1Keepalive bool) ([]string, error) {
	if appID < 1 || appID > 1023 {
		return nil, errors.New("iol application id must be between 1 and 1023")
	}

	adapters := 0
	if spec.Ethernet > 0 {
		adapters = (spec.Ethernet + 3) / 4
	}
	args := []string{
		"-e", strconv.Itoa(adapters),
		"-s", "0",
		"-m", strconv.Itoa(spec.RAM),
		"-n", strconv.Itoa(spec.NVRAM),
	}
	if l1Keepalive {
		args = append(args, "-l")
	}

	return append(args, strconv.Itoa(appID)), nil
}

// buildNETMAP renders IOL interface netmap lines: local UDP port, peer host,
// peer UDP port. IOL listens on the local port and sends to the peer.
func buildNETMAP(pairs [][2]int) string {
	var builder strings.Builder
	for _, pair := range pairs {
		fmt.Fprintf(&builder, "%d:127.0.0.1:%d\n", pair[0], pair[1])
	}

	return builder.String()
}

// iolAppID derives a stable instance identifier for a node.
func iolAppID(spec Spec) int {
	sum := sha256.Sum256([]byte("iol:" + spec.LabID + ":" + spec.ID))

	return (int(sum[0])<<8|int(sum[1]))%1023 + 1
}

func (m *Manager) startIOL(spec Spec, runDir string) (NodeInfo, error) {
	return m.startIOLAttempt(spec, runDir, nil)
}

func (m *Manager) startIOLAttempt(spec Spec, runDir string, attempt *startAttempt) (NodeInfo, error) {
	if err := ensureExecutable(spec.Image); err != nil {
		return NodeInfo{}, fmt.Errorf("%w: iol image is not executable: %v", ErrEngineUnavailable, err)
	}
	iourc := spec.Iourc
	if iourc == "" {
		iourc = m.cfg.IOLIourc
	}
	licence, err := readIOLIourc(iourc)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return NodeInfo{}, fmt.Errorf(
				"%w: iourc not found at %s; install the user-supplied licence file",
				ErrEngineUnavailable,
				iourc,
			)
		}
		return NodeInfo{}, fmt.Errorf("%w: cannot read iourc: %v", ErrEngineUnavailable, err)
	}
	identity, err := m.labIdentityFor(spec)
	if err != nil {
		return NodeInfo{}, err
	}
	handle, err := m.openRunDirHandle(spec, runDir)
	if err != nil {
		return NodeInfo{}, err
	}
	defer handle.close()
	runDir = handle.path

	appID, peerID, iolReservation, err := m.reserveIOLIDs(spec, identity)
	if err != nil {
		return NodeInfo{}, err
	}
	registered := false
	defer func() {
		if !registered {
			m.releaseIOLReservation(iolReservation)
		}
	}()
	l1Keepalive := m.iolImageSupportsL1(identity, spec.Image)
	if !l1Keepalive {
		m.logger.Info("iol image does not advertise layer-1 keepalives; interface state will not follow the topology",
			"image", spec.Image, "node", spec.ID)
	}
	args, err := BuildIOLArgs(spec, appID, l1Keepalive)
	if err != nil {
		return NodeInfo{}, err
	}

	taps := make([]string, 0, spec.Ethernet)
	linked := make([]bool, spec.Ethernet)
	netmapLines := make([]string, 0, spec.Ethernet)
	for index := 0; index < spec.Ethernet; index++ {
		tap := spec.TapName(index)
		if err := m.createLabTap(spec, identity, tap, spec.Networks[index]); err != nil {
			m.cleanupTaps(taps)
			return NodeInfo{}, err
		}
		taps = append(taps, tap)
		linked[index] = strings.TrimSpace(spec.Networks[index]) != ""
		netmapLines = append(netmapLines, iolNetmapLine(appID, peerID, index))
	}

	relay, err := startIOLNetio(appID, peerID, identity, taps)
	if err != nil {
		m.cleanupTaps(taps)
		return NodeInfo{}, err
	}
	relays := []io.Closer{relay}
	var l1 *iolL1Responder
	if l1Keepalive {
		l1, err = startIOLL1(appID, peerID, identity, linked)
		if err != nil {
			_ = relay.Close()
			m.cleanupTaps(taps)
			return NodeInfo{}, err
		}
		relays = append(relays, l1)
	}
	cleanup := func() {
		for _, closer := range relays {
			_ = closer.Close()
		}
		m.cleanupTaps(taps)
	}

	if err := m.prepareIOLFilesContent(identity, handle, licence, strings.Join(netmapLines, "\n")+"\n", attempt); err != nil {
		cleanup()
		return NodeInfo{}, err
	}

	if spec.Config != "" {
		startupConfig := spec.Config
		// The L2 build keeps VLAN definitions in vlan.dat unless the
		// configuration itself makes VTP transparent. Only the inserted
		// line changes; the rest of the user's file stays byte-identical.
		if isIOLSwitchImage(spec.Image) {
			if fixed, changed := EnsureVlanDatabaseMode(startupConfig); changed {
				m.logger.Info("iol: enable vtp transparent for L2 startup config", "node", spec.ID)
				startupConfig = fixed
			}
		}
		if err := handle.writeFile("startup-config", []byte(startupConfig), 0o640, identity, attempt); err != nil {
			cleanup()
			return NodeInfo{}, fmt.Errorf("write iol startup configuration: %w", err)
		}
		args = append(args, "-c", "startup-config")
	}

	ptmx, tty, err := pty.Open()
	if err != nil {
		cleanup()
		return NodeInfo{}, fmt.Errorf("open iol pty: %w", err)
	}
	logFile, err := handle.openLog("engine.log", 0o640, identity, attempt)
	if err != nil {
		_ = ptmx.Close()
		_ = tty.Close()
		cleanup()
		return NodeInfo{}, fmt.Errorf("open iol log: %w", err)
	}

	command := exec.Command(spec.Image, args...)
	command.Dir = runDir
	command.Env = engineEnvironment([]string{
		"PATH=/usr/local/bin:/usr/bin:/bin",
		"HOME=" + m.engineHome(spec, runDir),
		"IOURC=" + filepath.Join(runDir, "iourc"),
		"LD_LIBRARY_PATH=" + filepath.Dir(spec.Image),
		"TERM=vt100",
	}, m.privateTmpDir(spec))
	command.Stdin = tty
	command.Stdout = tty
	command.Stderr = logFile
	identity.apply(command)
	if err := m.ownLabRunTree(spec, identity); err != nil {
		_ = logFile.Close()
		_ = ptmx.Close()
		_ = tty.Close()
		cleanup()
		return NodeInfo{}, err
	}

	if err := engineSpawn(command); err != nil {
		_ = logFile.Close()
		_ = ptmx.Close()
		_ = tty.Close()
		cleanup()
		return NodeInfo{}, fmt.Errorf("start iol: %w", err)
	}
	_ = tty.Close()
	_ = logFile.Close()

	cgroupPath, err := m.applyCgroup(command.Process.Pid, spec)
	if err != nil {
		_ = command.Process.Kill()
		_ = command.Wait()
		_ = ptmx.Close()
		cleanup()
		return NodeInfo{}, err
	}

	node := &Node{
		Spec:           spec,
		Cmd:            command,
		PTY:            ptmx,
		Relays:         relays,
		RunDir:         runDir,
		Taps:           taps,
		CgroupPath:     cgroupPath,
		LabUID:         identity.UID,
		LabGID:         identity.GID,
		State:          "running",
		Started:        time.Now(),
		iolReservation: iolReservation,
		Done:           make(chan struct{}),
		consoleDone:    make(chan struct{}),
		subscribers:    map[chan []byte]struct{}{},
	}
	go m.pumpPTY(node)

	info, err := m.register(node)
	if err != nil {
		return info, err
	}
	registered = true
	// The probe only runs once the node is registered: it attaches through
	// the same console session as a client. It never fails the start.
	m.startIOLPostBoot(node)

	return info, nil
}

// readIOLIourc opens the configured licence once, verifies the checked inode
// is regular, and reads that same descriptor. The startup path never reopens
// the configured path after checking it.
func readIOLIourc(iourc string) ([]byte, error) {
	if iourc == "" {
		return nil, &os.PathError{Op: "open", Path: iourc, Err: syscall.ENOENT}
	}
	absolute, err := filepath.Abs(iourc)
	if err != nil {
		return nil, err
	}
	if !strings.HasPrefix(absolute, string(os.PathSeparator)) {
		return nil, errors.New("iourc path is not absolute")
	}
	file, err := os.OpenFile(absolute, os.O_RDONLY|syscall.O_CLOEXEC|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer func() { _ = file.Close() }()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() {
		return nil, errors.New("iourc is not a regular file")
	}

	return io.ReadAll(file)
}

// prepareIOLFiles places the licence and interface map where IOL expects them.
func (m *Manager) prepareIOLFiles(identity labIdentity, runDir, iourc, netmap string) error {
	handle, err := openRunDirHandle(m.runRoot(), runDir)
	if err != nil {
		return err
	}
	defer handle.close()
	licence, err := readIOLIourc(iourc)
	if err != nil {
		return fmt.Errorf("%w: cannot read iourc: %v", ErrEngineUnavailable, err)
	}

	return m.prepareIOLFilesContent(identity, handle, licence, netmap, nil)
}

func (m *Manager) prepareIOLFilesContent(
	identity labIdentity,
	handle *runDirHandle,
	licence []byte,
	netmap string,
	attempt *startAttempt,
) error {
	if err := handle.writeFile("iourc", licence, 0o640, identity, attempt); err != nil {
		return fmt.Errorf("write iol licence: %w", err)
	}
	if err := handle.writeFile("NETMAP", []byte(netmap), 0o640, identity, attempt); err != nil {
		return fmt.Errorf("write iol netmap: %w", err)
	}

	return nil
}

// ensureExecutable repairs uploaded engine binaries stored without an exec bit.
func ensureExecutable(path string) error {
	info, err := os.Stat(path)
	if err != nil {
		return err
	}
	if info.Mode()&0o111 != 0 {
		return nil
	}

	return os.Chmod(path, info.Mode().Perm()|0o111)
}
