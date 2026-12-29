// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"syscall"

	"golang.org/x/sys/unix"
)

// runDirHandle is a pinned directory descriptor for one node run directory.
// Every engine-owned log, configuration and disk check goes through openat(2)
// relative to this descriptor with O_NOFOLLOW, so a lab uid cannot swap an
// entry or a parent directory for a symlink between validation and use.
type runDirHandle struct {
	dir  *os.File
	path string
}

func (h *runDirHandle) close() {
	if h == nil || h.dir == nil {
		return
	}
	_ = h.dir.Close()
	h.dir = nil
}

func (h *runDirHandle) fd() int {
	return int(h.dir.Fd())
}

// openRunDirHandle opens runDir relative to root when it is below root, and as
// a pinned directory otherwise (direct unit fixtures). Every component opened
// below root uses O_DIRECTORY|O_NOFOLLOW; the pinned descriptor is the only
// handle used for later child operations.
func openRunDirHandle(root, runDir string) (*runDirHandle, error) {
	if strings.TrimSpace(runDir) == "" {
		return nil, fmt.Errorf("%w: empty run directory", errRunStateUnsafe)
	}
	runDir = filepath.Clean(runDir)
	if root != "" {
		root = filepath.Clean(root)
	}
	var dir *os.File
	var err error
	if root != "" && pathWithinRoot(root, runDir) && root != runDir {
		dir, err = openDirRelative(root, runDir)
	} else {
		dir, err = openPinnedDirPath(runDir)
	}
	if err != nil {
		return nil, err
	}

	return &runDirHandle{dir: dir, path: runDir}, nil
}

func (m *Manager) openRunDirHandle(spec Spec, runDir string) (*runDirHandle, error) {
	_ = spec

	return openRunDirHandle(m.runRoot(), runDir)
}

// openPinnedDirPath opens one directory as a pinned descriptor, refusing a
// final symlink or non-directory.
func openPinnedDirPath(path string) (*os.File, error) {
	path = filepath.Clean(path)
	if !strings.HasPrefix(path, string(os.PathSeparator)) {
		return nil, fmt.Errorf("%w: run directory %q is not absolute", errRunStateUnsafe, path)
	}
	fd, err := unix.Open(path, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		if errors.Is(err, unix.ELOOP) || errors.Is(err, unix.ENOTDIR) {
			return nil, fmt.Errorf("%w: run directory %q is not a real directory", errRunStateUnsafe, path)
		}

		return nil, fmt.Errorf("open run directory %q: %w", path, err)
	}

	return os.NewFile(uintptr(fd), path), nil
}

// openDirRelative opens target below root one component at a time with
// O_NOFOLLOW. The returned descriptor is pinned to the final directory inode.
func openDirRelative(root, target string) (*os.File, error) {
	root = filepath.Clean(root)
	target = filepath.Clean(target)
	rootPrefix := root + string(os.PathSeparator)
	if root == string(os.PathSeparator) {
		rootPrefix = root
	}
	if target == root {
		return nil, fmt.Errorf("%w: run directory %q is not below %q", errRunStateUnsafe, target, root)
	}
	if !strings.HasPrefix(target, rootPrefix) {
		return nil, fmt.Errorf("%w: run directory %q is outside %q", errRunStateUnsafe, target, root)
	}
	fd, err := unix.Open(root, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC, 0)
	if err != nil {
		return nil, fmt.Errorf("open run root %q: %w", root, err)
	}
	relative, err := filepath.Rel(root, target)
	if err != nil || relative == ".." || strings.HasPrefix(relative, ".."+string(os.PathSeparator)) {
		_ = unix.Close(fd)

		return nil, fmt.Errorf("%w: run directory %q is outside %q", errRunStateUnsafe, target, root)
	}
	for _, component := range strings.Split(relative, string(os.PathSeparator)) {
		if component == "" || component == "." {
			continue
		}
		if component == ".." {
			_ = unix.Close(fd)

			return nil, fmt.Errorf("%w: run directory %q escapes %q", errRunStateUnsafe, target, root)
		}
		next, openErr := unix.Openat(
			fd,
			component,
			unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC,
			0,
		)
		_ = unix.Close(fd)
		if openErr != nil {
			if errors.Is(openErr, unix.ELOOP) || errors.Is(openErr, unix.ENOTDIR) {
				return nil, fmt.Errorf("%w: run directory component %q is not a real directory", errRunStateUnsafe, component)
			}

			return nil, fmt.Errorf("open run directory %q: %w", target, openErr)
		}
		fd = next
	}

	return os.NewFile(uintptr(fd), target), nil
}

