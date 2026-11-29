#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 4 verify cases: the merge-gate CLI (`live-check --verify`) must be
# read-only and must fail closed for every mismatched, stale, skipped, or
# unreadable evidence/stamp pair. Fixtures are written by the real shared
# module, so the CLI is exercised against the documented schema.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/common.sh"

p4_init

# --- P4-VER-001: valid pair passes ------------------------------------
p4_case_dir ver-001
p4_start P4-VER-001 "a valid evidence and stamp pair passes verify read-only"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
before="$(p4_dir_snapshot "$P4_EV")"
p4_verify ver-001 "$P4_COMMIT"
p4_expect_rc 0
p4_expect_out "live-check: PASS: $P4_COMMIT"
p4_expect_out "stamp:    $P4_EV/live-deploy.json (evidence dir, self-attested)"
p4_expect_readonly_calls
after="$(p4_dir_snapshot "$P4_EV")"
if [ "$before" != "$after" ]; then
	p4_fail_note "verify modified the evidence directory"
fi
p4_finish

# --- P4-VER-002: verify defaults to HEAD ------------------------------
p4_case_dir ver-002
p4_start P4-VER-002 "verify without an explicit commit uses HEAD"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
p4_verify ver-002
p4_expect_rc 0
p4_expect_out "verifying $P4_COMMIT"
p4_finish

# --- P4-VER-003: missing evidence file --------------------------------
p4_case_dir ver-003
p4_start P4-VER-003 "a missing evidence file is rejected"
p4_write_stamp "$P4_EV" "$P4_COMMIT" "$P4_BRANCH"
p4_verify ver-003 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "evidence not found"
p4_finish

# --- P4-VER-004: missing evidence directory ---------------------------
p4_case_dir ver-004
p4_start P4-VER-004 "a missing evidence directory is rejected"
# shellcheck disable=SC2034 # consumed by the sourced helpers
	P4_CLOCK="$P4_VERIFY_NOW"
p4_invoke ver-004 "$P4_REPO" --verify "$P4_COMMIT" \
	--evidence-dir "$P4_WORK/no-such-evidence-dir"
p4_expect_rc 1
p4_expect_err "evidence directory does not exist"
p4_finish

# --- P4-VER-005: missing deploy stamp ---------------------------------
p4_case_dir ver-005
p4_start P4-VER-005 "a missing deploy stamp is rejected"
p4_write_evidence "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_START_AT" pass smoke=pass
p4_verify ver-005 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "deploy stamp not found"
p4_finish

# --- P4-VER-006: symlinked deploy stamp -------------------------------
p4_case_dir ver-006
p4_start P4-VER-006 "a symlinked deploy stamp is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
rm -f "$P4_EV/live-deploy.json"
ln -s mirror-live-deploy.json "$P4_EV/live-deploy.json"
p4_verify ver-006 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "deploy stamp not found"
p4_finish

# --- P4-VER-007: evidence without a smoke suite -----------------------
p4_case_dir ver-007
p4_start P4-VER-007 "evidence without a smoke suite is rejected"
p4_write_stamp "$P4_EV" "$P4_COMMIT" "$P4_BRANCH"
p4_write_evidence "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_START_AT" pass full=pass
p4_verify ver-007 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "smoke suite is missing"
p4_finish

# --- P4-VER-008: failed smoke suite -----------------------------------
p4_case_dir ver-008
p4_start P4-VER-008 "a failed smoke suite is rejected"
p4_write_stamp "$P4_EV" "$P4_COMMIT" "$P4_BRANCH"
p4_write_evidence "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_START_AT" fail smoke=fail
p4_verify ver-008 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "did not pass"
p4_finish

# --- P4-VER-009: --require-full without a full suite ------------------
p4_case_dir ver-009
p4_start P4-VER-009 "--require-full without a full suite is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
p4_verify ver-009 "$P4_COMMIT" --require-full
p4_expect_rc 1
p4_expect_err "required full suite is missing"
p4_finish

