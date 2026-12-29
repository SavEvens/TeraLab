// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package images

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

const (
	FormatQCOW2 = "qcow2"
	FormatISO   = "iso"
)

type Info struct {
	Path        string `json:"path"`
	Format      string `json:"format"`
	Size        int64  `json:"size"`
	VirtualSize int64  `json:"virtual_size,omitempty"`
	BackingFile string `json:"backing_file,omitempty"`
	SHA256      string `json:"sha256"`
}

// DetectFormat sniffs qcow2 and ISO 9660 signatures without execution.
func DetectFormat(path string) (string, error) {
	file, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer file.Close()

	header := make([]byte, 4)
	if _, err := io.ReadFull(file, header); err == nil && string(header) == "QFI\xfb" {
		return FormatQCOW2, nil
	}

	sector := make([]byte, 5)
	if _, err := file.ReadAt(sector, 0x8001); err == nil && string(sector) == "CD001" {
		return FormatISO, nil
	}
	if _, err := file.ReadAt(sector, 0x8801); err == nil && string(sector) == "CD001" {
		return FormatISO, nil
	}

	return "", errors.New("unsupported image format")
}

const (
	// qemuImgTimeout bounds every qemu-img invocation, including fallback
	// staging for an image the inspecting identity cannot read.
	qemuImgTimeout = 60 * time.Second
	// maxQEMUImgOutput caps what a failed qemu-img can return.
	maxQEMUImgOutput = 64 << 10
	// defaultMaxStageBytes caps a fallback inspection copy. Group-readable
	// production images are inspected in place, so staging is reserved for
	// private uploads and must not exhaust a shared temporary filesystem.
	defaultMaxStageBytes int64 = 4 << 30
	// stageReadBufferSize bounds each read from the source image.
	stageReadBufferSize = 1 << 20
)

// maxStageBytes is a variable so tests can exercise the limit with small
// synthetic fixtures.
var maxStageBytes = defaultMaxStageBytes

// chownStaged applies the inspecting identity to a fallback copy. Tests
// replace it to simulate a privileged agent on an unprivileged runner.
var chownStaged = os.Chown

// Command describes how qemu-img runs. The zero value runs as the agent user
// with the inherited environment; the agent always supplies a credential for
// the unprivileged VM user in production.
type Command struct {
	Credential *syscall.Credential
	Env        []string
	// Run is a test hook. Nil runs the prepared command with a capped output
	// buffer.
	Run func(command *exec.Cmd) ([]byte, error)
}

// Inspect validates an image and reports checksum, format, and size.
func Inspect(ctx context.Context, qemuImg, path string) (Info, error) {
	return InspectAs(ctx, qemuImg, path, Command{})
}

// InspectAs is Inspect with an explicit credential and environment. The image
// is read by the agent for the magic/checksum; qemu-img runs with the supplied
// credential so an untrusted qcow2 parser never executes as root. When the
// image is not readable by that user (for example a 0600 temporary upload), a
// bounded private staging copy owned only by the inspecting identity is
// inspected instead and removed on every exit.
func InspectAs(ctx context.Context, qemuImg, path string, command Command) (Info, error) {
	stat, err := os.Stat(path)
	if err != nil {
		return Info{}, fmt.Errorf("stat image: %w", err)
	}
	if !stat.Mode().IsRegular() {
		return Info{}, errors.New("image is not a regular file")
	}

	format, err := DetectFormat(path)
	if err != nil {
		return Info{}, err
	}
	checksum, err := checksum(path)
	if err != nil {
		return Info{}, err
	}

	info := Info{
		Path:   path,
		Format: format,
		Size:   stat.Size(),
		SHA256: checksum,
	}

	if format == FormatQCOW2 {
		if err := fillQEMUInfo(ctx, qemuImg, &info, command); err != nil {
			return Info{}, err
		}
	}

	return info, nil
}

