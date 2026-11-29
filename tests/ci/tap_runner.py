#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Run unittest modules and print TAP so the phase runner can count cases.

Usage::

    python3 tests/ci/tap_runner.py tests/ci/live_evidence_test.py
    python3 tests/ci/tap_runner.py --ids IDS_FILE tests/ci/live_evidence_test.py

Every test method is one TAP case. The exit status is 0 only when every case
passed; skips are reported as ``ok ... # SKIP`` and do not fail the run.

``--ids`` assigns the case IDs from IDS_FILE so a phase runner can match TAP
lines to its inventory exactly. Each line is either ``ID`` (in run order) or
``test_method<TAB>ID`` for an explicit method mapping. Every case must be
mapped and every mapped ID must appear exactly once.
"""

from __future__ import annotations

import importlib.util
import sys
import unittest
from pathlib import Path

sys.dont_write_bytecode = True


class TapResult(unittest.TestResult):
    def __init__(self, stream, ids=None):
        super().__init__()
        self.stream = stream
        self.index = 0
        self.ids = ids or []
        self.seen_methods = set()

    def _emit(self, verdict, test, suffix="", detail=""):
        self.index += 1
        case_id = None
        if isinstance(self.ids, dict):
            case_id = self.ids.get(test._testMethodName)
        elif self.index <= len(self.ids):
            case_id = self.ids[self.index - 1]
        name = f"{case_id} {test.id()}" if case_id else test.id()
        print(f"{verdict} {self.index} - {name}{suffix}", file=self.stream)
        for line in detail.rstrip().splitlines():
            print(f"# {line}", file=self.stream)

    def addSuccess(self, test):
        super().addSuccess(test)
        self.seen_methods.add(test._testMethodName)
        self._emit("ok", test)

    def addFailure(self, test, err):
        super().addFailure(test, err)
        self.seen_methods.add(test._testMethodName)
        self._emit("not ok", test, detail=self._exc_info_to_string(err, test))

    def addError(self, test, err):
        super().addError(test, err)
        self.seen_methods.add(test._testMethodName)
        self._emit("not ok", test, detail=self._exc_info_to_string(err, test))

    def addSkip(self, test, reason):
        super().addSkip(test, reason)
        self.seen_methods.add(test._testMethodName)
        self._emit("ok", test, suffix=f" # SKIP {reason}")

    def addExpectedFailure(self, test, err):
        super().addExpectedFailure(test, err)
        self.seen_methods.add(test._testMethodName)
        self._emit("ok", test, suffix=" # TODO expected failure")

    def addUnexpectedSuccess(self, test):
        super().addUnexpectedSuccess(test)
        self.seen_methods.add(test._testMethodName)
        self._emit("not ok", test, detail="unexpected success")


def load_module(path):
    spec = importlib.util.spec_from_file_location(Path(path).stem, path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


def read_ids(path):
    rows = []
    with open(path, encoding="utf-8") as handle:
        for line in handle:
            line = line.rstrip("\n")
            if not line.strip() or line.lstrip().startswith("#") or line == "ID":
                continue
            rows.append(line.split("\t"))
    if rows and all(len(row) == 2 for row in rows):
        return {row[0]: row[1] for row in rows}
    return [row[0] for row in rows]


def main(argv):
    ids = None
    if argv and argv[0] == "--ids":
        if len(argv) < 2:
            print("tap_runner: --ids needs a file", file=sys.stderr)
            return 2
        ids = read_ids(argv[1])
        argv = argv[2:]
    if not argv:
        print("usage: tap_runner.py [--ids IDS_FILE] TEST_FILE [TEST_FILE...]",
              file=sys.stderr)
        return 2
    suite = unittest.TestSuite()
    for path in argv:
        suite.addTests(unittest.TestLoader().loadTestsFromModule(load_module(path)))
    total = suite.countTestCases()
    if isinstance(ids, dict):
        if len(ids) != total:
            print(f"tap_runner: {len(ids)} mapped IDs but {total} cases",
                  file=sys.stderr)
            return 2
    elif ids is not None and len(ids) != total:
        print(f"tap_runner: {len(ids)} IDs but {total} cases", file=sys.stderr)
        return 2
    print(f"1..{total}")
    result = TapResult(sys.stdout, ids)
    suite.run(result)
    failed = len(result.failures) + len(result.errors) + len(result.unexpectedSuccesses)
    if isinstance(ids, dict):
        seen = {name for name in ids if name in getattr(result, "seen_methods", set())}
        if len(seen) != total:
            print(f"tap_runner: {total - len(seen)} cases have no mapped ID",
                  file=sys.stderr)
            failed += 1
    print(f"# tests {result.testsRun} failed {failed} skipped {len(result.skipped)}")
    return 0 if result.wasSuccessful() and failed == 0 else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
