// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

//go:build integration

package engine

import (
	"io"
	"log/slog"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/network"
)

// TestFRRDaemonsStartReady is a live-container check of the Docker readiness
// probe. It skips unless Docker is reachable and the FRR image is already
// present locally; it never pulls and is not part of scripts/test-all.sh.
//
// Run on the lab host with the image pre-pulled:
//
//	sudo -E go test -tags=integration ./internal/engine -run FRRDaemons
func TestFRRDaemonsStartReady(t *testing.T) {
	if testing.Short() {
		t.Skip("skipping FRR integration test in short mode")
	}
	binary := os.Getenv("TERALAB_DOCKER")
	if binary == "" {
		binary = "/usr/bin/docker"
	}
	if _, err := os.Stat(binary); err != nil {
		t.Skipf("docker binary not found at %s: %v", binary, err)
	}
	if err := exec.Command(binary, "info").Run(); err != nil {
		t.Skipf("docker daemon is not reachable: %v", err)
	}
	const image = "quay.io/frrouting/frr:10.7.1"
	if err := exec.Command(binary, "image", "inspect", image).Run(); err != nil {
		t.Skipf("local image %s is not present; pull it first", image)
	}

	cfg := config.Config{
		RunDir:         t.TempDir(),
		StateDir:       t.TempDir(),
		ImagesDir:      t.TempDir(),
		CgroupRoot:     t.TempDir(),
		DisableCgroups: true,
		NetworkBackend: network.BackendLinux,
		VMUser:         "teralab-vm",
		DockerBinary:   binary,
		AllowRootVM:    true,
	}
	manager := NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
	spec := Spec{
		ID:            "frrready" + strconv.FormatInt(time.Now().UnixNano(), 10),
		Name:          "FRR readiness integration",
		Engine:        "docker",
		Image:         image,
		TemplateImage: image,
		Ethernet:      0,
		Config: "frr version 10.7.1\nfrr defaults traditional\nhostname FRRReady\n" +
			"router ospf\n network 10.0.0.0/8 area 0\n!\n",
		Docker: &DockerOptions{
			ConsoleCommand:      "/usr/bin/vtysh",
			CapAdd:              []string{"NET_ADMIN", "SYS_ADMIN"},
			Daemons:             []string{"zebra", "ospfd"},
			ConfigPath:          "/etc/frr/frr.conf",
			Pull:                boolPointer(false),
			ReadyCommand:        []string{"/usr/bin/vtysh", "-c", "show daemons"},
			ReadyTimeoutSeconds: 10,
		},
	}
	spec.Normalize()
	if err := spec.Validate(nil); err != nil {
		t.Fatalf("integration spec does not validate: %v", err)
	}
	t.Cleanup(func() { _ = manager.Wipe(spec.ID) })

	start := time.Now()
	info, err := manager.Start(spec)
	if err != nil {
		t.Fatalf("start FRR docker node: %v", err)
	}
	if !info.Ready || info.State != "running" {
		t.Fatalf("node must be ready after the FRR probe: %+v", info)
	}
	t.Logf("FRR node reported ready after %s", time.Since(start).Round(time.Millisecond))

	container := dockerContainerName(spec.ID)
	daemons, err := exec.Command(
		binary, "exec", container, "/usr/bin/vtysh", "-c", "show daemons",
	).CombinedOutput()
	if err != nil {
		t.Fatalf("show daemons: %v: %s", err, strings.TrimSpace(string(daemons)))
	}
	for _, daemon := range []string{"zebra", "ospfd"} {
		if !strings.Contains(string(daemons), daemon) {
			t.Fatalf("%s missing from show daemons: %s", daemon, strings.TrimSpace(string(daemons)))
		}
	}
	running, err := exec.Command(
		binary, "exec", container, "/usr/bin/vtysh", "-c", "show running-config",
	).CombinedOutput()
	if err != nil {
		t.Fatalf("show running-config: %v: %s", err, strings.TrimSpace(string(running)))
	}
	if !strings.Contains(string(running), "router ospf") {
		t.Fatalf("router ospf missing from show running-config: %s", strings.TrimSpace(string(running)))
	}
}
