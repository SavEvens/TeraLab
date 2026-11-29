#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Private mount namespace for the Phase 3 deploy lifecycle tests.
#
# `unshare -rm` maps the unprivileged caller to root inside a new user and
# mount namespace. It is not host root: the caller's real uid owns every file
# outside the namespace, and nothing here survives the process. Three fixed
# paths that the deploy helper reads or writes are replaced with fixtures:
#
#   /etc/teralab   configuration the data backup includes (never the host's)
#   /opt/teralab   installed tree restored by --rollback (bind mount)
#   /var/backups   backup directory used by --rollback (bind mount)
#
# Every other path is unchanged, and the command runs with the caller's
# environment. If the kernel refuses unprivileged user namespaces the whole
# phase fails loudly in run.sh; it never falls back to the live paths.
set -euo pipefail

world="$1"
shift
mkdir -p "$world/opt" "$world/backups-ns"
mount --bind "$world/etc-ateralab" /etc/teralab
mount --bind "$world/opt" /opt/teralab
mount --bind "$world/backups-ns" /var/backups
exec "$@"
