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

while IFS= read -r line; do
	[ -n "$line" ] || continue
	case "$line" in
		\#*) continue ;;
	esac
	IFS=$'\t' read -r -a fields <<<"$line"
	[ "${fields[0]}" = "ID" ] && continue
	id="${fields[0]}"
	title="${fields[3]}"
	case_log="$CI_WORK/$id.log"
	if python3 "$DRIVER" run "$id" >"$case_log" 2>&1; then
		ok "$id $title"
	else
		fail "$id $title"
		sed 's/^/#   /' "$case_log" >&2 || true
	fi
done <"$INVENTORY"

if ci_summary; then
	exit 0
fi
exit 1
