#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
"""Run the API PHPUnit suite across a bounded pool of workers.

Composer invokes this script for ``composer test``. Each worker gets a disjoint
set of test files, its own cache directory and (when requested) its own JUnit
report; the worker reports are merged into the requested report so the existing
timing summary keeps working. PHPUnit itself remains the test runner: the
script only partitions files and propagates exit status and output.

Positional test paths are passed through to a single PHPUnit process so ad-hoc
``composer test -- tests/FooTest.php`` invocations keep their normal semantics.
TERALAB_PHPUNIT_JOBS (or TERALAB_TEST_JOBS) overrides the worker count.
"""

from __future__ import annotations

import os
import shutil
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

API_ROOT = Path(__file__).resolve().parent.parent
PHPUNIT = API_ROOT / "vendor" / "bin" / "phpunit"


def take_option(args: list[str], name: str) -> tuple[list[str], str | None]:
    """Remove one option (either ``name value`` or ``name=value``) from args."""
    kept: list[str] = []
    value: str | None = None
    index = 0
    while index < len(args):
        arg = args[index]
        if arg == name:
            if index + 1 >= len(args):
                raise SystemExit(f"{name} requires a value")
            value = args[index + 1]
            index += 2
            continue
        if arg.startswith(name + "="):
            value = arg.split("=", 1)[1]
            index += 1
            continue
        kept.append(arg)
        index += 1
    return kept, value


def has_positional_path(args: list[str]) -> bool:
    for arg in args:
        if arg.startswith("-"):
            continue
        candidate = Path(arg)
        if (API_ROOT / candidate).exists() or candidate.exists():
            return True
    return False


def worker_count(file_count: int) -> int:
    raw = os.environ.get("TERALAB_PHPUNIT_JOBS") or os.environ.get(
        "TERALAB_TEST_JOBS", ""
    )
    try:
        jobs = int(raw)
    except ValueError:
        jobs = 0
    if jobs <= 0:
        jobs = min(os.cpu_count() or 2, 4)
    return max(1, min(jobs, file_count))


def merge_junit(reports: list[Path], target: Path) -> None:
    merged = ET.Element("testsuites")
    found = False
    for report in reports:
        if not report.is_file():
            continue
        try:
            root = ET.parse(report).getroot()
        except (OSError, ET.ParseError):
            continue
        tag = root.tag.rsplit("}", 1)[-1]
        if tag == "testsuites":
            for child in list(root):
                merged.append(child)
                found = True
        else:
            merged.append(root)
            found = True
    if not found:
        return
    if hasattr(ET, "indent"):
        ET.indent(merged, space="  ")
    target.parent.mkdir(parents=True, exist_ok=True)
    ET.ElementTree(merged).write(target, encoding="utf-8", xml_declaration=True)


def run_worker(
    index: int,
    files: list[Path],
    pass_args: list[str],
    cache_root: Path,
    junit_dir: Path | None,
) -> tuple[int, int, str, str]:
    cache_dir = cache_root / f"worker-{index}"
    cache_dir.mkdir(parents=True, exist_ok=True)
    command = [str(PHPUNIT), "--cache-directory", str(cache_dir)]
    if junit_dir is not None:
        command += ["--log-junit", str(junit_dir / f"worker-{index}.xml")]
    command += pass_args
    command += [str(path.relative_to(API_ROOT)) for path in files]
    completed = subprocess.run(
        command,
        cwd=API_ROOT,
        capture_output=True,
        text=True,
        errors="replace",
        check=False,
    )
    return index, completed.returncode, completed.stdout, completed.stderr


def main(argv: list[str]) -> int:
    original = list(argv)
    args, log_junit = take_option(original, "--log-junit")
    args, cache_arg = take_option(args, "--cache-directory")

    if has_positional_path(args):
        completed = subprocess.run(
            [str(PHPUNIT), *original],
            cwd=API_ROOT,
            check=False,
        )
        return completed.returncode

    tests_dir = API_ROOT / "tests"
    files = sorted(
        path for path in tests_dir.rglob("*Test.php") if path.is_file()
    ) if tests_dir.is_dir() else []
    if not files:
        completed = subprocess.run(
            [str(PHPUNIT), *original],
            cwd=API_ROOT,
            check=False,
        )
        return completed.returncode

    jobs = worker_count(len(files))
    # Schedule one PHPUnit process per test file through a work pool. File
    # sizes are only a starting order; the pool naturally rebalances by
    # giving the next file to whichever worker finishes first.
    ordered = sorted(files, key=lambda path: (-path.stat().st_size, str(path)))
    temp_root = Path(tempfile.mkdtemp(prefix="teralab-phpunit-"))
    try:
        if cache_arg:
            cache_root = Path(cache_arg)
            cache_root.mkdir(parents=True, exist_ok=True)
        else:
            cache_root = temp_root / "cache"
        junit_dir = temp_root / "junit" if log_junit else None
        if junit_dir is not None:
            junit_dir.mkdir(parents=True, exist_ok=True)

        with ThreadPoolExecutor(max_workers=min(jobs, len(ordered))) as executor:
            results = list(
                executor.map(
                    lambda item: run_worker(
                        item[0], [item[1]], args, cache_root, junit_dir
                    ),
                    enumerate(ordered),
                )
            )

        failed = [result for result in results if result[1] != 0]
        for result in results:
            if result[1] == 0:
                _emit(result[2], result[3])
        for result in failed:
            _emit(result[2], result[3])

        if junit_dir is not None and log_junit:
            merge_junit(
                [junit_dir / f"worker-{index}.xml" for index in range(len(ordered))],
                Path(log_junit),
            )

        return 1 if failed else 0
    finally:
        shutil.rmtree(temp_root, ignore_errors=True)


def _emit(stdout: str, stderr: str) -> None:
    if stdout:
        sys.stdout.write(stdout)
        if not stdout.endswith("\n"):
            sys.stdout.write("\n")
    if stderr:
        sys.stderr.write(stderr)
        if not stderr.endswith("\n"):
            sys.stderr.write("\n")
    sys.stdout.flush()
    sys.stderr.flush()


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
