#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# P2-SRC-001..020: source/git preflight refusals.
set -Eeuo pipefail

run_src() {
	# P2-SRC-001: a missing source tree is refused before any git work.
	p2_case_begin P2-SRC-001
	rm -rf -- "$P2_REPO"
	p2_deploy_dry
	p2_assert_refused P2-SRC-001 "missing source tree is refused" "source tree does not exist"

	# P2-SRC-002: a directory that is not a git checkout is refused.
	p2_case_begin P2-SRC-002
	p2_deploy_dry
	p2_assert_refused P2-SRC-002 "non-git source is refused" "source is not a git checkout"

	# P2-SRC-003: a detached HEAD is refused.
	p2_case_begin P2-SRC-003
	p2_clean_repo
	p2_attached_head "$P2_REPO" "$P2_HEAD"
	p2_deploy_dry
	p2_assert_refused P2-SRC-003 "detached HEAD is refused" "detached HEAD; check out the candidate branch"

	# P2-SRC-004: a dirty tracked tree is refused.
	p2_case_begin P2-SRC-004
	p2_clean_repo
	printf 'local\n' >>"$P2_REPO/api/a.txt"
	p2_deploy_dry
	p2_assert_refused P2-SRC-004 "dirty tracked tree is refused" "tracked tree is dirty"

	# P2-SRC-005: untracked build-relevant files are refused.
	p2_case_begin P2-SRC-005
	p2_clean_repo
	printf 'new\n' >"$P2_REPO/api/new-file.txt"
	p2_deploy_dry
	p2_assert_refused P2-SRC-005 "untracked build file is refused" "untracked build-relevant files"

	# P2-SRC-006: untracked files outside the build inputs are allowed.
	p2_case_begin P2-SRC-006
	p2_clean_repo
	mkdir -p "$P2_REPO/tests"
	printf 'notes\n' >"$P2_REPO/tests/notes.md"
	p2_deploy_dry
	p2_assert_allowed P2-SRC-006 "untracked non-build file is allowed" "DRY RUN preflight OK"

	# P2-SRC-007: a mismatched expected commit is refused.
	p2_case_begin P2-SRC-007
	p2_clean_repo
	p2_deploy_dry --expected-commit 0000000000000000000000000000000000000000
	p2_assert_refused P2-SRC-007 "wrong expected commit is refused" "but HEAD is"

	# P2-SRC-008: the matching expected commit is accepted and echoed.
	p2_case_begin P2-SRC-008
	p2_clean_repo
	p2_deploy_dry --expected-commit "$P2_HEAD"
	p2_assert_allowed P2-SRC-008 "matching expected commit is accepted" "expected commit: $P2_HEAD"

	# P2-SRC-009: a missing TERALAB_VERSION is refused.
	p2_case_begin P2-SRC-009
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_repo_commit "$P2_REPO" init main >/dev/null
	p2_deploy_dry
	p2_assert_refused P2-SRC-009 "missing TERALAB_VERSION is refused" "TERALAB_VERSION is missing"

	# P2-SRC-010: an empty TERALAB_VERSION is refused.
	p2_case_begin P2-SRC-010
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "TERALAB_VERSION" ""
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_repo_commit "$P2_REPO" init main >/dev/null
	p2_deploy_dry
	p2_assert_refused P2-SRC-010 "empty TERALAB_VERSION is refused" "TERALAB_VERSION is empty"

	# P2-SRC-011: an unreadable TERALAB_VERSION fails the preflight.
	p2_case_begin P2-SRC-011
	p2_clean_repo
	chmod 0000 "$P2_REPO/TERALAB_VERSION"
	p2_deploy_dry
	chmod 0644 "$P2_REPO/TERALAB_VERSION"
	p2_assert_refused P2-SRC-011 "unreadable TERALAB_VERSION is refused" "FAILED during preflight"

	# P2-SRC-012: an untracked TERALAB_VERSION is refused.
	p2_case_begin P2-SRC-012
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_repo_commit "$P2_REPO" init main >/dev/null
	printf '1.6.0\n' >"$P2_REPO/TERALAB_VERSION"
	p2_deploy_dry
	p2_assert_refused P2-SRC-012 "untracked TERALAB_VERSION is refused" "TERALAB_VERSION is not tracked by git"

	# P2-SRC-013: surrounding whitespace in TERALAB_VERSION is trimmed.
	p2_case_begin P2-SRC-013
	p2_clean_repo
	p2_repo_write "$P2_REPO" "TERALAB_VERSION" ' 1.6.0 
'
	p2_repo_commit "$P2_REPO" whitespace main >/dev/null
	p2_deploy_dry
	p2_assert_allowed P2-SRC-013 "version whitespace is trimmed" "version:         1.6.0"

	# P2-SRC-014: a tracked TERALAB_VERSION symlink is read through.
	p2_case_begin P2-SRC-014
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "version.txt" '1.6.0
'
	p2_repo_write_symlink "$P2_REPO" "TERALAB_VERSION" "version.txt"
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_repo_commit "$P2_REPO" init main >/dev/null
	p2_deploy_dry
	p2_assert_allowed P2-SRC-014 "tracked version symlink is read" "version:         1.6.0"

	# P2-SRC-015: a branch name with a slash is accepted.
	p2_case_begin P2-SRC-015
	p2_clean_repo
	p2_repo_commit "$P2_REPO" slash "feature/x" >/dev/null
	p2_deploy_dry
	p2_assert_allowed P2-SRC-015 "branch name with a slash is accepted" "feature/x"

	# P2-SRC-016: a branch name with unicode is accepted.
	p2_case_begin P2-SRC-016
	p2_clean_repo
	p2_repo_commit "$P2_REPO" unicode "feature/über" >/dev/null
	p2_deploy_dry
	p2_assert_allowed P2-SRC-016 "branch name with unicode is accepted" "feature/über"

	# P2-SRC-017: a shallow clone is accepted (there is no shallow guard).
	p2_case_begin P2-SRC-017
	p2_clean_repo
	printf '%s\n' "$P2_HEAD" >"$P2_REPO/.git/shallow"
	p2_deploy_dry
	p2_assert_allowed P2-SRC-017 "shallow clone is accepted" "DRY RUN preflight OK"

	# P2-SRC-018: a git worktree checkout is accepted.
	p2_case_begin P2-SRC-018
	p2_clean_repo
	git -C "$P2_REPO" update-ref refs/heads/wt "$P2_HEAD"
	git -C "$P2_REPO" worktree add -q "$P2_CASE/wt" wt
	# Normalise the checked-out helper modes: a permissive umask must not make
	# the preflight source-helper check reject an otherwise clean worktree.
	chmod 0755 "$P2_CASE/wt/scripts/deploy-local.sh"
	chmod 0755 "$P2_CASE/wt/scripts" "$P2_CASE/wt/scripts/lib"
	chmod 0644 "$P2_CASE/wt/scripts/lib/live_evidence.py"
	p2_run_cli --dry-run --source "$P2_CASE/wt" --root "$P2_ROOT" --data "$P2_DATA" \
		--backup-dir "$P2_BACKUP" --evidence-dir "$P2_EVIDENCE"
	p2_assert_allowed P2-SRC-018 "worktree checkout is accepted" "wt, $P2_HEAD"

	# P2-SRC-019: a repository with no commits fails before any host change.
	p2_case_begin P2-SRC-019
	p2_repo_init "$P2_REPO"
	p2_deploy_dry
	p2_assert_refused P2-SRC-019 "repository without commits is refused" \
		"cannot determine the current commit"

	# P2-SRC-020: a symlinked source path is resolved to the real checkout.
	p2_case_begin P2-SRC-020
	p2_clean_repo
	ln -sfn "$P2_REPO" "$P2_CASE/repo-link"
	p2_run_cli --dry-run --source "$P2_CASE/repo-link" --root "$P2_ROOT" --data "$P2_DATA" \
		--backup-dir "$P2_BACKUP" --evidence-dir "$P2_EVIDENCE"
	p2_assert_allowed P2-SRC-020 "symlinked source path is resolved" "source:          $P2_REPO"
}
