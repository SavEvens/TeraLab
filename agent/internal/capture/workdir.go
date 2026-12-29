// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"syscall"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"golang.org/x/sys/unix"
)

const (
	// captureRootName is the single, stable base directory created once under
	// the agent's private temp root. It is root/agent-owned 0711 so a bare lab
	// UID can traverse it to reach its own session directory but cannot list or
	// create entries in it.
	captureRootName   = "teralab-capture"
	captureRootMode   = 0o711
	captureWorkPrefix = "capture-"
)

// workDirOwnershipOps isolates the privileged ownership operations on an
// already-open directory handle. Production uses the real fchmod/fchown/fstat
// syscalls; unprivileged tests inject success/failure without root.
type workDirOwnershipOps struct {
	chmod func(*os.File, os.FileMode) error
	chown func(*os.File, int, int) error
	owner func(*os.File) (uint32, uint32, error)
}

func defaultWorkDirOwnershipOps() workDirOwnershipOps {
	return workDirOwnershipOps{
		chmod: func(file *os.File, mode os.FileMode) error {
			return file.Chmod(mode)
		},
		chown: func(file *os.File, uid, gid int) error {
			return file.Chown(uid, gid)
		},
		owner: fileOwnerIDs,
	}
}

func fileOwnerIDs(file *os.File) (uint32, uint32, error) {
	info, err := file.Stat()
	if err != nil {
		return 0, 0, err
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, 0, errors.New("capture work directory ownership is unavailable")
	}
	return stat.Uid, stat.Gid, nil
}

func withDefaultWorkDirOps(ops workDirOwnershipOps) workDirOwnershipOps {
	defaults := defaultWorkDirOwnershipOps()
	if ops.chmod == nil {
		ops.chmod = defaults.chmod
	}
	if ops.chown == nil {
		ops.chown = defaults.chown
	}
	if ops.owner == nil {
		ops.owner = defaults.owner
	}
	return ops
}

// captureBaseMu serializes first-time base creation so concurrent captures do
// not observe a partially initialized base between mkdirat and chmod.
var captureBaseMu sync.Mutex

func openCaptureTempParent() (*os.File, error) {
	parent := os.TempDir()
	if !filepath.IsAbs(parent) {
		return nil, fmt.Errorf("capture temp parent %q is not absolute", parent)
	}
	fd, err := unix.Open(parent, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		return nil, fmt.Errorf("open capture temp parent %q: %w", parent, err)
	}
	return os.NewFile(uintptr(fd), parent), nil
}

func validateCaptureBase(base *os.File, ops workDirOwnershipOps) error {
	ops = withDefaultWorkDirOps(ops)
	info, err := base.Stat()
	if err != nil {
		return fmt.Errorf("stat capture temp root: %w", err)
	}
	if info.Mode()&os.ModeSymlink != 0 || !info.IsDir() {
		return fmt.Errorf("capture temp root is not a real directory")
	}
	if info.Mode().Perm() != captureRootMode {
		return fmt.Errorf("capture temp root mode is %o, want %o", info.Mode().Perm(), captureRootMode)
	}
	uid, gid, err := ops.owner(base)
	if err != nil {
		return fmt.Errorf("capture temp root ownership is unavailable: %w", err)
	}
	if int(uid) != os.Geteuid() || int(gid) != os.Getegid() {
		return fmt.Errorf("capture temp root owner %d:%d is not trusted %d:%d",
			uid, gid, os.Geteuid(), os.Getegid())
	}
	return nil
}

