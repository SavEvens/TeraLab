#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 2 runner: deploy-local preflight and refusals (P2-*).
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck source=harness.sh
# shellcheck disable=SC1091
source "$HERE/harness.sh"
# shellcheck source=src.sh
# shellcheck disable=SC1091
source "$HERE/src.sh"
# shellcheck source=help.sh
# shellcheck disable=SC1091
source "$HERE/help.sh"
# shellcheck source=workloads.sh
# shellcheck disable=SC1091
source "$HERE/workloads.sh"
# shellcheck source=filesystem.sh
# shellcheck disable=SC1091
source "$HERE/filesystem.sh"
# shellcheck source=cli.sh
# shellcheck disable=SC1091
source "$HERE/cli.sh"
# shellcheck source=artifact.sh
# shellcheck disable=SC1091
source "$HERE/artifact.sh"
p2_global_init
run_src
run_help
run_workloads
run_filesystem
run_cli
run_artifact
ci_summary
