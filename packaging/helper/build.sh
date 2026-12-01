#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Cross-compile the unprivileged capture helper into ignored output directories.
# No signing keys, installers, services or privileged artifacts are produced.

set -eu

REPO_ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
MODULE_DIR="$REPO_ROOT/helper"
TARGETS=${TARGETS:-"windows/amd64 darwin/amd64 darwin/arm64 linux/amd64 linux/arm64"}

if ! command -v go >/dev/null 2>&1; then
    echo "Go 1.27+ is required" >&2
    exit 1
fi

for target in $TARGETS; do
    os=${target%/*}
    arch=${target#*/}
    output="$MODULE_DIR/build/$os-$arch"
    mkdir -p "$output"
    name=teralab-capture-helper
    if [ "$os" = "windows" ]; then
        name=teralab-capture-helper.exe
    fi
    echo "building $os/$arch -> helper/build/$os-$arch/$name"
    (cd "$MODULE_DIR" && CGO_ENABLED=0 GOOS="$os" GOARCH="$arch" \
        go build -trimpath -o "$output/$name" ./cmd/teralab-capture-helper)
done

echo "artifacts are unsigned and remain in helper/build/ (ignored)"
