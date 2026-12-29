// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"golang.org/x/sys/unix"
)

// errStateRegistryUnavailable marks a state-validation failure caused by the
// uid registry itself rather than by the record. Such a record may be valid, so
// it must be left untouched: never quarantined, signalled or deleted.
var errStateRegistryUnavailable = errors.New("per-lab uid registry unavailable")

// labIdentity is the credential a lab's engines run as. In per-lab mode Slot is
// the numeric pool slot (>= 0); the rollback path uses the shared VMUser and
// Slot is -1.
type labIdentity struct {
	Key    string
	Slot   int
	UID    uint32
	GID    uint32
	Groups []uint32
	PerLab bool
}

// apply installs the credential and process group on a prepared engine
// command. A zero uid means the rollback mode was configured without a VM user
// (AllowRootVM); the command is then left unprivileged-by-configuration, exactly
// as stage 1 did.
func (i labIdentity) apply(command *exec.Cmd) {
	attribute := &syscall.SysProcAttr{Setpgid: true}
	if i.UID > 0 || i.GID > 0 {
		attribute.Credential = &syscall.Credential{
			Uid:    i.UID,
			Gid:    i.GID,
			Groups: append([]uint32(nil), i.Groups...),
		}
	}
	command.SysProcAttr = attribute
}

// labUIDKey derives the registry key from the lab's run-directory component.
// A node without a lab gets its own slot so it never shares a uid with an
// unrelated lab-less node; real labs always use shortPathComponent(labID).
func labUIDKey(labID, nodeID string) string {
	if labID != "" {
		return shortPathComponent(labID)
	}

	return "node:" + shortPathComponent(nodeID)
}

// legacyIdentity is the stage-1 shared identity used when per-lab uids are
// disabled and by callers that only need a stable command credential (tests).
func (m *Manager) legacyIdentity() labIdentity {
	return labIdentity{
		Slot:   -1,
		UID:    m.cfg.VMUID,
		GID:    m.cfg.VMGID,
		Groups: append([]uint32(nil), m.cfg.VMGroups...),
	}
}

// labIdentityFor resolves the identity for a node start. In per-lab mode it
// allocates (or reuses) a slot under the root-owned registry; allocation
// failures wrap ErrEngineUnavailable and never fall back to the shared user.
func (m *Manager) labIdentityFor(spec Spec) (labIdentity, error) {
	if !m.cfg.PerLabUID {
		return m.legacyIdentity(), nil
	}
	if err := m.perLabUIDFailure(); err != nil {
		return labIdentity{}, err
	}
	if m.uidRegistry == nil {
		return labIdentity{}, fmt.Errorf("%w: per-lab uid registry is not configured", ErrEngineUnavailable)
	}
	key := labUIDKey(spec.LabID, spec.ID)
	entry, err := m.uidRegistry.allocate(key, spec.LabID, time.Now())
	if err != nil {
		return labIdentity{}, err
	}

	return labIdentity{
		Key:    key,
		Slot:   entry.Slot,
		UID:    entry.UID,
		GID:    entry.GID,
		Groups: m.supplementaryGroups(),
		PerLab: true,
	}, nil
}

// supplementaryGroups returns the deduplicated non-primary groups every engine
// needs: the shared image-store group (when configured) and the /dev/kvm group
// (when the device exists). Device ownership is read from the inode, so no
// named account or passwd entry is required.
func (m *Manager) supplementaryGroups() []uint32 {
	groups := make([]uint32, 0, 2)
	if m.cfg.ImageGID != 0 {
		groups = append(groups, m.cfg.ImageGID)
	}
	if gid, ok := deviceGID("/dev/kvm"); ok {
		groups = append(groups, gid)
	}

	return dedupeGIDs(groups)
}

func deviceGID(path string) (uint32, bool) {
	info, err := os.Stat(path)
	if err != nil {
		return 0, false
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, false
	}

	return stat.Gid, true
}