func validRunChildName(name string) error {
	if name == "" || name == "." || name == ".." || strings.ContainsRune(name, '/') ||
		strings.ContainsRune(name, 0) || filepath.Base(name) != name {
		return fmt.Errorf("%w: invalid run file name %q", errRunStateUnsafe, name)
	}

	return nil
}

// openRegular opens or exclusively creates one regular run file and verifies
// its inode before any truncation. Existing symlinks, non-regular entries and
// multiply linked inodes are refused with an unsafe-run-state error.
func (h *runDirHandle) openRegular(name string, mode os.FileMode) (*os.File, bool, error) {
	if err := validRunChildName(name); err != nil {
		return nil, false, err
	}
	logical := filepath.Clean(filepath.Join(h.path, name))
	root := filepath.Clean(h.path)
	rootPrefix := root + string(os.PathSeparator)
	if root == string(os.PathSeparator) {
		rootPrefix = root
	}
	if !strings.HasPrefix(logical, rootPrefix) {
		return nil, false, fmt.Errorf("%w: run file %q is outside %q", errRunStateUnsafe, logical, root)
	}

	fd, err := unix.Openat(
		h.fd(),
		name,
		unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC,
		uint32(mode.Perm()),
	)
	created := false
	if err == nil {
		created = true
	} else {
		if !errors.Is(err, unix.EEXIST) {
			if errors.Is(err, unix.ELOOP) {
				return nil, false, fmt.Errorf("%w: run file %q is a symlink", errRunStateUnsafe, logical)
			}

			return nil, false, fmt.Errorf("open run file %q: %w", logical, err)
		}
		fd, err = unix.Openat(
			h.fd(),
			name,
			unix.O_WRONLY|unix.O_NOFOLLOW|unix.O_CLOEXEC|unix.O_NONBLOCK,
			0,
		)
		if err != nil {
			if errors.Is(err, unix.ELOOP) {
				return nil, false, fmt.Errorf("%w: run file %q is a symlink", errRunStateUnsafe, logical)
			}

			return nil, false, fmt.Errorf("%w: run file %q is not a usable regular file: %v", errRunStateUnsafe, logical, err)
		}
	}

	file := os.NewFile(uintptr(fd), logical)
	var stat unix.Stat_t
	if statErr := unix.Fstat(fd, &stat); statErr != nil {
		_ = file.Close()

		return nil, false, fmt.Errorf("stat run file %q: %w", logical, statErr)
	}
	if stat.Mode&unix.S_IFMT != unix.S_IFREG {
		_ = file.Close()

		return nil, false, fmt.Errorf("%w: run file %q is not a regular file", errRunStateUnsafe, logical)
	}
	if stat.Nlink != 1 {
		_ = file.Close()

		return nil, false, fmt.Errorf("%w: run file %q has %d hard links", errRunStateUnsafe, logical, stat.Nlink)
	}

	return file, created, nil
}

func (h *runDirHandle) lstatChild(name string) (unix.Stat_t, error) {
	if err := validRunChildName(name); err != nil {
		return unix.Stat_t{}, err
	}
	var stat unix.Stat_t
	if err := unix.Fstatat(h.fd(), name, &stat, unix.AT_SYMLINK_NOFOLLOW); err != nil {
		return unix.Stat_t{}, err
	}

	return stat, nil
}

// validateTarget verifies a path an external tool is about to create or reuse.
// It returns exists=true only for a single-link regular file.
func (h *runDirHandle) validateTarget(name string) (bool, error) {
	stat, err := h.lstatChild(name)
	if errors.Is(err, unix.ENOENT) {
		return false, nil
	}
	if err != nil {
		return false, fmt.Errorf("stat run file %q: %w", filepath.Join(h.path, name), err)
	}
	logical := filepath.Join(h.path, name)
	if stat.Mode&unix.S_IFMT == unix.S_IFLNK {
		return false, fmt.Errorf("%w: run file %q is a symlink", errRunStateUnsafe, logical)
	}
	if stat.Mode&unix.S_IFMT != unix.S_IFREG {
		return false, fmt.Errorf("%w: run file %q is not a regular file", errRunStateUnsafe, logical)
	}
	if stat.Nlink != 1 {
		return false, fmt.Errorf("%w: run file %q has %d hard links", errRunStateUnsafe, logical, stat.Nlink)
	}

	return true, nil
}

