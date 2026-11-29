#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 4 suite-execution cases: pass/fail propagation, log capture, evidence
# atomicity and modes, timeouts, and process cleanup. The suite itself is the
# fake npm in bin/npm; the host commands are recording shims.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/common.sh"

p4_init

# --- P4-SUI-001: smoke pass exit status -------------------------------
p4_case_dir sui-001
p4_start P4-SUI-001 "a passing smoke suite exits 0 with a PASS line"
p4_live sui-001 --smoke
p4_expect_rc 0
p4_expect_out "live suite smoke: PASS"
p4_expect_out "live-check: PASS (smoke=pass full=notrun)"
p4_finish

# --- P4-SUI-002: smoke pass evidence ----------------------------------
p4_case_dir sui-002
p4_start P4-SUI-002 "a passing smoke run writes pass evidence"
p4_live sui-002 --smoke
p4_expect_rc 0
p4_expect_file "$(p4_evidence_path)"
p4_expect_json "$(p4_evidence_path)" pass true
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_finish

# --- P4-SUI-003: smoke failure exit status ----------------------------
p4_case_dir sui-003
p4_start P4-SUI-003 "a failing smoke suite exits 1 with a FAILED line"
p4_env_set P4_NPM_LIVE_EXIT 1
p4_live sui-003 --smoke
p4_expect_rc 1
p4_expect_out "live suite smoke: FAIL"
p4_expect_err "live-check: FAILED"
p4_finish

# --- P4-SUI-004: smoke failure evidence -------------------------------
p4_case_dir sui-004
p4_start P4-SUI-004 "a failing smoke run writes fail evidence"
p4_env_set P4_NPM_LIVE_EXIT 1
p4_live sui-004 --smoke
p4_expect_rc 1
p4_expect_file "$(p4_evidence_path)"
p4_expect_json "$(p4_evidence_path)" pass false
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass false
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-SUI-005: injected clock ---------------------------------------
p4_case_dir sui-005
p4_start P4-SUI-005 "evidence startedAt uses the injected test clock"
p4_live sui-005 --smoke
p4_expect_rc 0
p4_expect_timestamp "$(p4_evidence_path)" startedAt "2026-11-29T12:00:00+00:00"
p4_finish

# --- P4-SUI-006: exit code is preserved in the log line ---------------
p4_case_dir sui-006
p4_start P4-SUI-006 "the failing suite exit code is reported"
p4_env_set P4_NPM_LIVE_EXIT 7
p4_live sui-006 --smoke
p4_expect_rc 1
p4_expect_out "live suite smoke: FAIL (exit 7)"
p4_finish

# --- P4-SUI-007: full pass records both suites ------------------------
p4_case_dir sui-007
p4_start P4-SUI-007 "a passing full run records both suites"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live sui-007 --full
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_expect_json "$(p4_evidence_path)" suites.full.pass true
p4_expect_out "live-check: PASS (smoke=pass full=pass)"
p4_finish

# --- P4-SUI-008: full suite failure -----------------------------------
p4_case_dir sui-008
p4_start P4-SUI-008 "a failing full suite fails the run and the evidence"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_env_set P4_NPM_APACHE_EXIT 4
p4_live sui-008 --full
p4_expect_rc 1
p4_expect_out "live suite full: FAIL (exit 4)"
p4_expect_json "$(p4_evidence_path)" pass false
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_expect_json "$(p4_evidence_path)" suites.full.pass false
p4_finish

# --- P4-SUI-009: suite stdout is captured -----------------------------
p4_case_dir sui-009
p4_start P4-SUI-009 "suite stdout is captured in the smoke log"
p4_live sui-009 --smoke
p4_expect_rc 0
p4_expect_file "$P4_EV/$P4_COMMIT-smoke.log"
p4_expect_contains "$P4_EV/$P4_COMMIT-smoke.log" "fake-npm stdout: run e2e:live"
p4_finish

# --- P4-SUI-010: suite stderr is captured -----------------------------
p4_case_dir sui-010
p4_start P4-SUI-010 "suite stderr is captured in the smoke log"
p4_live sui-010 --smoke
p4_expect_rc 0
p4_expect_contains "$P4_EV/$P4_COMMIT-smoke.log" "fake-npm stderr: run e2e:live"
p4_finish

# --- P4-SUI-011: full suite log ----------------------------------------
p4_case_dir sui-011
p4_start P4-SUI-011 "the full run writes the full suite log"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live sui-011 --full
p4_expect_rc 0
p4_expect_file "$P4_EV/$P4_COMMIT-full.log"
p4_expect_contains "$P4_EV/$P4_COMMIT-full.log" "fake-npm stdout: run e2e:apache"
p4_finish