func dedupeGIDs(values []uint32) []uint32 {
	if len(values) == 0 {
		return nil
	}
	seen := make(map[uint32]bool, len(values))
	result := make([]uint32, 0, len(values))
	for _, value := range values {
		if seen[value] {
			continue
		}
		seen[value] = true
		result = append(result, value)
	}

	return result
}

// prepareLabUIDs validates the registry at startup. A corrupt registry does not
// stop the agent (stop/wipe/status must keep working) but every lab start then
// fails closed until an operator fixes or removes the file.
func (m *Manager) prepareLabUIDs() error {
	if !m.cfg.PerLabUID || m.uidRegistry == nil {
		return nil
	}
	err := m.uidRegistry.validate()

	m.uidFailureMu.Lock()
	m.uidFailure = err
	m.uidFailureMu.Unlock()

	return err
}

func (m *Manager) perLabUIDFailure() error {
	m.uidFailureMu.Lock()
	defer m.uidFailureMu.Unlock()
	if m.uidFailure == nil {
		return nil
	}

	return fmt.Errorf("%w: per-lab uid registry is invalid: %v", ErrEngineUnavailable, m.uidFailure)
}

// releaseLab returns the lab's slot after its run subtree is gone. It shares
// releaseLabSlot so a uid that a still-running process holds is never reused.
func (m *Manager) releaseLab(labID string) {
	if !m.cfg.PerLabUID || labID == "" || m.uidRegistry == nil {
		return
	}
	m.releaseLabSlot(labUIDKey(labID, ""))
}

// releaseLabComponent releases a slot by run-directory component, which is what
// the reconcile sweep knows when it prunes a stale lab directory.
func (m *Manager) releaseLabComponent(component string) {
	if !m.cfg.PerLabUID || component == "" || m.uidRegistry == nil {
		return
	}
	m.releaseLabSlot(component)
	// A lab-less node directory also lives directly below RunDir and uses a
	// node-prefixed key.
	m.releaseLabSlot("node:" + component)
}

// releaseLabSlot frees one registry key only when no live process still runs
// with its uid. Removing the run directory does not stop an engine: if the uid
// is still held, the slot is deliberately leaked (and a warning logged) rather
// than reused by a new lab.
func (m *Manager) releaseLabSlot(key string) {
	entry, ok, err := m.uidRegistry.lookup(key)
	if err != nil || !ok {
		// An unreadable registry cannot be changed safely and an unknown key
		// has nothing to release.
		return
	}
	if m.uidInUse(entry.UID) {
		if m.logger != nil {
			m.logger.Warn(
				"leaving per-lab uid slot allocated: uid is still in use",
				"key", key,
				"uid", entry.UID,
			)
		}

		return
	}
	_ = m.uidRegistry.release(key)
}

// uidInUse reports whether any live process holds uid. It is a method so tests
// can inject a probe.
func (m *Manager) uidInUse(uid uint32) bool {
	if m.uidProbe != nil {
		return m.uidProbe(uid)
	}

	return processHoldsUID(uid)
}

// errRunStateUnsafe marks a failed start whose run tree could not be verified
// as real, contained, engine-owned directories. Cleanup and identity release
// fail closed in that case: an engine user may have planted a symlink or
// changed permissions, and the agent must not remove through it.
var errRunStateUnsafe = errors.New("run state cannot be verified safely")

// unsafeStartFailure reports an error that must block rollback. Permission,
// I/O and containment failures are never treated as "no run state".
func unsafeStartFailure(err error) bool {
	if err == nil {
		return false
	}

	return errors.Is(err, errRunStateUnsafe) ||
		errors.Is(err, os.ErrPermission) ||
		errors.Is(err, syscall.EACCES) ||
		errors.Is(err, syscall.EPERM) ||
		errors.Is(err, syscall.EIO)
}

// labStartLock returns the per-lab lock covering preparation, engine creation
// and failed-start cleanup. Lab-less nodes use their own key so they never
// block unrelated labs.
func (m *Manager) labStartLock(spec Spec) *sync.Mutex {
	key := labUIDKey(spec.LabID, spec.ID)
	m.startLocksMu.Lock()
	defer m.startLocksMu.Unlock()
	if m.startLocks == nil {
		m.startLocks = map[string]*sync.Mutex{}
	}
	lock := m.startLocks[key]
	if lock == nil {
		lock = &sync.Mutex{}
		m.startLocks[key] = lock
	}

	return lock
}

