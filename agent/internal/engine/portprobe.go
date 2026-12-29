// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"
)

// tcpListenerInodesForPort returns the socket inodes of IPv4 TCP LISTEN sockets
// bound to port on loopback or the wildcard address. /proc/net/tcp is the
// kernel's own view, so this identifies the actual listener rather than
// relying on a successful loopback dial.
func tcpListenerInodesForPort(port int) ([]string, error) {
	if port <= 0 || port > 65535 {
		return nil, errors.New("invalid tcp port")
	}
	data, err := os.ReadFile("/proc/net/tcp")
	if err != nil {
		return nil, fmt.Errorf("read /proc/net/tcp: %w", err)
	}
	lines := strings.Split(strings.TrimSpace(string(data)), "\n")
	inodes := make([]string, 0, 1)
	for _, line := range lines[1:] {
		fields := strings.Fields(line)
		if len(fields) < 10 || fields[3] != "0A" {
			continue
		}
		local := fields[1]
		colon := strings.LastIndexByte(local, ':')
		if colon < 0 {
			continue
		}
		address := local[:colon]
		if address != "0100007F" && address != "00000000" {
			continue
		}
		value, parseErr := strconv.ParseInt(local[colon+1:], 16, 32)
		if parseErr != nil || int(value) != port {
			continue
		}
		inodes = append(inodes, fields[9])
	}

	return inodes, nil
}

func processOwnsSocketInode(pid int, inode string) bool {
	if pid <= 0 || inode == "" {
		return false
	}
	entries, err := os.ReadDir(filepath.Join("/proc", strconv.Itoa(pid), "fd"))
	if err != nil {
		return false
	}
	target := "socket:[" + inode + "]"
	for _, entry := range entries {
		link, linkErr := os.Readlink(filepath.Join("/proc", strconv.Itoa(pid), "fd", entry.Name()))
		if linkErr == nil && link == target {
			return true
		}
	}

	return false
}

// probeTCPListenerOwnership reports whether the intended process owns a
// listening socket on the loopback port. owned=false, foreign=true means a
// different process already holds the port.
func probeTCPListenerOwnership(pid, port int) (owned bool, foreign bool, err error) {
	inodes, err := tcpListenerInodesForPort(port)
	if err != nil {
		return false, false, err
	}
	if len(inodes) == 0 {
		return false, false, nil
	}
	for _, inode := range inodes {
		if processOwnsSocketInode(pid, inode) {
			return true, false, nil
		}
	}

	return false, true, nil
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
			lastErr = err
		} else {
			if owned {
				return nil
			}
			if foreign {
				return fmt.Errorf("console port %d is owned by another process", port)
			}
			if pid > 0 {
				if killErr := syscall.Kill(pid, 0); errors.Is(killErr, syscall.ESRCH) {
					return fmt.Errorf("engine process exited before listening on console port %d", port)
				}
			}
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

// udpBoundInodesForPort returns the socket inodes of IPv4 UDP sockets bound to
// port on loopback or the wildcard address.
func udpBoundInodesForPort(port int) ([]string, error) {
	if port <= 0 || port > 65535 {
		return nil, errors.New("invalid udp port")
	}
	data, err := os.ReadFile("/proc/net/udp")
	if err != nil {
		return nil, fmt.Errorf("read /proc/net/udp: %w", err)
	}
	lines := strings.Split(strings.TrimSpace(string(data)), "\n")
	inodes := make([]string, 0, 1)
	for _, line := range lines[1:] {
		fields := strings.Fields(line)
		if len(fields) < 10 {
			continue
		}
		local := fields[1]
		colon := strings.LastIndexByte(local, ':')
		if colon < 0 {
			continue
		}
		address := local[:colon]
		if address != "0100007F" && address != "00000000" {
			continue
		}
		value, parseErr := strconv.ParseInt(local[colon+1:], 16, 32)
		if parseErr != nil || int(value) != port {
			continue
		}
		inodes = append(inodes, fields[9])
	}

	return inodes, nil
}

func probeUDPListenerOwnership(pid, port int) (owned bool, foreign bool, err error) {
	inodes, err := udpBoundInodesForPort(port)
	if err != nil {
		return false, false, err
	}
	if len(inodes) == 0 {
		return false, false, nil
	}
	for _, inode := range inodes {
		if processOwnsSocketInode(pid, inode) {
			return true, false, nil
		}
	}

	return false, true, nil
}

func waitForUDPOwned(port, pid int, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	var lastErr error
	for {
		owned, foreign, err := probeUDPListenerOwnership(pid, port)
		if err != nil {
			lastErr = err
		} else {
			if owned {
				return nil
			}
			if foreign {
				return fmt.Errorf("vpcs udp port %d is owned by another process", port)
			}
			if pid > 0 {
				if killErr := syscall.Kill(pid, 0); errors.Is(killErr, syscall.ESRCH) {
					return fmt.Errorf("engine process exited before binding udp port %d", port)
				}
			}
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