# --- P4-VER-010: --require-full with a full suite ---------------------
p4_case_dir ver-010
p4_start P4-VER-010 "--require-full with a full suite passes"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass full=pass
p4_verify ver-010 "$P4_COMMIT" --require-full
p4_expect_rc 0
p4_expect_out "live-check: PASS"
p4_finish

# --- P4-VER-011: stale evidence ---------------------------------------
p4_case_dir ver-011
p4_start P4-VER-011 "stale evidence is rejected"
p4_write_stamp "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_STALE_DEPLOY_AT"
p4_write_evidence "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_STALE_START_AT" pass smoke=pass
p4_verify ver-011 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "limit is"
p4_finish

# --- P4-VER-012: future evidence --------------------------------------
p4_case_dir ver-012
p4_start P4-VER-012 "live-check --verify: future evidence is rejected"
p4_write_stamp "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_FUTURE_DEPLOY_AT"
p4_write_evidence "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_FUTURE_START_AT" pass smoke=pass
p4_verify ver-012 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "in the future"
p4_finish

# --- P4-VER-013: skipped-test deploy stamp ----------------------------
p4_case_dir ver-013
p4_start P4-VER-013 "a skipped-test deploy stamp is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
ci_json_set "$P4_EV/live-deploy.json" tests.skipped true
p4_verify ver-013 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "tests.skipped"
p4_finish

# --- P4-VER-014: a false deploy check ---------------------------------
p4_case_dir ver-014
p4_start P4-VER-014 "a false deploy check is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
ci_json_set "$P4_EV/live-deploy.json" checks.health false
p4_verify ver-014 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "check 'health' is not true"
p4_finish

# --- P4-VER-015: wrong evidence branch --------------------------------
p4_case_dir ver-015
p4_start P4-VER-015 "a wrong evidence branch is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "other/p4-branch" smoke=pass
p4_verify ver-015 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "evidence branch"
p4_finish

# --- P4-VER-016: wrong stamp version ----------------------------------
p4_case_dir ver-016
p4_start P4-VER-016 "a wrong stamp version is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
ci_json_set "$P4_EV/live-deploy.json" version "0.0.0-p4"
p4_verify ver-016 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "deploy stamp version"
p4_finish

# --- P4-VER-017: wrong evidence commit --------------------------------
p4_case_dir ver-017
p4_start P4-VER-017 "a wrong evidence commit is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
ci_json_set "$(p4_evidence_path)" commit "0000000000000000000000000000000000000000"
p4_verify ver-017 "$P4_COMMIT"
p4_expect_rc 1
p4_expect_err "evidence commit"
p4_finish

# --- P4-VER-018: --out pointing at another evidence file --------------
p4_case_dir ver-018
p4_start P4-VER-018 "--out pointing at another evidence file is rejected"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
cp "$(p4_evidence_path)" "$P4_EV/other-evidence.json"
ci_json_set "$P4_EV/other-evidence.json" commit "1111111111111111111111111111111111111111"
p4_verify ver-018 "$P4_COMMIT" --out "$P4_EV/other-evidence.json"
p4_expect_rc 1
p4_expect_err "evidence commit"
p4_finish

# --- P4-VER-019: --stamp is not a merge-gate option -------------------
p4_case_dir ver-019
p4_start P4-VER-019 "--stamp is refused for the merge gate"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
p4_verify ver-019 "$P4_COMMIT" --stamp "$P4_EV/mirror-live-deploy.json"
p4_expect_rc 1
p4_expect_err "--stamp is not valid for the merge gate"
p4_finish

# --- P4-VER-020: --allow-short is not a merge-gate option -------------
p4_case_dir ver-020
p4_start P4-VER-020 "--allow-short is refused for the merge gate"
p4_write_pair "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" smoke=pass
p4_verify ver-020 "$P4_COMMIT" --allow-short
p4_expect_rc 1
p4_expect_err "--allow-short is not valid for the merge gate"
p4_finish

ci_summary
