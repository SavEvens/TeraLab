#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 0 harness self-tests (P0-HARN-001..012).
#
# Proves the harness itself: assertions and counts, temp cleanup, shim call
# capture, ordered expectations, forbidden commands, JSON mutation, TAP
# output, process-group timeouts, and the sourced pure functions from
# scripts/deploy-local.sh (scan_lab_engines and check_free_space).
#
# No root, no network, no Docker, no host writes.
# Subshell-local TERALAB_* overrides are intentional.
# shellcheck disable=SC2030,SC2031
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init

child="$CI_WORK/assertions.sh"
cat >"$child" <<EOF
#!/usr/bin/env bash
set -Eeuo pipefail
source "$CI_LIB_DIR/lib.sh"
ok "first case"
fail "second case"
skip "third case" "because"
ci_summary || true
EOF
assertions_out="$CI_WORK/assertions.out"
if bash "$child" >"$assertions_out" 2>&1; then
	:
fi

# P0-HARN-001: ok() emits a TAP pass and counts it.
if assert_contains "$assertions_out" "ok 1 - first case"; then
	ok "P0-HARN-001 assertion pass prints ok and counts"
else
	fail "P0-HARN-001 assertion pass prints ok and counts"
fi

# P0-HARN-002: fail() emits a TAP failure, counts it, and the summary fails.
if assert_contains "$assertions_out" "not ok 2 - second case" &&
	assert_contains "$assertions_out" "failed 1"; then
	ok "P0-HARN-002 assertion fail prints not ok and fails the summary"
else
	fail "P0-HARN-002 assertion fail prints not ok and fails the summary"
fi

# P0-HARN-003: skip() is counted separately and does not fail the run.
if assert_contains "$assertions_out" "# SKIP because" &&
	assert_contains "$assertions_out" "skipped 1"; then
	ok "P0-HARN-003 assertion skip is counted and non-fatal"
else
	fail "P0-HARN-003 assertion skip is counted and non-fatal"
fi

# P0-HARN-004: the temp directory is removed by the EXIT trap.
leaked="$(bash -c "source '$CI_LIB_DIR/lib.sh'; ci_init; touch \"\$CI_WORK/marker\"; printf '%s' \"\$CI_WORK\"")" || true
if [ -n "$leaked" ] && [ ! -d "$leaked" ]; then
	ok "P0-HARN-004 temp directory is removed on exit"
else
	fail "P0-HARN-004 temp directory is removed on exit"
fi

# P0-HARN-005: a shim records the command and its arguments.
shim_bin="$CI_WORK/bin"
ci_install_shims "$shim_bin" >/dev/null
ci_calls_reset
PATH="$shim_bin:$PATH" systemctl is-active --quiet apache2
if assert_contains "$TERALAB_TEST_CALLS" $'systemctl\tis-active\t--quiet\tapache2'; then
	ok "P0-HARN-005 fake command records argv"
else
	fail "P0-HARN-005 fake command records argv"
fi

# P0-HARN-006: an ordered expectation mismatch fails the case (exit 98).
printf 'systemctl stop apache2\n' >"$TERALAB_TEST_EXPECT"
rc=0
PATH="$shim_bin:$PATH" systemctl start apache2 >/dev/null 2>&1 || rc=$?
if [ "$rc" -eq 98 ] && assert_contains "$TERALAB_TEST_FAILURES" "UNEXPECTED"; then
	ok "P0-HARN-006 ordered expectation mismatch fails the call"
else
	fail "P0-HARN-006 ordered expectation mismatch fails the call"
fi
: >"$TERALAB_TEST_EXPECT"

# P0-HARN-007: a forbidden command fails the case (exit 97) and is recorded.
rc=0
TERALAB_TEST_FORBIDDEN=docker PATH="$shim_bin:$PATH" docker ps >/dev/null 2>&1 || rc=$?
if [ "$rc" -eq 97 ] && assert_contains "$TERALAB_TEST_FAILURES" "FORBIDDEN"; then
	ok "P0-HARN-007 forbidden command fails and is recorded"
else
	fail "P0-HARN-007 forbidden command fails and is recorded"
fi

# P0-HARN-008: JSON mutation helpers set, read, and delete fields.
cp "$CI_FIXTURES/stamp/valid.json" "$CI_WORK/stamp.json"
ci_json_set "$CI_WORK/stamp.json" tests.ran false
ci_json_set "$CI_WORK/stamp.json" checks.health true
deleted=0
ci_json_del "$CI_WORK/stamp.json" checks.health
if ! ci_json_has "$CI_WORK/stamp.json" checks.health; then
	deleted=1
fi
if [ "$(ci_json_get "$CI_WORK/stamp.json" tests.ran)" = "false" ] && [ "$deleted" -eq 1 ]; then
	ok "P0-HARN-008 JSON mutation set/get/delete"
else
	fail "P0-HARN-008 JSON mutation set/get/delete"
fi

# P0-HARN-009: TAP plan and summary format.
tap_child="$CI_WORK/tap.sh"
cat >"$tap_child" <<EOF
#!/usr/bin/env bash
set -Eeuo pipefail
source "$CI_LIB_DIR/lib.sh"
tap_plan 2
ok "one"
skip "two" "not today"
ci_summary || true
EOF
tap_out="$CI_WORK/tap.out"
bash "$tap_child" >"$tap_out" 2>&1 || true
if assert_contains "$tap_out" "1..2" &&
	assert_contains "$tap_out" "# total 2 passed 1 failed 0 skipped 1"; then
	ok "P0-HARN-009 TAP plan and summary format"
