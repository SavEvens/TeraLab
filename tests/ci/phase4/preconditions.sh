#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 4 precondition cases: the repository, service, health, setup, password,
# evidence-directory, npm, and image preconditions of scripts/live-check.sh.
# Every negative case must exit nonzero and leave no passing evidence.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/common.sh"

p4_init

# A repository with one tracked file, so a tracked-tree modification is
# detectable. Kept in the temp tree only.
p4_repo_with_file() {
	local dir="$1" branch="$2"
	git init -q -b "$branch" "$dir"
	printf 'committed\n' >"$dir/tracked.txt"
	git -C "$dir" add tracked.txt
	git -C "$dir" -c user.name="P4 fixture" -c user.email="p4@example.invalid" \
		-c commit.gpgsign=false commit -q -m "p4 fixture"
}

# --- P4-PRE-001: dirty tracked tree -----------------------------------
p4_case_dir pre-001
p4_start P4-PRE-001 "a dirty tracked tree is rejected"
P4_REPO_DIRTY="$P4_WORK/repo-dirty"
p4_repo_with_file "$P4_REPO_DIRTY" test/p4-dirty
printf 'modified\n' >"$P4_REPO_DIRTY/tracked.txt"
p4_invoke pre-001 "$P4_REPO_DIRTY" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_PW"
p4_expect_rc 1
p4_expect_err "tracked tree is dirty"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-002: detached HEAD ----------------------------------------
p4_case_dir pre-002
p4_start P4-PRE-002 "a detached HEAD is rejected"
P4_REPO_DETACHED="$P4_WORK/repo-detached"
git init -q -b test/p4-detached "$P4_REPO_DETACHED"
git -C "$P4_REPO_DETACHED" -c user.name="P4 fixture" \
	-c user.email="p4@example.invalid" -c commit.gpgsign=false \
	commit -q --allow-empty -m "p4 fixture"
git -C "$P4_REPO_DETACHED" checkout -q --detach
p4_invoke pre-002 "$P4_REPO_DETACHED" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_PW"
p4_expect_rc 1
p4_expect_err "detached HEAD"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-003: inactive teralab-agent -------------------------------
p4_case_dir pre-003
p4_start P4-PRE-003 "an inactive teralab-agent is rejected"
p4_env_set TERALAB_TEST_EXIT_SYSTEMCTL 1
p4_live pre-003 --smoke
p4_expect_rc 1
p4_expect_err "required service is not active: teralab-agent"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-004: inactive php8.4-fpm ----------------------------------
p4_case_dir pre-004
p4_start P4-PRE-004 "an inactive php8.4-fpm is rejected"
p4_env_set P4_SYSTEMCTL_FAIL_UNIT php8.4-fpm
p4_live pre-004 --smoke
p4_expect_rc 1
p4_expect_err "required service is not active: php8.4-fpm"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-005: health version mismatch ------------------------------
p4_case_dir pre-005
p4_start P4-PRE-005 "a health version mismatch is rejected"
p4_env_set TERALAB_TEST_STDOUT_CURL '{"status":"ok","version":"0.0.0-p4"}'
p4_live pre-005 --smoke
p4_expect_rc 1
p4_expect_err "does not match TERALAB_VERSION"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-006: health status other than ok --------------------------
p4_case_dir pre-006
p4_start P4-PRE-006 "a health status other than ok is rejected"
p4_env_set TERALAB_TEST_STDOUT_CURL "{\"status\":\"degraded\",\"version\":\"$P4_VERSION\"}"
p4_live pre-006 --smoke
p4_expect_rc 1
p4_expect_err "health status is 'degraded'"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-007: unreachable health endpoint --------------------------
p4_case_dir pre-007
p4_start P4-PRE-007 "an unreachable health endpoint is rejected"
p4_env_set TERALAB_TEST_EXIT_CURL 7
p4_live pre-007 --smoke
p4_expect_rc 1
p4_expect_err "health endpoint is not reachable"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-008: empty --url ------------------------------------------
p4_case_dir pre-008
p4_start P4-PRE-008 "an empty --url is rejected before host contact"
p4_live pre-008 --smoke --url ""
p4_expect_rc 2
p4_expect_err "requires a value"
p4_expect_no_file "$(p4_evidence_path)"
if [ -s "$P4_CALLS" ]; then
	p4_fail_note "an empty URL still contacted the host"
fi
p4_finish

# --- P4-PRE-009: open setup flow --------------------------------------
p4_case_dir pre-009
p4_start P4-PRE-009 "an open setup flow fails the suite with fail evidence"
if p4_mock_start '{"setup":"accepted"}'; then
	p4_env_set P4_NPM_SCENARIO setup-open
	p4_env_set P4_SETUP_PROBE "$P4_BIN/setup_probe.py"
	p4_live pre-009 --smoke --url "$P4_MOCK_URL"
	p4_expect_rc 1
	p4_expect_json "$(p4_evidence_path)" pass false
	p4_expect_json "$(p4_evidence_path)" suites.smoke.pass false
	p4_expect_contains "$P4_EV/$P4_COMMIT-smoke.log" "setup is open"
	p4_mock_stop
else
	p4_fail_note "the mock live server could not start"