// openPinnedChild opens a child as an O_PATH descriptor without following a
// final symlink, and verifies it is a single-link regular file.
func (h *runDirHandle) openPinnedRegular(name string) (int, unix.Stat_t, error) {
	if err := validRunChildName(name); err != nil {
		return -1, unix.Stat_t{}, err
	}
	fd, err := unix.Openat(h.fd(), name, unix.O_PATH|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		return -1, unix.Stat_t{}, err
	}
	var stat unix.Stat_t
	if statErr := unix.Fstat(fd, &stat); statErr != nil {
		_ = unix.Close(fd)

		return -1, unix.Stat_t{}, statErr
	}
	logical := filepath.Join(h.path, name)
	if stat.Mode&unix.S_IFMT == unix.S_IFLNK {
		_ = unix.Close(fd)

		return -1, unix.Stat_t{}, fmt.Errorf("%w: run file %q is a symlink", errRunStateUnsafe, logical)
	}
	if stat.Mode&unix.S_IFMT != unix.S_IFREG {
		_ = unix.Close(fd)

		return -1, unix.Stat_t{}, fmt.Errorf("%w: run file %q is not a regular file", errRunStateUnsafe, logical)
	}
	if stat.Nlink != 1 {
		_ = unix.Close(fd)

		return -1, unix.Stat_t{}, fmt.Errorf("%w: run file %q has %d hard links", errRunStateUnsafe, logical, stat.Nlink)
	}

	return fd, stat, nil
}

// writeFile securely creates or replaces one run file with exact mode and
// identity applied through the open descriptor, never by reopening its path.
func (h *runDirHandle) writeFile(
	name string,
	data []byte,
	mode os.FileMode,
	identity labIdentity,
	attempt *startAttempt,
) error {
	file, created, err := h.openRegular(name, mode)
	if err != nil {
		return err
	}
	if created {
		attempt.trackCreated(name)
	}
	logical := filepath.Join(h.path, name)
	if err := applyRunFileIdentity(file, logical, identity, mode); err != nil {
		_ = file.Close()

		return err
	}
	if err := unix.Ftruncate(int(file.Fd()), 0); err != nil {
		_ = file.Close()

		return fmt.Errorf("truncate run file %q: %w", logical, err)
	}
	written := 0
	for written < len(data) {
		count, writeErr := file.Write(data[written:])
		if writeErr != nil {
			_ = file.Close()

			return fmt.Errorf("write run file %q: %w", logical, writeErr)
		}
		if count == 0 {
			_ = file.Close()

			return fmt.Errorf("write run file %q: short write", logical)
		}
		written += count
	}
	if err := file.Close(); err != nil {
		return fmt.Errorf("close run file %q: %w", logical, err)
	}

	return nil
}

// openLog securely creates or truncates one engine log and returns the open
// descriptor for the engine's stderr/stdout. Type, link count, mode and
// ownership are all checked/applied through that descriptor before truncation.
func (h *runDirHandle) openLog(
	name string,
	mode os.FileMode,
	identity labIdentity,
	attempt *startAttempt,
) (*os.File, error) {
	file, created, err := h.openRegular(name, mode)
	if err != nil {
		return nil, err
	}
	if created {
		attempt.trackCreated(name)
	}
	logical := filepath.Join(h.path, name)
	if err := applyRunFileIdentity(file, logical, identity, mode); err != nil {
		_ = file.Close()

		return nil, err
	}
	if err := unix.Ftruncate(int(file.Fd()), 0); err != nil {
		_ = file.Close()

		return nil, fmt.Errorf("truncate run log %q: %w", logical, err)
	}

	return file, nil
}

// ownExistingRunFile applies ownership to an external tool's output through a
// pinned descriptor. A missing output is ignored for unit runners that stub
// the tool; any symlink, non-regular entry or hard link fails closed.
func (h *runDirHandle) ownExistingRunFile(name string, identity labIdentity) error {
	fd, _, err := h.openPinnedRegular(name)
	if errors.Is(err, unix.ENOENT) {
		return nil
	}
	if err != nil {
		return err
	}
	defer func() { _ = unix.Close(fd) }()

	return ownPinnedDescriptor(fd, filepath.Join(h.path, name), identity)
}

