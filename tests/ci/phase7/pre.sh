#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 7 group PRE: prerequisites, failure reporting, and exit status
# (P7-PRE-001..020).
#
# The gate runner is a copy of scripts/test-all.sh inside a throw-away checkout
# whose toolchain resolves from fake shims. No real suite, toolchain, root,
# network, or Docker call is made.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/lib7.sh"
set +e
ci_init

P7_PASS_OUT="$CI_WORK/p7-pass.out"
P7_FAIL_OUT="$CI_WORK/p7-fail.out"
P7_PASS_RC=1
P7_FAIL_RC=0

# One missing tool is refused before anything runs, and the hint names the
# install step. Each tool takes a different prerequisite branch.
p7_prereq_tool_case() {
	local id="$1" title="$2" tool="$3" hint="$4"
	local fix="$CI_WORK/$id" out="$CI_WORK/$id.out"
	if ! p7_build_fixture "$fix" "$tool"; then
		p7_fail "$id $title"
		return
	fi
	p7_gate "$out" "$fix" --fast
	if [ "$P7_RC" -eq 2 ] && grep -Fq "  - $tool ($hint)" "$out"; then
		p7_ok "$id $title"
	else
		p7_fail "$id $title"
	fi
}

# --- P7-PRE-001: the happy path -------------------------------------------
pass_fix="$CI_WORK/p7-pass"
p7_build_fixture "$pass_fix" || true
p7_gate "$P7_PASS_OUT" "$pass_fix" --fast
P7_PASS_RC=$P7_RC
if [ "$P7_PASS_RC" -eq 0 ] &&
	grep -Fq 'test-all: PASS' "$P7_PASS_OUT" &&
	grep -Eq '^PASS +policy/artifact' "$P7_PASS_OUT"; then
	p7_ok "P7-PRE-001 every prerequisite present: the gate exits 0 and reports PASS"
else
	p7_fail "P7-PRE-001 every prerequisite present: the gate exits 0 and reports PASS (rc=$P7_PASS_RC)"
fi

# --- P7-PRE-002..007, 010, 011: one missing tool at a time ----------------
p7_prereq_tool_case "P7-PRE-002" "missing php is refused with an install hint" \
	php "install PHP 8.4"
p7_prereq_tool_case "P7-PRE-003" "missing composer is refused with an install hint" \
	composer "install Composer"
p7_prereq_tool_case "P7-PRE-004" "missing go is refused with an install hint" \
	go "expected at ~/.local/go/bin/go"
p7_prereq_tool_case "P7-PRE-005" "missing gofmt is refused with an install hint" \
	gofmt "ships with Go"
p7_prereq_tool_case "P7-PRE-006" "missing node is refused with an install hint" \
	node "expected at ~/.local/node/bin/node"
p7_prereq_tool_case "P7-PRE-007" "missing npm is refused with an install hint" \
	npm "expected at ~/.local/node/bin/npm"
# --- P7-PRE-008: missing api/vendor -------------------------------------
vendor_fix="$CI_WORK/p7-vendor"
p7_build_fixture "$vendor_fix" || true
rm -rf -- "$vendor_fix/repo/api/vendor"
p7_gate "$CI_WORK/p7-vendor.out" "$vendor_fix" --fast
if [ "$P7_RC" -eq 2 ] &&
	grep -Fq '  - api/vendor/autoload.php (cd api && composer install)' \
		"$CI_WORK/p7-vendor.out"; then
	p7_ok "P7-PRE-008 missing api/vendor is refused and names composer install"
else
	p7_fail "P7-PRE-008 missing api/vendor is refused and names composer install (rc=$P7_RC)"
fi

# --- P7-PRE-009: missing ui/node_modules --------------------------------
modules_fix="$CI_WORK/p7-modules"
p7_build_fixture "$modules_fix" || true
rm -rf -- "$modules_fix/repo/ui/node_modules"
p7_gate "$CI_WORK/p7-modules.out" "$modules_fix" --fast
if [ "$P7_RC" -eq 2 ] &&
	grep -Fq '  - ui/node_modules (cd ui && npm ci)' \
		"$CI_WORK/p7-modules.out"; then
	p7_ok "P7-PRE-009 missing ui/node_modules is refused and names npm ci"
else
	p7_fail "P7-PRE-009 missing ui/node_modules is refused and names npm ci (rc=$P7_RC)"
fi

p7_prereq_tool_case "P7-PRE-010" "missing git is refused with an install hint" \
	git "required for the policy gates"
p7_prereq_tool_case "P7-PRE-011" "missing python3 is refused with an install hint" \
	python3 "required for the long-lived evidence tooling"

# --- P7-PRE-012..014: several missing prerequisites, one refusal --------
multi_fix="$CI_WORK/p7-multi"
p7_build_fixture "$multi_fix" php node python3 || true
p7_gate "$CI_WORK/p7-multi.out" "$multi_fix" --fast
multi_out="$CI_WORK/p7-multi.out"

if grep -Fq '  - php (' "$multi_out" &&
	grep -Fq '  - node (' "$multi_out" &&
	grep -Fq '  - python3 (' "$multi_out"; then
	p7_ok "P7-PRE-012 every missing prerequisite is listed, not just the first"
