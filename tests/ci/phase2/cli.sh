#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# P2-CLI-001..020: argument parsing and option validation.
set -Eeuo pipefail

run_cli() {
	# P2-CLI-001: --source without a value is refused.
	p2_case_begin P2-CLI-001
	p2_run_cli --source
	p2_assert_refused P2-CLI-001 "--source without a value is refused" "--source requires a value"

	# P2-CLI-002: --expected-commit without a value is refused.
	p2_case_begin P2-CLI-002
	p2_run_cli --expected-commit
	p2_assert_refused P2-CLI-002 "--expected-commit without a value is refused" \
		"--expected-commit requires a value"

	# P2-CLI-003: --rollback without a value is refused.
	p2_case_begin P2-CLI-003
	p2_run_cli --rollback
	p2_assert_refused P2-CLI-003 "--rollback without a value is refused" "--rollback requires a value"

	# P2-CLI-004: an unknown option is refused.
	p2_case_begin P2-CLI-004
	p2_run_cli --bogus
	p2_assert_refused P2-CLI-004 "unknown option is refused" "unknown option: --bogus"

	# P2-CLI-005: an extra positional argument is refused.
	p2_case_begin P2-CLI-005
	p2_run_cli extra-positional
	p2_assert_refused P2-CLI-005 "extra positional argument is refused" \
		"unknown option: extra-positional"

	# P2-CLI-006: an empty option value is refused like a missing one.
	p2_case_begin P2-CLI-006
	p2_run_cli --source ""
	p2_assert_refused P2-CLI-006 "empty --source value is refused" "--source requires a value"

	# P2-CLI-007: a relative source path is refused.
	p2_case_begin P2-CLI-007
	p2_run_cli --source relative/checkout
	p2_assert_refused P2-CLI-007 "relative source path is refused" "--source must be an absolute path"

	# P2-CLI-008: a relative root path is refused.
	p2_case_begin P2-CLI-008
	p2_run_cli --root relative/root
	p2_assert_refused P2-CLI-008 "relative root path is refused" "--root must be an absolute path"

	# P2-CLI-009: a relative data path is refused.
	p2_case_begin P2-CLI-009
	p2_run_cli --data relative/data
	p2_assert_refused P2-CLI-009 "relative data path is refused" "--data must be an absolute path"

	# P2-CLI-010: a relative evidence directory is refused.
	p2_case_begin P2-CLI-010
	p2_run_cli --evidence-dir relative/evidence
	p2_assert_refused P2-CLI-010 "relative evidence path is refused" \
		"--evidence-dir must be an absolute path"

	# P2-CLI-011: a relative backup directory is refused.
	p2_case_begin P2-CLI-011
	p2_run_cli --backup-dir relative/backups
	p2_assert_refused P2-CLI-011 "relative backup path is refused" \
		"--backup-dir must be an absolute path"

	# P2-CLI-012: a relative stamp path is refused.
	p2_case_begin P2-CLI-012
	p2_run_cli --stamp relative/stamp.json
	p2_assert_refused P2-CLI-012 "relative stamp path is refused" "--stamp must be an absolute path"

	# P2-CLI-013: a non-HTTP live URL is refused.
	p2_case_begin P2-CLI-013
	p2_clean_repo
	export TERALAB_LIVE_URL="ftp://example.invalid"
	p2_deploy_dry
	p2_assert_refused P2-CLI-013 "non-HTTP live URL is refused" \
		"TERALAB_LIVE_URL must start with http(s)://"

	# P2-CLI-014: --rollback cannot be combined with --dry-run.
	p2_case_begin P2-CLI-014
	p2_run_cli --rollback "$P2_CASE/code.tgz" --dry-run
	p2_assert_refused P2-CLI-014 "--rollback with --dry-run is refused" \
		"--rollback cannot be combined with --dry-run"

	# P2-CLI-015: rollback requires root.
	p2_case_begin P2-CLI-015
	p2_run_cli --rollback "$P2_CASE/code.tgz"
	p2_assert_refused P2-CLI-015 "non-root rollback is refused" "rollback requires root"

	# P2-CLI-016: a root rollback refuses path overrides.
	p2_case_begin P2-CLI-016
	p2_clean_repo
	p2_run_sourced --rollback "$P2_CASE/code.tgz" --source "$P2_REPO"
	p2_assert_refused P2-CLI-016 "rollback with a path override is refused" \
		"rollback accepts only the default paths and no overrides"

	# P2-CLI-017: --skip-tests is announced and skips the test gate.
	p2_case_begin P2-CLI-017
	p2_clean_repo
	p2_deploy_dry --skip-tests
	p2_assert_allowed P2-CLI-017 "--skip-tests is announced in dry-run" \
		"tests:           SKIPPED (not valid for a merge)"

	# P2-CLI-018: --help exits 0 without checking any path.
	p2_case_begin P2-CLI-018
	p2_run_cli --help
	p2_assert_allowed P2-CLI-018 "--help exits 0" "Usage: scripts/deploy-local.sh"

	# P2-CLI-019: an expected commit that is not 40 hex characters is refused.
	p2_case_begin P2-CLI-019
	p2_clean_repo
	p2_deploy_dry --expected-commit aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
	p2_assert_refused P2-CLI-019 "short expected commit is refused" \
		"--expected-commit must be 40 hex characters"

	# P2-CLI-020: a repeated option takes the last value.
	p2_case_begin P2-CLI-020
	p2_clean_repo
	cp -a "$P2_REPO" "$P2_CASE/repo2"
	p2_deploy_dry --source "$P2_CASE/repo2"
	p2_assert_allowed P2-CLI-020 "repeated --source takes the last value" \
		"source:          $P2_CASE/repo2"
}
