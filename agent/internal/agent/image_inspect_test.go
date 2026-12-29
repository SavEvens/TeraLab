// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"syscall"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/images"
)

func TestVMCredentialIncludesImageGroupAndDeduplicates(t *testing.T) {
	tests := []struct {
		name       string
		cfg        config.Config
		wantNil    bool
		wantGroups []uint32
	}{
		{
			name:    "zero uid refuses engine identity",
			cfg:     config.Config{VMGID: 989, VMGroups: []uint32{993}, ImageGID: 4242},
			wantNil: true,
		},
		{
			name: "image group added and unset/duplicate ids removed",
			cfg: config.Config{
				VMUID: 997, VMGID: 989,
				VMGroups: []uint32{0, 993, 993, 989, 4242, 0},
				ImageGID: 4242,
			},
			wantGroups: []uint32{993, 4242},
		},
		{
			name: "unset image group excluded",
			cfg: config.Config{
				VMUID: 997, VMGID: 989,
				VMGroups: []uint32{0, 993, 0},
				ImageGID: 0,
			},
			wantGroups: []uint32{993},
		},
		{
			name: "only image group",
			cfg: config.Config{
				VMUID: 997, VMGID: 989,
				ImageGID: 4242,
			},
			wantGroups: []uint32{4242},
		},
		{
			name: "primary gid and unset ids only",
			cfg: config.Config{
				VMUID: 997, VMGID: 989,
				VMGroups: []uint32{0, 989},
				ImageGID: 0,
			},
			wantGroups: nil,
		},
	}

	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			credential := vmCredential(test.cfg)
			if test.wantNil {
				if credential != nil {
					t.Fatalf("vmCredential returned %+v, want nil", credential)
				}

				return
			}
			if credential == nil {
				t.Fatal("vmCredential returned nil")
			}
			if credential.Uid != test.cfg.VMUID || credential.Gid != test.cfg.VMGID {
				t.Fatalf("credential ids = %d:%d, want %d:%d",
					credential.Uid, credential.Gid, test.cfg.VMUID, test.cfg.VMGID)
			}
			if !slices.Equal(credential.Groups, test.wantGroups) {
				t.Fatalf("credential groups = %v, want %v", credential.Groups, test.wantGroups)
			}
		})
	}
}

func TestImageInspectUsesImageGroupWithoutStaging(t *testing.T) {
	base := t.TempDir()
	sourceDir := filepath.Join(base, "images")
	stagingRoot := filepath.Join(base, "tmp")
	for _, dir := range []string{sourceDir, stagingRoot} {
		if err := os.MkdirAll(dir, 0o750); err != nil {
			t.Fatal(err)
		}
	}
	t.Setenv("TMPDIR", stagingRoot)

	imagePath := filepath.Join(sourceDir, "disk.qcow2")
	header := make([]byte, 1024)
	copy(header, "QFI\xfb")
	if err := os.WriteFile(imagePath, header, 0o640); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(imagePath, 0o640); err != nil {
		t.Fatal(err)
	}
	qemuImg := filepath.Join(sourceDir, "qemu-img")
	if err := os.WriteFile(qemuImg, []byte("#!/bin/sh\nexit 0\n"), 0o755); err != nil {
		t.Fatal(err)
	}

	info, err := os.Stat(imagePath)
	if err != nil {
		t.Fatal(err)
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		t.Fatal("image stat has no syscall metadata")
	}
	imageGID := uint32(stat.Gid)
	if imageGID == 0 {
		t.Skip("test requires a non-root file group")
	}

	otherGID := imageGID + 1000
	cfg := config.Config{
		VMUID:       uint32(os.Getuid()) + 1000,
		VMGID:       otherGID + 1,
		VMGroups:    []uint32{otherGID},
		ImageGID:    imageGID,
		AllowRootVM: false,
	}
	credential := vmCredential(cfg)
	if credential == nil {
		t.Fatal("test configuration produced a nil credential")
	}

	var inspected string
	command := images.Command{
		Credential: credential,
		Env:        []string{"PATH=/usr/bin"},
		Run: func(cmd *exec.Cmd) ([]byte, error) {
			inspected = cmd.Args[len(cmd.Args)-1]
			if cmd.SysProcAttr == nil || cmd.SysProcAttr.Credential == nil {
				t.Error("qemu-img did not run with the VM credential")
			} else if !slices.Contains(cmd.SysProcAttr.Credential.Groups, imageGID) {
				t.Errorf("credential groups %v miss image gid %d",
					cmd.SysProcAttr.Credential.Groups, imageGID)
			}

			return []byte(`{"format":"qcow2","virtual-size":1024}`), nil
		},
	}

	if _, err := images.InspectAs(context.Background(), qemuImg, imagePath, command); err != nil {
		t.Fatalf("inspect group-readable image: %v", err)
	}
	if inspected != imagePath {
		t.Fatalf("group-readable image was staged: inspected %q, want %q", inspected, imagePath)
	}
	entries, err := os.ReadDir(stagingRoot)
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 0 {
		t.Fatalf("inspection created staging entries for a group-readable image: %v", entries)
	}
	after, err := os.Stat(imagePath)
	if err != nil {
		t.Fatal(err)
	}
	if after.Mode().Perm() != 0o640 {
		t.Fatalf("live image mode changed to %04o", after.Mode().Perm())
	}
}
