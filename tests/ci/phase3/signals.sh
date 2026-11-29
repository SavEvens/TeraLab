#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 signals and timeouts (P3-SIG-001..015).
#
# SIGINT/SIGTERM are delivered to the whole process group at a named stage,
# and a timeout kills the group during the build and the install. Every case
# asserts the deploy never writes a pass stamp, never writes a failure record
# for an uncaught signal, leaves no temporary document behind, and leaves the
# services in the state the signal found them.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck disable=SC1091
source "$HERE/lib3.sh"

SIG_STAMP_SEEN=0
SIG_ORDERS=()

p3_sig_world() {
	p3_world "sig-$1"
	: >"$P3_W/order"
	: >"$P3_W/calls"
}

# Record whether any signal run produced a stamp (P3-SIG-015).
p3_sig_track() {
	SIG_ORDERS+=("$P3_W/order")
	if [ -e "$(p3_stamp)" ] || [ -e "$(p3_mirror)" ]; then
		SIG_STAMP_SEEN=1
	fi
}

sig_no_build() {
	! p3_has_order '^build$'
}

sig_no_stop() {
	! grep -Fq $'systemctl\tstop ' "$P3_W/calls"
}

sig_no_backup() {
	[ "$(find "$P3_W/backups" -maxdepth 1 -name '*.tgz' | wc -l | tr -d ' ')" = "0" ]
}

sig_data_backup_only() {
	[ "$(find "$P3_W/backups" -maxdepth 1 -name '*.tgz' | wc -l | tr -d ' ')" = "1" ] &&
		[ "$(find "$P3_W/backups" -maxdepth 1 -name '*code.tgz' | wc -l | tr -d ' ')" = "0" ]
}

sig_both_backups() {
	[ "$(find "$P3_W/backups" -maxdepth 1 -name '*.tgz' | wc -l | tr -d ' ')" = "2" ]
}

# p3_sig_case ID description expected-exit [extra-check...]
p3_sig_case() {
	local id="$1" desc="$2" want="$3" rc=0
	shift 3
	trap - ERR
	p3_sig_track
	[ "$P3_RC" -eq "$want" ] || {
		printf '# exit %s, expected %s\n' "$P3_RC" "$want" >&2
		rc=1
	}
	[ ! -e "$(p3_stamp)" ] || rc=1
	[ ! -e "$(p3_mirror)" ] || rc=1
	# The signal handler writes one failure record and nothing else.
	local listing expected
	listing="$(p3_dir_listing "$P3_W/evidence")"
	expected=""
	[ -f "$(p3_record)" ] && expected="deploy-$P3_HEAD-failed.json"
	[ "$listing" = "$expected" ] || rc=1
	[ "$(ci_json_get "$(p3_record)" pass 2>/dev/null)" = "false" ] || rc=1
	[ "$(ci_json_get "$(p3_record)" commit 2>/dev/null)" = "$P3_HEAD" ] || rc=1
	local check
	for check in "$@"; do
		"$check" || {
			printf '# extra check failed: %s\n' "$check" >&2
			rc=1
		}
	done
	if [ "$rc" -eq 0 ]; then
		ok "$id $desc"
	else
		fail "$id $desc (exit $P3_RC, expected $want)"
	fi
}

# --- signal during the test gate ------------------------------------------
p3_sig_world 001
: >"$P3_W/pause.tests"
p3_deploy_bg
p3_wait_ready "$P3_W/ready.tests" || printf '# stage marker missing\n' >&2
p3_signal INT
p3_sig_case "P3-SIG-001" "SIGINT during the test gate exits 130 before the build" 130 sig_no_build

p3_sig_world 002
: >"$P3_W/pause.tests"
p3_deploy_bg
p3_wait_ready "$P3_W/ready.tests" || true
p3_signal TERM
p3_sig_case "P3-SIG-002" "SIGTERM during the test gate exits 143 without a stamp" 143

# --- signal during the build ---------------------------------------------
p3_sig_world 003
: >"$P3_W/pause.build"
p3_deploy_bg
p3_wait_ready "$P3_W/ready.build" || true
p3_signal INT
p3_sig_case "P3-SIG-003" "SIGINT during the build exits 130 before any host change" 130 sig_no_stop sig_no_backup

p3_sig_world 004
: >"$P3_W/pause.build"
p3_deploy_bg
p3_wait_ready "$P3_W/ready.build" || true
p3_signal TERM
p3_sig_case "P3-SIG-004" "SIGTERM during the build exits 143 without a stamp" 143

# --- signal during the backups -------------------------------------------
p3_sig_world 005
p3_extra "TERALAB_TEST_PAUSE=backup-data" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal TERM
p3_sig_case "P3-SIG-005" "SIGTERM during the data backup exits 143 with no partial archive" 143 sig_no_backup

p3_sig_world 006
p3_extra "TERALAB_TEST_PAUSE=backup-code" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal INT
p3_sig_case "P3-SIG-006" "SIGINT during the code backup exits 130 keeping the data archive" 130 sig_data_backup_only