// ensureCaptureBase creates the base once or validates the existing one using
// a no-follow descriptor opened relative to the temp parent. A symlink, wrong
// type, unsafe mode or foreign owner is refused without modifying its target.
func ensureCaptureBase(ops workDirOwnershipOps) (*os.File, error) {
	ops = withDefaultWorkDirOps(ops)
	captureBaseMu.Lock()
	defer captureBaseMu.Unlock()

	parent, err := openCaptureTempParent()
	if err != nil {
		return nil, err
	}
	defer parent.Close()
	parentFD := int(parent.Fd())

	mkdirErr := unix.Mkdirat(parentFD, captureRootName, captureRootMode)
	created := mkdirErr == nil
	if mkdirErr != nil && !errors.Is(mkdirErr, syscall.EEXIST) {
		return nil, fmt.Errorf("create capture temp root: %w", mkdirErr)
	}
	fd, err := unix.Openat(parentFD, captureRootName,
		unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		if created {
			_ = unix.Unlinkat(parentFD, captureRootName, unix.AT_REMOVEDIR)
		}
		return nil, fmt.Errorf("open capture temp root: %w", err)
	}
	base := os.NewFile(uintptr(fd), captureTempRoot())
	fail := func(err error) (*os.File, error) {
		_ = base.Close()
		if created {
			_ = unix.Unlinkat(parentFD, captureRootName, unix.AT_REMOVEDIR)
		}
		return nil, err
	}
	if created {
		if err := ops.chmod(base, captureRootMode); err != nil {
			return fail(fmt.Errorf("set capture temp root mode: %w", err))
		}
	}
	if err := validateCaptureBase(base, ops); err != nil {
		return fail(err)
	}
	return base, nil
}

func openExistingCaptureBase() (*os.File, error) {
	captureBaseMu.Lock()
	defer captureBaseMu.Unlock()

	parent, err := openCaptureTempParent()
	if err != nil {
		return nil, err
	}
	defer parent.Close()
	fd, err := unix.Openat(int(parent.Fd()), captureRootName,
		unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		return nil, fmt.Errorf("open capture temp root: %w", err)
	}
	base := os.NewFile(uintptr(fd), captureTempRoot())
	if err := validateCaptureBase(base, defaultWorkDirOwnershipOps()); err != nil {
		_ = base.Close()
		return nil, err
	}
	return base, nil
}

func captureSessionName(path string) (string, error) {
	if path == "" {
		return "", errors.New("empty capture work directory path")
	}
	base := captureTempRoot()
	if filepath.Dir(path) != base {
		return "", fmt.Errorf("capture work directory %q is outside %q", path, base)
	}
	name := filepath.Base(path)
	if !strings.HasPrefix(name, captureWorkPrefix) {
		return "", fmt.Errorf("capture work directory %q is not a session entry", path)
	}
	id := strings.TrimPrefix(name, captureWorkPrefix)
	if !validCaptureID(id) {
		return "", fmt.Errorf("capture work directory %q has an invalid session id", path)
	}
	return name, nil
}

// prepareWorkDir creates one exclusive per-capture directory relative to the
// verified base descriptor, then sets and verifies its mode and ownership via
// the opened child descriptor. Any failure removes only the entry it created.
func prepareWorkDir(path string, target engine.CaptureTarget) error {
	return prepareWorkDirWithOps(path, target, defaultWorkDirOwnershipOps())
}

func prepareWorkDirWithOps(path string, target engine.CaptureTarget, ops workDirOwnershipOps) error {
	ops = withDefaultWorkDirOps(ops)
	name, err := captureSessionName(path)
	if err != nil {
		return err
	}
	base, err := ensureCaptureBase(ops)
	if err != nil {
		return err
	}
	defer base.Close()
	baseFD := int(base.Fd())

	if err := unix.Mkdirat(baseFD, name, captureWorkMode); err != nil {
		if errors.Is(err, syscall.EEXIST) {
			return fmt.Errorf("capture work directory %q already exists", name)
		}
		return fmt.Errorf("create capture work directory: %w", err)
	}
	removeCreated := func() {
		_ = unix.Unlinkat(baseFD, name, unix.AT_REMOVEDIR)
	}
	fd, err := unix.Openat(baseFD, name,
		unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		removeCreated()
		return fmt.Errorf("open capture work directory: %w", err)
	}
	child := os.NewFile(uintptr(fd), path)
	fail := func(err error) error {
		_ = child.Close()
		removeCreated()
		return err
	}
	if err := ops.chmod(child, captureWorkMode); err != nil {
		return fail(fmt.Errorf("set capture work directory mode: %w", err))
	}
	if target.LabUID > 0 {
		if err := ops.chown(child, int(target.LabUID), int(target.LabGID)); err != nil {
			return fail(fmt.Errorf("own capture work directory: %w", err))
		}
	}
	if err := verifyCaptureWorkDir(child, target, ops); err != nil {
		return fail(err)
	}
	if err := child.Close(); err != nil {
		removeCreated()
		return fmt.Errorf("close capture work directory: %w", err)
	}
	return nil
}

