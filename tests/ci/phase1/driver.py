#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Run one Phase 1 case, or check the Phase 1 inventory.

Usage::

    python3 tests/ci/phase1/driver.py check tests/ci/phase1/inventory.tsv
    python3 tests/ci/phase1/driver.py list
    python3 tests/ci/phase1/driver.py run P1-EV-001

``check`` validates the inventory contract before any case runs: exactly 100
rows, phase 1, the four documented ID ranges, one row per implemented case,
and no duplicate or empty fields. ``run`` executes exactly one case in its own
process so a failure cannot leak state into the next case.
"""

from __future__ import annotations

import re
import sys
import traceback
from pathlib import Path

sys.dont_write_bytecode = True

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import cases  # noqa: E402  (path setup has to happen first)

COLUMNS = [
    "ID",
    "phase",
    "group",
    "title",
    "layer",
    "runtime",
    "requirement",
    "mutation",
    "owner",
]
EXPECTED_GROUPS = {"EV": 40, "ST": 30, "PAIR": 20, "MAL": 10}
ID_RE = re.compile(r"^P1-(EV|ST|PAIR|MAL)-(\d{3})$")
LAYER_RE = re.compile(r"^L[0-9]+$")


def check_inventory(path: str) -> list[str]:
    """Return every contract violation in the Phase 1 inventory."""
    errors: list[str] = []
    rows: list[list[str]] = []
    header_seen = False
    try:
        handle = open(path, encoding="utf-8")
    except OSError as exc:
        return [f"cannot read the inventory: {exc}"]

    with handle:
        for number, line in enumerate(handle, 1):
            line = line.rstrip("\n")
            if not line or line.startswith("#"):
                continue
            fields = line.split("\t")
            if fields[0] == "ID":
                header_seen = True
                if fields != COLUMNS:
                    errors.append(f"{path}:{number}: header is not {COLUMNS}")
                continue
            if len(fields) != len(COLUMNS):
                errors.append(
                    f"{path}:{number}: expected {len(COLUMNS)} columns, "
                    f"got {len(fields)}"
                )
                continue
            for index in (0, 1, 2, 3, 4, 5, 6, 7, 8):
                if not fields[index].strip():
                    errors.append(
                        f"{path}:{number}: column {COLUMNS[index]} is empty"
                    )
            rows.append(fields)

    if not header_seen:
        errors.append(f"{path}: missing the {COLUMNS} header row")
    if len(rows) != 100:
        errors.append(f"{path}: expected 100 case rows, found {len(rows)}")

    seen: set[str] = set()
    per_group: dict[str, list[int]] = {group: [] for group in EXPECTED_GROUPS}
    for fields in rows:
        case_id, phase, group, title, layer, runtime, requirement, mutation, owner = fields
        match = ID_RE.match(case_id)
        if not match:
            errors.append(f"{path}: bad case id {case_id!r}")
            continue
        if group != match.group(1):
            errors.append(f"{path}: {case_id} group column is {group!r}")
        if phase != "1":
            errors.append(f"{path}: {case_id} phase column is {phase!r}, expected '1'")
        if not LAYER_RE.match(layer):
            errors.append(f"{path}: {case_id} layer {layer!r} is not L<n>")
        if not runtime:
            errors.append(f"{path}: {case_id} runtime is empty")
        if not title or len(title) < 10:
            errors.append(f"{path}: {case_id} title is empty or too short")
        if not requirement:
            errors.append(f"{path}: {case_id} requirement is empty")
        if not mutation:
            errors.append(f"{path}: {case_id} mutation is empty")
        if not owner:
            errors.append(f"{path}: {case_id} owner is empty")
        if case_id in seen:
            errors.append(f"{path}: duplicate case id {case_id}")
        seen.add(case_id)
        per_group[match.group(1)].append(int(match.group(2)))

    for group, expected in EXPECTED_GROUPS.items():
        numbers = sorted(per_group.get(group, []))
        if len(numbers) != expected:
            errors.append(
                f"{path}: group {group} has {len(numbers)} rows, expected {expected}"
            )
        if numbers != list(range(1, expected + 1)):
            errors.append(
                f"{path}: group {group} ids are not {group}-001..{group}-{expected:03d}"
            )

    inventory_ids = {fields[0] for fields in rows}
    implemented = set(cases.CASES)
    missing = sorted(inventory_ids - implemented)
    extra = sorted(implemented - inventory_ids)
    if missing:
        errors.append(f"{path}: inventory ids without a case: {missing}")
    if extra:
        errors.append(f"{path}: implemented cases missing from the inventory: {extra}")

    return errors


def run_case(case_id: str) -> int:
    function = cases.CASES.get(case_id)
    if function is None:
        print(f"unknown case id: {case_id}", file=sys.stderr)
        return 2
    try:
        function()
    except AssertionError as exc:
        print(f"{case_id}: {exc}", file=sys.stderr)
        return 1
    except Exception:  # noqa: BLE001 - a crash is a case failure, not a pass
        traceback.print_exc()
        return 1
    return 0


def main(argv: list[str]) -> int:
    if not argv:
        print(__doc__.strip(), file=sys.stderr)
        return 2
    action = argv[0]
    if action == "check":
        if len(argv) != 2:
            print("usage: driver.py check INVENTORY", file=sys.stderr)
            return 2
        errors = check_inventory(argv[1])
        for message in errors:
            print(f"phase1 inventory: {message}", file=sys.stderr)
        return 1 if errors else 0
    if action == "list":
        for case_id in sorted(cases.CASES):
            print(case_id)
        return 0
    if action == "run":
        if len(argv) != 2:
            print("usage: driver.py run CASE_ID", file=sys.stderr)
            return 2
        return run_case(argv[1])
    print(f"unknown action: {action}", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