// rollbackFailedStart reclaims a node identity after a failed start. It is the
// compatibility wrapper for callers without a tracked start attempt.
func (m *Manager) rollbackFailedStart(spec Spec, runDir string, cause error) {
	m.rollbackFailedStartAttempt(spec, runDir, nil, cause)
}

// rollbackFailedStartAttempt reclaims a node identity after a failed start.
// Only files recorded as created by this attempt are removed, through a pinned
// run-directory descriptor; pre-existing generated disks, other run state and
// state records are retained, which keeps their uid reservation. A fresh
// attempt whose created files are removed leaves no partial run directory and
// releases its slot. Unsafe run state still fails closed and keeps the slot.
func (m *Manager) rollbackFailedStartAttempt(spec Spec, runDir string, attempt *startAttempt, cause error) {
	if attempt != nil {
		if err := m.removeCreatedFiles(spec, runDir, attempt); err != nil {
			m.warnRollback(spec, "cannot remove files created by the failed start; keeping the slot", err)
			return
		}
	}
	if unsafeStartFailure(cause) {
		m.warnRollback(spec, "run state is unsafe; keeping the slot", cause)
		return
	}
	if attempt != nil && !attempt.stateExisted {
		m.removeStatePath(m.statePathFor(spec.ID, spec.LabID))
	}
	if attempt == nil || !attempt.stateExisted {
		if err := m.removeFailedNodeDir(spec, runDir); err != nil {
			m.warnRollback(spec, "cannot remove the failed node directory; keeping the slot", err)
			return
		}
	}
	clear, err := m.failedStartRunStateClear(spec, runDir)
	if err != nil {
		m.warnRollback(spec, "cannot verify run state; keeping the slot", err)
		return
	}
	if !clear {
		m.warnRollback(spec, "run state remains; keeping the slot", nil)
		return
	}
	m.releaseNodeRunRoot(spec)
}

func (m *Manager) warnRollback(spec Spec, message string, cause error) {
	if m.logger == nil {
		return
	}
	if cause == nil {
		m.logger.Warn("failed start rollback", "id", spec.ID, "lab", spec.LabID, "reason", message)
		return
	}
	m.logger.Warn("failed start rollback", "id", spec.ID, "lab", spec.LabID, "reason", message, "error", cause)
}

// removeFailedNodeDir removes only the failed node's own empty real directory.
// It uses Lstat and resolved-path containment at every level, so a planted
// symlink, a foreign directory, preserved run state or an I/O error stops
// directory removal instead of deleting through the link or into a sibling
// lab. A non-empty directory is retained and keeps the uid reservation.
func (m *Manager) removeFailedNodeDir(spec Spec, runDir string) error {
	root := filepath.Clean(m.runRoot())
	rootPrefix := root + string(os.PathSeparator)
	if root == string(os.PathSeparator) {
		rootPrefix = root
	}
	resolvedRoot, err := filepath.EvalSymlinks(root)
	if err != nil {
		return fmt.Errorf("%w: resolve run root %q: %v", errRunStateUnsafe, root, err)
	}
	labRoot := filepath.Clean(m.labRunRoot(spec))
	if !pathWithinRoot(root, labRoot) {
		return fmt.Errorf("%w: lab run root %q is outside %q", errRunStateUnsafe, labRoot, root)
	}
	labInfo, err := os.Lstat(labRoot)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if labInfo.Mode()&os.ModeSymlink != 0 || !labInfo.IsDir() {
		return fmt.Errorf("%w: lab run root %q is not a real directory", errRunStateUnsafe, labRoot)
	}
	resolvedLab, err := filepath.EvalSymlinks(labRoot)
	if err != nil {
		return fmt.Errorf("%w: resolve lab run root %q: %v", errRunStateUnsafe, labRoot, err)
	}
	if !pathWithinRoot(resolvedRoot, resolvedLab) {
		return fmt.Errorf("%w: lab run root %q resolves outside %q", errRunStateUnsafe, labRoot, root)
	}

	node := runDir
	if node == "" {
		node = m.runDirFor(spec.ID, spec.LabID)
	}
	node = filepath.Clean(node)
	if !strings.HasPrefix(node, rootPrefix) {
		return fmt.Errorf("%w: node run directory %q is outside %q", errRunStateUnsafe, node, root)
	}
	if !pathWithinRoot(labRoot, node) {
		return fmt.Errorf("%w: node run directory %q is outside %q", errRunStateUnsafe, node, labRoot)
	}
	info, err := os.Lstat(node)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if info.Mode()&os.ModeSymlink != 0 || !info.IsDir() {
		return fmt.Errorf("%w: node run directory %q is not a real directory", errRunStateUnsafe, node)
	}
	resolvedNode, err := filepath.EvalSymlinks(node)
	if err != nil {
		return fmt.Errorf("%w: resolve node run directory %q: %v", errRunStateUnsafe, node, err)
	}
	if !pathWithinRoot(resolvedLab, resolvedNode) {
		return fmt.Errorf("%w: node run directory %q resolves outside %q", errRunStateUnsafe, node, labRoot)
	}

	removeErr := os.Remove(node)
	if errors.Is(removeErr, os.ErrNotExist) || errors.Is(removeErr, syscall.ENOTEMPTY) || errors.Is(removeErr, syscall.EEXIST) {
		return nil
	}

	return removeErr
}

