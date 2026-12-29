// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"syscall"
	"time"
)

var (
	procNetTCPPath    = "/proc/net/tcp"
	procNetTCP6Path   = "/proc/net/tcp6"
	procNetUDPPath    = "/proc/net/udp"
	procNetUDP6Path   = "/proc/net/udp6"
	procRootPath      = "/proc"
	processFDInodeSet = processFDInodes
)

type socketInodeEntry struct {
	inode string
	uid   uint32
}

func allowedSocketAddress(address string, ipv6 bool) bool {
	if ipv6 {
		// ::1 (01000000 in the last little-endian 32-bit word) and :: wildcard.
		return address == "00000000000000000000000000000000" ||
			address == "00000000000000000000000001000000"
	}
	// 127.0.0.1 and 0.0.0.0 in /proc/net/tcp's little-endian hex form.
	return address == "0100007F" || address == "00000000"
}

func parseProcNetTable(data string, port int, tcp bool, ipv6 bool) []socketInodeEntry {
	entries := make([]socketInodeEntry, 0, 1)
	lines := strings.Split(strings.TrimSpace(data), "\n")
	for _, line := range lines[1:] {
		fields := strings.Fields(line)
		if len(fields) < 10 {
			continue
		}
		if tcp && fields[3] != "0A" {
			continue
		}
		local := fields[1]
		colon := strings.LastIndexByte(local, ':')
		if colon < 0 || !allowedSocketAddress(local[:colon], ipv6) {
			continue
		}
		value, parseErr := strconv.ParseInt(local[colon+1:], 16, 32)
		if parseErr != nil || int(value) != port {
			continue
		}
		uidValue, uidErr := strconv.ParseUint(fields[7], 10, 32)
		if uidErr != nil {
			continue
		}
		entries = append(entries, socketInodeEntry{inode: fields[9], uid: uint32(uidValue)})
	}

	return entries
}

func readSocketTable(path string, port int, tcp bool, ipv6 bool, optional bool) ([]socketInodeEntry, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		if optional && errors.Is(err, os.ErrNotExist) {
			return nil, nil
		}
		return nil, fmt.Errorf("read %s: %w", path, err)
	}

	return parseProcNetTable(string(data), port, tcp, ipv6), nil
}

func tcpListenerEntriesForPort(port int) ([]socketInodeEntry, error) {
	if port <= 0 || port > 65535 {
		return nil, errors.New("invalid tcp port")
	}
	ipv4, err := readSocketTable(procNetTCPPath, port, true, false, false)
	if err != nil {
		return nil, err
	}
	ipv6, err := readSocketTable(procNetTCP6Path, port, true, true, true)
	if err != nil {
		return nil, err
	}

	return append(ipv4, ipv6...), nil
}

func udpBoundEntriesForPort(port int) ([]socketInodeEntry, error) {
	if port <= 0 || port > 65535 {
		return nil, errors.New("invalid udp port")
	}
	ipv4, err := readSocketTable(procNetUDPPath, port, false, false, false)
	if err != nil {
		return nil, err
	}
	ipv6, err := readSocketTable(procNetUDP6Path, port, false, true, true)
	if err != nil {
		return nil, err
	}

	return append(ipv4, ipv6...), nil
}

func processFDInodes(pid int) (map[string]bool, error) {
	if pid <= 0 {
		return nil, errors.New("invalid pid")
	}
	dir := filepath.Join(procRootPath, strconv.Itoa(pid), "fd")
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	inodes := make(map[string]bool, len(entries))
	for _, entry := range entries {
		link, linkErr := os.Readlink(filepath.Join(dir, entry.Name()))
		if linkErr != nil {
			if errors.Is(linkErr, os.ErrPermission) {
				return nil, linkErr
			}
			continue
		}
		if strings.HasPrefix(link, "socket:[") && strings.HasSuffix(link, "]") {
			inodes[link[len("socket:["):len(link)-1]] = true
		}
	}

	return inodes, nil
}

func processOwnsSocketInode(pid int, inode string) bool {
	if pid <= 0 || inode == "" {
		return false
	}
	inodes, err := processFDInodeSet(pid)
	if err != nil {
		return false
	}

	return inodes[inode]
}