else
	p7_fail "P7-PRE-012 every missing prerequisite is listed, not just the first"
fi

if [ "$P7_RC" -eq 2 ] && ! grep -q '^== ' "$multi_out" &&
	[ ! -s "$multi_fix/calls.log" ]; then
	p7_ok "P7-PRE-013 nothing is run when a prerequisite is missing"
else
	p7_fail "P7-PRE-013 nothing is run when a prerequisite is missing (rc=$P7_RC)"
fi

if grep -Fq 'test-all: missing prerequisites; nothing was run.' "$multi_out" &&
	grep -Fq 'Install the dependencies, then run this gate again.' "$multi_out"; then
	p7_ok "P7-PRE-014 the nothing-was-run banner and the install hint are printed"
else
	p7_fail "P7-PRE-014 the nothing-was-run banner and the install hint are printed"
fi

# --- P7-PRE-015..017: one failing suite ---------------------------------
fail_fix="$CI_WORK/p7-fail"
p7_build_fixture "$fail_fix" || true
P7_FAIL="composer:test" p7_gate "$P7_FAIL_OUT" "$fail_fix" --fast
P7_FAIL_RC=$P7_RC
unset P7_FAIL

if [ "$P7_FAIL_RC" -eq 1 ] &&
	grep -Eq '^FAIL +api/test' "$P7_FAIL_OUT" &&
	grep -Fq '== go/vet: Go vet ==' "$P7_FAIL_OUT" &&
	grep -Eq '^PASS +ui/test' "$P7_FAIL_OUT"; then
	p7_ok "P7-PRE-015 a failing suite sets exit 1 and later suites still run"
else
	p7_fail "P7-PRE-015 a failing suite sets exit 1 and later suites still run (rc=$P7_FAIL_RC)"
fi

if grep -Fq -- '-- api/test failed (exit 1); last log lines: --' "$P7_FAIL_OUT" &&
	grep -Fq 'p7-fail tool=composer' "$P7_FAIL_OUT"; then
	p7_ok "P7-PRE-016 the failing suite is named with its exit status and log tail"
else
	p7_fail "P7-PRE-016 the failing suite is named with its exit status and log tail"
fi

summary="$CI_WORK/p7-summary.txt"
grep -E '^Summary: ' "$P7_FAIL_OUT" >"$summary"
sections="$(grep -c '^== ' "$P7_FAIL_OUT")"
read -r s_pass s_fail s_skip s_total < <(
	sed -n 's/^Summary: \([0-9][0-9]*\) passed, \([0-9][0-9]*\) failed, \([0-9][0-9]*\) skipped (\([0-9][0-9]*\) total)$/\1 \2 \3 \4/p' "$summary"
)
if [ "$s_fail" = "1" ] && [ "$s_total" = "$sections" ] &&
	[ "$s_pass" = "$((s_total - s_fail - s_skip))" ]; then
	p7_ok "P7-PRE-017 the summary counts match the recorded suites"
else
	p7_fail "P7-PRE-017 the summary counts match the recorded suites (sections=$sections pass=$s_pass fail=$s_fail skip=$s_skip total=$s_total)"
fi

# --- P7-PRE-018: the same fixture with no injected failure --------------
if [ "$P7_PASS_RC" -eq 0 ] &&
	! grep -q '^FAIL ' "$P7_PASS_OUT" &&
	grep -Eq '^PASS +api/test' "$P7_PASS_OUT"; then
	p7_ok "P7-PRE-018 an all-pass run exits 0 with no FAIL rows"
else
	p7_fail "P7-PRE-018 an all-pass run exits 0 with no FAIL rows (rc=$P7_PASS_RC)"
fi

# --- P7-PRE-019: CLI misuse on the tracked runner -----------------------
usage_out="$CI_WORK/p7-usage.out"
usage_rc=0
bash "$CI_REPO/scripts/test-all.sh" --bogus >"$usage_out" 2>&1 || usage_rc=$?
if [ "$usage_rc" -eq 2 ] &&
	grep -Fq 'test-all: unknown option: --bogus' "$usage_out" &&
	grep -Fq 'Usage: scripts/test-all.sh' "$usage_out"; then
	p7_ok "P7-PRE-019 an unknown option exits 2 and prints the usage"
else
	p7_fail "P7-PRE-019 an unknown option exits 2 and prints the usage (rc=$usage_rc)"
fi

# --- P7-PRE-020: the documented exit status contract --------------------
if [ "$P7_PASS_RC" -eq 0 ] && [ "$P7_FAIL_RC" -eq 1 ] && [ "$usage_rc" -eq 2 ]; then
	p7_ok "P7-PRE-020 exit status contract: 0 pass, 1 suite failure, 2 refusal"
else
	p7_fail "P7-PRE-020 exit status contract: 0 pass, 1 suite failure, 2 refusal (pass=$P7_PASS_RC fail=$P7_FAIL_RC refusal=$usage_rc)"
fi

if [ "$P7_N" -ne 20 ]; then
	printf '# phase 7 PRE emitted %s cases, expected 20\n' "$((P7_N - ${P7_BASE:-0}))" >&2
	exit 1
fi
exit 0