// failedStartRunStateClear reports whether a failed start left no run state
// for this lab or node. A missing directory is safe; a symlink, a non-directory,
// a path outside the run root, a permission/IO error, a preserved state file
// (Docker's container association) or another node's directory is not.
func (m *Manager) failedStartRunStateClear(spec Spec, runDir string) (bool, error) {
	root := filepath.Clean(m.runRoot())
	labRoot := filepath.Clean(m.labRunRoot(spec))
	node := runDir
	if node == "" {
		node = m.runDirFor(spec.ID, spec.LabID)
	}
	node = filepath.Clean(node)
	if !pathWithinRoot(root, labRoot) || !pathWithinRoot(labRoot, node) {
		return false, fmt.Errorf("%w: run directories are outside the run root", errRunStateUnsafe)
	}
	resolvedRoot, err := filepath.EvalSymlinks(root)
	if err != nil {
		return false, fmt.Errorf("%w: resolve run root %q: %v", errRunStateUnsafe, root, err)
	}

	labMissing := false
	labInfo, err := os.Lstat(labRoot)
	if errors.Is(err, os.ErrNotExist) {
		labMissing = true
	} else if err != nil {
		return false, err
	} else {
		if labInfo.Mode()&os.ModeSymlink != 0 || !labInfo.IsDir() {
			return false, fmt.Errorf("%w: lab run root %q is not a real directory", errRunStateUnsafe, labRoot)
		}
		resolvedLab, resolveErr := filepath.EvalSymlinks(labRoot)
		if resolveErr != nil {
			return false, fmt.Errorf("%w: resolve lab run root %q: %v", errRunStateUnsafe, labRoot, resolveErr)
		}
		if !pathWithinRoot(resolvedRoot, resolvedLab) {
			return false, fmt.Errorf("%w: lab run root %q resolves outside %q", errRunStateUnsafe, labRoot, root)
		}
	}

	nodeMissing := false
	nodeInfo, err := os.Lstat(node)
	if errors.Is(err, os.ErrNotExist) {
		nodeMissing = true
	} else if err != nil {
		return false, err
	} else {
		if nodeInfo.Mode()&os.ModeSymlink != 0 || !nodeInfo.IsDir() {
			return false, fmt.Errorf("%w: node run directory %q is not a real directory", errRunStateUnsafe, node)
		}
		resolvedNode, resolveErr := filepath.EvalSymlinks(node)
		if resolveErr != nil {
			return false, fmt.Errorf("%w: resolve node run directory %q: %v", errRunStateUnsafe, node, resolveErr)
		}
		if !pathWithinRoot(resolvedRoot, resolvedNode) {
			return false, fmt.Errorf("%w: node run directory %q resolves outside %q", errRunStateUnsafe, node, root)
		}
		return false, nil
	}

	// A preserved state file is the Docker container association and must
	// keep its slot even when the run directory was removed.
	if _, err := os.Lstat(m.statePathFor(spec.ID, spec.LabID)); err == nil {
		return false, nil
	} else if !errors.Is(err, os.ErrNotExist) {
		return false, err
	}
	m.mu.Lock()
	tracked := m.nodes[spec.ID] != nil
	m.mu.Unlock()
	if tracked {
		return false, nil
	}
	if !nodeMissing {
		return false, nil
	}
	if !labMissing {
		entries, err := os.ReadDir(labRoot)
		if err != nil {
			return false, err
		}
		for _, entry := range entries {
			if entry.Name() != "tmp" {
				return false, nil
			}
		}
	}

	return true, nil
}