func verifyCaptureWorkDir(child *os.File, target engine.CaptureTarget, ops workDirOwnershipOps) error {
	info, err := child.Stat()
	if err != nil {
		return fmt.Errorf("stat capture work directory: %w", err)
	}
	if info.Mode()&os.ModeSymlink != 0 || !info.IsDir() {
		return errors.New("capture work directory is not a real directory")
	}
	if info.Mode().Perm() != captureWorkMode {
		return fmt.Errorf("capture work directory mode is %o, want %o", info.Mode().Perm(), captureWorkMode)
	}
	uid, gid, err := ops.owner(child)
	if err != nil {
		return fmt.Errorf("read capture work directory ownership: %w", err)
	}
	expectedUID, expectedGID := uint32(os.Geteuid()), uint32(os.Getegid())
	if target.LabUID > 0 {
		expectedUID, expectedGID = target.LabUID, target.LabGID
	}
	if uid != expectedUID || gid != expectedGID {
		return fmt.Errorf("capture work directory owner %d:%d, want %d:%d",
			uid, gid, expectedUID, expectedGID)
	}
	return nil
}

// cleanupWorkDir removes only one validated capture session directory. It
// never removes the stable base or follows links, so concurrent sessions and
// unrelated paths are protected.
func cleanupWorkDir(path string) {
	_ = cleanupWorkDirSafe(path)
}

func cleanupWorkDirSafe(path string) error {
	name, err := captureSessionName(path)
	if err != nil {
		return err
	}
	base, err := openExistingCaptureBase()
	if err != nil {
		return err
	}
	defer base.Close()
	baseFD := int(base.Fd())

	fd, err := unix.Openat(baseFD, name,
		unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		return fmt.Errorf("open capture work directory: %w", err)
	}
	dir := os.NewFile(uintptr(fd), path)
	info, err := dir.Stat()
	if err != nil {
		_ = dir.Close()
		return fmt.Errorf("stat capture work directory: %w", err)
	}
	if info.Mode()&os.ModeSymlink != 0 || !info.IsDir() {
		_ = dir.Close()
		return errors.New("capture work directory is not a real directory")
	}
	entries, err := dir.Readdirnames(-1)
	if err != nil {
		_ = dir.Close()
		return fmt.Errorf("list capture work directory: %w", err)
	}
	for _, entry := range entries {
		if entry == "." || entry == ".." {
			continue
		}
		if err := removeCaptureEntryAt(fd, entry); err != nil {
			_ = dir.Close()
			return err
		}
	}
	if err := dir.Close(); err != nil {
		return fmt.Errorf("close capture work directory: %w", err)
	}
	if err := unix.Unlinkat(baseFD, name, unix.AT_REMOVEDIR); err != nil {
		return fmt.Errorf("remove capture work directory: %w", err)
	}
	return nil
}

func removeCaptureEntryAt(parentFD int, name string) error {
	var stat unix.Stat_t
	if err := unix.Fstatat(parentFD, name, &stat, unix.AT_SYMLINK_NOFOLLOW); err != nil {
		if errors.Is(err, syscall.ENOENT) {
			return nil
		}
		return fmt.Errorf("stat capture work entry: %w", err)
	}
	if stat.Mode&unix.S_IFMT == unix.S_IFDIR {
		fd, err := unix.Openat(parentFD, name,
			unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
		if err != nil {
			return fmt.Errorf("open capture work subdirectory: %w", err)
		}
		dir := os.NewFile(uintptr(fd), name)
		entries, err := dir.Readdirnames(-1)
		if err != nil {
			_ = dir.Close()
			return fmt.Errorf("list capture work subdirectory: %w", err)
		}
		for _, entry := range entries {
			if entry == "." || entry == ".." {
				continue
			}
			if err := removeCaptureEntryAt(fd, entry); err != nil {
				_ = dir.Close()
				return err
			}
		}
		if err := dir.Close(); err != nil {
			return fmt.Errorf("close capture work subdirectory: %w", err)
		}
		if err := unix.Unlinkat(parentFD, name, unix.AT_REMOVEDIR); err != nil && !errors.Is(err, syscall.ENOENT) {
			return fmt.Errorf("remove capture work subdirectory: %w", err)
		}
		return nil
	}
	if err := unix.Unlinkat(parentFD, name, 0); err != nil && !errors.Is(err, syscall.ENOENT) {
		return fmt.Errorf("remove capture work entry: %w", err)
	}
	return nil
}
