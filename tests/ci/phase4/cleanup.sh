#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 4 cleanup/idempotency cases: reruns, evidence overwrite, artifact
# directories, the absence of lab/container/bridge tooling, secret handling,
# temporary files, stray processes, signal cleanup, and the repository tree.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/common.sh"

p4_init

# --- P4-CLN-001: rerun the same commit --------------------------------
p4_case_dir cln-001
p4_start P4-CLN-001 "rerunning the same commit succeeds"
p4_live cln-001 --smoke
first_rc="$P4_LAST_RC"
p4_live cln-001 --smoke
p4_expect_rc 0
if [ "$first_rc" -ne 0 ]; then
	p4_fail_note "the first run exited $first_rc"
fi
p4_expect_json "$(p4_evidence_path)" pass true
p4_finish

# --- P4-CLN-002: rerun replaces the evidence inode --------------------
p4_case_dir cln-002
p4_start P4-CLN-002 "rerunning replaces the evidence inode"
p4_live cln-002 --smoke
inode_one="$(stat -c '%i' "$(p4_evidence_path)" 2>/dev/null || true)"
p4_live cln-002 --smoke
inode_two="$(stat -c '%i' "$(p4_evidence_path)" 2>/dev/null || true)"
p4_expect_rc 0
if [ -n "$inode_one" ] && [ "$inode_one" = "$inode_two" ]; then
	p4_fail_note "the rerun reused the evidence inode"
fi
count="$(find "$P4_EV" -maxdepth 1 -name "$P4_COMMIT.json" | wc -l | tr -d ' ')"
if [ "$count" != "1" ]; then
	p4_fail_note "expected one evidence file, found $count"
fi
p4_finish

# --- P4-CLN-003: stale fail evidence is overwritten -------------------
p4_case_dir cln-003
p4_start P4-CLN-003 "a stale fail evidence file is overwritten by a pass"
p4_write_evidence "$P4_EV" "$P4_COMMIT" "$P4_BRANCH" "$P4_START_AT" fail smoke=fail
if [ "$(ci_json_get "$(p4_evidence_path)" pass 2>/dev/null)" != "false" ]; then
	p4_fail_note "the fail fixture was not written"
fi
p4_live cln-003 --smoke
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" pass true
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_finish

# --- P4-CLN-004: artifacts smoke directory ----------------------------
p4_case_dir cln-004
p4_start P4-CLN-004 "the artifacts smoke directory is created"
p4_live cln-004 --smoke
p4_expect_rc 0
artifacts="$P4_EV/artifacts-$P4_COMMIT"
if [ ! -d "$artifacts/smoke" ]; then
	p4_fail_note "missing directory: $artifacts/smoke"
fi
p4_finish

# --- P4-CLN-005: artifacts full directory -----------------------------
p4_case_dir cln-005
p4_start P4-CLN-005 "the artifacts full directory is created in full mode"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live cln-005 --full
p4_expect_rc 0
artifacts="$P4_EV/artifacts-$P4_COMMIT"
if [ ! -d "$artifacts/full" ]; then
	p4_fail_note "missing directory: $artifacts/full"
fi
p4_finish

# --- P4-CLN-006: no docker command ------------------------------------
p4_case_dir cln-006
p4_start P4-CLN-006 "no docker command is invoked"
p4_env_set P4_NPM_PROBE "$P4_WORK/cln-006.probe"
p4_live cln-006 --smoke
p4_expect_rc 0
p4_expect_contains "$P4_WORK/cln-006.probe" "docker=$P4_HOME/.local/node/bin/docker"
p4_expect_no_docker_call
p4_finish

# --- P4-CLN-007: no ip command ----------------------------------------
p4_case_dir cln-007
p4_start P4-CLN-007 "no ip command is invoked"
p4_env_set P4_NPM_PROBE "$P4_WORK/cln-007.probe"
p4_live cln-007 --smoke
p4_expect_rc 0
p4_expect_contains "$P4_WORK/cln-007.probe" "ip=$P4_HOME/.local/node/bin/ip"
if grep -Eq '^ip(	|$)' "$P4_CALLS" 2>/dev/null; then
	p4_fail_note "an ip command was invoked"
fi
p4_finish

# --- P4-CLN-008: no iptables command ----------------------------------
p4_case_dir cln-008
p4_start P4-CLN-008 "no iptables command is invoked"
p4_env_set P4_NPM_PROBE "$P4_WORK/cln-008.probe"
p4_live cln-008 --smoke
p4_expect_rc 0
p4_expect_contains "$P4_WORK/cln-008.probe" "iptables=$P4_HOME/.local/node/bin/iptables"
if grep -Eq '^iptables(	|$)' "$P4_CALLS" 2>/dev/null; then
	p4_fail_note "an iptables command was invoked"