// labRunRoot is the lab's own subtree below RunDir. A lab-less node owns its
// node directory instead.
func (m *Manager) labRunRoot(spec Spec) string {
	if spec.LabID != "" {
		return filepath.Join(m.runRoot(), shortPathComponent(spec.LabID))
	}

	return m.runDirFor(spec.ID, "")
}

// privateTmpDir is the per-lab private tmp. Rollback mode keeps the stage-1
// environment (shared node run dir as HOME, no TMPDIR override).
func (m *Manager) privateTmpDir(spec Spec) string {
	if !m.cfg.PerLabUID {
		return ""
	}

	return filepath.Join(m.labRunRoot(spec), "tmp")
}

// engineHome is the engine HOME: the private tmp in per-lab mode, otherwise the
// node run directory as before.
func (m *Manager) engineHome(spec Spec, runDir string) string {
	if tmp := m.privateTmpDir(spec); tmp != "" {
		return tmp
	}

	return runDir
}

// engineEnvironment is the minimal engine environment plus the per-lab TMPDIR.
// The base list is engine-specific so rollback mode keeps exactly the stage-1
// environment; per-lab mode only switches HOME to the private tmp and adds
// TMPDIR.
func engineEnvironment(base []string, tmp string) []string {
	if tmp == "" {
		return base
	}

	return append(base, "TMPDIR="+tmp)
}

// tapOwner is the identity `ip tuntap add ... user` binds the tap to. The
// numeric uid form is accepted by iproute2 without a passwd entry; rollback
// mode keeps the configured account name.
func (m *Manager) tapOwner(identity labIdentity) string {
	if m.cfg.PerLabUID {
		return strconv.FormatUint(uint64(identity.UID), 10)
	}

	return m.cfg.VMUser
}

// createLabTap creates a tap owned by the lab identity and attaches it.
func (m *Manager) createLabTap(spec Spec, identity labIdentity, tap, bridge string) error {
	return m.net.CreateTapAs(tap, bridge, m.tapOwner(identity))
}

// chownAs applies the identity to one path through a pinned descriptor. A
// symlink is never followed or chowned. Errors are ignored because the agent
// may run unprivileged in tests; production paths report root failures through
// ownLabRunTree and the secure run-file writers.
func (m *Manager) chownAs(identity labIdentity, path string) {
	if identity.UID == 0 && identity.GID == 0 {
		return
	}
	fd, err := unix.Open(path, unix.O_PATH|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		return
	}
	defer func() { _ = unix.Close(fd) }()
	var stat unix.Stat_t
	if err := unix.Fstat(fd, &stat); err != nil {
		return
	}
	if stat.Mode&unix.S_IFMT == unix.S_IFLNK {
		return
	}
	_ = ownPinnedDescriptor(fd, path, identity)
}

