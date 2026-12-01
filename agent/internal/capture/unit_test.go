// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"os"
	"strings"
	"testing"
)

// TestSystemdUnitAllowsPacketCapture pins the packaged hardening: dumpcap
// needs AF_PACKET, while every existing restriction stays in place.
func TestSystemdUnitAllowsPacketCapture(t *testing.T) {
	data, err := os.ReadFile("../../systemd/teralab-agent.service")
	if err != nil {
		t.Fatal(err)
	}
	unit := string(data)
	for _, required := range []string{
		"RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6 AF_NETLINK AF_PACKET",
		"Environment=TERALAB_DUMPCAP=/usr/bin/dumpcap",
		"Environment=TERALAB_TSHARK=/usr/bin/tshark",
		"NoNewPrivileges=yes",
		"PrivateTmp=yes",
		"ProtectSystem=strict",
		"ProtectKernelTunables=yes",
		"ProtectKernelModules=yes",
		"CapabilityBoundingSet=",
		"AmbientCapabilities=",
	} {
		if !strings.Contains(unit, required) {
			t.Fatalf("unit is missing %q", required)
		}
	}
	for _, forbidden := range []string{"CAP_NET_RAW removed", "\nRestrictAddressFamilies=AF_UNIX AF_INET\n"} {
		if strings.Contains(unit, forbidden) {
			t.Fatalf("unit contains a weakened directive: %q", forbidden)
		}
	}
	line := ""
	for _, candidate := range strings.Split(unit, "\n") {
		if strings.HasPrefix(candidate, "RestrictAddressFamilies=") {
			line = candidate
		}
	}
	if strings.Count(line, "AF_PACKET") != 1 {
		t.Fatalf("AF_PACKET must appear exactly once: %q", line)
	}
}
