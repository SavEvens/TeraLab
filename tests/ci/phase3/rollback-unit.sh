#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# shellcheck disable=SC2034 # the globals below are consumed by the sourced helper
# Copyright (C) 2026 TeraLab contributors
#
# Run do_rollback(), the real rollback function from scripts/deploy-local.sh,
# against a relocated default root and backup directory.
#
# A real rollback always targets /opt/teralab and /var/backups, and
# TERALAB_TEST_MODE refuses to run against the production paths, so the CLI
# cannot exercise the restore path in a unit test. Sourcing the helper and
# rebinding DEFAULT_ROOT/DEFAULT_BACKUP_DIR keeps every check (symlink,
# readable regular file, backup-directory prefix, root ownership, 0600,
# tarball validity, entry prefix, `..` refusal, service order) and only
# relocates the two paths the restore writes to. Called inside the namespace,
# so root ownership is real.
set -uo pipefail

world="$1"
archive="$2"
export TERALAB_TEST_MODE=1
# The stat shim (world/bin) can report a foreign archive owner; every other
# stat call falls through to the real command.
PATH="$world/bin:$PATH"
export PATH
# The assignments below are the helper's own globals, consumed by the
# sourced do_rollback(); shellcheck cannot see the cross-file use.
# shellcheck disable=SC1090,SC1091
source "$TERALAB_DEPLOY"

ROOT="$world/root"
DATA="$world/data"
BACKUP_DIR="$world/backups"
EVIDENCE_DIR="$world/evidence"
STAMP="$world/evidence/live-deploy.json"
DEFAULT_ROOT="$world/root"
DEFAULT_BACKUP_DIR="$world/backups"
SYSTEMCTL="$world/bin/systemctl"
TAR="$world/bin/tar"
DRY_RUN=0
ROLLBACK="$archive"
do_rollback
