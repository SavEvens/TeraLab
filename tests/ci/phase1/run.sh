#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 1 runner: the deploy-stamp and live-evidence contract.
#
# Every inventory row is one case and runs in its own Python process. The
# runner prints TAP (``ok N - ID title`` / ``not ok N - ID title``), fails when
# any case fails, and refuses to start when the inventory and the implemented
# cases disagree.
#
# The cases only read scripts/lib/live_evidence.py and write under temporary
# directories. No root, no network, no Docker, and no host writes.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init

INVENTORY="$HERE/inventory.tsv"
DRIVER="$HERE/driver.py"

if ! python3 "$DRIVER" check "$INVENTORY"; then
	printf 'phase1: inventory and implemented cases disagree\n' >&2
	exit 1
fi

ids=()
titles=()
while IFS= read -r line; do
	[ -n "$line" ] || continue
	case "$line" in
		\#*) continue ;;
	esac
	IFS=$'\t' read -r -a fields <<<"$line"
	[ "${fields[0]}" = "ID" ] && continue
	ids+=("${fields[0]}")
	titles+=("${fields[3]}")
done <"$INVENTORY"

jobs="$(ci_jobs_default)"
running=0
for index in "${!ids[@]}"; do
	id="${ids[$index]}"
	if [ "$running" -ge "$jobs" ]; then
		wait -n 2>/dev/null || true
		running=$((running - 1))
	fi
	(
		set +e
		python3 "$DRIVER" run "$id" >"$CI_WORK/$id.log" 2>&1
		printf '%s\n' "$?" >"$CI_WORK/$id.rc"
	) &
	running=$((running + 1))
done
wait || true

for index in "${!ids[@]}"; do
	id="${ids[$index]}"
	title="${titles[$index]}"
	rc=1
	if [ -f "$CI_WORK/$id.rc" ]; then
		rc="$(cat "$CI_WORK/$id.rc" 2>/dev/null || printf '1')"
	fi
	case "$rc" in
		''|*[!0-9]*) rc=1 ;;
	esac
	if [ "$rc" -eq 0 ]; then
		ok "$id $title"
	else
		fail "$id $title"
		sed 's/^/#   /' "$CI_WORK/$id.log" >&2 || true
	fi
done

if ci_summary; then
	exit 0
fi
exit 1
