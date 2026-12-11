#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Unit tests for scripts/lib/live_evidence.py.

Covers the Phase 0 cases in tests/ci/inventory.tsv: timestamp parsing, schema
shapes, valid and invalid evidence/stamp pairs, redaction, atomic writes, and
an equivalence check against the frozen pre-refactor validator.

Run with::

    python3 -m unittest tests/ci/live_evidence_test.py

No root, network, Docker, or host state is used. Every file is written under a
temporary directory.
"""

from __future__ import annotations

import datetime
import importlib.util
import json
import os
import stat
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

sys.dont_write_bytecode = True

REPO = Path(__file__).resolve().parents[2]
MODULE_PATH = REPO / "scripts" / "lib" / "live_evidence.py"
ORACLE_PATH = Path(__file__).resolve().parent / "fixtures" / "legacy_validate.py"

COMMIT = "a" * 40
OTHER_COMMIT = "b" * 40
BRANCH = "test/v1.6-stability"
VERSION = "1.6.0-rc2"
MAX_AGE = 7 * 86400


def load_module():
    spec = importlib.util.spec_from_file_location("teralab_live_evidence", MODULE_PATH)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


live_evidence = load_module()


def utc_now() -> datetime.datetime:
    return datetime.datetime.now(datetime.timezone.utc)


def iso(moment: datetime.datetime) -> str:
    return moment.isoformat(timespec="seconds")


def valid_stamp(changes=None):
    document = live_evidence.build_stamp(
        commit=COMMIT,
        branch=BRANCH,
        version=VERSION,
        installed_version="1.6.0~rc2-1",
        deployed_at=iso(utc_now() - datetime.timedelta(minutes=1)),
        artifact="/tmp/teralab.deb",
        artifact_sha256="0" * 64,
        backup="/tmp/data.tgz",
        code_backup="/tmp/code.tgz",
        tests_ran=True,
        tests_skipped=False,
        checks={key: True for key in live_evidence.STAMP_CHECKS},
    )
    document.update(changes or {})
    return document


def valid_evidence(changes=None):
    document = live_evidence.build_evidence(
        commit=COMMIT,
        branch=BRANCH,
        version=VERSION,
        url="http://127.0.0.1",
        started_at=iso(utc_now()),
        duration_ms=5000,
        suites={"smoke": {"pass": True, "checks": []}},
        overall="pass",
    )
    document.update(changes or {})
    return document


class PairCase(unittest.TestCase):
    """Base class: writes a pair, verifies it, and compares with the oracle."""

    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self._tmp.cleanup)
        self.dir = Path(self._tmp.name)
        self.evidence_path = self.dir / "evidence.json"
        self.stamp_path = self.dir / "stamp.json"

    def write(self, path, document):
        path.write_text(json.dumps(document, indent=2), encoding="utf-8")

    def oracle(self, **options):
        return subprocess.run(
            [
                sys.executable,
                str(ORACLE_PATH),
                str(self.evidence_path),
                str(self.stamp_path),
                options.get("commit", COMMIT),
                options.get("branch", BRANCH),
                options.get("version", VERSION),
                str(options.get("max_age", MAX_AGE)),
                "1" if options.get("require_full") else "0",
                "1" if options.get("allow_short") else "0",
            ],
            capture_output=True,
            text=True,
            check=False,
        )

    def verify(self, **options):
        settings = {
            "commit": COMMIT,
            "branch": BRANCH,
            "version": VERSION,
            "max_age": MAX_AGE,
        }
        settings.update(options)
        return live_evidence.verify_files(
            str(self.evidence_path), str(self.stamp_path), **settings
        )

    def gate(self, evidence=None, stamp=None, *, write_evidence=True, write_stamp=True, **options):
        if write_evidence and evidence is not None:
            self.write(self.evidence_path, evidence)
        if write_stamp and stamp is not None:
            self.write(self.stamp_path, stamp)
        errors = self.verify(**options)
        result = self.oracle(**options)
        self.assertEqual(
            1 if errors else 0,
            result.returncode,
            msg=f"module={errors!r} oracle={result.stderr.strip()!r}",
        )
        return errors

    def assertRejected(self, errors, fragment):
        self.assertTrue(errors, "expected the gate to reject the pair")
        joined = "\n".join(errors)
        self.assertIn(fragment, joined)


class ValidPairTests(PairCase):
    def test_valid_pair_accepted(self):
        errors = self.gate(valid_evidence(), valid_stamp())
        self.assertEqual([], errors)

    def test_missing_evidence_file_rejected(self):
        errors = self.gate(None, valid_stamp(), write_evidence=False)
        self.assertRejected(errors, "evidence is not readable valid JSON")

    def test_malformed_json_rejected(self):
        self.evidence_path.write_text("{not json", encoding="utf-8")
        self.write(self.stamp_path, valid_stamp())
        errors = self.verify()
        result = self.oracle()
        self.assertEqual(1, result.returncode)
        self.assertRejected(errors, "evidence is not readable valid JSON")

    def test_wrong_evidence_tool_rejected(self):
        errors = self.gate(valid_evidence({"tool": "teralab-deploy-local"}), valid_stamp())
        self.assertRejected(errors, "evidence tool is not teralab-live-check")

    def test_evidence_pass_false_rejected(self):
        errors = self.gate(valid_evidence({"pass": False}), valid_stamp())
        self.assertRejected(errors, "evidence does not report pass: true")

    def test_evidence_commit_mismatch_rejected(self):
        errors = self.gate(valid_evidence({"commit": OTHER_COMMIT}), valid_stamp())
        self.assertRejected(errors, "evidence commit")

    def test_evidence_branch_mismatch_rejected(self):
        errors = self.gate(valid_evidence({"branch": "other-branch"}), valid_stamp())
        self.assertRejected(errors, "evidence branch")

    def test_evidence_version_mismatch_rejected(self):
        errors = self.gate(valid_evidence({"version": "0.0.0"}), valid_stamp())
        self.assertRejected(errors, "evidence version")

    def test_evidence_before_stamp_rejected(self):
        evidence = valid_evidence({"startedAt": iso(utc_now() - datetime.timedelta(minutes=5))})
        stamp = valid_stamp({"deployedAt": iso(utc_now())})
        errors = self.gate(evidence, stamp)
        self.assertRejected(errors, "evidence is older than the deploy stamp")

    def test_future_evidence_rejected(self):
        evidence = valid_evidence({"startedAt": iso(utc_now() + datetime.timedelta(hours=1))})
        errors = self.gate(evidence, valid_stamp())
        self.assertRejected(errors, "evidence startedAt is in the future")

    def test_require_full_mismatch_rejected(self):
        errors = self.gate(valid_evidence(), valid_stamp(), require_full=True)
        self.assertRejected(errors, "required full suite")

    def test_short_duration_and_allow_short(self):
        evidence = valid_evidence({"durationMs": 1})
        errors = self.gate(evidence, valid_stamp())
        self.assertRejected(errors, "implausibly short")
        self.assertEqual([], self.gate(evidence, valid_stamp(), allow_short=True))


class ContractTests(PairCase):
    def test_timestamp_parsing_variants(self):
        utc = live_evidence.parse_timestamp("2026-01-01T00:00:00Z", "startedAt")
        offset = live_evidence.parse_timestamp("2026-01-01T02:00:00+02:00", "startedAt")
        naive = live_evidence.parse_timestamp("2026-01-01T00:00:00", "startedAt")
        self.assertEqual(utc, offset)
        self.assertEqual(utc, naive)
        self.assertEqual(datetime.timedelta(0), naive.utcoffset())
        with self.assertRaises(ValueError) as caught:
            live_evidence.parse_timestamp("not-a-timestamp", "startedAt")
        self.assertIn("is not an ISO-8601 timestamp", str(caught.exception))
        with self.assertRaises(ValueError) as caught:
            live_evidence.parse_timestamp("", "startedAt")
        self.assertIn("is missing", str(caught.exception))

    def test_schema_shapes(self):
        self.assertEqual([], live_evidence.assert_schema(valid_stamp(), "stamp"))
        self.assertEqual([], live_evidence.assert_schema(valid_evidence(), "evidence"))
        failure = live_evidence.build_failure_record(
            stage="verify", error="boom", commit=COMMIT
        )
        self.assertEqual([], live_evidence.assert_schema(failure, "failure"))

        broken = valid_stamp()
        broken["commit"] = "short"
        broken["artifactSha256"] = "zz"
        broken["checks"]["health"] = "yes"
        errors = live_evidence.assert_schema(broken, "stamp")
        self.assertIn("stamp commit is not a 40-hex commit id", errors)
        self.assertIn("stamp artifactSha256 is not a 64-hex digest", errors)
        self.assertIn("stamp check 'health' is not a boolean", errors)

        unknown = valid_evidence()
        unknown["extra"] = True
        self.assertEqual([], live_evidence.assert_schema(unknown, "evidence"))
        self.assertIn(
            "evidence has an unknown key: extra",
            live_evidence.assert_schema(unknown, "evidence", strict=True),
        )

    def test_redaction_removes_secrets(self):
        text = "password=hunter2 token=abc123 csrf=zzz999 cookie=deadbeef"
        redacted = live_evidence.redact_text(text)
        for secret in ("hunter2", "abc123", "zzz999", "deadbeef"):
            self.assertNotIn(secret, redacted)
        self.assertEqual(4, redacted.count("<redacted>"))
        self.assertEqual(redacted, live_evidence.redact_text(redacted))

        nested = {"log": ["password=hunter2", "token=abc123"]}
        cleaned = live_evidence.redact(nested)
        self.assertNotIn("hunter2", json.dumps(cleaned))
        self.assertNotIn("abc123", json.dumps(cleaned))
        self.assertEqual(cleaned, live_evidence.redact(cleaned))

    def test_test_clock_injection_is_gated(self):
        saved = {name: os.environ.get(name) for name in ("TERALAB_TEST_MODE", "TERALAB_TEST_NOW")}
        try:
            os.environ["TERALAB_TEST_NOW"] = "2030-01-01T00:00:00+00:00"
            os.environ.pop("TERALAB_TEST_MODE", None)
            self.assertFalse(live_evidence.iso_now().startswith("2030-"))
            os.environ["TERALAB_TEST_MODE"] = "1"
            injected = live_evidence.parse_timestamp("2030-01-01T00:00:00+00:00", "test")
            stamped = live_evidence.parse_timestamp(live_evidence.iso_now(), "iso_now")
            self.assertEqual(injected, stamped)
            self.assertEqual(2030, live_evidence.utc_now().year)
            self.assertEqual(injected, live_evidence.local_now())
        finally:
            for name, value in saved.items():
                if value is None:
                    os.environ.pop(name, None)
                else:
                    os.environ[name] = value

    def test_atomic_write_is_atomic_and_refuses_symlink(self):
        path = self.dir / "stamp.json"
        live_evidence.atomic_write(str(path), {"a": 1})
        self.assertEqual({"a": 1}, json.loads(path.read_text(encoding="utf-8")))
        self.assertEqual(0o644, stat.S_IMODE(path.stat().st_mode))
        self.assertEqual(["stamp.json"], sorted(item.name for item in self.dir.iterdir()))

        target = self.dir / "target.json"
        target.write_text("{}\n", encoding="utf-8")
        link = self.dir / "link.json"
        link.symlink_to(target)
        with self.assertRaises(RuntimeError):
            live_evidence.atomic_write(str(link), {"a": 2}, strict=True)
        self.assertEqual("{}\n", target.read_text(encoding="utf-8"))

        directory = self.dir / "dir"
        directory.mkdir()
        dir_link = self.dir / "dirlink"
        dir_link.symlink_to(directory)
        with self.assertRaises(RuntimeError):
            live_evidence.atomic_write(str(dir_link / "out.json"), {"a": 3}, strict=True)
        self.assertEqual([], sorted(item.name for item in directory.iterdir()))

        live_evidence.atomic_write(str(path), {"b": 2}, strict=True)
        self.assertEqual({"b": 2}, json.loads(path.read_text(encoding="utf-8")))
        self.assertFalse(any(item.name.startswith(".") for item in self.dir.iterdir()))


class FixtureShapeTests(unittest.TestCase):
    """The committed fixtures must stay parseable and match their schema."""

    def test_committed_fixtures_parse(self):
        fixtures = Path(__file__).resolve().parent / "fixtures"
        stamp_dir = fixtures / "stamp"
        evidence_dir = fixtures / "evidence"
        for path in sorted(stamp_dir.glob("*.json")):
            document = json.loads(path.read_text(encoding="utf-8"))
            kind = "failure" if path.name == "failure.json" else "stamp"
            errors = live_evidence.assert_schema(document, kind)
            if path.name in {"bad-sha.json", "missing-check.json",
                             "wrong-tool.json"}:
                self.assertTrue(errors, f"{path.name} should be structurally invalid")
            else:
                self.assertEqual([], errors, msg=f"{path}: {errors}")
        for path in sorted(evidence_dir.glob("*.json")):
            document = json.loads(path.read_text(encoding="utf-8"))
            errors = live_evidence.assert_schema(document, "evidence")
            if path.name in {"bad-timestamp.json", "no-page-errors.json",
                             "wrong-tool.json"}:
                self.assertTrue(errors, f"{path.name} should be structurally invalid")
            else:
                self.assertEqual([], errors, msg=f"{path}: {errors}")


if __name__ == "__main__":
    unittest.main()
