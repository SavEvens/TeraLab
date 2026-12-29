#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Build an unsigned per-user .app. Release signing and notarisation use
# credentials supplied by the environment; no key or certificate is committed.

set -eu

REPO_ROOT=$(CDPATH='' cd -- "$(dirname -- "$0")/../../.." && pwd)
MODULE_DIR="$REPO_ROOT/helper"
OUTPUT="$MODULE_DIR/build/darwin-app"
BUNDLE="$OUTPUT/TeraLab Capture Helper.app"
BINARY="$BUNDLE/Contents/MacOS/teralab-capture-helper"

mkdir -p "$BUNDLE/Contents/MacOS"
cp "$REPO_ROOT/packaging/helper/macos/Info.plist" "$BUNDLE/Contents/Info.plist"
(cd "$MODULE_DIR" && CGO_ENABLED=0 GOOS=darwin GOARCH=${GOARCH:-arm64} \
    go build -trimpath -o "$BINARY" ./cmd/teralab-capture-helper)

if [ -n "${TERALAB_MACOS_SIGNING_IDENTITY:-}" ]; then
    /usr/bin/codesign --force --deep --sign "$TERALAB_MACOS_SIGNING_IDENTITY" "$BUNDLE"
else
    echo "unsigned build: set TERALAB_MACOS_SIGNING_IDENTITY for a signed release" >&2
fi

if [ -n "${TERALAB_MACOS_NOTARY_PROFILE:-}" ]; then
    /usr/bin/ditto -c -k --keepParent "$BUNDLE" "$OUTPUT/TeraLab Capture Helper.zip"
    /usr/bin/xcrun notarytool submit "$OUTPUT/TeraLab Capture Helper.zip" \
        --keychain-profile "$TERALAB_MACOS_NOTARY_PROFILE" --wait
else
    echo "not notarised: set TERALAB_MACOS_NOTARY_PROFILE for a notarised release" >&2
fi

echo "bundle at $BUNDLE (ignored build output)"
