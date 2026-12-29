// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"crypto/sha256"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"os/exec"
	"time"

	"github.com/creack/pty"
	"golang.org/x/sys/unix"
)

// udpTapRelay bridges an engine UDP socket pair to an Ethernet tap.
//
// VPCS exchanges raw Ethernet frames over UDP in its default mode; the relay
// gives it a real lab-bridge interface while keeping all traffic on loopback.
type udpTapRelay struct {
	udp    *net.UDPConn
	tap    *os.File
	target *net.UDPAddr
}

func (r *udpTapRelay) Close() error {
	_ = r.udp.Close()
	if r.tap != nil {
		return r.tap.Close()
	}

	return nil
}

func startUDPTapRelay(tap string, listenPort, targetPort int) (*udpTapRelay, error) {
	udp, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1), Port: listenPort})
	if err != nil {
		return nil, fmt.Errorf("bind vpcs relay: %w", err)
	}
	tapFile, err := openTapFile(tap)
	if err != nil {
		_ = udp.Close()
		return nil, err
	}

	relay := &udpTapRelay{
		udp:    udp,
		tap:    tapFile,
		target: &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1), Port: targetPort},
	}

	go func() {
		buffer := make([]byte, 65536)
		for {
			read, readErr := tapFile.Read(buffer)
			if readErr != nil {
				return
			}
			if _, writeErr := udp.WriteToUDP(buffer[:read], relay.target); writeErr != nil {
				return
			}
		}
	}()

	go func() {
		buffer := make([]byte, 65536)
		for {
			read, _, readErr := udp.ReadFromUDP(buffer)
			if readErr != nil {
				return
			}
			if _, writeErr := tapFile.Write(buffer[:read]); writeErr != nil {
				return
			}
		}
	}()

	return relay, nil
}

func openTap(name string) (*os.File, error) {
	fd, err := unix.Open("/dev/net/tun", unix.O_RDWR|unix.O_CLOEXEC, 0)
	if err != nil {
		return nil, fmt.Errorf("open tun device: %w", err)
	}
	ifreq, err := unix.NewIfreq(name)
	if err != nil {
		_ = unix.Close(fd)
		return nil, fmt.Errorf("tap name: %w", err)
	}
	ifreq.SetUint16(unix.IFF_TAP | unix.IFF_NO_PI)
	if err := unix.IoctlIfreq(fd, unix.TUNSETIFF, ifreq); err != nil {
		_ = unix.Close(fd)
		return nil, fmt.Errorf("attach to tap %s: %w", name, err)
	}

	return os.NewFile(uintptr(fd), name), nil
}

// openTapFile is replaceable in tests so tap relays can be exercised without
// /dev/net/tun or root.
var openTapFile = openTap

func freeUDPPortPair() (int, int, error) {
	first, err := freeUDPPort()
	if err != nil {
		return 0, 0, err
	}
	for attempt := 0; attempt < 20; attempt++ {
		second, err := freeUDPPort()
		if err != nil {
			return 0, 0, err
		}
		if second != first {
			return first, second, nil
		}
	}

	return 0, 0, errors.New("cannot reserve two vpcs udp ports")
}

func freeUDPPort() (int, error) {
	connection, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		return 0, err
	}
	port := connection.LocalAddr().(*net.UDPAddr).Port
	_ = connection.Close()

	return port, nil
}

func vpcsMACOffset(spec Spec) int {
	sum := sha256.Sum256([]byte("vpcs:" + spec.LabID + ":" + spec.ID))

	return int(sum[0])
}

func (m *Manager) startVPCS(spec Spec, runDir string) (NodeInfo, error) {
	return m.startVPCSAttempt(spec, runDir, nil)
}

func (m *Manager) startVPCSAttempt(spec Spec, runDir string, attempt *startAttempt) (NodeInfo, error) {
	if _, err := os.Stat(m.cfg.VPCSBinary); err != nil {
		return NodeInfo{}, fmt.Errorf("%w: vpcs binary not found at %s", ErrEngineUnavailable, m.cfg.VPCSBinary)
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

	macOffset, vpcsReservation, err := m.reserveVPCSMACOffset(spec)
	if err != nil {
		return NodeInfo{}, err
	}
	registered := false
	defer func() {
		if !registered {
			m.releaseVPCSMACReservation(vpcsReservation)
		}
	}()

	tap := spec.TapName(0)
	bridge := spec.Networks[0]
	if err := m.createLabTap(spec, identity, tap, bridge); err != nil {
		return NodeInfo{}, err
	}

	listenPort, sendPort, err := freeUDPPortPair()
	if err != nil {
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, err
	}
	relay, err := startUDPTapRelay(tap, sendPort, listenPort)
	if err != nil {
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, err
	}

	ptmx, tty, err := pty.Open()
	if err != nil {
		_ = relay.Close()
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, fmt.Errorf("open vpcs pty: %w", err)
	}
	logFile, err := handle.openLog("engine.log", 0o640, identity, attempt)
	if err != nil {
		_ = ptmx.Close()
		_ = tty.Close()
		_ = relay.Close()
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, fmt.Errorf("open vpcs log: %w", err)
	}

	command := exec.Command(
		m.cfg.VPCSBinary,
		"-i", "1",
		"-s", fmt.Sprint(listenPort),
		"-c", fmt.Sprint(sendPort),
		"-t", "127.0.0.1",
		"-m", fmt.Sprint(macOffset),
	)
	command.Dir = runDir
	command.Env = engineEnvironment([]string{
		"PATH=/usr/local/bin:/usr/bin:/bin",
		"HOME=" + m.engineHome(spec, runDir),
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
		_ = relay.Close()
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, err
	}

	if err := engineSpawn(command); err != nil {
		_ = logFile.Close()
		_ = ptmx.Close()
		_ = tty.Close()
		_ = relay.Close()
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, fmt.Errorf("start vpcs: %w", err)
	}
	_ = tty.Close()
	_ = logFile.Close()

	if err := waitForUDPOwned(listenPort, command.Process.Pid, 5*time.Second); err != nil {
		_ = command.Process.Kill()
		_ = command.Wait()
		_ = ptmx.Close()
		_ = relay.Close()
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, fmt.Errorf("vpcs udp console did not start: %w", err)
	}

	cgroupPath, err := m.applyCgroup(command.Process.Pid, spec)
	if err != nil {
		_ = command.Process.Kill()
		_ = command.Wait()
		_ = ptmx.Close()
		_ = relay.Close()
		m.cleanupTaps([]string{tap})
		return NodeInfo{}, err
	}

	node := &Node{
		Spec:            spec,
		Cmd:             command,
		PTY:             ptmx,
		Relays:          []io.Closer{relay},
		RunDir:          runDir,
		Taps:            []string{tap},
		CgroupPath:      cgroupPath,
		LabUID:          identity.UID,
		LabGID:          identity.GID,
		State:           "running",
		Started:         time.Now(),
		vpcsReservation: vpcsReservation,
		Done:            make(chan struct{}),
		consoleDone:     make(chan struct{}),
		subscribers:     map[chan []byte]struct{}{},
	}
	go m.pumpPTY(node)

	info, err := m.register(node)
	if err != nil {
		return info, err
	}
	registered = true
	// VPCS is ready once its prompt answers on the console.
	m.startConsoleProbe(node, nil)

	return info, nil
}