func fillQEMUInfo(ctx context.Context, qemuImg string, info *Info, command Command) error {
	if _, err := os.Stat(qemuImg); err != nil {
		return fmt.Errorf("qemu-img is not available: %w", err)
	}
	ctx, cancel := context.WithTimeout(ctx, qemuImgTimeout)
	defer cancel()

	inspectPath := info.Path
	if command.Credential != nil {
		stat, err := os.Stat(info.Path)
		if err != nil {
			return fmt.Errorf("stat image for inspection: %w", err)
		}
		if !readableByCredential(stat, command.Credential) {
			staged, cleanup, stageErr := stageReadable(ctx, info.Path, command.Credential)
			if stageErr != nil {
				return fmt.Errorf("stage image for the VM user: %w", stageErr)
			}
			defer cleanup()
			inspectPath = staged
		}
	}

	cmd := exec.CommandContext(ctx, qemuImg, "info", "--output=json", inspectPath)
	if len(command.Env) > 0 {
		cmd.Env = command.Env
	}
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true, Credential: command.Credential}
	output, err := runQEMUImg(cmd, command.Run)
	if errors.Is(ctx.Err(), context.DeadlineExceeded) {
		return fmt.Errorf("qemu-img info timed out after %s", qemuImgTimeout)
	}
	if err != nil {
		return fmt.Errorf("qemu-img info: %w", err)
	}

	var parsed struct {
		Format      string `json:"format"`
		VirtualSize int64  `json:"virtual-size"`
		BackingFile string `json:"backing-filename"`
		ActualSize  int64  `json:"actual-size"`
	}
	if err := json.Unmarshal(output, &parsed); err != nil {
		return fmt.Errorf("parse qemu-img info: %w", err)
	}
	if parsed.Format != FormatQCOW2 {
		return errors.New("qemu-img reported an unexpected format")
	}
	if parsed.BackingFile != "" {
		return errors.New("base images must not have a backing file")
	}
	info.VirtualSize = parsed.VirtualSize

	return nil
}

func checksum(path string) (string, error) {
	file, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer file.Close()

	hash := sha256.New()
	if _, err := io.Copy(hash, file); err != nil {
		return "", err
	}

	return hex.EncodeToString(hash.Sum(nil)), nil
}

// ResolveUnder canonicalizes a path and confines it to root.
func ResolveUnder(path, root string) (string, error) {
	return ResolveUnderAny(path, []string{root})
}

// ResolveUnderAny canonicalizes a path and confines it to any of roots. A root
// that cannot be resolved is inert as long as another root resolves; a resolved
// target must land under one of them, so symlinks escaping every root fail.
func ResolveUnderAny(path string, roots []string) (string, error) {
	absolute, err := filepath.Abs(path)
	if err != nil {
		return "", errors.New("invalid image path")
	}
	resolved, err := filepath.EvalSymlinks(absolute)
	if err != nil {
		return "", fmt.Errorf("image does not exist: %w", err)
	}
	var rootErr error
	resolvedRoots := 0
	for _, root := range roots {
		if root == "" {
			continue
		}
		resolvedRoot, err := filepath.EvalSymlinks(root)
		if err != nil {
			if rootErr == nil {
				rootErr = fmt.Errorf("image root does not exist: %w", err)
			}
			continue
		}
		resolvedRoots++
		if pathWithinRoot(resolvedRoot, resolved) {
			return resolved, nil
		}
	}
	if resolvedRoots == 0 && rootErr != nil {
		return "", rootErr
	}

	return "", errors.New("image path is outside the image root")
}

func pathWithinRoot(root, target string) bool {
	relative, err := filepath.Rel(root, target)
	if err != nil {
		return false
	}

	return relative != ".." && !strings.HasPrefix(relative, ".."+string(os.PathSeparator))
}

// runQEMUImg executes the prepared command. Tests inject Run to inspect the
// credential and argv without requiring root.
func runQEMUImg(cmd *exec.Cmd, run func(*exec.Cmd) ([]byte, error)) ([]byte, error) {
	if run != nil {
		return run(cmd)
	}
	output := &cappedBuffer{limit: maxQEMUImgOutput}
	cmd.Stdout = output
	cmd.Stderr = output
	err := cmd.Run()

	return output.Bytes(), err
}

// cappedBuffer keeps the first limit bytes and discards the rest.
type cappedBuffer struct {
	buffer bytes.Buffer
	limit  int
}

