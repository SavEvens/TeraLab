#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Removes only the current user's binary and optional systemd --user unit.

set -eu

UNIT="$HOME/.config/systemd/user/teralab-capture-helper.service"

if [ -f "$UNIT" ]; then
    systemctl --user disable teralab-capture-helper.service 2>/dev/null || true
    rm -f "$UNIT"
    systemctl --user daemon-reload 2>/dev/null || true
fi
rm -f "$HOME/.local/bin/teralab-capture-helper"
echo "TeraLab Capture Helper removed for the current user"
