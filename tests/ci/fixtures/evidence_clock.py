#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Run the evidence helper with a fixed clock in a disposable fixture."""

import importlib.util
import sys
from unittest.mock import patch


def main():
    clock, path, *args = sys.argv[1:]
    sys.dont_write_bytecode = True
    spec = importlib.util.spec_from_file_location("fixture_live_evidence", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    now = module.parse_timestamp(clock, "fixture clock")
    with patch.object(module, "utc_now", return_value=now):
        return module.main(args)


if __name__ == "__main__":
    sys.exit(main())
