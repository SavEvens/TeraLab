// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"os"
	"strings"
	"testing"
)

func readAgentUnit(t *testing.T) string {
	t.Helper()
	data, err := os.ReadFile("../../systemd/teralab-agent.service")
	if err != nil {
		t.Fatalf("read unit: %v", err)
	}

	return string(data)
}

func TestAgentUnitCanSignalEngineProcesses(t *testing.T) {
	unit := readAgentUnit(t)
	// CAP_SYS_ADMIN is used to enter the container netns (nsenter/setns) and
	// configure the veth peer; moving the link itself is CAP_NET_ADMIN. Docker
	// containers are never started with --privileged.
	for _, capability := range []string{"CAP_KILL", "CAP_SETUID", "CAP_SETGID", "CAP_NET_ADMIN", "CAP_SYS_ADMIN"} {
		if !strings.Contains(unit, "CapabilityBoundingSet=") || !strings.Contains(unit, capability) {
			t.Fatalf("agent unit must include %s", capability)
		}
	}
	if !strings.Contains(unit, "AmbientCapabilities=") ||
		!strings.Contains(unit, "CAP_KILL") ||
		!strings.Contains(unit, "CAP_SYS_ADMIN") {
		t.Fatal("agent unit must grant ambient CAP_KILL and CAP_SYS_ADMIN for stop and netns entry")
	}
}

// TestAgentUnitCanSecurePerLabSocketDirectories pins CAP_FOWNER. The engine
// chowns /tmp/netio<uid> and /tmp/netl1<uid> to the per-lab uid and only then
// applies mode 0770; root is no longer the owner, so the chmod needs
// CAP_FOWNER. Without it every IOL start fails with EPERM from
// secureIOSocketDir.
func TestAgentUnitCanSecurePerLabSocketDirectories(t *testing.T) {
	unit := readAgentUnit(t)
	for _, setting := range []string{"CapabilityBoundingSet=", "AmbientCapabilities="} {
		found := false
		for _, line := range strings.Split(unit, "\n") {
			if !strings.HasPrefix(line, setting) {
				continue
			}
			found = true
			if !strings.Contains(line, "CAP_FOWNER") {
				t.Errorf("%s must include CAP_FOWNER", setting)
			}
		}
		if !found {
			t.Errorf("unit is missing %s", setting)
		}
	}
}
