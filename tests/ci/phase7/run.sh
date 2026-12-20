#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 7 runner: test-all.sh, CI, and meta-tests (62 cases).
#
# Runs the three case scripts with continuous TAP numbering, then cross-checks
# the emitted case ids against tests/ci/phase7/inventory.tsv. A run that emits
# fewer than the declared minimum, a duplicate id, or an id missing from the
# inventory fails.
#
# No root, no network, no Docker, no real suite, no host writes: every fixture
# lives under a temp directory that is removed on exit.
set -Eeuo pipefail

# Keep Python bytecode out of the checkout (the licence gate scans tests/).
export PYTHONDONTWRITEBYTECODE=1

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"

base="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
WORK="$(mktemp -d "$base/teralab-p7.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

LOG="$WORK/tap.log"
: >"$LOG"
rc=0

parts=(pre.sh mode.sh ci.sh)
offsets=(0 20 41)
jobs="$(ci_jobs_default)"
running=0
for index in "${!parts[@]}"; do
	script="${parts[$index]}"
	if [ "$running" -ge "$jobs" ]; then
		wait -n 2>/dev/null || true
		running=$((running - 1))
	fi
	offset="${offsets[$index]}"
	(
		set +e
		P7_BASE="$offset" bash "$HERE/$script" >"$WORK/$script.out" 2>&1
		printf '%s\n' "$?" >"$WORK/$script.rc"
	) &
	running=$((running + 1))
done
wait || true
for script in "${parts[@]}"; do
	printf '\n# phase 7: %s\n' "${script%.sh}" >>"$LOG"
	if [ -f "$WORK/$script.out" ]; then
		cat "$WORK/$script.out" >>"$LOG"
	fi
	status=1
	if [ -f "$WORK/$script.rc" ]; then
		status="$(cat "$WORK/$script.rc" 2>/dev/null || printf '1')"
	fi
	case "$status" in
		''|*[!0-9]*) status=1 ;;
	esac
	if [ "$status" -ne 0 ]; then
		rc=1
	fi
done
cat "$LOG"

tap_ids="$WORK/tap.ids"
inv_ids="$WORK/inv.ids"
grep -oE '^(ok|not ok) [0-9]+ - P7-[A-Z]+-[0-9]{3}' "$LOG" |
	awk '{ print $4 }' | sort -u >"$tap_ids"
awk -F'\t' '!/^#/ && NF && $1 ~ /^P7-/ { print $1 }' \
	"$HERE/inventory.tsv" | sort -u >"$inv_ids"

cases="$(grep -cE '^(ok|not ok) [0-9]+ - ' "$LOG" || true)"
failed="$(grep -cE '^not ok [0-9]+ - ' "$LOG" || true)"
skipped="$(grep -cE '^ok [0-9]+ - .* # SKIP ' "$LOG" || true)"
minimum="$(awk '!/^#/ && NF { print; exit }' "$HERE/minimum" 2>/dev/null)"

if [ "$cases" -ne 62 ] || [ "$failed" -ne 0 ] || [ "$skipped" -ne 0 ]; then
	rc=1
fi
if ! diff -q "$tap_ids" "$inv_ids" >/dev/null; then
	printf '# phase 7: emitted case ids and inventory ids differ\n' >&2
	diff -u "$tap_ids" "$inv_ids" >&2 || true
	rc=1
fi

printf '\n# phase 7 cases: %s (minimum %s), failed %s, skipped %s\n' \
	"$cases" "${minimum:-unset}" "$failed" "$skipped"

if [ "$rc" -ne 0 ]; then
	printf 'phase7: FAILED\n' >&2
	exit 1
fi
printf 'phase7: PASS\n'
