#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 0 runner: testability and harness foundation.
#
# The three groups run in order and share one TAP stream:
#   harness.sh      P0-HARN-001..012  harness self-tests
#   equivalence.sh  P0-EQ-001..018    evidence/stamp contract and equivalence
#   static.sh       P0-STAT-001..010  L0 static and tooling gates
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"

export PYTHONDONTWRITEBYTECODE=1

jobs="$(ci_jobs_default)"
base="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
WORK="$(mktemp -d "$base/teralab-p0.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

scripts=(harness equivalence static)
running=0
for script in "${scripts[@]}"; do
	if [ "$running" -ge "$jobs" ]; then
		wait -n 2>/dev/null || true
		running=$((running - 1))
	fi
	(
		set +e
		bash "$HERE/$script.sh" >"$WORK/$script.out" 2>&1
		printf '%s\n' "$?" >"$WORK/$script.rc"
	) &
	running=$((running + 1))
done
wait || true

status=0
for script in "${scripts[@]}"; do
	if [ -f "$WORK/$script.out" ]; then
		cat "$WORK/$script.out"
	fi
	rc=1
	if [ -f "$WORK/$script.rc" ]; then
		rc="$(cat "$WORK/$script.rc" 2>/dev/null || printf '1')"
	fi
	case "$rc" in
		''|*[!0-9]*) rc=1 ;;
	esac
	if [ "$rc" -ne 0 ]; then
		printf 'phase0: %s failed (exit %d)\n' "$script" "$rc" >&2
		status=1
	fi
done

exit "$status"