func processEngineCredential(pid int) (uid uint32, gid uint32, ok bool) {
	if pid <= 0 {
		return 0, 0, false
	}
	data, err := os.ReadFile(filepath.Join(procRootPath, strconv.Itoa(pid), "status"))
	if err != nil {
		return 0, 0, false
	}
	var uidOK, gidOK bool
	for _, line := range strings.Split(string(data), "\n") {
		if strings.HasPrefix(line, "Uid:") {
			fields := strings.Fields(line)
			if len(fields) < 4 {
				return 0, 0, false
			}
			values := make([]uint64, 0, 3)
			for index := 1; index <= 3; index++ {
				value, parseErr := strconv.ParseUint(fields[index], 10, 32)
				if parseErr != nil {
					return 0, 0, false
				}
				values = append(values, value)
			}
			if values[0] != values[1] || values[0] != values[2] {
				return 0, 0, false
			}
			uid = uint32(values[0])
			uidOK = true
		} else if strings.HasPrefix(line, "Gid:") {
			fields := strings.Fields(line)
			if len(fields) < 4 {
				return 0, 0, false
			}
			values := make([]uint64, 0, 3)
			for index := 1; index <= 3; index++ {
				value, parseErr := strconv.ParseUint(fields[index], 10, 32)
				if parseErr != nil {
					return 0, 0, false
				}
				values = append(values, value)
			}
			if values[0] != values[1] || values[0] != values[2] {
				return 0, 0, false
			}
			gid = uint32(values[0])
			gidOK = true
		}
	}

	return uid, gid, uidOK && gidOK
}

func currentFSIDs() (uid int, gid int, ok bool) {
	data, err := os.ReadFile(filepath.Join(procRootPath, "self", "status"))
	if err != nil {
		return 0, 0, false
	}
	for _, line := range strings.Split(string(data), "\n") {
		switch {
		case strings.HasPrefix(line, "Uid:"):
			fields := strings.Fields(line)
			if len(fields) >= 5 {
				value, parseErr := strconv.Atoi(fields[4])
				if parseErr == nil {
					uid = value
					ok = true
				}
			}
		case strings.HasPrefix(line, "Gid:"):
			fields := strings.Fields(line)
			if len(fields) >= 5 {
				value, parseErr := strconv.Atoi(fields[4])
				if parseErr == nil && ok {
					gid = value
					return uid, gid, true
				}
			}
		}
	}

	return 0, 0, false
}

func setFSIDRaw(number uintptr, value int) (int, error) {
	previous, _, errno := syscall.RawSyscall(number, uintptr(value), 0, 0)
	if errno != 0 {
		return 0, errno
	}
	// Verify the change took effect: setfsuid/setfsgid silently retain the
	// old value when the caller lacks the matching capability.
	check, _, errno := syscall.RawSyscall(number, uintptr(value), 0, 0)
	if errno != 0 {
		return int(previous), errno
	}
	if int(check) != value {
		return int(previous), os.ErrPermission
	}

	return int(previous), nil
}

// withEngineFSIDs temporarily assumes the child's filesystem uid/gid on a
// locked OS thread. This uses the agent's existing CAP_SETUID/CAP_SETGID to
// satisfy the kernel's PTRACE_MODE_READ_FSCREDS check while inspecting exactly
// that child's /proc/<pid>/fd; it never uses a UID-only socket-owner guess.
func withEngineFSIDs(uid, gid uint32, fn func() (map[string]bool, error)) (map[string]bool, error) {
	oldUID, oldGID, ok := currentFSIDs()
	if !ok {
		return nil, errors.New("cannot read current filesystem credentials")
	}
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()
	changedUID := oldUID != int(uid)
	changedGID := oldGID != int(gid)
	if changedUID {
		if _, err := setFSIDRaw(syscall.SYS_SETFSUID, int(uid)); err != nil {
			return nil, fmt.Errorf("temporarily assume engine filesystem uid %d: %w", uid, err)
		}
	}
	if changedGID {
		if _, err := setFSIDRaw(syscall.SYS_SETFSGID, int(gid)); err != nil {
			if changedUID {
				_, _ = setFSIDRaw(syscall.SYS_SETFSUID, oldUID)
			}
			return nil, fmt.Errorf("temporarily assume engine filesystem gid %d: %w", gid, err)
		}
	}
	inodes, resultErr := fn()
	restoreErr := error(nil)
	if changedGID {
		if _, err := setFSIDRaw(syscall.SYS_SETFSGID, oldGID); err != nil {
			restoreErr = fmt.Errorf("restore filesystem gid: %w", err)
		}
	}
	if changedUID {
		if _, err := setFSIDRaw(syscall.SYS_SETFSUID, oldUID); err != nil && restoreErr == nil {
			restoreErr = fmt.Errorf("restore filesystem uid: %w", err)
		}
	}
	if restoreErr != nil {
		return nil, restoreErr
	}
	if resultErr != nil {
		return nil, resultErr
	}

	return inodes, nil
}

