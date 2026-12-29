// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package images

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
)

func stagingFixture(t *testing.T, mode os.FileMode) (string, string, string) {
	t.Helper()
	base := t.TempDir()
	sourceDir := filepath.Join(base, "src")
	stagingRoot := filepath.Join(base, "tmp")
	for _, dir := range []string{sourceDir, stagingRoot} {
		if err := os.MkdirAll(dir, 0o750); err != nil {
			t.Fatal(err)
		}
	}
	t.Setenv("TMPDIR", stagingRoot)
	imagePath := writeQCOW2(t, sourceDir)
	if err := os.Chmod(imagePath, mode); err != nil {
		t.Fatal(err)
	}
	qemuImg := filepath.Join(sourceDir, "qemu-img")
	if err := os.WriteFile(qemuImg, []byte("#!/bin/sh\nexit 0\n"), 0o755); err != nil {
		t.Fatal(err)
	}

	return imagePath, qemuImg, stagingRoot
}

func TestInspectAsRefusesUnownedFallbackAndCleansUp(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("requires an unprivileged test process so chown to another uid is refused")
	}
	imagePath, qemuImg, stagingRoot := stagingFixture(t, 0o600)
	credential := &syscall.Credential{
		Uid: uint32(os.Getuid()) + 1000,
		Gid: uint32(os.Getgid()) + 1000,
	}
	ran := false
	command := Command{
		Credential: credential,
		Env:        []string{"PATH=/usr/bin"},
		Run: func(cmd *exec.Cmd) ([]byte, error) {
			ran = true
			return []byte(`{"format":"qcow2","virtual-size":1024}`), nil
		},
	}

	if _, err := InspectAs(context.Background(), qemuImg, imagePath, command); err == nil {
		t.Fatal("expected staging ownership failure")
	}
	if ran {
		t.Fatal("qemu-img must not inspect an unowned staging copy")
	}
	entries, err := os.ReadDir(stagingRoot)
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 0 {
		t.Fatalf("failed fallback left staging entries: %v", entries)
	}
	info, err := os.Stat(imagePath)
	if err != nil {
		t.Fatal(err)
	}
	if info.Mode().Perm() != 0o600 {
		t.Fatalf("source image mode changed to %04o", info.Mode().Perm())
	}
}

func TestInspectAsFallbackHonorsCanceledContext(t *testing.T) {
	imagePath, qemuImg, stagingRoot := stagingFixture(t, 0o600)
	credential := &syscall.Credential{
		Uid: uint32(os.Getuid()) + 1000,
		Gid: uint32(os.Getgid()) + 1000,
	}
	ran := false
	command := Command{
		Credential: credential,
		Env:        []string{"PATH=/usr/bin"},
		Run: func(cmd *exec.Cmd) ([]byte, error) {
			ran = true
			return []byte(`{"format":"qcow2","virtual-size":1024}`), nil
		},
	}
	ctx, cancel := context.WithCancel(context.Background())
	cancel()

	_, err := InspectAs(ctx, qemuImg, imagePath, command)
	if err == nil || !errors.Is(err, context.Canceled) {
		t.Fatalf("inspect error = %v, want context.Canceled", err)
	}
	if ran {
		t.Fatal("qemu-img ran after the request was canceled")
	}
	entries, readErr := os.ReadDir(stagingRoot)
	if readErr != nil {
		t.Fatal(readErr)
	}
	if len(entries) != 0 {
		t.Fatalf("canceled fallback left staging entries: %v", entries)
	}
}

func TestInspectAsFallbackCleansUpWhenOwnershipFails(t *testing.T) {
	for _, failOn := range []int{1, 2} {
		t.Run(fmt.Sprintf("chown call %d", failOn), func(t *testing.T) {
			imagePath, qemuImg, stagingRoot := stagingFixture(t, 0o600)
			calls := 0
			originalChown := chownStaged
			chownStaged = func(string, int, int) error {
				calls++
				if calls == failOn {
					return errors.New("injected ownership failure")
				}
				return nil
			}
			t.Cleanup(func() { chownStaged = originalChown })

			ran := false
			command := Command{
				Credential: &syscall.Credential{Uid: 997, Gid: 989},
				Env:        []string{"PATH=/usr/bin"},
				Run: func(cmd *exec.Cmd) ([]byte, error) {
					ran = true
					return []byte(`{"format":"qcow2","virtual-size":1024}`), nil
				},
			}
			if _, err := InspectAs(context.Background(), qemuImg, imagePath, command); err == nil {
				t.Fatal("expected ownership failure")
			}
			if ran {
				t.Fatal("qemu-img ran despite failed staging ownership")
			}
			if calls != failOn {
				t.Fatalf("ownership calls = %d, want %d", calls, failOn)
			}
			entries, err := os.ReadDir(stagingRoot)
			if err != nil {
				t.Fatal(err)
			}
			if len(entries) != 0 {
				t.Fatalf("failed ownership left staging entries: %v", entries)
			}
		})
	}
}

func TestInspectAsRejectsOversizedFallback(t *testing.T) {
	imagePath, qemuImg, stagingRoot := stagingFixture(t, 0o600)
	originalLimit := maxStageBytes
	maxStageBytes = 8
	t.Cleanup(func() { maxStageBytes = originalLimit })
	originalChown := chownStaged
	chownCalls := 0
	chownStaged = func(string, int, int) error {
		chownCalls++
		return nil
	}
	t.Cleanup(func() { chownStaged = originalChown })

	ran := false
	command := Command{
		Credential: &syscall.Credential{Uid: 997, Gid: 989},
		Env:        []string{"PATH=/usr/bin"},
		Run: func(cmd *exec.Cmd) ([]byte, error) {
			ran = true
			return []byte(`{"format":"qcow2","virtual-size":1024}`), nil
		},
	}
	_, err := InspectAs(context.Background(), qemuImg, imagePath, command)
	if err == nil || !strings.Contains(err.Error(), "too large to stage") {
		t.Fatalf("inspect error = %v, want oversized staging rejection", err)
	}
	if ran {
		t.Fatal("qemu-img ran for an oversized fallback image")
	}
	if chownCalls != 0 {
		t.Fatalf("ownership was changed for an oversized fallback: %d calls", chownCalls)
	}
	entries, readErr := os.ReadDir(stagingRoot)
	if readErr != nil {
		t.Fatal(readErr)
	}
	if len(entries) != 0 {
		t.Fatalf("oversized fallback left staging entries: %v", entries)
	}
}

func TestCopyBoundedStopsAtLimitAndCancellation(t *testing.T) {
	var dst bytes.Buffer
	if _, err := copyBounded(context.Background(), &dst, strings.NewReader(strings.Repeat("x", 64)), 32); err == nil ||
		!strings.Contains(err.Error(), "too large to stage") {
		t.Fatalf("copy error = %v, want limit rejection", err)
	}
	if dst.Len() > 32 {
		t.Fatalf("copy wrote %d bytes past limit", dst.Len())
	}

	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	dst.Reset()
	if _, err := copyBounded(ctx, &dst, strings.NewReader("data"), 32); !errors.Is(err, context.Canceled) {
		t.Fatalf("copy error = %v, want context.Canceled", err)
	}
	if dst.Len() != 0 {
		t.Fatalf("canceled copy wrote %d bytes", dst.Len())
	}
}
