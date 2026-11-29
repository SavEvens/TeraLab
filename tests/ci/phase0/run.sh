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
status=0

bash "$HERE/harness.sh" || status=1
bash "$HERE/equivalence.sh" || status=1
bash "$HERE/static.sh" || status=1

exit "$status"