fi
p4_finish

# --- P4-CLN-009: only read-only host commands -------------------------
p4_case_dir cln-009
p4_start P4-CLN-009 "the run invokes only read-only host commands"
p4_live cln-009 --smoke
p4_expect_rc 0
p4_expect_readonly_calls
if grep -Eq '^curl	.*	(-X|-d|--data)(	|$)' "$P4_CALLS" 2>/dev/null; then
	p4_fail_note "curl sent a mutating request"
fi
p4_finish

# --- P4-CLN-010: password absent from evidence ------------------------
p4_case_dir cln-010
p4_start P4-CLN-010 "the password is absent from evidence"
p4_live cln-010 --smoke
p4_expect_rc 0
p4_expect_not_contains "$(p4_evidence_path)" "$P4_PASSWORD"
p4_finish

# --- P4-CLN-011: password absent from stdout and stderr ---------------
p4_case_dir cln-011
p4_start P4-CLN-011 "the password is absent from stdout and stderr"
p4_live cln-011 --smoke
p4_expect_rc 0
p4_expect_not_contains "$P4_LAST_OUT" "$P4_PASSWORD"
p4_expect_not_contains "$P4_LAST_ERR" "$P4_PASSWORD"
p4_finish

# --- P4-CLN-012: password absent from the suite log -------------------
p4_case_dir cln-012
p4_start P4-CLN-012 "the password is absent from the suite logs"
p4_live cln-012 --smoke
p4_expect_rc 0
p4_expect_not_contains "$P4_EV/$P4_COMMIT-smoke.log" "$P4_PASSWORD"
p4_finish

# --- P4-CLN-013: no secret-shaped fragment in evidence ----------------
p4_case_dir cln-013
p4_start P4-CLN-013 "evidence contains no secret-shaped fragments"
p4_live cln-013 --smoke
p4_expect_rc 0
if grep -Eiq '(password|token|secret|csrf)[[:space:]]*[=:]' "$(p4_evidence_path)" 2>/dev/null; then
	p4_fail_note "evidence contains a secret-shaped fragment"
fi
p4_finish

# --- P4-CLN-014: no .live-check temporary file ------------------------
p4_case_dir cln-014
p4_start P4-CLN-014 "no .live-check temporary file remains"
p4_live cln-014 --smoke
p4_expect_rc 0
leftover="$(find "$P4_EV" -maxdepth 1 -name '.live-check-*' -print | head -n 1)"
if [ -n "$leftover" ]; then
	p4_fail_note "temporary file remains: $leftover"
fi
p4_finish

# --- P4-CLN-015: no *.tmp file in the evidence directory --------------
p4_case_dir cln-015
p4_start P4-CLN-015 "no temporary file remains in the evidence directory"
p4_live cln-015 --smoke
p4_expect_rc 0
leftover="$(find "$P4_EV" -name '*.tmp' -print | head -n 1)"
if [ -n "$leftover" ]; then
	p4_fail_note "temporary file remains: $leftover"
fi
p4_finish

# --- P4-CLN-016: no suite process survives the run --------------------
p4_case_dir cln-016
p4_start P4-CLN-016 "no suite process survives the run"
p4_env_set P4_NPM_CHILD_PIDFILE "$P4_WORK/cln-016.child-pid"
p4_env_set P4_NPM_CHILD_SECONDS 1
p4_live cln-016 --smoke
p4_expect_rc 0
if [ -f "$P4_WORK/cln-016.child-pid" ]; then
	child_pid="$(head -n 1 "$P4_WORK/cln-016.child-pid")"
	if [ -n "$child_pid" ] && kill -0 "$child_pid" 2>/dev/null; then
		p4_fail_note "suite child $child_pid is still running"
		kill -KILL "$child_pid" 2>/dev/null || true
	fi
else
	p4_fail_note "the suite did not record a child process"
fi
if p4_stray_process; then
	p4_fail_note "a live-check process for this case is still running"
fi
p4_finish