else
	fail "P0-HARN-009 TAP plan and summary format"
fi

# P0-HARN-010: the timeout helper kills the whole process group.
spawn="$CI_WORK/spawn.sh"
cat >"$spawn" <<'EOF'
#!/usr/bin/env bash
set -u
sleep 30 &
printf '%s\n' "$!" >"$1"
wait
EOF
started="$(date +%s)"
rc=0
ci_run_with_timeout 1 bash "$spawn" "$CI_WORK/child.pid" || rc=$?
elapsed=$(( $(date +%s) - started ))
child_pid="$(cat "$CI_WORK/child.pid" 2>/dev/null || printf '0')"
alive=0
if [ "$child_pid" != "0" ] && kill -0 "$child_pid" 2>/dev/null; then
	alive=1
	kill -KILL "$child_pid" 2>/dev/null || true
fi
if [ "$rc" -eq 124 ] && [ "$elapsed" -lt 15 ] && [ "$alive" -eq 0 ]; then
	ok "P0-HARN-010 timeout kills the process group"
else
	fail "P0-HARN-010 timeout kills the process group (rc=$rc elapsed=$elapsed alive=$alive)"
fi

# P0-HARN-011: sourced scan_lab_engines sees a fake /proc qemu cwd under DATA.
engine_proc="$CI_WORK/proc"
mkdir -p "$engine_proc"
cp -R "$CI_FIXTURES/proc/qemu-lab/4242" "$engine_proc/4242"
mkdir -p "$CI_WORK/data/run/lab-1"
ln -sfn "$CI_WORK/data/run/lab-1" "$engine_proc/4242/cwd"
engine_out="$CI_WORK/engine.out"
rc=0
(
	# shellcheck disable=SC2030,SC2031
	export TERALAB_TEST_MODE=1 TERALAB_PROC_ROOT="$engine_proc"
	# shellcheck disable=SC1091,SC2034
	source "$CI_REPO/scripts/deploy-local.sh"
	export DATA="$CI_WORK/data"
	export DRY_RUN=1
	export EVIDENCE_DIR="$CI_WORK/evidence"
	scan_lab_engines
) >"$engine_out" 2>&1 || rc=$?
rm -f "$engine_proc/4242"/* 2>/dev/null || true
cp -R "$CI_FIXTURES/proc/qemu-outside/5000" "$engine_proc/5000"
rc_outside=0
(
	# shellcheck disable=SC2030,SC2031
	export TERALAB_TEST_MODE=1 TERALAB_PROC_ROOT="$engine_proc"
	# shellcheck disable=SC1091,SC2034
	source "$CI_REPO/scripts/deploy-local.sh"
	export DATA="$CI_WORK/data"
	export DRY_RUN=1
	export EVIDENCE_DIR="$CI_WORK/evidence"
	scan_lab_engines
) >/dev/null 2>&1 || rc_outside=$?
if [ "$rc" -ne 0 ] && assert_contains "$engine_out" "lab engines are running" &&
	[ "$rc_outside" -eq 0 ]; then
	ok "P0-HARN-011 sourced scan_lab_engines detects and ignores correctly"
else
	fail "P0-HARN-011 sourced scan_lab_engines detects and ignores correctly (rc=$rc outside=$rc_outside)"
fi

# P0-HARN-012: sourced check_free_space honours the df/du shims and refuses
# when the shim reports too little space. DRY_RUN=1 keeps record_failure
# from writing a record.
space_ok=0
space_refused=0
for scenario in enough short; do
	rc=0
	(
		# shellcheck disable=SC2030,SC2031
		export TERALAB_TEST_MODE=1 TERALAB_DF="$shim_bin/df" TERALAB_DU="$shim_bin/du"
		if [ "$scenario" = "short" ]; then
			export TERALAB_TEST_STDOUT_DF="Filesystem 1024-blocks Used Available Capacity Mounted on
/dev/fake 1000 900 100 90% /tmp"
		else
			export TERALAB_TEST_STDOUT_DF="Filesystem 1024-blocks Used Available Capacity Mounted on
/dev/fake 1000000 1000 500000 1% /tmp"
		fi
		export TERALAB_TEST_STDOUT_DU="0 $CI_WORK/data"
		# shellcheck disable=SC1091,SC2034
		source "$CI_REPO/scripts/deploy-local.sh"
		export ROOT="$CI_WORK/root"
		export DATA="$CI_WORK/data"
		export BACKUP_DIR="$CI_WORK/backups"
		export DRY_RUN=1
		export EVIDENCE_DIR="$CI_WORK/evidence"
		check_free_space
	) >/dev/null 2>&1 || rc=$?
	if [ "$scenario" = "enough" ] && [ "$rc" -eq 0 ]; then
		space_ok=1
	fi
	if [ "$scenario" = "short" ] && [ "$rc" -ne 0 ]; then
		space_refused=1
	fi
done
if [ "$space_ok" -eq 1 ] && [ "$space_refused" -eq 1 ]; then
	ok "P0-HARN-012 sourced check_free_space uses the shims"
else
	fail "P0-HARN-012 sourced check_free_space uses the shims"
fi

ci_summary