fi
p4_finish

# --- P4-PRE-010: password file is a directory -------------------------
p4_case_dir pre-010
p4_start P4-PRE-010 "a password path that is a directory is rejected"
mkdir -p "$P4_WORK/password-dir"
p4_invoke pre-010 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_WORK/password-dir"
p4_expect_rc 1
p4_expect_err "password file is not readable"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-011: unreadable password file -----------------------------
p4_case_dir pre-011
p4_start P4-PRE-011 "an unreadable password file is rejected"
printf '%s\n' "$P4_PASSWORD" >"$P4_WORK/password-unreadable"
chmod 000 "$P4_WORK/password-unreadable"
p4_invoke pre-011 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_WORK/password-unreadable"
p4_expect_rc 1
p4_expect_err "password file is not readable"
p4_expect_no_file "$(p4_evidence_path)"
chmod 0644 "$P4_WORK/password-unreadable"
p4_finish

# --- P4-PRE-012: empty password file ----------------------------------
p4_case_dir pre-012
p4_start P4-PRE-012 "an empty password file is rejected"
: >"$P4_WORK/password-empty"
chmod 0600 "$P4_WORK/password-empty"
p4_invoke pre-012 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_WORK/password-empty"
p4_expect_rc 1
p4_expect_err "the password source is empty"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-013: first line and CR trimming ---------------------------
p4_case_dir pre-013
p4_start P4-PRE-013 "the password file uses the first line and trims CR"
printf 'first-line-p4\r\nsecond-line-p4\n' >"$P4_WORK/password-lines"
chmod 0600 "$P4_WORK/password-lines"
p4_env_set P4_NPM_RECORD "$P4_WORK/pre-013.record"
p4_invoke pre-013 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_WORK/password-lines"
p4_expect_rc 0
p4_expect_contains "$P4_WORK/pre-013.record" "password=first-line-p4"
p4_expect_not_contains "$P4_WORK/pre-013.record" "second-line-p4"
p4_finish

# --- P4-PRE-014: world-readable password file is refused --------------
p4_case_dir pre-014
p4_start P4-PRE-014 "a world-readable password file is refused"
printf '%s\n' "$P4_PASSWORD" >"$P4_WORK/password-world"
chmod 0644 "$P4_WORK/password-world"
p4_invoke pre-014 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_WORK/password-world"
p4_expect_rc 1
p4_expect_err "password file is group or world readable"
p4_expect_no_file "$(p4_evidence_path)"

# The retired test flag cannot bypass the password file mode check.
p4_invoke pre-014-flagged "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_WORK/password-world" --allow-insecure-password-file
p4_expect_rc 1
p4_expect_err "--allow-insecure-password-file is fixture-only"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-015: non-writable evidence directory ----------------------
p4_case_dir pre-015
p4_start P4-PRE-015 "a non-writable evidence directory is rejected"
P4_EV_RO="$P4_WORK/evidence-readonly"
mkdir -p "$P4_EV_RO"
chmod 0555 "$P4_EV_RO"
p4_invoke pre-015 "$P4_REPO" --smoke --evidence-dir "$P4_EV_RO" \
	--password-file "$P4_PW"
p4_expect_rc 1
p4_expect_err "evidence directory is not writable"
p4_expect_no_file "$P4_EV_RO/$P4_COMMIT.json"
chmod 0755 "$P4_EV_RO"
p4_finish

# --- P4-PRE-016: npm fixture override is refused -----------------------
p4_case_dir pre-016
p4_start P4-PRE-016 "the npm fixture override is rejected before host checks"
p4_env_set TERALAB_NPM "$P4_WORK/absent/npm"
p4_live pre-016 --smoke
p4_expect_rc 1
p4_expect_err "TERALAB_NPM is fixture-only"
if [ -s "$P4_CALLS" ] || [ -s "$P4_NPM_CALLS" ]; then
	p4_fail_note "the rejected override reached host checks or npm"
fi
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-017: --full without an image ------------------------------
p4_case_dir pre-017
p4_start P4-PRE-017 "--full without an image is rejected"
p4_live pre-017 --full
p4_expect_rc 1
p4_expect_err "--full requires TERALAB_TEST_IMAGE"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-018: --full with an unreadable image ----------------------
p4_case_dir pre-018
p4_start P4-PRE-018 "--full with an unreadable image is rejected"
p4_env_set TERALAB_TEST_IMAGE "$P4_WORK/no-such-image.qcow2"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live pre-018 --full
p4_expect_rc 1
p4_expect_err "TERALAB_TEST_IMAGE is not a readable file"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-019: --full without an ISO --------------------------------
p4_case_dir pre-019
p4_start P4-PRE-019 "--full without an ISO is rejected"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_live pre-019 --full
p4_expect_rc 1
p4_expect_err "--full requires TERALAB_TEST_ISO"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-PRE-020: --full with an unreadable ISO ------------------------
p4_case_dir pre-020
p4_start P4-PRE-020 "--full with an unreadable ISO is rejected"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_WORK/no-such-image.iso"
p4_live pre-020 --full
p4_expect_rc 1
p4_expect_err "TERALAB_TEST_ISO is not a readable file"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

ci_summary