func applyRunFileIdentity(file *os.File, logical string, identity labIdentity, mode os.FileMode) error {
	if identity.UID != 0 || identity.GID != 0 {
		if err := setPinnedOwner(int(file.Fd()), logical, int(identity.UID), int(identity.GID)); err != nil {
			if os.Geteuid() == 0 {
				return fmt.Errorf("own %q: %w", logical, err)
			}
			if !errors.Is(err, syscall.EPERM) && !errors.Is(err, syscall.EACCES) {
				return fmt.Errorf("own %q: %w", logical, err)
			}
		}
	}
	if err := setPinnedMode(int(file.Fd()), logical, mode); err != nil {
		return fmt.Errorf("set mode on %q: %w", logical, err)
	}

	return nil
}

func ownPinnedDescriptor(fd int, logical string, identity labIdentity) error {
	if identity.UID == 0 && identity.GID == 0 {
		return nil
	}
	if err := setPinnedOwner(fd, logical, int(identity.UID), int(identity.GID)); err != nil {
		if os.Geteuid() == 0 {
			return fmt.Errorf("own %q: %w", logical, err)
		}
		if !errors.Is(err, syscall.EPERM) && !errors.Is(err, syscall.EACCES) {
			return fmt.Errorf("own %q: %w", logical, err)
		}
	}

	return nil
}

// testHookOverridden reports whether a test replaced one of the package-level
// path hooks. Production always takes the descriptor-pinned branch; injected
// tests keep working with the logical path argument.
func testHookOverridden(current, original any) bool {
	return reflect.ValueOf(current).Pointer() != reflect.ValueOf(original).Pointer()
}

func setPinnedMode(fd int, logical string, mode os.FileMode) error {
	if testHookOverridden(chmodFile, os.Chmod) {
		return chmodFile(logical, mode)
	}

	return os.Chmod(fmt.Sprintf("/proc/self/fd/%d", fd), mode)
}

func setPinnedOwner(fd int, logical string, uid, gid int) error {
	if testHookOverridden(lchownFile, os.Lchown) {
		return lchownFile(logical, uid, gid)
	}

	return os.Chown(fmt.Sprintf("/proc/self/fd/%d", fd), uid, gid)
}

type startAttempt struct {
	createdFiles map[string]struct{}
	stateExisted bool
}

func newStartAttempt(m *Manager, spec Spec) *startAttempt {
	attempt := &startAttempt{createdFiles: map[string]struct{}{}}
	if m == nil {
		return attempt
	}
	stateRoot := filepath.Clean(m.stateRoot())
	stateRootPrefix := stateRoot + string(os.PathSeparator)
	if stateRoot == string(os.PathSeparator) {
		stateRootPrefix = stateRoot
	}
	statePath := filepath.Clean(m.statePathFor(spec.ID, spec.LabID))
	if statePath == stateRoot {
		attempt.stateExisted = true
		return attempt
	}
	if !strings.HasPrefix(statePath, stateRootPrefix) {
		attempt.stateExisted = true
		return attempt
	}
	_, err := os.Lstat(statePath)
	if err == nil || !errors.Is(err, os.ErrNotExist) {
		attempt.stateExisted = true
	}

	return attempt
}

func (a *startAttempt) trackCreated(name string) {
	if a == nil {
		return
	}
	if validRunChildName(name) != nil {
		return
	}
	if a.createdFiles == nil {
		a.createdFiles = map[string]struct{}{}
	}
	a.createdFiles[name] = struct{}{}
}

// removeCreatedFiles removes only entries this start attempt created, relative
// to the pinned run directory. Pre-existing artifacts (generated disks, logs,
// planted links) are never touched. A non-missing error fails closed.
func (m *Manager) removeCreatedFiles(spec Spec, runDir string, attempt *startAttempt) error {
	if attempt == nil || len(attempt.createdFiles) == 0 {
		return nil
	}
	handle, err := m.openRunDirHandle(spec, runDir)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil
		}

		return err
	}
	defer handle.close()
	for name := range attempt.createdFiles {
		if err := validRunChildName(name); err != nil {
			return err
		}
		unlinkErr := unix.Unlinkat(handle.fd(), name, 0)
		if unlinkErr != nil && !errors.Is(unlinkErr, unix.ENOENT) {
			return fmt.Errorf("remove created run file %q: %w", filepath.Join(handle.path, name), unlinkErr)
		}
	}

	return nil
}
