#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 4 runner: live-check modes, suites, and verify.
#
# Every case is unprivileged, offline, and isolated in a temp directory. The
# fake npm, the recording shims, and a throwaway git repository stand in for the
# host; the mock live server is only used for the open-setup precondition.
set -Eeuo pipefail

# Keep Python bytecode out of the checkout.
export PYTHONDONTWRITEBYTECODE=1

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
rc=0
# shellcheck disable=SC1091
source "$HERE/../lib.sh"

jobs="$(ci_jobs_default)"
[ "$jobs" -gt 5 ] && jobs=5

base="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
WORK="$(mktemp -d "$base/teralab-p4.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

scripts=(cli preconditions suites verify cleanup)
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

for script in "${scripts[@]}"; do
	if [ -f "$WORK/$script.out" ]; then
		cat "$WORK/$script.out"
	fi
	status=1
	if [ -f "$WORK/$script.rc" ]; then
		status="$(cat "$WORK/$script.rc" 2>/dev/null || printf '1')"
	fi
	case "$status" in
		''|*[!0-9]*) status=1 ;;
	esac
	if [ "$status" -ne 0 ]; then
		printf 'phase4: %s failed (exit %d)\n' "$script" "$status" >&2
		rc=1
	fi
done

exit "$rc"
