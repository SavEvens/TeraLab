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

base="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
WORK="$(mktemp -d "$base/teralab-p7.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

LOG="$WORK/tap.log"
: >"$LOG"
rc=0

run_part() {
	local script="$1" offset="$2"
	printf '\n# phase 7: %s\n' "${script%.sh}"
	if ! P7_BASE="$offset" bash "$HERE/$script" 2>&1 | tee -a "$LOG"; then
		rc=1
	fi
}

run_part pre.sh 0
run_part mode.sh 20
run_part ci.sh 41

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
