#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Per-user binary install with an OPTIONAL systemd --user unit.
# No sudo, root service, setuid, setcap or privileged helper.

set -eu

BINARY=${1:-"helper/build/linux-amd64/teralab-capture-helper"}
BIN_DIR="$HOME/.local/bin"
UNIT_DIR="$HOME/.config/systemd/user"
SETTINGS_DIR="$HOME/.config/teralab-capture-helper"

mkdir -p "$BIN_DIR" "$SETTINGS_DIR"
cp "$BINARY" "$BIN_DIR/teralab-capture-helper"
chmod 0755 "$BIN_DIR/teralab-capture-helper"
echo "installed $BIN_DIR/teralab-capture-helper for the current user"
echo "create $SETTINGS_DIR/settings.json with explicit enrolled origins"

if [ "${TERALAB_HELPER_STARTUP:-0}" = "1" ]; then
    mkdir -p "$UNIT_DIR"
    cp "$(dirname -- "$0")/teralab-capture-helper.service" \
        "$UNIT_DIR/teralab-capture-helper.service"
    systemctl --user daemon-reload
    systemctl --user enable teralab-capture-helper.service
    echo "optional systemd --user unit enabled"
else
    echo "foreground command: $BIN_DIR/teralab-capture-helper --config $SETTINGS_DIR/settings.json"
fi