func processFDInodesAsEngine(pid int) (map[string]bool, error) {
	uid, gid, ok := processEngineCredential(pid)
	if !ok {
		return nil, fmt.Errorf("cannot determine uniform uid/gid of engine process %d", pid)
	}

	return withEngineFSIDs(uid, gid, func() (map[string]bool, error) {
		return processFDInodeSet(pid)
	})
}

func socketEntriesOwnership(pid int, entries []socketInodeEntry) (owned bool, foreign bool, err error) {
	if len(entries) == 0 {
		return false, false, nil
	}
	inodes, fdErr := processFDInodeSet(pid)
	if fdErr != nil && (errors.Is(fdErr, os.ErrPermission) || errors.Is(fdErr, syscall.EACCES) || errors.Is(fdErr, syscall.EPERM)) {
		// The production agent sandbox bounds CAP_SYS_PTRACE away. Retry the
		// same child-specific /proc/<pid>/fd inspection with the child's
		// filesystem uid/gid on a locked thread instead of guessing from the
		// socket owner UID (which siblings share).
		inodes, fdErr = processFDInodesAsEngine(pid)
	}
	if fdErr != nil {
		return false, false, fdErr
	}
	for _, entry := range entries {
		if inodes[entry.inode] {
			return true, false, nil
		}
	}

	return false, true, nil
}

// probeTCPListenerOwnership reports whether the intended process owns a
// listening TCP socket on the loopback/wildcard port in either address family.
func probeTCPListenerOwnership(pid, port int) (owned bool, foreign bool, err error) {
	entries, err := tcpListenerEntriesForPort(port)
	if err != nil {
		return false, false, err
	}

	return socketEntriesOwnership(pid, entries)
}

func probeUDPListenerOwnership(pid, port int) (owned bool, foreign bool, err error) {
	entries, err := udpBoundEntriesForPort(port)
	if err != nil {
		return false, false, err
	}

	return socketEntriesOwnership(pid, entries)
}

func processAlive(pid int) bool {
	if pid <= 0 {
		return true
	}
	killErr := syscall.Kill(pid, 0)

	return !errors.Is(killErr, syscall.ESRCH)
}

// waitForTCPOwned waits until pid owns the loopback TCP listener on port. It
// fails immediately when a mismatched listener is already bound there so it is
// never accepted as the intended console.
func waitForTCPOwned(port, pid int, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	var lastErr error
	for {
		owned, foreign, err := probeTCPListenerOwnership(pid, port)
		if err != nil {
			if errors.Is(err, os.ErrPermission) || errors.Is(err, syscall.EACCES) || errors.Is(err, syscall.EPERM) {
				return fmt.Errorf("cannot verify console listener ownership on port %d: %w", port, err)
			}
			lastErr = err
		} else {
			if owned {
				return nil
			}
			if foreign {
				return fmt.Errorf("console port %d is owned by another process", port)
			}
		}
		if !processAlive(pid) {
			return fmt.Errorf("engine process exited before listening on console port %d", port)
		}
		if time.Now().After(deadline) {
			if lastErr != nil {
				return fmt.Errorf("console port %d did not become ready: %w", port, lastErr)
			}
			return fmt.Errorf("console port %d was not opened by the engine process", port)
		}
		time.Sleep(50 * time.Millisecond)
	}
}

func waitForUDPOwned(port, pid int, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	var lastErr error
	for {
		owned, foreign, err := probeUDPListenerOwnership(pid, port)
		if err != nil {
			if errors.Is(err, os.ErrPermission) || errors.Is(err, syscall.EACCES) || errors.Is(err, syscall.EPERM) {
				return fmt.Errorf("cannot verify VPCS UDP listener ownership on port %d: %w", port, err)
			}
			lastErr = err
		} else {
			if owned {
				return nil
			}
			if foreign {
				return fmt.Errorf("vpcs udp port %d is owned by another process", port)
			}
		}
		if !processAlive(pid) {
			return fmt.Errorf("engine process exited before binding udp port %d", port)
		}
		if time.Now().After(deadline) {
			if lastErr != nil {
				return fmt.Errorf("vpcs udp port %d did not become ready: %w", port, lastErr)
			}
			return fmt.Errorf("vpcs udp port %d was not bound by the engine process", port)
		}
		time.Sleep(50 * time.Millisecond)
	}
}