// ownLabRunTree applies the ownership matrix to the lab's own run subtree only.
// Rollback mode keeps the stage-1 behaviour (lab and node directories); per-lab
// mode walks the whole subtree through directory-relative descriptors without
// following symlinks. Every mode and ownership change goes through the pinned
// inode descriptor, never a reopened path, so a racing lab uid cannot redirect
// it to another file or directory.
func (m *Manager) ownLabRunTree(spec Spec, identity labIdentity) error {
	runRoot := filepath.Clean(m.runRoot())
	labRoot := filepath.Clean(m.labRunRoot(spec))
	if labRoot == runRoot || !pathWithinRoot(runRoot, labRoot) {
		return fmt.Errorf("%w: refusing to own a path outside the lab run subtree: %s", errRunStateUnsafe, labRoot)
	}

	if !identity.PerLab {
		nodeDir := filepath.Clean(m.runDirFor(spec.ID, spec.LabID))
		if parent := filepath.Dir(nodeDir); parent != runRoot {
			if err := ownRunDirPath(runRoot, parent, identity); err != nil {
				return err
			}
		}
		return ownRunDirPath(runRoot, nodeDir, identity)
	}

	tmpDir := filepath.Clean(m.privateTmpDir(spec))
	labDescriptor, err := openDirRelative(runRoot, labRoot)
	if err != nil {
		return err
	}
	defer func() { _ = labDescriptor.Close() }()

	return ownRunDirDescriptor(labDescriptor, labRoot, tmpDir, identity)
}

func ownRunDirPath(runRoot, target string, identity labIdentity) error {
	descriptor, err := openDirRelative(runRoot, target)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil
		}
		return err
	}
	defer func() { _ = descriptor.Close() }()
	if err := ownTreeInode(int(descriptor.Fd()), target, 0, identity); err != nil {
		return err
	}

	return nil
}

func ownRunDirDescriptor(dirDescriptor *os.File, logical, tmpDir string, identity labIdentity) error {
	mode := os.FileMode(0o750)
	if filepath.Clean(logical) == filepath.Clean(tmpDir) {
		mode = 0o700
	}
	if err := ownTreeInode(int(dirDescriptor.Fd()), logical, mode, identity); err != nil {
		return err
	}
	names, err := dirDescriptor.Readdirnames(-1)
	if err != nil {
		return err
	}
	parentFD := int(dirDescriptor.Fd())
	for _, name := range names {
		if err := ownRunTreeChild(parentFD, name, filepath.Join(logical, name), tmpDir, identity); err != nil {
			return err
		}
	}

	return nil
}

