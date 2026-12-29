#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 0 static and tooling checks (P0-STAT-001..010).
#
# These are the L0 gates the plan lists for Phase 0: shellcheck, bash -n,
# Python compile, JSON fixture parsing, inventory completeness and count,
# licence headers, artifact policy, the secret-pattern scan, and the wiring
# between the phase runner, test-all.sh, and CI.
#
# Read-only: nothing here writes to the checkout.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init

SHELL_FILES=(
	"$CI_REPO/scripts/live-check.sh"
	"$CI_REPO/scripts/deploy-local.sh"
	"$CI_REPO/scripts/test-all.sh"
	"$CI_REPO/packaging/teralab/path-guard.sh"
	"$CI_REPO/tests/ci/lib.sh"
	"$CI_REPO/tests/ci/run-all.sh"
	"$CI_REPO/tests/ci/swarm-install-safety.sh"
	"$CI_REPO/tests/ci/workflow-tools.sh"
	"$CI_REPO/tests/ci/phase0/harness.sh"
	"$CI_REPO/tests/ci/phase0/static.sh"
	"$CI_REPO/tests/ci/phase0/equivalence.sh"
	"$CI_REPO/tests/ci/phase0/run.sh"
)
while IFS= read -r -d '' shim; do
	SHELL_FILES+=("$shim")
done < <(find "$CI_REPO/tests/ci/shims" -type f -print0 | sort -z)

PYTHON_FILES=(
	"$CI_REPO/scripts/lib/live_evidence.py"
	"$CI_REPO/tests/ci/live_evidence_test.py"
	"$CI_REPO/tests/ci/tap_runner.py"
	"$CI_REPO/tests/ci/fixtures/legacy_validate.py"
)

# Files owned by this phase. Other phases append their own cases, so the
# header and secret checks are scoped here instead of scanning all of tests/ci.
PHASE0_FILES=(
	"$CI_REPO/scripts/lib/live_evidence.py"
	"$CI_REPO/tests/ci/lib.sh"
	"$CI_REPO/tests/ci/run-all.sh"
	"$CI_REPO/tests/ci/tap_runner.py"
	"$CI_REPO/tests/ci/live_evidence_test.py"
	"$CI_REPO/tests/ci/inventory.tsv"
	"$CI_REPO/tests/ci/workflow-tools.sh"
	"$CI_REPO/tests/ci/phase0/harness.sh"
	"$CI_REPO/tests/ci/phase0/equivalence.sh"
	"$CI_REPO/tests/ci/phase0/static.sh"
	"$CI_REPO/tests/ci/phase0/run.sh"
	"$CI_REPO/tests/ci/phase0/minimum"
	"$CI_REPO/tests/ci/fixtures/legacy_validate.py"
	"$CI_REPO/tests/README.md"
)
while IFS= read -r -d '' shim; do
	PHASE0_FILES+=("$shim")
done < <(find "$CI_REPO/tests/ci/shims" -type f -print0 | sort -z)

# P0-STAT-001: shellcheck is clean on the new and changed shell files.
if command -v shellcheck >/dev/null 2>&1; then
	shellcheck_out="$CI_WORK/shellcheck.out"
	if bash "$CI_REPO/scripts/shellcheck-parallel.sh" \
		"${SHELL_FILES[@]}" >"$shellcheck_out" 2>&1; then
		ok "P0-STAT-001 shellcheck is clean"
	else
		cat "$shellcheck_out" >&2
		fail "P0-STAT-001 shellcheck is clean"
	fi
else
	skip "P0-STAT-001 shellcheck is clean" "shellcheck not installed"
fi

# P0-STAT-002: every shell file parses with bash -n.
bad_syntax=0
for file in "${SHELL_FILES[@]}"; do
	if ! bash -n "$file" 2>/dev/null; then
		printf '# bash -n failed: %s\n' "$file" >&2
		bad_syntax=1
	fi
done
if [ "$bad_syntax" -eq 0 ]; then
	ok "P0-STAT-002 bash -n parses every shell file"
else
	fail "P0-STAT-002 bash -n parses every shell file"
fi

# P0-STAT-003: every Python file compiles, without writing __pycache__.
if python3 - "${PYTHON_FILES[@]}" <<'PY'
import sys

failed = False
for path in sys.argv[1:]:
    try:
        with open(path, encoding="utf-8") as handle:
            compile(handle.read(), path, "exec")
    except (OSError, SyntaxError) as exc:
        print(f"{path}: {exc}", file=sys.stderr)
        failed = True
raise SystemExit(1 if failed else 0)
PY
then
	ok "P0-STAT-003 Python sources compile"
else
	fail "P0-STAT-003 Python sources compile"
fi

