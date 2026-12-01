#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Removes only the current user's app bundle and optional LaunchAgent.

set -eu

DEST="$HOME/Applications/TeraLab Capture Helper.app"
PLIST="$HOME/Library/LaunchAgents/com.teralab.capture-helper.plist"

if [ -f "$PLIST" ]; then
    launchctl unload "$PLIST" 2>/dev/null || true
    rm -f "$PLIST"
fi
rm -rf "$DEST"
echo "TeraLab Capture Helper app removed for the current user"
