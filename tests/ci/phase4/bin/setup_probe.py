#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Probe the mock setup endpoint for the Phase 4 open-setup precondition.

The real live smoke suite must refuse to run against a host whose setup flow is
still open. This probe reproduces that precondition against the mock server:
POST /api/v2/setup without a token. A 200 means setup is open (failure); any
4xx means the first-run flow is closed (success).
"""

import json
import sys
import urllib.error
import urllib.request


def main(argv: list[str]) -> int:
    if len(argv) != 2:
        print("usage: setup_probe.py URL", file=sys.stderr)
        return 2
    base = argv[1].rstrip("/")
    request = urllib.request.Request(
        f"{base}/api/v2/setup",
        data=json.dumps({"username": "probe"}).encode("utf-8"),
        method="POST",
        headers={"Content-Type": "application/json"},
    )
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            status = response.status
    except urllib.error.HTTPError as error:
        status = error.code
    except OSError as error:
        print(f"setup probe could not reach {base}: {error}", file=sys.stderr)
        return 1
    if status == 200:
        print("setup is open", file=sys.stderr)
        return 1
    print(f"setup closed (HTTP {status})")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
