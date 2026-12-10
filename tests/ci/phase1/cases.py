#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Phase 1 truth table: the deploy-stamp and live-evidence contract.

Every case in ``tests/ci/phase1/inventory.tsv`` maps to exactly one function
here. A case passes when it raises no assertion; a negative case must prove a
rejection (no PASS) and, where the branch allows it, name the exact gate
message so a mutated branch cannot silently change the outcome.

The functions call the three public entry points of
``scripts/lib/live_evidence.py``: :func:`verify_pair`, :func:`assert_schema`,
and :func:`parse_timestamp`. File-level cases use :func:`verify_files` and
:func:`atomic_write` through that same module.

Every field the schema validates is also checked by :func:`verify_pair`
before its historical field checks, so malformed artifact, sha256, backup,
installedVersion, evidence-url, or unknown-key documents are rejected by
``--verify`` as well as by the schema validator. The affected cases assert
both gates.

No root, no network, no Docker, and no host writes. The clock is fixed, and
every file is written under ``tempfile.TemporaryDirectory``.
"""

from __future__ import annotations

import datetime
import json
import os
import sys
import tempfile
from pathlib import Path
from typing import Callable

sys.dont_write_bytecode = True

REPO = Path(__file__).resolve().parents[3]
MODULE_PATH = REPO / "scripts" / "lib" / "live_evidence.py"

_COMMIT = "0123456789abcdef" * 2 + "01234567"
assert len(_COMMIT) == 40
COMMIT = _COMMIT
OTHER_COMMIT = "b" * 40
BRANCH = "test/v1.6-stability"
VERSION = "1.6.0-rc1"
MAX_AGE = 7 * 86400
NOW = datetime.datetime(2026, 11, 29, 12, 0, 0, tzinfo=datetime.timezone.utc)

#: Sentinel used to delete a key while building a mutated document.
MISSING = object()


def _load_module():
    import importlib.util

    spec = importlib.util.spec_from_file_location("teralab_live_evidence_p1", MODULE_PATH)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


live_evidence = _load_module()


# ---------------------------------------------------------------------------
# Builders
# ---------------------------------------------------------------------------
def iso(moment: datetime.datetime) -> str:
    """Render an aware datetime the way the shell tools write it."""
    return moment.isoformat(timespec="seconds")


def _apply(document: dict, changes: dict) -> dict:
    for key, value in changes.items():
        if value is MISSING:
            document.pop(key, None)
        elif key in ("tests", "checks", "suites") and isinstance(value, dict) and isinstance(
            document.get(key), dict
        ):
            merged = dict(document[key])
            merged.update(value)
            document[key] = merged
        else:
            document[key] = value
    return document


def stamp(**changes) -> dict:
    """A valid deploy stamp; ``changes`` mutate top-level keys."""
    document = live_evidence.build_stamp(
        commit=COMMIT,
        branch=BRANCH,
        version=VERSION,
        installed_version="1.6.0~rc1-1",
        deployed_at=iso(NOW - datetime.timedelta(seconds=60)),
        artifact="/var/tmp/teralab/teralab_1.6dev_all.deb",
        artifact_sha256="a" * 64,
        backup="/var/tmp/teralab/backup/data.tgz",
        code_backup="/var/tmp/teralab/backup/code.tgz",
        tests_ran=True,
        tests_skipped=False,
        checks={key: True for key in live_evidence.STAMP_CHECKS},
    )
    return _apply(document, changes)


def evidence(**changes) -> dict:
    """Valid live-check evidence; ``changes`` mutate top-level keys."""
    document = live_evidence.build_evidence(
        commit=COMMIT,
        branch=BRANCH,
        version=VERSION,
        url="http://127.0.0.1",
        started_at=iso(NOW),
        duration_ms=5000,
        suites={
            "smoke": {
                "pass": True,
                "checks": [{"name": "health", "pass": True}],
            }
        },
        overall="pass",
    )
    return _apply(document, changes)


# ---------------------------------------------------------------------------
# Gate wrappers
# ---------------------------------------------------------------------------
def gate(ev: dict | None, st: dict | None, **options) -> list[str]:
    """Run the merge-gate comparison against the fixed expected values."""
    settings = {
        "commit": COMMIT,
        "branch": BRANCH,
        "version": VERSION,
        "max_age": MAX_AGE,
        "now": NOW,
    }
    settings.update(options)
    return live_evidence.verify_pair(ev, st, **settings)


def verify_files(evidence_path: Path, stamp_path: Path, **options) -> list[str]:
    """Run the file-level gate used by ``live-check --verify``."""
    settings = {
        "commit": COMMIT,
        "branch": BRANCH,
        "version": VERSION,
        "max_age": MAX_AGE,
        "now": NOW,
    }
    settings.update(options)
    return live_evidence.verify_files(str(evidence_path), str(stamp_path), **settings)


def write_json(path: Path, document: dict) -> None:
    path.write_text(json.dumps(document, indent=2), encoding="utf-8")


# ---------------------------------------------------------------------------
# Assertions
# ---------------------------------------------------------------------------
def expect_pass(errors: list[str]) -> None:
    """Assert that a gate accepted the document (an empty error list)."""
    assert errors == [], f"expected the gate to pass, got {errors!r}"


def expect_rejected(errors: list[str], *fragments: str) -> None:
    """Assert that the verifier rejected the pair and named the branch."""
    assert errors, "expected the gate to reject the pair, but it reported PASS"
    joined = "\n".join(errors)
    for fragment in fragments:
        assert fragment in joined, f"missing {fragment!r} in {errors!r}"


def expect_schema_rejected(errors: list[str], *fragments: str) -> None:
    """Assert that the schema validator rejected the document."""
    assert errors, "expected the schema to reject the document, but it was valid"
    joined = "\n".join(errors)
    for fragment in fragments:
        assert fragment in joined, f"missing {fragment!r} in {errors!r}"


def expect_parse(value, expected: datetime.datetime, label: str = "timestamp") -> None:
    parsed = live_evidence.parse_timestamp(value, label)
    assert parsed == expected, f"parsed {parsed!r}, expected {expected!r}"


# ---------------------------------------------------------------------------
# Case registry
# ---------------------------------------------------------------------------
CASES: dict[str, Callable[[], None]] = {}


def case(case_id: str):
    def register(function: Callable[[], None]) -> Callable[[], None]:
        assert case_id not in CASES, f"duplicate case id: {case_id}"
        CASES[case_id] = function
        return function

    return register


# ===========================================================================
# Evidence fields (P1-EV-001..040)
# ===========================================================================
@case("P1-EV-001")
def ev_001_valid_evidence():
    ev = evidence()
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(live_evidence.assert_schema(stamp(), "stamp"))
    expect_pass(gate(ev, stamp()))


@case("P1-EV-002")
def ev_002_commit_decimal_digits():
    commit = "0123456789" * 4
    ev = evidence(commit=commit)
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(gate(ev, stamp(commit=commit), commit=commit))


@case("P1-EV-003")
def ev_003_branch_with_slashes():
    branch = "feature/v1.6/evidence-contract"
    ev = evidence(branch=branch)
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(gate(ev, stamp(branch=branch), branch=branch))


@case("P1-EV-004")
def ev_004_version_prerelease():
    version = "1.6.0-rc.1+build.7"
    ev = evidence(version=version)
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(gate(ev, stamp(version=version), version=version))


@case("P1-EV-005")
def ev_005_https_ipv6_url():
    ev = evidence(url="https://[::1]:8443/")
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(gate(ev, stamp()))


@case("P1-EV-006")
def ev_006_startedat_z_suffix():
    expect_parse("2026-11-29T12:00:00Z", NOW, "evidence startedAt")


@case("P1-EV-007")
def ev_007_startedat_offset():
    expect_parse("2026-11-29T14:00:00+02:00", NOW, "evidence startedAt")


@case("P1-EV-008")
def ev_008_startedat_naive():
    parsed = live_evidence.parse_timestamp("2026-11-29T12:00:00", "evidence startedAt")
    assert parsed == NOW, f"naive timestamp parsed as {parsed!r}"
    assert parsed.utcoffset() == datetime.timedelta(0), "naive timestamp is not UTC"


@case("P1-EV-009")
def ev_009_duration_floor_accepted():
    ev = evidence(durationMs=1000)
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(gate(ev, stamp()))


@case("P1-EV-010")
def ev_010_page_errors_accepted():
    ev = evidence(pageErrors=["console error: request failed with 500"])
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_pass(gate(ev, stamp()))


@case("P1-EV-011")
def ev_011_wrong_tool():
    ev = evidence(tool="teralab-deploy-local")
    expect_rejected(gate(ev, stamp()), "evidence tool is not teralab-live-check")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence tool is not teralab-live-check",
    )


@case("P1-EV-012")
def ev_012_pass_false():
    ev = evidence(**{"pass": False})
    expect_rejected(gate(ev, stamp()), "evidence does not report pass: true")


@case("P1-EV-013")
def ev_013_pass_not_boolean():
    ev = evidence(**{"pass": "true"})
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence pass is not a boolean",
    )
    expect_rejected(gate(ev, stamp()), "evidence does not report pass: true")


@case("P1-EV-014")
def ev_014_commit_uppercase():
    ev = evidence(commit="A" * 40)
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence commit is not a 40-hex commit id",
    )
    expect_rejected(gate(ev, stamp(commit="A" * 40)), "evidence commit")


@case("P1-EV-015")
def ev_015_commit_null():
    ev = evidence(commit=None)
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence commit is not a 40-hex commit id",
    )
    expect_rejected(gate(ev, stamp()), "evidence commit")


@case("P1-EV-016")
def ev_016_branch_empty():
    ev = evidence(branch="")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence branch is missing",
    )


@case("P1-EV-017")
def ev_017_branch_numeric():
    ev = evidence(branch=17)
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence branch is missing",
    )


@case("P1-EV-018")
def ev_018_version_empty():
    ev = evidence(version="")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence version is missing",
    )


@case("P1-EV-019")
def ev_019_version_boolean():
    ev = evidence(version=False)
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence version is missing",
    )


@case("P1-EV-020")
def ev_020_url_missing():
    ev = evidence(url=MISSING)
    expect_rejected(gate(ev, stamp()), "evidence url is missing")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence url is missing",
    )


@case("P1-EV-021")
def ev_021_url_scheme():
    ev = evidence(url="ftp://127.0.0.1/live")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence url does not start with http(s)://",
    )
    expect_rejected(
        gate(ev, stamp()),
        "evidence url does not start with http(s)://",
    )


@case("P1-EV-022")
def ev_022_startedat_garbage():
    ev = evidence(startedAt="yesterday")
    expect_rejected(
        gate(ev, stamp()),
        "evidence startedAt is not an ISO-8601 timestamp",
    )


@case("P1-EV-023")
def ev_023_startedat_missing():
    ev = evidence(startedAt=MISSING)
    expect_rejected(gate(ev, stamp()), "evidence startedAt is missing")


@case("P1-EV-024")
def ev_024_duration_below_floor():
    ev = evidence(durationMs=999)
    expect_rejected(gate(ev, stamp()), "implausibly short (minimum 1000)")


@case("P1-EV-025")
def ev_025_duration_negative():
    ev = evidence(durationMs=-1)
    expect_rejected(gate(ev, stamp()), "evidence durationMs is missing or invalid")


@case("P1-EV-026")
def ev_026_duration_boolean():
    ev = evidence(durationMs=True)
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence durationMs is missing or invalid",
    )
    expect_rejected(gate(ev, stamp()), "evidence durationMs is missing or invalid")


@case("P1-EV-027")
def ev_027_duration_string():
    ev = evidence(durationMs="5000")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence durationMs is missing or invalid",
    )
    expect_rejected(gate(ev, stamp()), "evidence durationMs is missing or invalid")


@case("P1-EV-028")
def ev_028_page_errors_missing():
    ev = evidence(pageErrors=MISSING)
    expect_rejected(gate(ev, stamp()), "evidence pageErrors is not a list")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence pageErrors is not a list",
    )


@case("P1-EV-029")
def ev_029_suites_missing():
    ev = evidence(suites=MISSING)
    expect_rejected(gate(ev, stamp()), "evidence suites is missing")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence suites is missing",
    )


@case("P1-EV-030")
def ev_030_smoke_missing():
    ev = evidence()
    del ev["suites"]["smoke"]
    expect_rejected(
        gate(ev, stamp()),
        "the required smoke suite is missing or did not pass",
    )


@case("P1-EV-031")
def ev_031_smoke_failed():
    ev = evidence()
    ev["suites"]["smoke"]["pass"] = False
    expect_rejected(
        gate(ev, stamp()),
        "the required smoke suite is missing or did not pass",
        "suite 'smoke' did not pass",
    )


@case("P1-EV-032")
def ev_032_extra_suite_failed():
    ev = evidence(suites={"full": {"pass": False, "checks": []}})
    expect_rejected(gate(ev, stamp()), "suite 'full' did not pass")


@case("P1-EV-033")
def ev_033_deploystamp_wrong_name():
    ev = evidence(deployStamp="deploy.json")
    expect_rejected(
        gate(ev, stamp()),
        "evidence deployStamp does not name the canonical live-deploy.json",
    )


@case("P1-EV-034")
def ev_034_unknown_key_strict_only():
    ev = evidence(extra="smuggled")
    expect_pass(live_evidence.assert_schema(ev, "evidence"))
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence", strict=True),
        "evidence has an unknown key: extra",
    )
    expect_rejected(
        gate(ev, stamp()),
        "evidence has an unknown key: extra",
    )


@case("P1-EV-035")
def ev_035_suite_not_object():
    ev = evidence(suites={"weird": "not-an-object"})
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence suite 'weird' is not an object",
    )


@case("P1-EV-036")
def ev_036_suite_pass_not_boolean():
    ev = evidence(suites={"extra": {"pass": "yes", "checks": []}})
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence suite 'extra' pass is not a boolean",
    )


@case("P1-EV-037")
def ev_037_suite_checks_not_list():
    ev = evidence(suites={"extra": {"pass": True, "checks": "nope"}})
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence suite 'extra' checks is not a list",
    )


@case("P1-EV-038")
def ev_038_deploystamp_missing():
    ev = evidence(**{"deployStamp": MISSING})
    expect_rejected(
        gate(ev, stamp()),
        "evidence deployStamp does not name the canonical live-deploy.json",
    )
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence deployStamp is not live-deploy.json",
    )


@case("P1-EV-039")
def ev_039_duration_missing():
    ev = evidence(durationMs=MISSING)
    expect_rejected(gate(ev, stamp()), "evidence durationMs is missing or invalid")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence durationMs is missing or invalid",
    )


@case("P1-EV-040")
def ev_040_tool_missing():
    ev = evidence(tool=MISSING)
    expect_rejected(gate(ev, stamp()), "evidence tool is not teralab-live-check")
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence tool is not teralab-live-check",
    )


# ===========================================================================
# Stamp fields (P1-ST-001..030)
# ===========================================================================
@case("P1-ST-001")
def st_001_valid_stamp():
    st = stamp()
    expect_pass(live_evidence.assert_schema(st, "stamp"))
    expect_pass(gate(evidence(), st))


@case("P1-ST-002")
def st_002_deployedat_z_suffix():
    st = stamp(deployedAt="2026-11-29T12:00:00Z")
    expect_pass(live_evidence.assert_schema(st, "stamp"))
    expect_pass(gate(evidence(), st))


@case("P1-ST-003")
def st_003_wrong_tool():
    st = stamp(tool="teralab-live-check")
    expect_rejected(gate(evidence(), st), "deploy stamp tool is not teralab-deploy-local")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp tool is not teralab-deploy-local",
    )


@case("P1-ST-004")
def st_004_pass_false():
    st = stamp(**{"pass": False})
    expect_rejected(gate(evidence(), st), "deploy stamp does not report pass: true")


@case("P1-ST-005")
def st_005_pass_not_boolean():
    st = stamp(**{"pass": "true"})
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp pass is not a boolean",
    )
    expect_rejected(gate(evidence(), st), "deploy stamp does not report pass: true")


@case("P1-ST-006")
def st_006_commit_uppercase():
    st = stamp(commit="A" * 40)
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp commit is not a 40-hex commit id",
    )
    expect_rejected(gate(evidence(), st), "deploy stamp commit")


@case("P1-ST-007")
def st_007_commit_null():
    st = stamp(commit=None)
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp commit is not a 40-hex commit id",
    )


@case("P1-ST-008")
def st_008_branch_empty():
    st = stamp(branch="")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp branch is missing",
    )


@case("P1-ST-009")
def st_009_version_empty():
    st = stamp(version="")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp version is missing",
    )


@case("P1-ST-010")
def st_010_installed_version_missing():
    st = stamp(**{"installedVersion": MISSING})
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp installedVersion is missing",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp installedVersion is missing",
    )


@case("P1-ST-011")
def st_011_deployedat_garbage():
    st = stamp(deployedAt="not-a-timestamp")
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp deployedAt is not an ISO-8601 timestamp",
    )
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp deployedAt is not an ISO-8601 timestamp",
    )


@case("P1-ST-012")
def st_012_deployedat_missing():
    st = stamp(**{"deployedAt": MISSING})
    expect_rejected(gate(evidence(), st), "deploy stamp deployedAt is missing")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp deployedAt is missing",
    )


@case("P1-ST-013")
def st_013_artifact_not_string():
    st = stamp(artifact=42)
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp artifact is not a string",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp artifact is not a string",
    )


@case("P1-ST-014")
def st_014_sha_uppercase():
    st = stamp(artifactSha256="A" * 64)
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp artifactSha256 is not a 64-hex digest",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp artifactSha256 is not a 64-hex digest",
    )


@case("P1-ST-015")
def st_015_sha_short():
    st = stamp(artifactSha256="abc123")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp artifactSha256 is not a 64-hex digest",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp artifactSha256 is not a 64-hex digest",
    )


@case("P1-ST-016")
def st_016_sha_null():
    st = stamp(artifactSha256=None)
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp artifactSha256 is not a 64-hex digest",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp artifactSha256 is not a 64-hex digest",
    )


@case("P1-ST-017")
def st_017_backup_not_string():
    st = stamp(backup=1)
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp backup is not a string",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp backup is not a string",
    )


@case("P1-ST-018")
def st_018_code_backup_not_string():
    st = stamp(codeBackup=[])
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp codeBackup is not a string",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp codeBackup is not a string",
    )


@case("P1-ST-019")
def st_019_tests_not_ran():
    st = stamp(tests={"ran": False})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp does not report tests.ran: true",
    )


@case("P1-ST-020")
def st_020_tests_skipped():
    st = stamp(tests={"skipped": True})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp reports tests.skipped (the gate requires a tested deploy)",
    )


@case("P1-ST-021")
def st_021_tests_ran_not_boolean():
    st = stamp(tests={"ran": "yes"})
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp tests.ran is not a boolean",
    )


@case("P1-ST-022")
def st_022_tests_missing():
    st = stamp(tests=MISSING)
    expect_rejected(gate(evidence(), st), "deploy stamp tests is missing")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp tests is missing",
    )


@case("P1-ST-023")
def st_023_checks_missing():
    st = stamp(checks=MISSING)
    expect_rejected(gate(evidence(), st), "deploy stamp checks is missing")
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp"),
        "stamp checks is missing",
    )


@case("P1-ST-024")
def st_024_services_check_false():
    st = stamp(checks={"services": False})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp check 'services' is not true",
    )


@case("P1-ST-025")
def st_025_health_check_false():
    st = stamp(checks={"health": False})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp check 'health' is not true",
    )


@case("P1-ST-026")
def st_026_ui_check_false():
    st = stamp(checks={"ui": False})
    expect_rejected(gate(evidence(), st), "deploy stamp check 'ui' is not true")


@case("P1-ST-027")
def st_027_setup_closed_check_false():
    st = stamp(checks={"setupClosed": False})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp check 'setupClosed' is not true",
    )


@case("P1-ST-028")
def st_028_security_headers_check_false():
    st = stamp(checks={"securityHeaders": False})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp check 'securityHeaders' is not true",
    )


@case("P1-ST-029")
def st_029_install_perms_check_false():
    st = stamp(checks={"installPerms": False})
    expect_rejected(
        gate(evidence(), st),
        "deploy stamp check 'installPerms' is not true",
    )


@case("P1-ST-030")
def st_030_unknown_key_strict_only():
    st = stamp(extra="smuggled")
    expect_pass(live_evidence.assert_schema(st, "stamp"))
    expect_schema_rejected(
        live_evidence.assert_schema(st, "stamp", strict=True),
        "stamp has an unknown key: extra",
    )
    expect_rejected(
        gate(evidence(), st),
        "stamp has an unknown key: extra",
    )


# ===========================================================================
# Pair and temporal rules (P1-PAIR-001..020)
# ===========================================================================
@case("P1-PAIR-001")
def pair_001_valid():
    expect_pass(gate(evidence(), stamp()))


@case("P1-PAIR-002")
def pair_002_stamp_commit_mismatch():
    expect_rejected(
        gate(evidence(), stamp(commit=OTHER_COMMIT)),
        f"deploy stamp commit {OTHER_COMMIT!r} does not match {COMMIT}",
    )


@case("P1-PAIR-003")
def pair_003_evidence_commit_mismatch():
    expect_rejected(
        gate(evidence(commit=OTHER_COMMIT), stamp()),
        f"evidence commit {OTHER_COMMIT!r} does not match {COMMIT}",
    )


@case("P1-PAIR-004")
def pair_004_stamp_branch_mismatch():
    expect_rejected(
        gate(evidence(), stamp(branch="release/v1.5")),
        "deploy stamp branch 'release/v1.5' does not match",
    )


@case("P1-PAIR-005")
def pair_005_evidence_branch_mismatch():
    expect_rejected(
        gate(evidence(branch="release/v1.5"), stamp()),
        "evidence branch 'release/v1.5' does not match",
    )


@case("P1-PAIR-006")
def pair_006_stamp_version_mismatch():
    expect_rejected(
        gate(evidence(), stamp(version="1.5.9")),
        "deploy stamp version '1.5.9' does not match",
    )


@case("P1-PAIR-007")
def pair_007_evidence_version_mismatch():
    expect_rejected(
        gate(evidence(version="1.5.9"), stamp()),
        "evidence version '1.5.9' does not match",
    )


@case("P1-PAIR-008")
def pair_008_evidence_older_than_stamp():
    ev = evidence(startedAt=iso(NOW - datetime.timedelta(seconds=120)))
    st = stamp(deployedAt=iso(NOW - datetime.timedelta(seconds=60)))
    expect_rejected(gate(ev, st), "evidence is older than the deploy stamp")


@case("P1-PAIR-009")
def pair_009_equal_timestamps():
    ev = evidence(startedAt=iso(NOW))
    st = stamp(deployedAt=iso(NOW))
    expect_pass(gate(ev, st))


@case("P1-PAIR-010")
def pair_010_exactly_max_age():
    ev = evidence(startedAt=iso(NOW - datetime.timedelta(seconds=MAX_AGE)))
    st = stamp(deployedAt=iso(NOW - datetime.timedelta(seconds=MAX_AGE + 60)))
    expect_pass(gate(ev, st))


@case("P1-PAIR-011")
def pair_011_past_max_age():
    ev = evidence(startedAt=iso(NOW - datetime.timedelta(seconds=MAX_AGE + 1)))
    st = stamp(deployedAt=iso(NOW - datetime.timedelta(seconds=MAX_AGE + 120)))
    expect_rejected(gate(ev, st), f"old; limit is {MAX_AGE} seconds")


@case("P1-PAIR-012")
def pair_012_future_evidence():
    ev = evidence(startedAt=iso(NOW + datetime.timedelta(seconds=3600)))
    expect_rejected(
        gate(ev, stamp()),
        "evidence startedAt is in the future",
    )


@case("P1-PAIR-013")
def pair_013_max_age_override_zero():
    ev = evidence(startedAt=iso(NOW - datetime.timedelta(seconds=1)))
    st = stamp(deployedAt=iso(NOW - datetime.timedelta(seconds=2)))
    expect_rejected(gate(ev, st, max_age=0), "old; limit is 0 seconds")


@case("P1-PAIR-014")
def pair_014_require_full_missing():
    expect_rejected(
        gate(evidence(), stamp(), require_full=True),
        "the required full suite is missing or did not pass",
    )


@case("P1-PAIR-015")
def pair_015_require_full_passing():
    ev = evidence(suites={"full": {"pass": True, "checks": []}})
    expect_pass(gate(ev, stamp(), require_full=True))


@case("P1-PAIR-016")
def pair_016_require_full_failing():
    ev = evidence(suites={"full": {"pass": False, "checks": []}})
    expect_rejected(
        gate(ev, stamp(), require_full=True),
        "the required full suite is missing or did not pass",
        "suite 'full' did not pass",
    )


@case("P1-PAIR-017")
def pair_017_extra_full_not_required():
    ev = evidence(suites={"full": {"pass": True, "checks": []}})
    expect_pass(gate(ev, stamp()))


@case("P1-PAIR-018")
def pair_018_failing_smoke_passing_full():
    ev = evidence()
    ev["suites"]["smoke"]["pass"] = False
    ev["suites"]["full"] = {"pass": True, "checks": []}
    expect_rejected(
        gate(ev, stamp()),
        "the required smoke suite is missing or did not pass",
        "suite 'smoke' did not pass",
    )


@case("P1-PAIR-019")
def pair_019_both_files_missing():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        errors = verify_files(root / "evidence.json", root / "stamp.json")
    expect_rejected(
        errors,
        "evidence is not readable valid JSON",
        "deploy stamp is not readable valid JSON",
    )


@case("P1-PAIR-020")
def pair_020_stamp_file_missing():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        write_json(evidence_path, evidence())
        errors = verify_files(evidence_path, root / "stamp.json")
    expect_rejected(errors, "deploy stamp is not readable valid JSON")
    assert "evidence is not readable" not in "\n".join(errors), (
        "a valid evidence file must not be reported unreadable"
    )


# ===========================================================================
# Malformed input and security (P1-MAL-001..010)
# ===========================================================================
@case("P1-MAL-001")
def mal_001_invalid_evidence_json():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        evidence_path.write_text("{not json", encoding="utf-8")
        write_json(stamp_path, stamp())
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(errors, "evidence is not readable valid JSON")


@case("P1-MAL-002")
def mal_002_invalid_stamp_json():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        write_json(evidence_path, evidence())
        stamp_path.write_text("{not json", encoding="utf-8")
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(errors, "deploy stamp is not readable valid JSON")


@case("P1-MAL-003")
def mal_003_duplicate_pass_keys():
    raw = json.dumps(evidence())
    original = '"pass": true'
    assert original in raw, "the fixture has no top-level pass key"
    raw = raw.replace(original, '"pass": true, "pass": false', 1)
    assert json.loads(raw)["pass"] is False, "duplicate key did not resolve last-wins"
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        evidence_path.write_text(raw, encoding="utf-8")
        write_json(stamp_path, stamp())
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(errors, "evidence does not report pass: true")


@case("P1-MAL-004")
def mal_004_symlinked_stamp_refused():
    sentinel = '{"sentinel": true}\n'
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        target = root / "stamp-real.json"
        target.write_text(sentinel, encoding="utf-8")
        link = root / "stamp.json"
        link.symlink_to(target)
        evidence_path = root / "evidence.json"
        write_json(evidence_path, evidence())
        raised = False
        try:
            live_evidence.atomic_write(str(link), stamp(), strict=True, context="stamp")
        except RuntimeError:
            raised = True
        assert raised, "strict writer followed a symlinked stamp path"
        assert target.read_text(encoding="utf-8") == sentinel, (
            "the symlink target was modified"
        )
        assert link.is_symlink(), "the refused write replaced the symlink"
        errors = verify_files(evidence_path, link)
    expect_rejected(errors, "deploy stamp tool is not teralab-deploy-local")


@case("P1-MAL-005")
def mal_005_unreadable_evidence():
    errors = []
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        write_json(evidence_path, evidence())
        write_json(stamp_path, stamp())
        original_mode = evidence_path.stat().st_mode
        os.chmod(evidence_path, 0o000)
        try:
            if os.access(evidence_path, os.R_OK):
                # A privileged runner can still read mode 000. A directory is
                # unreadable as a file for every uid and takes the same
                # OSError branch in load_document.
                os.chmod(evidence_path, original_mode)
                evidence_path.unlink()
                evidence_path.mkdir()
            errors = verify_files(evidence_path, stamp_path)
        finally:
            if evidence_path.is_file():
                os.chmod(evidence_path, original_mode)
    expect_rejected(errors, "evidence is not readable valid JSON")


@case("P1-MAL-006")
def mal_006_commit_path_traversal():
    traversal = "../../../../etc/passwd"
    ev = evidence(commit=traversal)
    st = stamp(commit=traversal)
    expect_schema_rejected(
        live_evidence.assert_schema(ev, "evidence"),
        "evidence commit is not a 40-hex commit id",
    )
    expect_rejected(gate(ev, st), "evidence commit")
    assert len(traversal) != 40, "the traversal fixture must not look like a commit"


@case("P1-MAL-007")
def mal_007_oversized_truncation():
    prefix = json.dumps(evidence())[:-1]
    padding = "A" * (2 * 1024 * 1024)
    raw = prefix + ', "padding": "' + padding + '", "deployStamp": "evil.json"}'
    assert len(raw) > 2_000_000, "the fixture is not oversized"
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        evidence_path.write_text(raw, encoding="utf-8")
        write_json(stamp_path, stamp())
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(
        errors,
        "evidence deployStamp does not name the canonical live-deploy.json",
    )


@case("P1-MAL-008")
def mal_008_raw_nul_byte():
    raw = json.dumps(evidence()).encode("utf-8")
    raw = raw.replace(b'"tool"', b'"to\x00ol"', 1)
    assert b"\x00" in raw, "the fixture has no raw NUL byte"
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        evidence_path.write_bytes(raw)
        write_json(stamp_path, stamp())
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(errors, "evidence is not readable valid JSON")


@case("P1-MAL-009")
def mal_009_swapped_documents():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        write_json(evidence_path, stamp())
        write_json(stamp_path, evidence())
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(
        errors,
        "evidence tool is not teralab-live-check",
        "deploy stamp tool is not teralab-deploy-local",
    )


@case("P1-MAL-010")
def mal_010_trailing_garbage():
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        evidence_path = root / "evidence.json"
        stamp_path = root / "stamp.json"
        evidence_path.write_text(json.dumps(evidence()) + "\ntrailing\n", encoding="utf-8")
        write_json(stamp_path, stamp())
        errors = verify_files(evidence_path, stamp_path)
    expect_rejected(errors, "evidence is not readable valid JSON")