# --- P4-CLN-017: SIGINT writes no passing evidence --------------------
p4_case_dir cln-017
p4_start P4-CLN-017 "SIGTERM during a suite exits nonzero without pass evidence"
p4_env_set P4_NPM_SLEEP_LIVE 5
p4_env_set P4_NPM_STARTED "$P4_WORK/cln-017.started"
p4_env_set P4_NPM_CHILD_PIDFILE "$P4_WORK/cln-017.child-pid"
p4_env_set P4_NPM_CHILD_SECONDS 30
p4_spawn cln-017 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_PW"
if p4_wait_for_file "$P4_WORK/cln-017.started" &&
	p4_wait_for_file "$P4_WORK/cln-017.child-pid"; then
	kill -TERM -- "-$P4_BG_PID" 2>/dev/null || kill -TERM "$P4_BG_PID" 2>/dev/null || true
	p4_wait_bg
	if [ "$P4_LAST_RC" -eq 0 ]; then
		p4_fail_note "the interrupted run reported success"
	fi
	p4_expect_no_file "$(p4_evidence_path)"
	p4_expect_no_pass_evidence "$(p4_evidence_path)"
	child_pid="$(head -n 1 "$P4_WORK/cln-017.child-pid")"
	if [ -n "$child_pid" ] && kill -0 "$child_pid" 2>/dev/null; then
		p4_fail_note "suite child $child_pid survived the signal cleanup"
		kill -KILL "$child_pid" 2>/dev/null || true
	fi
	if p4_stray_process; then
		p4_fail_note "a live-check process for this case is still running"
	fi
else
	p4_fail_note "the suite or its child never started"
	p4_wait_bg
fi
p4_finish

# --- P4-CLN-018: SIGINT leaves no partial evidence -------------------
p4_case_dir cln-018
p4_start P4-CLN-018 "a SIGTERM run leaves no partial evidence or temporary files"
p4_env_set P4_NPM_SLEEP_LIVE 5
p4_env_set P4_NPM_STARTED "$P4_WORK/cln-018.started"
p4_env_set P4_NPM_CHILD_PIDFILE "$P4_WORK/cln-018.child-pid"
p4_env_set P4_NPM_CHILD_SECONDS 30
p4_spawn cln-018 "$P4_REPO" --smoke --evidence-dir "$P4_EV" \
	--password-file "$P4_PW"
if p4_wait_for_file "$P4_WORK/cln-018.started" &&
	p4_wait_for_file "$P4_WORK/cln-018.child-pid"; then
	kill -TERM -- "-$P4_BG_PID" 2>/dev/null || kill -TERM "$P4_BG_PID" 2>/dev/null || true
	p4_wait_bg
	if [ "$P4_LAST_RC" -eq 0 ]; then
		p4_fail_note "the interrupted run reported success"
	fi
	p4_expect_no_file "$(p4_evidence_path)"
	p4_expect_no_pass_evidence "$(p4_evidence_path)"
	leftover="$(find "$P4_EV" -maxdepth 1 \( -name '.live-check-*' -o -name '*.tmp' \) -print | head -n 1)"
	if [ -n "$leftover" ]; then
		p4_fail_note "interrupted run left a partial file: $leftover"
	fi
	child_pid="$(head -n 1 "$P4_WORK/cln-018.child-pid")"
	if [ -n "$child_pid" ] && kill -0 "$child_pid" 2>/dev/null; then
		p4_fail_note "suite child $child_pid survived the signal cleanup"
		kill -KILL "$child_pid" 2>/dev/null || true
	fi
	if p4_stray_process; then
		p4_fail_note "a live-check process for this case is still running"
	fi
else
	p4_fail_note "the suite or its child never started"
	p4_wait_bg
fi
p4_finish

# --- P4-CLN-019: evidence stays outside the repository ----------------
p4_case_dir cln-019
p4_start P4-CLN-019 "evidence stays outside the repository"
case "$P4_EV" in
	"$CI_REPO"|"$CI_REPO"/*) p4_fail_note "evidence directory is inside the repository" ;;
esac
case "$P4_EV" in
	/*) ;;
	*) p4_fail_note "evidence directory is not absolute" ;;
esac
repo_before="$(git -C "$P4_REPO" status --porcelain)"
p4_live cln-019 --smoke
p4_expect_rc 0
repo_after="$(git -C "$P4_REPO" status --porcelain)"
if [ "$repo_before" != "$repo_after" ]; then
	p4_fail_note "the fixture repository changed during the run"
fi
p4_finish

# --- P4-CLN-020: the repository tree is unchanged ---------------------
p4_case_dir cln-020
p4_start P4-CLN-020 "the repository tree is unchanged by a run"
tree_before="$(git -C "$CI_REPO" status --porcelain --untracked-files=all)"
p4_live cln-020 --smoke
p4_expect_rc 0
tree_after="$(git -C "$CI_REPO" status --porcelain --untracked-files=all)"
if [ "$tree_before" != "$tree_after" ]; then
	p4_fail_note "the repository status changed during the run"
fi
p4_finish

ci_summary