# --- signal during the install -------------------------------------------
p3_sig_world 007
p3_extra "TERALAB_TEST_PAUSE=apt" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal TERM
p3_sig_case "P3-SIG-007" "SIGTERM during the install exits 143 keeping both backups" 143 sig_both_backups
sig_install_world="$P3_W"

p3_sig_world 008
p3_extra "TERALAB_TEST_PAUSE=apt" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal INT
p3_sig_case "P3-SIG-008" "SIGINT during the install exits 130 without a stamp" 130

# --- signal during the post-install checks -------------------------------
p3_sig_world 009
p3_extra "TERALAB_TEST_PAUSE=health" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal TERM
p3_sig_case "P3-SIG-009" "SIGTERM during a post-install check exits 143 without a stamp" 143
sig_post_world="$P3_W"

p3_sig_world 010
p3_extra "TERALAB_TEST_PAUSE=health" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal INT
p3_sig_case "P3-SIG-010" "SIGINT during a post-install check exits 130 without a stamp" 130

# --- timeout -------------------------------------------------------------
p3_sig_world 011
: >"$P3_W/pause.build"
p3_deploy_timeout 2
rc=0
[ "$P3_RC" -eq 124 ] || rc=1
[ ! -e "$(p3_stamp)" ] || rc=1
[ ! -e "$(p3_mirror)" ] || rc=1
[ "$(p3_dir_listing "$P3_W/evidence")" = "deploy-$P3_HEAD-failed.json" ] || rc=1
[ "$(ci_json_get "$(p3_record)" pass 2>/dev/null)" = "false" ] || rc=1
p3_sig_track
if [ "$rc" -eq 0 ]; then
	ok "P3-SIG-011 a timeout during the build exits 124 without a stamp"
else
	fail "P3-SIG-011 a timeout during the build exits 124 without a stamp (exit $P3_RC)"
fi

p3_sig_world 012
p3_extra "TERALAB_TEST_PAUSE=apt" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_timeout 2
rc=0
[ "$P3_RC" -eq 124 ] || rc=1
[ ! -e "$(p3_stamp)" ] || rc=1
[ ! -e "$(p3_mirror)" ] || rc=1
[ "$(p3_dir_listing "$P3_W/evidence")" = "deploy-$P3_HEAD-failed.json" ] || rc=1
[ "$(ci_json_get "$(p3_record)" pass 2>/dev/null)" = "false" ] || rc=1
p3_sig_track
if [ "$rc" -eq 0 ]; then
	ok "P3-SIG-012 a timeout during the install exits 124 without a stamp"
else
	fail "P3-SIG-012 a timeout during the install exits 124 without a stamp (exit $P3_RC)"
fi

# --- cleanup and service state -------------------------------------------
# P3-SIG-013: no temporary deploy directory and no temporary document survive
# a signal during the install (the EXIT trap removed them).
p3_sig_world 013
p3_extra "TERALAB_TEST_PAUSE=apt" "TERALAB_TEST_PAUSE_READY=$P3_W/ready"
p3_deploy_bg
p3_wait_ready "$P3_W/ready" || true
p3_signal TERM
rc=0
[ -z "$(p3_dir_listing "$P3_W/tmp")" ] || rc=1
p3_no_temp_leftovers "$P3_W/evidence" || rc=1
p3_sig_track
if [ "$rc" -eq 0 ]; then
	ok "P3-SIG-013 a signal leaves no temporary deploy directory or document"
else
	fail "P3-SIG-013 a signal leaves no temporary deploy directory or document"
fi

# P3-SIG-014: the signal handler restarts the services that were stopped for
# the install, and the post-check signal leaves the already-running services
# started. Neither leaves the host with the three units stopped.
install_state=0
grep -q $'^systemctl\tstop ' "$sig_install_world/calls" || install_state=1
grep -Fq $'systemctl\tstart php8.4-fpm' "$sig_install_world/calls" || install_state=1
grep -Fq $'systemctl\tstart apache2' "$sig_install_world/calls" || install_state=1
grep -Fq $'systemctl\trestart teralab-agent' "$sig_install_world/calls" || install_state=1
post_state=0
grep -Fq $'systemctl\tstart php8.4-fpm' "$sig_post_world/calls" || post_state=1
grep -Fq $'systemctl\tstart apache2' "$sig_post_world/calls" || post_state=1
grep -Fq $'systemctl\trestart teralab-agent' "$sig_post_world/calls" || post_state=1
if [ "$install_state" -eq 0 ] && [ "$post_state" -eq 0 ]; then
	ok "P3-SIG-014 the signal restores the services it found stopped"
else
	fail "P3-SIG-014 the signal restores the services it found stopped"
fi

# P3-SIG-015: none of the signal runs produced a stamp, a mirror, or the
# premature-stamp sentinel.
premature=0
for order in "${SIG_ORDERS[@]}"; do
	grep -Fq 'PREMATURE' "$order" && premature=1
done
if [ "$SIG_STAMP_SEEN" -eq 0 ] && [ "$premature" -eq 0 ]; then
	ok "P3-SIG-015 no signal or timeout run writes a green stamp"
else
	fail "P3-SIG-015 no signal or timeout run writes a green stamp"
fi

ci_summary
