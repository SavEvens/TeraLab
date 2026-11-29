#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# P2-FS-001..020: path validation, writability, and free-space boundaries.
set -Eeuo pipefail

run_filesystem() {
	# P2-FS-001: a read-only backup directory is refused.
	p2_case_begin P2-FS-001
	p2_clean_repo
	mkdir -p "$P2_CASE/ro-backup"
	chmod 0500 "$P2_CASE/ro-backup"
	p2_deploy_dry --backup-dir "$P2_CASE/ro-backup"
	chmod 0700 "$P2_CASE/ro-backup"
	p2_assert_refused P2-FS-001 "read-only backup directory is refused" \
		"backup directory is not writable"

	# P2-FS-002: a read-only evidence directory is refused.
	p2_case_begin P2-FS-002
	p2_clean_repo
	mkdir -p "$P2_CASE/ro-evidence"
	chmod 0500 "$P2_CASE/ro-evidence"
	p2_deploy_dry --evidence-dir "$P2_CASE/ro-evidence"
	chmod 0700 "$P2_CASE/ro-evidence"
	p2_assert_refused P2-FS-002 "read-only evidence directory is refused" \
		"evidence directory is not writable"

	# P2-FS-003: a missing installed tree is refused by the real-run path.
	p2_case_begin P2-FS-003
	p2_clean_repo
	p2_deploy_real --root "$P2_CASE/absent-root"
	p2_assert_refused P2-FS-003 "missing installed tree is refused" \
		"installed tree does not exist"

	# P2-FS-004: a missing runtime data directory is refused.
	p2_case_begin P2-FS-004
	p2_clean_repo
	p2_deploy_real --data "$P2_CASE/absent-data"
	p2_assert_refused P2-FS-004 "missing runtime data directory is refused" \
		"runtime data directory does not exist"

	# P2-FS-005: DATA under ROOT is refused.
	p2_case_begin P2-FS-005
	p2_clean_repo
	p2_deploy_dry --data "$P2_ROOT/rt"
	p2_assert_refused P2-FS-005 "data under root is refused" \
		"--data must not be under --root"

	# P2-FS-006: `..` traversal is resolved before the ROOT check.
	p2_case_begin P2-FS-006
	p2_clean_repo
	p2_deploy_dry --data "$P2_ROOT/sub/../rt"
	p2_assert_refused P2-FS-006 "traversal into root is refused" \
		"--data must not be under --root"

	# P2-FS-007: an evidence directory inside the source is refused.
	p2_case_begin P2-FS-007
	p2_clean_repo
	p2_deploy_dry --evidence-dir "$P2_REPO/evidence"
	p2_assert_refused P2-FS-007 "evidence inside source is refused" \
		"--evidence-dir must be outside the source and install trees"

	# P2-FS-008: an evidence directory inside ROOT is refused.
	p2_case_begin P2-FS-008
	p2_clean_repo
	p2_deploy_dry --evidence-dir "$P2_ROOT/evidence"
	p2_assert_refused P2-FS-008 "evidence inside root is refused" \
		"--evidence-dir must be outside the source and install trees"

	# P2-FS-009: a stamp inside ROOT is refused.
	p2_case_begin P2-FS-009
	p2_clean_repo
	p2_deploy_dry --stamp "$P2_ROOT/live-deploy.json"
	p2_assert_refused P2-FS-009 "stamp inside root is refused" \
		"--stamp must not be under --root"

	# P2-FS-010: a symlinked evidence directory is refused.
	p2_case_begin P2-FS-010
	p2_clean_repo
	mkdir -p "$P2_CASE/evidence-real"
	ln -sfn "$P2_CASE/evidence-real" "$P2_CASE/evidence-link"
	p2_deploy_dry --evidence-dir "$P2_CASE/evidence-link"
	p2_assert_refused P2-FS-010 "symlinked evidence directory is refused" \
		"--evidence-dir must not be a symlink"

	# P2-FS-011: a symlinked stamp directory is refused.
	p2_case_begin P2-FS-011
	p2_clean_repo
	mkdir -p "$P2_CASE/stamp-real"
	ln -sfn "$P2_CASE/stamp-real" "$P2_CASE/stamp-link"
	p2_deploy_dry --stamp "$P2_CASE/stamp-link/live-deploy.json"
	p2_assert_refused P2-FS-011 "symlinked stamp directory is refused" \
		"--stamp directory must not be a symlink"

	# P2-FS-012: a symlinked stamp file is refused.
	p2_case_begin P2-FS-012
	p2_clean_repo
	printf '{}\n' >"$P2_CASE/stamp-real.json"
	ln -sfn "$P2_CASE/stamp-real.json" "$P2_CASE/stamp-link.json"
	p2_deploy_dry --stamp "$P2_CASE/stamp-link.json"
	p2_assert_refused P2-FS-012 "symlinked stamp file is refused" \
		"--stamp must be a regular file and not a symlink"

	# P2-FS-013: a stamp that is a directory is refused.
	p2_case_begin P2-FS-013
	p2_clean_repo
	mkdir -p "$P2_CASE/stamp-dir"
	p2_deploy_dry --stamp "$P2_CASE/stamp-dir"
	p2_assert_refused P2-FS-013 "non-regular stamp is refused" \
		"--stamp must be a regular file and not a symlink"

	# P2-FS-014: a dangerous ROOT path is refused.
	p2_case_begin P2-FS-014
	p2_clean_repo
	p2_deploy_dry --root /opt
	p2_assert_refused P2-FS-014 "dangerous root path is refused" \
		"refusing dangerous --root path: /opt"

	# P2-FS-015: a backup directory equal to the source is refused.
	p2_case_begin P2-FS-015
	p2_clean_repo
	p2_deploy_dry --backup-dir "$P2_REPO"
	p2_assert_refused P2-FS-015 "backup directory equal to source is refused" \
		"refusing --backup-dir"

	# P2-FS-016: a backup directory equal to ROOT is refused.
	p2_case_begin P2-FS-016
	p2_clean_repo
	p2_deploy_dry --backup-dir "$P2_ROOT"
	p2_assert_refused P2-FS-016 "backup directory equal to root is refused" \
		"refusing --backup-dir"

	# P2-FS-017: low free space is refused.
	p2_case_begin P2-FS-017
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DU="1000000 $P2_DATA"
	export TERALAB_TEST_STDOUT_DF="Filesystem 1024-blocks Used Available Capacity Mounted on
/dev/fake 1000000 999900 100 100% /tmp"
	p2_deploy_dry
	p2_assert_refused P2-FS-017 "low free space is refused" "not enough free space"

	# P2-FS-018: exactly the required free space is accepted (boundary).
	p2_case_begin P2-FS-018
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DU="0 $P2_DATA"
	export TERALAB_TEST_STDOUT_DF="Filesystem 1024-blocks Used Available Capacity Mounted on
/dev/fake 1000000 0 262144 1% /tmp"
	p2_deploy_dry
	p2_assert_allowed P2-FS-018 "required free space boundary is accepted" "DRY RUN preflight OK"

	# P2-FS-019: an empty/unparseable df result is refused with the
	# structured message, not left to a set -e failure.
	p2_case_begin P2-FS-019
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DF=""
	p2_deploy_dry
	p2_assert_refused P2-FS-019 "unparseable df output is refused" "cannot determine free space"

	# P2-FS-020: a du failure is tolerated and treated as zero usage.
	p2_case_begin P2-FS-020
	p2_clean_repo
	export TERALAB_TEST_EXIT_DU=1
	p2_deploy_dry
	p2_assert_allowed P2-FS-020 "du failure is tolerated as zero usage" "DRY RUN preflight OK"
}