func ownRunTreeChild(parentFD int, name, logical, tmpDir string, identity labIdentity) error {
	if err := validRunChildName(name); err != nil {
		return err
	}
	fd, err := unix.Openat(parentFD, name, unix.O_PATH|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		if errors.Is(err, unix.ENOENT) {
			return nil
		}
		if errors.Is(err, unix.ELOOP) || errors.Is(err, unix.ENOTDIR) {
			return fmt.Errorf("%w: run tree entry %q is not a real directory", errRunStateUnsafe, logical)
		}

		return fmt.Errorf("open run tree entry %q: %w", logical, err)
	}
	var stat unix.Stat_t
	if err := unix.Fstat(fd, &stat); err != nil {
		_ = unix.Close(fd)

		return fmt.Errorf("stat run tree entry %q: %w", logical, err)
	}
	kind := stat.Mode & unix.S_IFMT
	if kind == unix.S_IFLNK {
		// Never follow or change an engine-planted symlink.
		_ = unix.Close(fd)

		return nil
	}
	isDir := kind == unix.S_IFDIR
	mode := os.FileMode(0o640)
	switch {
	case isDir && filepath.Clean(logical) == filepath.Clean(tmpDir):
		mode = 0o700
	case isDir:
		mode = 0o750
	case kind == unix.S_IFSOCK:
		mode = 0o660
	}
	if err := ownTreeInode(fd, logical, mode, identity); err != nil {
		_ = unix.Close(fd)

		return err
	}
	if !isDir {
		_ = unix.Close(fd)

		return nil
	}
	childFD, err := unix.Openat(parentFD, name, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	_ = unix.Close(fd)
	if err != nil {
		if errors.Is(err, unix.ELOOP) || errors.Is(err, unix.ENOTDIR) {
			return fmt.Errorf("%w: run directory %q is not a real directory", errRunStateUnsafe, logical)
		}
		if errors.Is(err, unix.ENOENT) {
			return nil
		}

		return fmt.Errorf("open run directory %q: %w", logical, err)
	}
	logical = filepath.Clean(logical)
	if !strings.HasPrefix(logical, string(os.PathSeparator)) {
		_ = unix.Close(childFD)
		return fmt.Errorf("%w: run tree entry %q is not absolute", errRunStateUnsafe, logical)
	}
	child := os.NewFile(uintptr(childFD), logical)
	defer func() { _ = child.Close() }()

	return ownRunDirDescriptor(child, logical, tmpDir, identity)
}

func ownTreeInode(fd int, logical string, mode os.FileMode, identity labIdentity) error {
	var stat unix.Stat_t
	if err := unix.Fstat(fd, &stat); err != nil {
		return fmt.Errorf("stat %s: %w", logical, err)
	}
	if mode != 0 && os.FileMode(stat.Mode&0o777) != mode {
		if err := setPinnedMode(fd, logical, mode); err != nil {
			return fmt.Errorf("set mode on %s: %w", logical, err)
		}
	}
	if identity.UID == 0 && identity.GID == 0 {
		return nil
	}
	if uint32(stat.Uid) != identity.UID || uint32(stat.Gid) != identity.GID {
		if err := setPinnedOwner(fd, logical, int(identity.UID), int(identity.GID)); err != nil {
			if os.Geteuid() == 0 {
				return fmt.Errorf("own %s: %w", logical, err)
			}
			if !errors.Is(err, syscall.EPERM) && !errors.Is(err, syscall.EACCES) {
				return fmt.Errorf("own %s: %w", logical, err)
			}
		}
	}

	return nil
}

// lchownFile and chmodFile remain replaceable in tests so ownership containment
// and failure injection can be asserted without root. The default production
// path uses descriptor-pinned /proc/self/fd operations (see runfiles.go).
var (
	lchownFile = os.Lchown
	chmodFile  = os.Chmod
)

// releaseNodeRunRoot releases the identity of a wiped node. A lab keeps its
// slot while any node directory remains; a lab-less node releases its own slot
// as soon as its directory is gone.
func (m *Manager) releaseNodeRunRoot(spec Spec) {
	if spec.LabID != "" {
		m.dropEmptyLabRunDir(spec.LabID)

		return
	}
	if m.cfg.PerLabUID && m.uidRegistry != nil {
		m.releaseLabSlot(labUIDKey("", spec.ID))
	}
}

// labDirIsEmptyExceptTmp reports whether the lab run directory holds no node
// directory any more. The private tmp is the only entry the agent keeps.
func labDirIsEmptyExceptTmp(dir string) bool {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return false
	}
	for _, entry := range entries {
		if entry.Name() != "tmp" {
			return false
		}
	}

	return true
}

// dropEmptyLabRunDir removes the lab subtree once every node is gone and
// releases its uid slot. It only runs when the directory is below RunDir.
func (m *Manager) dropEmptyLabRunDir(labID string) {
	if labID == "" {
		return
	}
	runRoot := filepath.Clean(m.runRoot())
	runRootPrefix := runRoot + string(os.PathSeparator)
	if runRoot == string(os.PathSeparator) {
		runRootPrefix = runRoot
	}
	labDir := filepath.Join(runRoot, shortPathComponent(labID))
	if labDir == runRoot || !pathWithinRoot(runRoot, labDir) {
		return
	}
	if !strings.HasPrefix(labDir, runRootPrefix) {
		return
	}
	if _, err := os.Lstat(labDir); errors.Is(err, os.ErrNotExist) {
		// A failed preparation before the lab directory existed leaves no run
		// state, so the slot must not leak.
		m.releaseLab(labID)
		return
	} else if err != nil {
		return
	}
	if !labDirIsEmptyExceptTmp(labDir) {
		return
	}
	_ = os.RemoveAll(filepath.Join(labDir, "tmp"))
	if err := os.Remove(labDir); err != nil {
		return
	}
	m.releaseLab(labID)
}

