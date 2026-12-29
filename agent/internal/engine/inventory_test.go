// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/network"
)

func TestNodeInfoImageInventoryAndJSONBoundary(t *testing.T) {
	manager := newDiskTestManager(t, "/bin/true")
	primary := writeImage(t, manager.cfg.ImagesDir, "primary.qcow2")
	primaryReal := filepath.Join(manager.cfg.ImagesDir, "primary-real.qcow2")
	if err := os.WriteFile(primaryReal, []byte("q"), 0o600); err != nil {
		t.Fatal(err)
	}
	primaryLink := filepath.Join(manager.cfg.ImagesDir, "primary-link.qcow2")
	if err := os.Symlink(primaryReal, primaryLink); err != nil {
		t.Fatal(err)
	}
	iso := filepath.Join(manager.cfg.ImagesDir, "boot.iso")
	kernel := filepath.Join(manager.cfg.ImagesDir, "kernel")
	initrd := filepath.Join(manager.cfg.ImagesDir, "initrd")
	disk := filepath.Join(manager.cfg.ImagesDir, "extra.qcow2")
	for _, path := range []string{iso, kernel, initrd, disk} {
		if err := os.WriteFile(path, []byte("q"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	_ = primary

	qemu := Spec{
		ID:       "q-inventory",
		LabID:    "lab-inv",
		Name:     "Q",
		Engine:   "qemu",
		Image:    primaryLink,
		ISO:      iso,
		Kernel:   kernel,
		Initrd:   initrd,
		Ethernet: 0,
		Disks: []DiskSpec{
			{Slot: "virtiob", Image: disk},
			{Slot: "virtioc", SizeGB: 5},
		},
	}
	qemu.Normalize()
	docker := Spec{ID: "d-inventory", LabID: "lab-inv", Name: "D", Engine: "docker", Image: "alpine:3.20", TemplateImage: "alpine:3.20"}
	docker.Normalize()
	vpcs := Spec{ID: "v-inventory", LabID: "lab-inv", Name: "V", Engine: "vpcs", Ethernet: 1, Networks: []string{network.BridgeName("lab-inv", "0")}}
	vpcs.Normalize()
	missing := Spec{ID: "m-inventory", LabID: "lab-inv", Name: "M", Engine: "qemu", Image: filepath.Join(manager.cfg.ImagesDir, "missing.qcow2")}
	missing.Normalize()
	runningMissing := Spec{ID: "r-inventory", LabID: "lab-inv", Name: "RM", Engine: "qemu", Image: filepath.Join(manager.cfg.ImagesDir, "running-missing.qcow2")}
	runningMissing.Normalize()

	manager.mu.Lock()
	manager.nodes[qemu.ID] = &Node{Spec: qemu, State: "stopped"}
	manager.nodes[docker.ID] = &Node{Spec: docker, State: "running"}
	manager.nodes[vpcs.ID] = &Node{Spec: vpcs, State: "running"}
	manager.nodes[missing.ID] = &Node{Spec: missing, State: "stopped"}
	manager.nodes[runningMissing.ID] = &Node{Spec: runningMissing, State: "running"}
	manager.mu.Unlock()

	byID := map[string]NodeInfo{}
	for _, info := range manager.List() {
		byID[info.ID] = info
	}
	wantImages := []string{primaryReal, iso, kernel, initrd, disk}
	if !reflect.DeepEqual(byID[qemu.ID].Images, wantImages) || !byID[qemu.ID].ImageInventoryComplete {
		t.Fatalf("qemu inventory = %#v complete=%v, want %#v", byID[qemu.ID].Images, byID[qemu.ID].ImageInventoryComplete, wantImages)
	}
	for _, id := range []string{docker.ID, vpcs.ID} {
		if byID[id].Images == nil || len(byID[id].Images) != 0 || !byID[id].ImageInventoryComplete {
			t.Fatalf("%s inventory = %#v complete=%v, want non-nil empty", id, byID[id].Images, byID[id].ImageInventoryComplete)
		}
	}
	if !byID[missing.ID].ImageInventoryComplete {
		t.Fatal("stopped node with missing image should not mark inventory incomplete")
	}
	if byID[missing.ID].Images == nil || len(byID[missing.ID].Images) != 0 {
		t.Fatalf("stopped node with missing image inventory = %#v, want non-nil empty list", byID[missing.ID].Images)
	}
	if byID[runningMissing.ID].ImageInventoryComplete {
		t.Fatal("running node with missing image must report incomplete inventory")
	}

	payload, err := json.Marshal(byID[qemu.ID])
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(payload), primaryReal) || strings.Contains(string(payload), `"images"`) {
		t.Fatalf("ordinary NodeInfo JSON leaked image inventory: %s", payload)
	}
}

func TestIOLPeerAndLayerOneSocketsStayDisjoint(t *testing.T) {
	originalRoot := iolSocketRoot
	t.Cleanup(func() { iolSocketRoot = originalRoot })
	iolSocketRoot = t.TempDir()
	fixtureFakeTap(t)
	manager := fixtureLegacyManager(t)
	manager.cfg.VMUID = 0
	manager.cfg.VMGID = 0
	image := writeFakeExecutable(t, manager.cfg.ImagesDir, "iol-l1.bin",
		"if [ \"$1\" = \"-h\" ]; then echo '-l layer 1 keepalive'; exit 0; fi\nexec sleep 30")
	manager.cfg.IOLIourc = filepath.Join(t.TempDir(), "iourc")
	if err := os.WriteFile(manager.cfg.IOLIourc, []byte("licence\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	fixtureIOLStartCaptor(t, manager)
	firstID, secondID := fixtureFindIOLCollisionSameLab(t, "lab-l1")
	first := fixtureIOLSpec(firstID, "lab-l1", image)
	second := fixtureIOLSpec(secondID, "lab-l1", image)
	if _, err := manager.Start(first); err != nil {
		t.Fatalf("start first: %v", err)
	}
	if _, err := manager.Start(second); err != nil {
		t.Fatalf("start second: %v", err)
	}
	paths := map[string]string{}
	l1Seen := 0
	for _, id := range []string{first.ID, second.ID} {
		manager.mu.Lock()
		node := manager.nodes[id]
		manager.mu.Unlock()
		for _, closer := range node.Relays {
			switch relay := closer.(type) {
			case *iolNetioRelay:
				for _, path := range []string{relay.local, relay.target.Name} {
					if owner, ok := paths[path]; ok && owner != id {
						t.Fatalf("netio path %s shared by %s and %s", path, owner, id)
					}
					paths[path] = id
				}
			case *iolL1Responder:
				l1Seen++
				for _, path := range []string{relay.local, relay.target.Name} {
					if owner, ok := paths[path]; ok && owner != id {
						t.Fatalf("L1 socket path %s shared by %s and %s", path, owner, id)
					}
					paths[path] = id
				}
			}
		}
	}
	if l1Seen != 2 {
		t.Fatalf("expected L1 responders for both nodes, saw %d", l1Seen)
	}
}