# --- P4-SUI-012: evidence is written only after the suites ------------
p4_case_dir sui-012
p4_start P4-SUI-012 "evidence is written only after the suites complete"
p4_env_set P4_EVIDENCE_PROBE "$P4_WORK/sui-012.probe"
p4_env_set P4_EVIDENCE_MUST_NOT_EXIST "$(p4_evidence_path)"
p4_live sui-012 --smoke
p4_expect_rc 0
p4_expect_contains "$P4_WORK/sui-012.probe" "absent"
p4_expect_not_contains "$P4_WORK/sui-012.probe" "present"
p4_finish

# --- P4-SUI-013: atomic replacement of an existing evidence file ------
p4_case_dir sui-013
p4_start P4-SUI-013 "an existing evidence file is replaced atomically"
printf '{"pass":false,"stale":true}\n' >"$(p4_evidence_path)"
p4_inode_before="$(stat -c '%i' "$(p4_evidence_path)")"
p4_live sui-013 --smoke
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" pass true
p4_inode_after="$(stat -c '%i' "$(p4_evidence_path)")"
if [ "$p4_inode_before" = "$p4_inode_after" ]; then
	p4_fail_note "the evidence file was rewritten in place, not replaced"
fi
p4_finish

# --- P4-SUI-014: no temporary evidence file ---------------------------
p4_case_dir sui-014
p4_start P4-SUI-014 "no temporary evidence file is left behind"
p4_live sui-014 --smoke
p4_expect_rc 0
leftover="$(find "$P4_EV" -maxdepth 1 -name '.live-check-*' -print | head -n 1)"
if [ -n "$leftover" ]; then
	p4_fail_note "temporary evidence file left behind: $leftover"
fi
p4_finish

# --- P4-SUI-015: evidence file mode -----------------------------------
p4_case_dir sui-015
p4_start P4-SUI-015 "the evidence file mode is 0644"
p4_live sui-015 --smoke
p4_expect_rc 0
p4_expect_mode "$(p4_evidence_path)" 644
p4_finish

# --- P4-SUI-016: suite timeout ----------------------------------------
p4_case_dir sui-016
p4_start P4-SUI-016 "a suite timeout fails the run and writes fail evidence"
p4_env_set P4_NPM_SLEEP_LIVE 10
p4_live sui-016 --smoke --timeout 1
p4_expect_rc 1
p4_expect_out "live suite smoke: FAIL (exit 124)"
p4_expect_json "$(p4_evidence_path)" pass false
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass false
p4_finish

# --- P4-SUI-017: timeout kills the suite process group ----------------
p4_case_dir sui-017
p4_start P4-SUI-017 "a suite timeout kills the suite process group"
p4_env_set P4_NPM_CHILD_PIDFILE "$P4_WORK/sui-017.child-pid"
p4_env_set P4_NPM_SLEEP_LIVE 10
p4_live sui-017 --smoke --timeout 1
p4_expect_rc 1
if [ -f "$P4_WORK/sui-017.child-pid" ]; then
	child_pid="$(head -n 1 "$P4_WORK/sui-017.child-pid")"
	if [ -n "$child_pid" ] && kill -0 "$child_pid" 2>/dev/null; then
		p4_fail_note "the suite child process $child_pid survived the timeout"
		kill -KILL "$child_pid" 2>/dev/null || true
	fi
else
	p4_fail_note "the suite did not record a child process"
fi
p4_finish

# --- P4-SUI-018: a suite run writes no deploy stamp -------------------
p4_case_dir sui-018
p4_start P4-SUI-018 "a suite run writes no deploy stamp"
p4_live sui-018 --smoke
p4_expect_rc 0
p4_expect_no_file "$P4_EV/live-deploy.json"
p4_finish

# --- P4-SUI-019: detail checks are propagated -------------------------
p4_case_dir sui-019
p4_start P4-SUI-019 "suite detail checks are propagated to evidence"
p4_env_set P4_NPM_DETAILS checks
p4_live sui-019 --smoke
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" suites.smoke.checks.0 "smoke-check"
p4_finish

# --- P4-SUI-020: detail pageErrors are propagated ---------------------
p4_case_dir sui-020
p4_start P4-SUI-020 "suite detail pageErrors are propagated to evidence"
p4_env_set P4_NPM_DETAILS pageerrors
p4_live sui-020 --smoke
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" pageErrors.0 "synthetic-page-error"
p4_finish

ci_summary