func (b *cappedBuffer) Write(data []byte) (int, error) {
	remaining := b.limit - b.buffer.Len()
	if remaining > 0 {
		if len(data) > remaining {
			_, _ = b.buffer.Write(data[:remaining])
		} else {
			_, _ = b.buffer.Write(data)
		}
	}

	return len(data), nil
}

func (b *cappedBuffer) Bytes() []byte {
	return b.buffer.Bytes()
}

// readableByCredential reports whether the credential could open the file for
// reading, using the standard owner/group/other rules.
func readableByCredential(info os.FileInfo, credential *syscall.Credential) bool {
	if credential == nil || credential.Uid == 0 {
		return true
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return false
	}
	mode := info.Mode().Perm()
	if uint32(stat.Uid) == credential.Uid {
		return mode&0o400 != 0
	}
	if uint32(stat.Gid) == credential.Gid {
		return mode&0o040 != 0
	}
	for _, group := range credential.Groups {
		if uint32(stat.Gid) == group {
			return mode&0o040 != 0
		}
	}

	return mode&0o004 != 0
}

// stageReadable copies a source that the inspecting identity cannot read into
// a private temporary directory. Only that identity can traverse the 0700
// directory or read the 0600 copy. The copy is bounded by maxStageBytes and
// the caller's context, and cleanup removes the directory on every exit.
func stageReadable(ctx context.Context, source string, credential *syscall.Credential) (string, func(), error) {
	if err := ctx.Err(); err != nil {
		return "", nil, err
	}
	if credential == nil {
		return "", nil, errors.New("staging requires an inspection credential")
	}
	src, err := os.Open(source)
	if err != nil {
		return "", nil, err
	}
	defer src.Close()
	info, err := src.Stat()
	if err != nil {
		return "", nil, err
	}
	if !info.Mode().IsRegular() {
		return "", nil, errors.New("image is not a regular file")
	}
	limit := maxStageBytes
	if info.Size() > limit {
		return "", nil, fmt.Errorf("image is too large to stage for inspection (limit %d bytes)", limit)
	}

	dir, err := os.MkdirTemp("", "teralab-inspect-*")
	if err != nil {
		return "", nil, err
	}
	cleanup := func() {
		_ = os.RemoveAll(dir)
	}
	if err := os.Chmod(dir, 0o700); err != nil {
		cleanup()

		return "", nil, err
	}
	stagedPath := filepath.Join(dir, "image")
	staged, err := os.OpenFile(stagedPath, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		cleanup()

		return "", nil, err
	}
	_, copyErr := copyBounded(ctx, staged, src, limit)
	closeErr := staged.Close()
	if copyErr != nil {
		cleanup()

		return "", nil, copyErr
	}
	if closeErr != nil {
		cleanup()

		return "", nil, closeErr
	}
	if err := os.Chmod(stagedPath, 0o600); err != nil {
		cleanup()

		return "", nil, err
	}
	if err := ctx.Err(); err != nil {
		cleanup()

		return "", nil, err
	}
	uid, gid := int(credential.Uid), int(credential.Gid)
	if err := chownStaged(stagedPath, uid, gid); err != nil {
		cleanup()

		return "", nil, fmt.Errorf("own staging copy: %w", err)
	}
	if err := chownStaged(dir, uid, gid); err != nil {
		cleanup()

		return "", nil, fmt.Errorf("own staging directory: %w", err)
	}

	return stagedPath, cleanup, nil
}

// copyBounded copies at most limit bytes and stops promptly when the request
// context is canceled.
func copyBounded(ctx context.Context, dst io.Writer, src io.Reader, limit int64) (int64, error) {
	buffer := make([]byte, stageReadBufferSize)
	var total int64
	for {
		if err := ctx.Err(); err != nil {
			return total, err
		}
		read, readErr := src.Read(buffer)
		if read > 0 {
			if total+int64(read) > limit {
				return total, fmt.Errorf("image is too large to stage for inspection (limit %d bytes)", limit)
			}
			if _, err := dst.Write(buffer[:read]); err != nil {
				return total, err
			}
			total += int64(read)
		}
		if errors.Is(readErr, io.EOF) {
			return total, nil
		}
		if readErr != nil {
			return total, readErr
		}
	}
}