# P0-STAT-004: every committed JSON fixture parses.
if python3 - "$CI_FIXTURES" <<'PY'
import json
import sys
from pathlib import Path

root = Path(sys.argv[1])
paths = sorted(root.rglob("*.json"))
if not paths:
    print("no JSON fixtures found", file=sys.stderr)
    raise SystemExit(1)
for path in paths:
    try:
        json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        print(f"{path}: {exc}", file=sys.stderr)
        raise SystemExit(1)
print(f"{len(paths)} fixtures parsed")
PY
then
	ok "P0-STAT-004 JSON fixtures parse"
else
	fail "P0-STAT-004 JSON fixtures parse"
fi

# P0-STAT-005: the inventory has a header, nine columns, and unique IDs.
if python3 - "$CI_LIB_DIR/inventory.tsv" <<'PY'
import re
import sys

COLUMNS = ["ID", "phase", "group", "title", "layer", "runtime", "requirement", "mutation", "owner"]
ID_RE = re.compile(r"^P[0-9]+-[A-Z]+-[0-9]{3}$")
path = sys.argv[1]
rows = []
with open(path, encoding="utf-8") as handle:
    for number, line in enumerate(handle, 1):
        line = line.rstrip("\n")
        if not line or line.startswith("#"):
            continue
        fields = line.split("\t")
        if fields[0] == "ID":
            if fields != COLUMNS:
                raise SystemExit(f"{path}:{number}: header is not {COLUMNS}")
            continue
        # Other phases append their own rows to this shared inventory; their
        # own runners validate those. Phase 0 checks only its rows so a
        # concurrent phase edit cannot red the Phase 0 gate.
        if len(fields) < 2 or fields[1] != "0":
            continue
        if len(fields) != len(COLUMNS):
            raise SystemExit(f"{path}:{number}: expected {len(COLUMNS)} columns, got {len(fields)}")
        if not ID_RE.match(fields[0]):
            raise SystemExit(f"{path}:{number}: bad case id {fields[0]!r}")
        if fields[0].split("-")[0] != "P0":
            raise SystemExit(f"{path}:{number}: phase column does not match {fields[0]}")
        if not fields[4].startswith("L") or not fields[4][1:].isdigit():
            raise SystemExit(f"{path}:{number}: bad layer {fields[4]!r}")
        for index in (2, 3, 6, 7, 8):
            if not fields[index].strip():
                raise SystemExit(f"{path}:{number}: column {COLUMNS[index]} is empty")
        rows.append(fields)
if not rows:
    raise SystemExit(f"{path}: no Phase 0 rows")
seen = set()
for fields in rows:
    if fields[0] in seen:
        raise SystemExit(f"duplicate case id: {fields[0]}")
    seen.add(fields[0])
print(f"{len(rows)} inventory rows")
PY
then
	ok "P0-STAT-005 inventory shape is valid"
else
	fail "P0-STAT-005 inventory shape is valid"
fi

# P0-STAT-006: Phase 0 has at least its planned minimum of cases.
if python3 - "$CI_LIB_DIR/inventory.tsv" <<'PY'
import sys

minimum = {"0": 30}
counts = {}
with open(sys.argv[1], encoding="utf-8") as handle:
    for line in handle:
        if not line.strip() or line.startswith("#"):
            continue
        fields = line.rstrip("\n").split("\t")
        if fields[0] == "ID":
            continue
        counts[fields[1]] = counts.get(fields[1], 0) + 1
failed = False
for phase, planned in minimum.items():
    actual = counts.get(phase, 0)
    print(f"phase {phase}: {actual} cases (minimum {planned})")
    if actual < planned:
        failed = True
raise SystemExit(1 if failed else 0)
PY
then
	ok "P0-STAT-006 Phase 0 meets its planned minimum"
else
	fail "P0-STAT-006 Phase 0 meets its planned minimum"
fi

# P0-STAT-007: every new file carries an SPDX header. JSON fixtures are exempt
# for the same reason the repository licence checker exempts JSON.
bad_header=0
for file in "${PHASE0_FILES[@]}"; do
	if ! head -n 8 "$file" | grep -q 'SPDX-License-Identifier: AGPL-3.0-or-later'; then
		printf '# missing SPDX header: %s\n' "$file" >&2
		bad_header=1
	fi
done
if [ "$bad_header" -eq 0 ]; then
	ok "P0-STAT-007 licence headers are present"
else
	fail "P0-STAT-007 licence headers are present"
fi

# P0-STAT-008: the tracked-file artifact policy still passes.
if "$CI_REPO/scripts/check-artifact-policy.sh" --tracked >/dev/null 2>&1; then
	ok "P0-STAT-008 artifact policy passes"
