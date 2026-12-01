#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Per-user app install with an OPTIONAL LaunchAgent. No sudo, no root daemon.

set -eu

BUNDLE=${1:-"helper/build/darwin-app/TeraLab Capture Helper.app"}
APP_DIR="$HOME/Applications"
DEST="$APP_DIR/TeraLab Capture Helper.app"
LAUNCH_AGENTS="$HOME/Library/LaunchAgents"
PLIST="$LAUNCH_AGENTS/com.teralab.capture-helper.plist"

mkdir -p "$APP_DIR"
rm -rf "$DEST"
cp -R "$BUNDLE" "$DEST"
echo "installed $DEST for the current user"

if [ "${TERALAB_HELPER_STARTUP:-0}" = "1" ]; then
    mkdir -p "$LAUNCH_AGENTS"
    sed -e "s|__BUNDLE_PATH__|$DEST|g" \
        -e "s|__SETTINGS_PATH__|$HOME/.config/teralab-capture-helper/settings.json|g" \
        "$(dirname -- "$0")/launchagent.plist" > "$PLIST"
    launchctl unload "$PLIST" 2>/dev/null || true
    launchctl load "$PLIST"
    echo "optional per-user LaunchAgent enabled"
fi