// labUIDInPool reports whether uid belongs to the configured pool.
func (m *Manager) labUIDInPool(uid uint32) bool {
	if m.cfg.LabUIDSlots < 1 {
		return false
	}
	last := uint64(m.cfg.LabUIDFirst) + uint64(m.cfg.LabUIDSlots) - 1

	return uint64(uid) >= uint64(m.cfg.LabUIDFirst) && uint64(uid) <= last
}

// stateUIDValid validates a non-docker state record against the registry. It
// fails closed when the registry is corrupt or has no allocation for the lab.
func (m *Manager) stateUIDValid(state nodeState) error {
	key := labUIDKey(state.LabID, state.ID)
	entry, ok, err := m.uidRegistry.lookup(key)
	if err != nil {
		// A corrupt or unreadable registry says nothing about this record.
		// Tag it so reconciliation leaves the record untouched instead of
		// quarantining otherwise-valid state.
		return fmt.Errorf("%w: %v", errStateRegistryUnavailable, err)
	}
	if !ok {
		return fmt.Errorf("no per-lab uid allocation for %q", key)
	}
	if entry.LabID != state.LabID {
		return fmt.Errorf(
			"per-lab uid allocation for %q belongs to lab %q, not %q",
			key,
			entry.LabID,
			state.LabID,
		)
	}
	if entry.UID != state.UID || entry.GID != state.GID {
		return fmt.Errorf(
			"state record uid/gid %d/%d does not match the allocation %d/%d",
			state.UID,
			state.GID,
			entry.UID,
			entry.GID,
		)
	}

	return nil
}

// processUID reads the real uid from /proc/<pid>/status. The second result is
// false when the process is gone or the field is unavailable.
func processUID(pid int) (uint32, bool) {
	if pid <= 0 {
		return 0, false
	}
	data, err := os.ReadFile(filepath.Join("/proc", strconv.Itoa(pid), "status"))
	if err != nil {
		return 0, false
	}
	for _, line := range strings.Split(string(data), "\n") {
		if !strings.HasPrefix(line, "Uid:") {
			continue
		}
		fields := strings.Fields(line)
		if len(fields) < 2 {
			return 0, false
		}
		uid, err := strconv.ParseUint(fields[1], 10, 32)
		if err != nil {
			return 0, false
		}

		return uint32(uid), true
	}

	return 0, false
}

// processHoldsUID reports whether any live process runs with the real uid. It
// fails closed: when /proc cannot be read the uid is assumed to be in use, so a
// uid slot is never reused while its owner may still be running.
func processHoldsUID(uid uint32) bool {
	entries, err := os.ReadDir("/proc")
	if err != nil {
		return true
	}
	for _, entry := range entries {
		pid, err := strconv.Atoi(entry.Name())
		if err != nil || pid <= 0 {
			continue
		}
		if actual, ok := processUID(pid); ok && actual == uid {
			return true
		}
	}

	return false
}

// processMatchesState verifies the executable, start time and (in per-lab mode)
// the real uid of a recorded engine. A record that fails any check is never
// signalled.
func (m *Manager) processMatchesState(state nodeState) bool {
	if !processMatches(state.PID, state.Exe, state.StartTicks) {
		return false
	}
	if !m.cfg.PerLabUID || state.Engine == "docker" {
		return true
	}
	if state.UID == 0 {
		return false
	}
	actual, ok := processUID(state.PID)

	return ok && actual == state.UID
}

// cgroupLabDir is the per-lab cgroup parent under the configured root. The lab
// component makes a cgroup attributable to exactly one lab; lab-less nodes keep
// their cgroup directly under the root for backwards compatibility.
func (m *Manager) cgroupLabDir(labID string) string {
	root := m.cgroupRoot()
	if root == "" || labID == "" {
		return root
	}

	return filepath.Join(root, "lab-"+shortPathComponent(labID))
}

// cgroupNodePath is the node cgroup path for a spec.
func (m *Manager) cgroupNodePath(spec Spec) string {
	return filepath.Join(m.cgroupLabDir(spec.LabID), "node-"+spec.ID)
}