else
	fail "P0-STAT-008 artifact policy passes"
fi

# P0-STAT-009: no secret-shaped string appears in the new test files. The
# repository secret scan only sees tracked files, so scan the working tree
# here with the same patterns.
secret_hits="$CI_WORK/secret-hits.out"
: >"$secret_hits"
patterns=(
	'-----BEGIN (RSA|OPENSSH|EC|DSA) PRIVATE KEY-----'
	'AKIA[0-9A-Z]{16}'
	'gh[pousr]_[A-Za-z0-9]{20,}'
	'github_pat_[A-Za-z0-9_]{20,}'
	'xox[baprs]-[A-Za-z0-9-]{10,}'
)
for file in "${PHASE0_FILES[@]}"; do
	for pattern in "${patterns[@]}"; do
		if grep -Eq -- "$pattern" "$file"; then
			printf '%s: %s\n' "$file" "$pattern" >>"$secret_hits"
		fi
	done
done
if [ ! -s "$secret_hits" ]; then
	ok "P0-STAT-009 no secret-shaped strings in the new tests"
else
	cat "$secret_hits" >&2
	fail "P0-STAT-009 no secret-shaped strings in the new tests"
fi

# P0-STAT-010: test-all.sh and CI run the Phase 0 runner and the Python tests,
# and the shellcheck lists include the new files.
wiring_ok=1
for needle in \
	'tests/ci/run-all.sh --phase 0' \
	'tests/ci/live_evidence_test.py' \
	'find tests/ci tests/vm'; do
	if ! grep -Fq -- "$needle" "$CI_REPO/scripts/test-all.sh"; then
		printf '# test-all.sh is missing: %s\n' "$needle" >&2
		wiring_ok=0
	fi
done
if ! grep -Fq -- 'tests/ci/run-all.sh --phase 0' "$CI_REPO/.github/workflows/ci.yml"; then
	printf '# CI workflow is missing the Phase 0 runner\n' >&2
	wiring_ok=0
fi
if [ "$wiring_ok" -eq 1 ]; then
	ok "P0-STAT-010 phase runner is wired into test-all and CI"
else
	fail "P0-STAT-010 phase runner is wired into test-all and CI"
fi

# P0-STAT-011: the equivalence ID map covers exactly the inventory's P0-EQ
# rows, every mapped method exists in the unittest module, and the title
# column matches the inventory row for that ID. A swapped ID is caught by the
# title, not only by the ID set.
eq_ids_ok=1
eq_ids="$CI_REPO/tests/ci/phase0/equivalence.ids.tsv"
eq_module="$CI_REPO/tests/ci/live_evidence_test.py"
eq_inventory="$CI_REPO/tests/ci/phase0/inventory.tsv"
if [ ! -f "$eq_ids" ] || [ ! -f "$eq_module" ]; then
	printf '# missing %s or %s\n' "$eq_ids" "$eq_module" >&2
	eq_ids_ok=0
else
	inv_ids="$(awk -F'\t' '$1 ~ /^P0-EQ-/ {print $1}' "$eq_inventory" | sort)"
	map_ids="$(awk -F'\t' '!/^#/ && NF >= 2 {print $2}' "$eq_ids" | sort)"
	if [ "$inv_ids" != "$map_ids" ]; then
		printf '# inventory P0-EQ IDs and equivalence.ids.tsv disagree\n' >&2
		eq_ids_ok=0
	fi
	if [ -n "$(awk -F'\t' '!/^#/ && NF >= 2 {print $2}' "$eq_ids" | sort | uniq -d)" ]; then
		printf '# duplicate ID in equivalence.ids.tsv\n' >&2
		eq_ids_ok=0
	fi
	while IFS=$'\t' read -r method mapped_id mapped_title; do
		case "$method" in
			''|'#'*) continue ;;
		esac
		if ! grep -Fq "def $method(" "$eq_module"; then
			printf '# equivalence.ids.tsv maps an unknown method: %s\n' "$method" >&2
			eq_ids_ok=0
		fi
		want_title="$(awk -F'\t' -v id="$mapped_id" '$1 == id {print $4}' "$eq_inventory")"
		if [ -z "$want_title" ] || [ "$mapped_title" != "$want_title" ]; then
			printf '# %s is mapped to %s but its title does not match the inventory\n' \
				"$method" "$mapped_id" >&2
			eq_ids_ok=0
		fi
	done <"$eq_ids"
fi
if [ "$eq_ids_ok" -eq 1 ]; then
	ok "P0-STAT-011 equivalence IDs match the inventory and the unittest module"
else
	fail "P0-STAT-011 equivalence IDs match the inventory and the unittest module"
fi

ci_summary
