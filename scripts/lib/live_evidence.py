#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Shared deploy-stamp and live-evidence logic for the TeraLab release gate.

This module holds the JSON, timestamp, redaction, and atomic-write logic that
``scripts/deploy-local.sh`` and ``scripts/live-check.sh`` used to embed as
heredoc Python. Both scripts call it through the small command line interface
at the bottom of this file; the test suite imports the functions directly.

Standard library only. No third-party validator, no network, no host access.

The clock is injectable. ``TERALAB_TEST_NOW`` is honoured only when
``TERALAB_TEST_MODE=1``; production runs always read the real clock.

Subcommands::

    live_evidence.py validate --evidence PATH --stamp PATH --commit SHA ...
    live_evidence.py write-stamp --stamp PATH --mirror PATH ...
    live_evidence.py write-failure --path PATH ...
    live_evidence.py write-evidence --path PATH ...
    live_evidence.py redact        # stdin -> stdout
    live_evidence.py schema --kind stamp|evidence|failure --path PATH
"""

from __future__ import annotations

import argparse
import datetime
import json
import os
import re
import stat
import sys
import tempfile
from typing import Any

EVIDENCE_TOOL = "teralab-live-check"
STAMP_TOOL = "teralab-deploy-local"
FAILURE_TOOL = "teralab-deploy-local"
EVIDENCE_STAMP_NAME = "live-deploy.json"

#: Check keys a pass stamp must report as true.
STAMP_CHECKS = (
    "services",
    "health",
    "ui",
    "setupClosed",
    "securityHeaders",
    "installPerms",
)

#: The redaction pattern used for evidence details and logs.
SECRET_PATTERN = re.compile(
    r"(?i)\b(token|password|secret|csrf|authorization|cookie)"
    r"(\s*[=:]\s*)([^\s,;&\"']+)"
)

_COMMIT_PATTERN = re.compile(r"^[0-9a-f]{40}$")
_SHA256_PATTERN = re.compile(r"^[0-9a-f]{64}$")


# ---------------------------------------------------------------------------
# Clock
# ---------------------------------------------------------------------------
def test_now() -> datetime.datetime | None:
    """Return the injected clock, but only in explicit test mode."""
    if os.environ.get("TERALAB_TEST_MODE") != "1":
        return None
    raw = os.environ.get("TERALAB_TEST_NOW", "")
    if not raw:
        return None
    return parse_timestamp(raw, "TERALAB_TEST_NOW")


def local_now() -> datetime.datetime:
    """An aware local-time datetime, honouring the injected test clock."""
    injected = test_now()
    if injected is not None:
        return injected.astimezone()
    return datetime.datetime.now().astimezone()


def utc_now() -> datetime.datetime:
    """An aware UTC datetime, honouring the injected test clock."""
    injected = test_now()
    if injected is not None:
        return injected.astimezone(datetime.timezone.utc)
    return datetime.datetime.now(datetime.timezone.utc)


def iso_now() -> str:
    """The timestamp format written to stamps and failure records."""
    return local_now().isoformat(timespec="seconds")


# ---------------------------------------------------------------------------
# Parsing and validation
# ---------------------------------------------------------------------------
def parse_timestamp(value: Any, label: str = "timestamp") -> datetime.datetime:
    """Parse an ISO-8601 timestamp into an aware datetime.

    Raises ``ValueError`` with the message the merge gate prints, so callers
    can either collect it or propagate it.
    """
    if not isinstance(value, str) or not value:
        raise ValueError(f"{label} is missing")
    try:
        parsed = datetime.datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError as exc:
        raise ValueError(f"{label} is not an ISO-8601 timestamp: {value}") from exc
    if parsed.tzinfo is None:
        parsed = parsed.replace(tzinfo=datetime.timezone.utc)
    return parsed


def load_document(path: str, label: str, errors: list[str]) -> dict[str, Any] | None:
    """Load a JSON object, recording the gate message on failure."""
    try:
        with open(path, encoding="utf-8") as handle:
            value = json.load(handle)
    except (OSError, json.JSONDecodeError) as exc:
        errors.append(f"{label} is not readable valid JSON: {exc}")
        return None
    if not isinstance(value, dict):
        errors.append(f"{label} is not a JSON object")
        return None
    return value


def read_json_object(path: str) -> dict[str, Any]:
    """Best-effort JSON object read used for optional detail files."""
    try:
        with open(path, encoding="utf-8") as handle:
            data = json.load(handle)
    except (OSError, json.JSONDecodeError):
        return {}
    return data if isinstance(data, dict) else {}


# ---------------------------------------------------------------------------
# Redaction
# ---------------------------------------------------------------------------
def redact_text(value: str) -> str:
    """Replace ``key=value`` secret fragments in one string."""
    return SECRET_PATTERN.sub(r"\1\2<redacted>", value)


def redact(value: Any) -> Any:
    """Recursively redact strings inside lists and dictionaries."""
    if isinstance(value, str):
        return redact_text(value)
    if isinstance(value, list):
        return [redact(item) for item in value]
    if isinstance(value, dict):
        return {key: redact(item) for key, item in value.items()}
    return value


# ---------------------------------------------------------------------------
# Document builders
# ---------------------------------------------------------------------------
def build_stamp(
    *,
    commit: str,
    branch: str,
    version: str,
    installed_version: str | None = None,
    deployed_at: str | None = None,
    artifact: str = "",
    artifact_sha256: str = "",
    backup: str = "",
    code_backup: str = "",
    tests_ran: bool = True,
    tests_skipped: bool = False,
    checks: dict[str, bool] | None = None,
    tool: str = STAMP_TOOL,
    passed: bool = True,
    self_attested: bool = True,
) -> dict[str, Any]:
    """Build the deploy stamp document written by ``deploy-local.sh``."""
    checks = checks or {}
    return {
        "tool": tool,
        "pass": bool(passed),
        "commit": commit,
        "branch": branch,
        "version": version,
        "installedVersion": version if installed_version is None else installed_version,
        "deployedAt": deployed_at or iso_now(),
        "artifact": artifact,
        "artifactSha256": artifact_sha256,
        "backup": backup,
        "codeBackup": code_backup,
        "tests": {"ran": bool(tests_ran), "skipped": bool(tests_skipped)},
        "checks": {key: bool(checks.get(key, False)) for key in STAMP_CHECKS},
        "selfAttested": bool(self_attested),
    }


def build_failure_record(
    *,
    stage: str,
    error: str,
    commit: str,
    failed_at: str | None = None,
    backup: str = "",
    code_backup: str = "",
    rollback: str = "",
    tool: str = FAILURE_TOOL,
) -> dict[str, Any]:
    """Build the failure record written by ``deploy-local.sh`` on failure."""
    return {
        "tool": tool,
        "pass": False,
        "stage": stage,
        "error": error,
        "commit": commit,
        "failedAt": failed_at or iso_now(),
        "backup": backup,
        "codeBackup": code_backup,
        "rollback": rollback,
    }


def build_suite(status: str, details: dict[str, Any] | None) -> dict[str, Any]:
    """Build one evidence suite entry from a runner status and detail file."""
    checks = (details or {}).get("checks")
    if not isinstance(checks, list):
        checks = []
    return {"pass": status == "pass", "checks": redact(checks)}


def build_evidence(
    *,
    commit: str,
    branch: str,
    version: str,
    url: str,
    started_at: str,
    duration_ms: int,
    suites: dict[str, dict[str, Any]],
    page_errors: list[Any] | None = None,
    overall: str = "fail",
    deploy_stamp: str = EVIDENCE_STAMP_NAME,
    tool: str = EVIDENCE_TOOL,
) -> dict[str, Any]:
    """Build the live-check evidence document."""
    return {
        "tool": tool,
        "pass": overall == "pass",
        "commit": commit,
        "branch": branch,
        "version": version,
        "url": url,
        "startedAt": started_at,
        "durationMs": int(duration_ms),
        "suites": {
            name: {
                "pass": bool(suite.get("pass") is True),
                "checks": redact(suite.get("checks") or []),
            }
            for name, suite in suites.items()
        },
        "pageErrors": redact(list(page_errors or [])),
        "deployStamp": deploy_stamp,
    }


# ---------------------------------------------------------------------------
# Pair verification (the merge gate)
# ---------------------------------------------------------------------------
def verify_pair(
    evidence: dict[str, Any] | None,
    stamp: dict[str, Any] | None,
    *,
    commit: str,
    branch: str,
    version: str,
    max_age: int,
    require_full: bool = False,
    allow_short: bool = False,
    now: datetime.datetime | None = None,
) -> list[str]:
    """Return the list of gate failures for an evidence/stamp pair.

    The messages and their order are the contract the shell tools print; the
    equivalence tests compare this function against the pre-refactor copy
    embedded in the original scripts.
    """
    errors: list[str] = []

    def fail(message: str) -> None:
        errors.append(message)

    # Validate the documented schema first. This makes ``--verify`` reject a
    # malformed artifact, sha256, backup, installedVersion, evidence url, or
    # unknown key instead of silently ignoring the field.
    if evidence is not None:
        errors.extend(assert_schema(evidence, "evidence", strict=True))
    if stamp is not None:
        errors.extend(assert_schema(stamp, "stamp", strict=True))

    evidence_started: datetime.datetime | None = None

    if evidence is not None:
        if evidence.get("tool") != EVIDENCE_TOOL:
            fail("evidence tool is not teralab-live-check")
        if evidence.get("pass") is not True:
            fail("evidence does not report pass: true")
        if evidence.get("commit") != commit:
            fail(f"evidence commit {evidence.get('commit')!r} does not match {commit}")
        if evidence.get("branch") != branch:
            fail(f"evidence branch {evidence.get('branch')!r} does not match {branch}")
        if evidence.get("version") != version:
            fail(f"evidence version {evidence.get('version')!r} does not match {version}")
        if evidence.get("deployStamp") != EVIDENCE_STAMP_NAME:
            fail("evidence deployStamp does not name the canonical live-deploy.json")
        if not isinstance(evidence.get("url"), str) or not evidence["url"]:
            fail("evidence url is missing")
        duration = evidence.get("durationMs")
        if isinstance(duration, bool) or not isinstance(duration, int) or duration < 0:
            fail("evidence durationMs is missing or invalid")
        elif duration < 1000 and not allow_short:
            fail(f"evidence durationMs {duration} is implausibly short (minimum 1000)")
        page_errors = evidence.get("pageErrors")
        if not isinstance(page_errors, list):
            fail("evidence pageErrors is not a list")
        try:
            evidence_started = parse_timestamp(evidence.get("startedAt"), "evidence startedAt")
        except ValueError as exc:
            fail(str(exc))

        suites = evidence.get("suites")
        if not isinstance(suites, dict):
            fail("evidence suites is missing")
            suites = {}
        smoke = suites.get("smoke")
        if not isinstance(smoke, dict) or smoke.get("pass") is not True:
            fail("the required smoke suite is missing or did not pass")
        if require_full:
            full = suites.get("full")
            if not isinstance(full, dict) or full.get("pass") is not True:
                fail("the required full suite is missing or did not pass")
        for name, suite in suites.items():
            if not isinstance(suite, dict) or suite.get("pass") is not True:
                fail(f"suite {name!r} did not pass")

    if stamp is not None:
        if stamp.get("tool") != STAMP_TOOL:
            fail("deploy stamp tool is not teralab-deploy-local")
        if stamp.get("pass") is not True:
            fail("deploy stamp does not report pass: true")
        if stamp.get("commit") != commit:
            fail(f"deploy stamp commit {stamp.get('commit')!r} does not match {commit}")
        if stamp.get("branch") != branch:
            fail(f"deploy stamp branch {stamp.get('branch')!r} does not match {branch}")
        if stamp.get("version") != version:
            fail(f"deploy stamp version {stamp.get('version')!r} does not match {version}")
        tests = stamp.get("tests")
        if not isinstance(tests, dict):
            fail("deploy stamp tests is missing")
        else:
            if tests.get("skipped") is not False:
                fail("deploy stamp reports tests.skipped (the gate requires a tested deploy)")
            if tests.get("ran") is not True:
                fail("deploy stamp does not report tests.ran: true")
        checks = stamp.get("checks")
        if not isinstance(checks, dict):
            fail("deploy stamp checks is missing")
        else:
            for key in STAMP_CHECKS:
                if checks.get(key) is not True:
                    fail(f"deploy stamp check {key!r} is not true")
        try:
            deployed_at = parse_timestamp(stamp.get("deployedAt"), "deploy stamp deployedAt")
        except ValueError as exc:
            fail(str(exc))
            deployed_at = None
        if evidence is not None and evidence_started is not None and deployed_at is not None:
            if evidence_started < deployed_at:
                fail("evidence is older than the deploy stamp")
        if evidence is not None and evidence_started is not None:
            reference = now or utc_now()
            if reference.tzinfo is None:
                reference = reference.replace(tzinfo=datetime.timezone.utc)
            age = reference - evidence_started
            if age < datetime.timedelta(0):
                fail("evidence startedAt is in the future")
            elif age > datetime.timedelta(seconds=max_age):
                fail(f"evidence is {age} old; limit is {max_age} seconds")

    return errors


def verify_files(
    evidence_path: str,
    stamp_path: str,
    *,
    commit: str,
    branch: str,
    version: str,
    max_age: int,
    require_full: bool = False,
    allow_short: bool = False,
    now: datetime.datetime | None = None,
) -> list[str]:
    """Load both documents and return the gate failures."""
    errors: list[str] = []
    evidence = load_document(evidence_path, "evidence", errors)
    stamp = load_document(stamp_path, "deploy stamp", errors)
    errors.extend(
        verify_pair(
            evidence,
            stamp,
            commit=commit,
            branch=branch,
            version=version,
            max_age=max_age,
            require_full=require_full,
            allow_short=allow_short,
            now=now,
        )
    )
    return errors


# ---------------------------------------------------------------------------
# Schema shapes
# ---------------------------------------------------------------------------
def _is_bool(value: Any) -> bool:
    return isinstance(value, bool)


def _is_text(value: Any) -> bool:
    return isinstance(value, str) and bool(value)


def _check_timestamp(document: dict[str, Any], key: str, label: str, errors: list[str]) -> None:
    try:
        parse_timestamp(document.get(key), f"{label} {key}")
    except ValueError as exc:
        errors.append(str(exc))


def assert_schema(document: Any, kind: str, *, strict: bool = False) -> list[str]:
    """Validate the structural shape of a stamp, evidence, or failure record.

    This is deliberately separate from :func:`verify_pair`: ``--verify`` keeps
    its historical acceptance rules, while this validator describes the
    documented schema and is what Phase 1 builds its truth table on.
    """
    errors: list[str] = []
    if not isinstance(document, dict):
        return [f"{kind} is not a JSON object"]

    if kind == "stamp":
        if document.get("tool") != STAMP_TOOL:
            errors.append("stamp tool is not teralab-deploy-local")
        if not _is_bool(document.get("pass")):
            errors.append("stamp pass is not a boolean")
        if not isinstance(document.get("commit"), str) or not _COMMIT_PATTERN.match(
            document.get("commit", "")
        ):
            errors.append("stamp commit is not a 40-hex commit id")
        if not _is_text(document.get("branch")):
            errors.append("stamp branch is missing")
        if not _is_text(document.get("version")):
            errors.append("stamp version is missing")
        if not _is_text(document.get("installedVersion")):
            errors.append("stamp installedVersion is missing")
        _check_timestamp(document, "deployedAt", "stamp", errors)
        if not isinstance(document.get("artifact"), str):
            errors.append("stamp artifact is not a string")
        sha = document.get("artifactSha256")
        if not isinstance(sha, str) or not _SHA256_PATTERN.match(sha):
            errors.append("stamp artifactSha256 is not a 64-hex digest")
        for key in ("backup", "codeBackup"):
            if not isinstance(document.get(key), str):
                errors.append(f"stamp {key} is not a string")
        tests = document.get("tests")
        if not isinstance(tests, dict):
            errors.append("stamp tests is missing")
        else:
            if not _is_bool(tests.get("ran")):
                errors.append("stamp tests.ran is not a boolean")
            if not _is_bool(tests.get("skipped")):
                errors.append("stamp tests.skipped is not a boolean")
        checks = document.get("checks")
        if not isinstance(checks, dict):
            errors.append("stamp checks is missing")
        else:
            for key in STAMP_CHECKS:
                if not _is_bool(checks.get(key)):
                    errors.append(f"stamp check {key!r} is not a boolean")
        if strict:
            allowed = {
                "tool",
                "pass",
                "commit",
                "branch",
                "version",
                "installedVersion",
                "deployedAt",
                "artifact",
                "artifactSha256",
                "backup",
                "codeBackup",
                "tests",
                "checks",
                "selfAttested",
            }
            for key in sorted(set(document) - allowed):
                errors.append(f"stamp has an unknown key: {key}")

    elif kind == "evidence":
        if document.get("tool") != EVIDENCE_TOOL:
            errors.append("evidence tool is not teralab-live-check")
        if not _is_bool(document.get("pass")):
            errors.append("evidence pass is not a boolean")
        if not isinstance(document.get("commit"), str) or not _COMMIT_PATTERN.match(
            document.get("commit", "")
        ):
            errors.append("evidence commit is not a 40-hex commit id")
        for key in ("branch", "version", "url"):
            if not _is_text(document.get(key)):
                errors.append(f"evidence {key} is missing")
        if _is_text(document.get("url")) and not str(document["url"]).startswith(
            ("http://", "https://")
        ):
            errors.append("evidence url does not start with http(s)://")
        _check_timestamp(document, "startedAt", "evidence", errors)
        duration = document.get("durationMs")
        if isinstance(duration, bool) or not isinstance(duration, int) or duration < 0:
            errors.append("evidence durationMs is missing or invalid")
        suites = document.get("suites")
        if not isinstance(suites, dict):
            errors.append("evidence suites is missing")
        else:
            for name, suite in suites.items():
                if not isinstance(suite, dict):
                    errors.append(f"evidence suite {name!r} is not an object")
                    continue
                if not _is_bool(suite.get("pass")):
                    errors.append(f"evidence suite {name!r} pass is not a boolean")
                if not isinstance(suite.get("checks"), list):
                    errors.append(f"evidence suite {name!r} checks is not a list")
        if not isinstance(document.get("pageErrors"), list):
            errors.append("evidence pageErrors is not a list")
        if document.get("deployStamp") != EVIDENCE_STAMP_NAME:
            errors.append("evidence deployStamp is not live-deploy.json")
        if strict:
            allowed = {
                "tool",
                "pass",
                "commit",
                "branch",
                "version",
                "url",
                "startedAt",
                "durationMs",
                "suites",
                "pageErrors",
                "deployStamp",
            }
            for key in sorted(set(document) - allowed):
                errors.append(f"evidence has an unknown key: {key}")

    elif kind == "failure":
        if document.get("tool") != FAILURE_TOOL:
            errors.append("failure record tool is not teralab-deploy-local")
        if document.get("pass") is not False:
            errors.append("failure record pass is not false")
        for key in ("stage", "error", "commit"):
            if not _is_text(document.get(key)):
                errors.append(f"failure record {key} is missing")
        _check_timestamp(document, "failedAt", "failure record", errors)
        for key in ("backup", "codeBackup", "rollback"):
            if not isinstance(document.get(key), str):
                errors.append(f"failure record {key} is not a string")
        if strict:
            allowed = {
                "tool",
                "pass",
                "stage",
                "error",
                "commit",
                "failedAt",
                "backup",
                "codeBackup",
                "rollback",
            }
            for key in sorted(set(document) - allowed):
                errors.append(f"failure record has an unknown key: {key}")

    else:
        return [f"unknown schema kind: {kind}"]

    return errors


# ---------------------------------------------------------------------------
# Atomic writes
# ---------------------------------------------------------------------------
def atomic_write(
    path: str,
    document: dict[str, Any],
    *,
    mode: int = 0o644,
    prefix: str = ".live-evidence-",
    owner: tuple[int, int] | None = None,
    strict: bool = False,
    create_dir: bool = False,
    fsync: bool = False,
    context: str = "evidence",
) -> None:
    """Write JSON atomically, refusing symlinks when ``strict`` is set.

    ``strict`` mirrors the deploy stamp writer: the directory must be a real
    path, an existing target must be a regular file, and (optionally) the file
    and directory are fsynced. ``owner`` is applied only when running as root.
    """
    directory = os.path.dirname(path) or "."
    if strict:
        if os.path.realpath(directory) != os.path.abspath(directory):
            raise RuntimeError(f"refusing a symlinked {context} directory: {directory}")
        if create_dir:
            os.makedirs(directory, exist_ok=True)
        if os.path.lexists(path):
            current = os.lstat(path)
            if stat.S_ISLNK(current.st_mode):
                raise RuntimeError(f"refusing a symlinked {context} path: {path}")
            if not stat.S_ISREG(current.st_mode):
                raise RuntimeError(f"{context} path is not a regular file: {path}")

    handle, temporary = tempfile.mkstemp(prefix=prefix, dir=directory)
    try:
        with os.fdopen(handle, "w", encoding="utf-8") as stream:
            json.dump(document, stream, indent=2, sort_keys=True)
            stream.write("\n")
            if fsync:
                stream.flush()
                os.fsync(stream.fileno())
        os.chmod(temporary, mode)
        if owner is not None and os.geteuid() == 0:
            os.chown(temporary, owner[0], owner[1])
        os.replace(temporary, path)
        if fsync:
            control = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(control)
            finally:
                os.close(control)
    finally:
        if os.path.lexists(temporary):
            os.unlink(temporary)


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------
def _test_flags(args: argparse.Namespace) -> tuple[bool, bool]:
    return bool(args.require_full), bool(args.allow_short)


def _cmd_validate(args: argparse.Namespace) -> int:
    require_full, allow_short = _test_flags(args)
    errors = verify_files(
        args.evidence,
        args.stamp,
        commit=args.commit,
        branch=args.branch,
        version=args.version,
        max_age=args.max_age,
        require_full=require_full,
        allow_short=allow_short,
    )
    if errors:
        for message in errors:
            print(f"verify: FAIL: {message}", file=sys.stderr)
        return 1
    print("verify: stamp and evidence fields OK")
    return 0


def _cmd_write_stamp(args: argparse.Namespace) -> int:
    checks: dict[str, bool] = {}
    for item in args.check or []:
        key, _, value = item.partition("=")
        checks[key] = value == "1"
    document = build_stamp(
        commit=args.commit,
        branch=args.branch,
        version=args.version,
        installed_version=args.installed_version,
        artifact=args.artifact,
        artifact_sha256=args.artifact_sha256,
        backup=args.backup,
        code_backup=args.code_backup,
        tests_ran=args.tests_ran == "1",
        tests_skipped=args.tests_skipped == "1",
        checks=checks,
    )
    owner = None
    if args.owner_uid is not None:
        owner = (int(args.owner_uid), int(args.owner_gid))
    try:
        for path in (args.mirror, args.stamp):
            atomic_write(
                path,
                document,
                mode=args.mode,
                prefix=".live-deploy-",
                owner=owner,
                strict=True,
                fsync=True,
                context="stamp",
            )
    except (OSError, RuntimeError) as exc:
        print(f"live_evidence: cannot write the deploy stamp: {exc}", file=sys.stderr)
        return 1
    return 0


def _cmd_write_failure(args: argparse.Namespace) -> int:
    document = build_failure_record(
        stage=args.stage,
        error=args.error,
        commit=args.commit,
        backup=args.backup,
        code_backup=args.code_backup,
        rollback=args.rollback,
    )
    owner = None
    if args.owner_uid is not None:
        owner = (int(args.owner_uid), int(args.owner_gid))
    try:
        atomic_write(
            args.path,
            document,
            mode=0o644,
            prefix=".deploy-failure-",
            owner=owner,
            strict=True,
            create_dir=True,
            fsync=True,
            context="failure-record",
        )
    except (OSError, RuntimeError) as exc:
        print(f"live_evidence: cannot write the failure record: {exc}", file=sys.stderr)
        return 1
    return 0


def _cmd_write_evidence(args: argparse.Namespace) -> int:
    suites: dict[str, dict[str, Any]] = {}
    page_errors: list[Any] = []
    for spec in args.suite or []:
        name, status, path = spec.split("=", 2)
        details = read_json_object(path)
        suites[name] = build_suite(status, details)
        errors = details.get("pageErrors")
        if isinstance(errors, list):
            page_errors.extend(errors)
    document = build_evidence(
        commit=args.commit,
        branch=args.branch,
        version=args.version,
        url=args.url,
        started_at=args.started_at,
        duration_ms=args.duration_ms,
        suites=suites,
        page_errors=page_errors,
        overall=args.overall,
    )
    try:
        atomic_write(args.path, document, mode=0o644, prefix=".live-check-")
    except (OSError, RuntimeError) as exc:
        print(f"live_evidence: cannot write the evidence: {exc}", file=sys.stderr)
        return 1
    return 0


def _cmd_redact(args: argparse.Namespace) -> int:
    del args
    for line in sys.stdin:
        sys.stdout.write(redact_text(line))
    return 0


def _cmd_now(args: argparse.Namespace) -> int:
    del args
    print(iso_now())
    return 0


def _cmd_schema(args: argparse.Namespace) -> int:
    errors: list[str] = []
    document = load_document(args.path, args.kind, errors)
    if document is not None:
        errors.extend(assert_schema(document, args.kind, strict=args.strict))
    if errors:
        for message in errors:
            print(f"schema: FAIL: {message}", file=sys.stderr)
        return 1
    print(f"schema: {args.kind} OK")
    return 0


def _build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="live_evidence.py",
        description="TeraLab deploy-stamp and live-evidence helper.",
    )
    sub = parser.add_subparsers(dest="command", required=True)

    validate = sub.add_parser("validate", help="verify an evidence/stamp pair")
    validate.add_argument("--evidence", required=True)
    validate.add_argument("--stamp", required=True)
    validate.add_argument("--commit", required=True)
    validate.add_argument("--branch", required=True)
    validate.add_argument("--version", required=True)
    validate.add_argument("--max-age", type=int, required=True)
    validate.add_argument("--require-full", action="store_true")
    validate.add_argument("--allow-short", action="store_true")
    validate.set_defaults(handler=_cmd_validate)

    stamp = sub.add_parser("write-stamp", help="write the deploy stamp and mirror")
    stamp.add_argument("--stamp", required=True)
    stamp.add_argument("--mirror", required=True)
    stamp.add_argument("--commit", required=True)
    stamp.add_argument("--branch", required=True)
    stamp.add_argument("--version", required=True)
    stamp.add_argument("--installed-version", required=True)
    stamp.add_argument("--artifact", default="")
    stamp.add_argument("--artifact-sha256", default="")
    stamp.add_argument("--backup", default="")
    stamp.add_argument("--code-backup", default="")
    stamp.add_argument("--tests-ran", default="1")
    stamp.add_argument("--tests-skipped", default="0")
    stamp.add_argument("--check", action="append", default=[])
    stamp.add_argument("--owner-uid")
    stamp.add_argument("--owner-gid")
    stamp.add_argument("--mode", type=lambda value: int(value, 8), default=0o644)
    stamp.set_defaults(handler=_cmd_write_stamp)

    failure = sub.add_parser("write-failure", help="write a deploy failure record")
    failure.add_argument("--path", required=True)
    failure.add_argument("--stage", required=True)
    failure.add_argument("--error", required=True)
    failure.add_argument("--commit", required=True)
    failure.add_argument("--backup", default="")
    failure.add_argument("--code-backup", default="")
    failure.add_argument("--rollback", default="")
    failure.add_argument("--owner-uid")
    failure.add_argument("--owner-gid")
    failure.set_defaults(handler=_cmd_write_failure)

    evidence = sub.add_parser("write-evidence", help="write live-check evidence")
    evidence.add_argument("--path", required=True)
    evidence.add_argument("--commit", required=True)
    evidence.add_argument("--branch", required=True)
    evidence.add_argument("--version", required=True)
    evidence.add_argument("--url", required=True)
    evidence.add_argument("--started-at", required=True)
    evidence.add_argument("--duration-ms", type=int, required=True)
    evidence.add_argument("--overall", default="fail")
    evidence.add_argument("--suite", action="append", default=[])
    evidence.set_defaults(handler=_cmd_write_evidence)

    redact_cmd = sub.add_parser("redact", help="redact secrets on stdin")
    redact_cmd.set_defaults(handler=_cmd_redact)

    now_cmd = sub.add_parser("now", help="print the current stamp timestamp")
    now_cmd.set_defaults(handler=_cmd_now)

    schema = sub.add_parser("schema", help="validate a document shape")
    schema.add_argument("--kind", choices=("stamp", "evidence", "failure"), required=True)
    schema.add_argument("--path", required=True)
    schema.add_argument("--strict", action="store_true")
    schema.set_defaults(handler=_cmd_schema)

    return parser


def main(argv: list[str] | None = None) -> int:
    args = _build_parser().parse_args(argv)
    return int(args.handler(args))


if __name__ == "__main__":
    sys.exit(main())
