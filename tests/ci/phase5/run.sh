#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CI="$(dirname "$HERE")"
export PATH="${HOME}/.local/node/bin:/usr/local/bin:/usr/bin:/bin:${PATH}"
exec node --test --test-reporter=tap "$CI/live-mjs.test.mjs"
