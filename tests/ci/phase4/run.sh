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

for script in cli preconditions suites verify cleanup; do
	bash "$HERE/$script.sh" || rc=1
done

exit "$rc"
