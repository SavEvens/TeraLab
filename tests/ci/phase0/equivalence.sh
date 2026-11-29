#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 0 refactor-equivalence cases (P0-EQ-001..018).
#
# The cases live in tests/ci/live_evidence_test.py. The TAP wrapper turns each
# unittest method into one counted case and assigns the P0-EQ-NNN ID from the
# inventory, so a TAP line and an inventory row are one-to-one.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
exec python3 "$HERE/../tap_runner.py" --ids "$HERE/equivalence.ids.tsv" \
	"$HERE/../live_evidence_test.py"
