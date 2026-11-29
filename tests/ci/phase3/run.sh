#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 runner: deploy-local lifecycle, failure, rollback.
#
# Runs five TAP sections (success, post-install failures, rollback,
# idempotency, signals/timeouts), then checks that every inventory ID ran
# exactly once and that the phase met its declared minimum. A missing or
# duplicated case is a failure: a phase that silently runs fewer cases must
# never report PASS.
set -Eeuo pipefail
umask 022

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SECTIONS=(success post rollback idempotency signals)

die() {
	printf 'phase3: %s\n' "$*" >&2
	exit 2
}

# ---------------------------------------------------------------------------
# Preflight: the harness itself must be intact before any case runs.
# ---------------------------------------------------------------------------
for file in "$HERE"/*.sh "$HERE"/shims/*; do
	[ -f "$file" ] || continue
	bash -n "$file" || die "shell syntax error: $file"
done

command -v unshare >/dev/null 2>&1 || die "unshare (util-linux) is required"
command -v python3 >/dev/null 2>&1 || die "python3 is required"
if ! unshare -rm true 2>/dev/null; then
	die "unprivileged user namespaces are unavailable; phase 3 refuses to run against the live host"
fi

minimum="$(awk '!/^#/ && NF {print; exit}' "$HERE/minimum" 2>/dev/null || true)"
[ -n "$minimum" ] || die "minimum is missing"

python3 - "$HERE/inventory.tsv" "$minimum" <<'PY' || die "inventory check failed"
import sys

path, minimum = sys.argv[1], int(sys.argv[2])
expected = (
    [f"P3-SUC-{i:03d}" for i in range(1, 21)]
    + [f"P3-POST-{i:03d}" for i in range(1, 31)]
    + [f"P3-RB-{i:03d}" for i in range(1, 21)]
    + [f"P3-IDEM-{i:03d}" for i in range(1, 17)]
    + [f"P3-SIG-{i:03d}" for i in range(1, 16)]
)
rows = []
header = None
with open(path, encoding="utf-8") as handle:
    for line in handle:
        if not line.strip() or line.startswith("#"):
            continue
        fields = line.rstrip("\n").split("\t")
        if header is None:
            header = fields
            continue
        rows.append(fields)
if header != ["ID", "phase", "group", "title", "layer", "runtime", "requirement", "mutation", "owner"]:
    sys.exit(f"unexpected inventory header: {header}")
ids = [row[0] for row in rows]
if len(rows) != len(expected):
    sys.exit(f"inventory has {len(rows)} rows, expected {len(expected)}")
if len(set(ids)) != len(ids):
    sys.exit("inventory has duplicate IDs")
missing = sorted(set(expected) - set(ids))
extra = sorted(set(ids) - set(expected))
if missing or extra:
    sys.exit(f"inventory ID mismatch: missing={missing} extra={extra}")
if any(len(row) != 9 for row in rows):
    sys.exit("inventory row does not have nine columns")
if len(rows) < minimum:
    sys.exit(f"inventory rows ({len(rows)}) are below the minimum ({minimum})")
PY

# ---------------------------------------------------------------------------
# Sections
# ---------------------------------------------------------------------------
LOG="$(mktemp "${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}/teralab-phase3.XXXXXX")" 2>/dev/null ||
	LOG="$(mktemp "${TMPDIR:-/tmp}/teralab-phase3.XXXXXX")"
trap 'rm -f "$LOG"' EXIT

rc=0
for section in "${SECTIONS[@]}"; do
	printf '# phase3 section %s\n' "$section"
	set +e
	bash "$HERE/$section.sh" 2>&1 | tee -a "$LOG"
	section_rc=${PIPESTATUS[0]}
	set -e
	[ "$section_rc" -eq 0 ] || rc=1
done

# ---------------------------------------------------------------------------
# Coverage: every planned case ran exactly once, and every case passed.
# ---------------------------------------------------------------------------
python3 - "$LOG" "$minimum" <<'PY' || rc=1
import re
import sys

log, minimum = sys.argv[1], int(sys.argv[2])
expected = set(
    [f"P3-SUC-{i:03d}" for i in range(1, 21)]
    + [f"P3-POST-{i:03d}" for i in range(1, 31)]
    + [f"P3-RB-{i:03d}" for i in range(1, 21)]
    + [f"P3-IDEM-{i:03d}" for i in range(1, 17)]
    + [f"P3-SIG-{i:03d}" for i in range(1, 16)]
)
case = re.compile(r"^(ok|not ok) \d+ - (P3-[A-Z]+-\d{3})\b")
seen = {}
failed = 0
total = 0
with open(log, encoding="utf-8", errors="replace") as handle:
    for line in handle:
        match = case.match(line)
        if not match:
            continue
        total += 1
        status, case_id = match.groups()
        if status == "not ok":
            failed += 1
        seen[case_id] = seen.get(case_id, 0) + 1

problems = []
if total < minimum:
    problems.append(f"{total} cases ran, minimum is {minimum}")
if failed:
    problems.append(f"{failed} case(s) failed")
for case_id in sorted(expected):
    count = seen.get(case_id, 0)
    if count != 1:
        problems.append(f"{case_id} ran {count} times")
for case_id in sorted(set(seen) - expected):
    problems.append(f"unexpected case id {case_id}")
if problems:
    print("# phase3 coverage: FAIL")
    for problem in problems:
        print(f"# {problem}")
    sys.exit(1)
print(f"# phase3 coverage: PASS ({total} cases, {len(expected)} planned)")
PY

[ "$rc" -eq 0 ] || { printf 'phase3: FAILED\n' >&2; exit 1; }
printf 'phase3: PASS\n'
