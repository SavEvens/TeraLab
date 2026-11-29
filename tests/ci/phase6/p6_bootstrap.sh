#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Bootstrap for one Phase 6 diagnostics run.
#
# The runner invokes this file under `env -i` with a controlled PATH. Sourcing
# p6_functions.sh installs and exports the fake-command wrappers, then the
# helper under test runs in a child bash that imports them. The helper's own
# `PATH=...` assignment cannot defeat a function, so the fake host stays in
# force even though it prepends /usr/sbin and /usr/bin.
set -u

# shellcheck source=./p6_functions.sh
# shellcheck disable=SC1091
source "$P6_FUNCTIONS"
bash "$P6_SCRIPT"
