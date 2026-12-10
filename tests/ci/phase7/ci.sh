#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 7 group CI: parity between the local gate, the workflow, and the test
# inventory (P7-CI-001..021).
#
# Reads the tracked runner, workflow, and inventory; runs the fixture gate once
# in full mode so the suite list can be compared with what actually executes.
# No network, no root, no real suite.
set -Eeuo pipefail

# Keep Python bytecode out of the checkout even when this script is run alone.
export PYTHONDONTWRITEBYTECODE=1

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/lib7.sh"
set +e
ci_init

PARSE="$HERE/ci_parse.py"
WORKFLOW="$CI_REPO/.github/workflows/ci.yml"
LIST="$CI_WORK/ci-list.out"
LIST_FAST="$CI_WORK/ci-list-fast.out"
list_rc=0
list_fast_rc=0

bash "$CI_REPO/scripts/test-all.sh" --list >"$LIST" 2>&1 || list_rc=$?
bash "$CI_REPO/scripts/test-all.sh" --list --fast >"$LIST_FAST" 2>&1 || list_fast_rc=$?
python3 "$PARSE" list-ids "$LIST" | sort -u >"$CI_WORK/list.ids"
list_count="$(wc -l <"$CI_WORK/list.ids" | tr -d ' ')"

# A full fixture run: the build and E2E execute against the fake toolchain.
full_fix="$CI_WORK/ci-full"
full_out="$CI_WORK/ci-full.out"
p7_build_fixture "$full_fix" || true
p7_gate "$full_out" "$full_fix"
full_rc=$P7_RC
python3 "$PARSE" run-ids "$full_out" | sort -u >"$CI_WORK/run.ids"

p7_argv_exact() { # fixture name argv
	awk -F'\t' -v n="$2" -v a="$3" '$1 == n && $2 == a { found = 1 } END { exit(found ? 0 : 1) }' \
		"$1/calls.log"
}

# --- P7-CI-001: the suite list is complete and stable -------------------
if [ "$list_rc" -eq 0 ] && [ "$list_count" -ge 20 ] &&
	case "$(head -n 1 "$LIST")" in policy/artifact*) true ;; *) false ;; esac; then
	p7_ok "P7-CI-001 --list exits 0 and starts with the policy suites"
else
	p7_fail "P7-CI-001 --list exits 0 and starts with the policy suites (rc=$list_rc count=$list_count)"
fi

# --- P7-CI-002: every listed suite runs (or skips) in a full run --------
# A full run may execute extra suites (the stability layers are full-only);
# the contract is that every suite --list advertises actually runs.
missing_run="$(grep -vxF -f "$CI_WORK/run.ids" "$CI_WORK/list.ids" || true)"
missing_display="$(printf '%s' "$missing_run" | tr '\n' ' ')"
if [ "$full_rc" -eq 0 ] && [ -z "$missing_run" ]; then
	p7_ok "P7-CI-002 every --list entry maps to a suite section in a full run"
else
	p7_fail "P7-CI-002 every --list entry maps to a suite section in a full run (missing: $missing_display)"
	diff -u "$CI_WORK/list.ids" "$CI_WORK/run.ids" >&2 || true
fi

# --- P7-CI-003: --fast documents what it skips --------------------------
if [ "$list_fast_rc" -eq 0 ] &&
	grep -Fq -- '--fast skips ui/build and ui/e2e.' "$LIST_FAST" &&
	! grep -Fq -- '--fast skips' "$LIST"; then
	p7_ok "P7-CI-003 --list --fast documents the build and e2e skip"
else
	p7_fail "P7-CI-003 --list --fast documents the build and e2e skip"
fi

# --- P7-CI-004: artifact policy ----------------------------------------
if grep -Eq '^policy/artifact +\./scripts/check-artifact-policy\.sh --tracked$' "$LIST" &&
	p7_argv_exact "$full_fix" check-artifact-policy.sh "--tracked" &&
	grep -Eq '^PASS +policy/artifact' "$full_out"; then
	p7_ok "P7-CI-004 policy/artifact is listed and invoked with --tracked"
else
	p7_fail "P7-CI-004 policy/artifact is listed and invoked with --tracked"
fi

# --- P7-CI-005: licence headers and the secret scan --------------------
if grep -Eq '^policy/licence +\./scripts/check-licence-headers\.sh$' "$LIST" &&
	grep -Eq '^policy/secrets +\./scripts/check-secrets\.sh$' "$LIST" &&
	p7_argv_exact "$full_fix" check-licence-headers.sh "" &&
	p7_argv_exact "$full_fix" check-secrets.sh ""; then
	p7_ok "P7-CI-005 policy/licence and policy/secrets are listed and invoked"
else
	p7_fail "P7-CI-005 policy/licence and policy/secrets are listed and invoked"
fi

# --- P7-CI-006: workflow tool tests and the Phase 0 harness -------------
if grep -Eq '^tests/workflow-tools +bash tests/ci/workflow-tools\.sh$' "$LIST" &&
	grep -Eq '^tests/phase-0 +bash tests/ci/run-all\.sh --phase 0$' "$LIST" &&
	p7_argv_exact "$full_fix" workflow-tools.sh "" &&
	p7_argv_exact "$full_fix" run-all.sh "--phase 0" &&
	grep -Eq '^PASS +tests/workflow-tools' "$full_out" &&
	grep -Eq '^PASS +tests/phase-0' "$full_out"; then
	p7_ok "P7-CI-006 tests/workflow-tools and tests/phase-0 are listed and invoked"
else
	p7_fail "P7-CI-006 tests/workflow-tools and tests/phase-0 are listed and invoked"
fi

# --- P7-CI-007: install permission matrix ------------------------------
if grep -Eq '^install/perms ' "$LIST" &&
	p7_argv_exact "$full_fix" check-install-perms.sh "" &&
	grep -Eq '^PASS +install/perms' "$full_out"; then
	p7_ok "P7-CI-007 install/perms is listed and invoked in a full run"
else
	p7_fail "P7-CI-007 install/perms is listed and invoked in a full run"
fi

# --- P7-CI-008: shellcheck reach covers the stability tree --------------
# The local gate and the workflow express the same reach differently (explicit
# lists, globs, and a find|xargs step), so compare the resolved file sets: every
# shell file under tests/ci and tests/vm (plus the shim/npm/iptables helpers)
# must be linted by the workflow, and the local gate must not lint less than CI.
coverage="$CI_WORK/shellcheck-coverage.txt"
python3 "$PARSE" shellcheck-coverage "$CI_REPO" \
	>"$coverage" 2>"$CI_WORK/shellcheck-coverage.err"
coverage_rc=$?
coverage_metric() { sed -n "s/^$1=//p" "$coverage" | head -n 1; }
if [ "$coverage_rc" -eq 0 ] &&
	[ "$(coverage_metric stability)" -ge 30 ] &&
	[ "$(coverage_metric testall)" -ge 25 ] &&
	[ "$(coverage_metric stability_not_workflow)" = "0" ] &&
	[ "$(coverage_metric testall_not_workflow)" = "0" ]; then
	p7_ok "P7-CI-008 every stability shell file is shellchecked by the workflow and the local gate"
else
	p7_fail "P7-CI-008 every stability shell file is shellchecked by the workflow and the local gate (stability=$(coverage_metric stability) uncovered=$(coverage_metric stability_not_workflow) local-gap=$(coverage_metric testall_not_workflow))"
	cat "$CI_WORK/shellcheck-coverage.err" >&2 || true
fi

# --- P7-CI-009..011: the policy gates also run in CI -------------------
if grep -Fq './scripts/check-licence-headers.sh' "$WORKFLOW" &&
	grep -Eq '^  licence:' "$WORKFLOW"; then
	p7_ok "P7-CI-009 the workflow runs the licence header check"
else
	p7_fail "P7-CI-009 the workflow runs the licence header check"
fi

if grep -Fq './scripts/check-artifact-policy.sh --tracked' "$WORKFLOW" &&
	grep -Eq '^  artifact-policy:' "$WORKFLOW"; then
	p7_ok "P7-CI-010 the workflow runs the artifact policy check"
else
	p7_fail "P7-CI-010 the workflow runs the artifact policy check"
fi

if grep -Fq './scripts/check-secrets.sh' "$WORKFLOW" &&
	grep -Eq '^  secrets:' "$WORKFLOW"; then
	p7_ok "P7-CI-011 the workflow runs the secret scan"
else
	p7_fail "P7-CI-011 the workflow runs the secret scan"
fi

# --- P7-CI-012: the workflow-tools job ----------------------------------
if grep -Eq '^  workflow-tools:' "$WORKFLOW" &&
	grep -Fq 'bash tests/ci/workflow-tools.sh' "$WORKFLOW"; then
	p7_ok "P7-CI-012 the workflow-tools job runs the workflow tool tests"
else
	p7_fail "P7-CI-012 the workflow-tools job runs the workflow tool tests"
fi

# --- P7-CI-013: live.mjs syntax check -----------------------------------
if grep -Fq 'node --check ui/e2e/live.mjs' "$WORKFLOW" &&
	[ -f "$CI_REPO/ui/e2e/live.mjs" ]; then
	p7_ok "P7-CI-013 the workflow checks ui/e2e/live.mjs syntax with node"
else
	p7_fail "P7-CI-013 the workflow checks ui/e2e/live.mjs syntax with node"
fi

# --- P7-CI-014: evidence module and Phase 0 in the workflow -------------
if grep -Fq 'python3 -m unittest tests/ci/live_evidence_test.py' "$WORKFLOW" &&
	grep -Fq 'bash tests/ci/run-all.sh --phase 0' "$WORKFLOW" &&
	[ -f "$CI_REPO/tests/ci/live_evidence_test.py" ]; then
	p7_ok "P7-CI-014 the workflow runs the evidence module and Phase 0 harness"
else
	p7_fail "P7-CI-014 the workflow runs the evidence module and Phase 0 harness"
fi

# --- P7-CI-015: the workflow parses, declares the expected jobs, and wires
# the package artifact --------------------------------------------------
jobs_out="$CI_WORK/jobs.out"
python3 "$PARSE" jobs "$WORKFLOW" >"$jobs_out" 2>"$CI_WORK/jobs.err"
jobs_rc=$?
missing_jobs=""
for job in artifact-policy licence php-lint api agent capture-helper \
	dynamips-package deb-package shellcheck workflow-tools ui \
	dependency-audit release-gate python-syntax secrets release-assets; do
	grep -qxF "$job" "$jobs_out" || missing_jobs="$missing_jobs $job"
done
missing_content=""
# shellcheck disable=SC2016 # needles are literal workflow text, never expanded.
for needle in './packaging/teralab/build-deb.sh --output dist' \
	'uses: actions/upload-artifact@' 'uses: actions/download-artifact@' \
	'gh release create' 'gh release upload' '- "v*"' '- "release/**"' \
	'contents: write' \
	'^v[0-9]+\.[0-9]+\.[0-9]+(-rc[0-9]+)?$' \
	'deb_version="${version#v}"' \
	'deb_version="${deb_version%%-*}~${deb_version#*-}-1"' \
	'if [[ "$tag" == *-rc* ]]; then' '--prerelease'; do
	grep -Fq -- "$needle" "$WORKFLOW" || missing_content="$missing_content $needle"
done
if [ "$jobs_rc" -eq 0 ] && [ -z "$missing_jobs" ] && [ -z "$missing_content" ] &&
	! grep -Eq 'uses: actions/(upload|download)-artifact@(v|main|master)' "$WORKFLOW"; then
	p7_ok "P7-CI-015 the workflow parses, declares the expected jobs, and wires the package artifact"
else
	p7_fail "P7-CI-015 the workflow parses, declares the expected jobs, and wires the package artifact (rc=$jobs_rc missing:$missing_jobs$missing_content mutable-actions)"
fi

# --- P7-CI-016: every CI gate command is listed or gate-backed --------
# Columns: suite id | advertised by --list (yes/no) | CI command. Every row
# must appear in the workflow and run in the gate; an advertised suite must also
# be in --list, and a stability layer that --list does not advertise must be
# mirrored by test-all.sh itself.
missing_parity=""
while IFS='|' read -r ident listed command; do
	[ -n "$ident" ] || continue
	grep -Fq -- "$command" "$WORKFLOW" || missing_parity="$missing_parity ci:$ident"
	grep -qxF "$ident" "$CI_WORK/run.ids" || missing_parity="$missing_parity run:$ident"
	if [ "$listed" = "yes" ]; then
		grep -qxF "$ident" "$CI_WORK/list.ids" || missing_parity="$missing_parity list:$ident"
	else
		grep -Fq -- "$command" "$CI_REPO/scripts/test-all.sh" ||
			missing_parity="$missing_parity local:$ident"
	fi
done <<'TABLE'
policy/artifact|yes|check-artifact-policy.sh --tracked
policy/licence|yes|./scripts/check-licence-headers.sh
policy/secrets|yes|./scripts/check-secrets.sh
php/lint|yes|./scripts/php-lint.sh
api/validate|yes|composer validate --strict
api/lint|yes|composer lint
api/stan|yes|composer stan
api/test|yes|composer test
api/audit|yes|composer audit --locked --no-interaction
go/fmt|yes|gofmt -l .
go/vet|yes|go vet ./...
go/test|yes|go test ./...
go/build|yes|go build ./...
ui/test|yes|npm test
ui/build|yes|npm run build
ui/e2e|yes|npm run e2e
tests/workflow-tools|yes|bash tests/ci/workflow-tools.sh
tests/phase-0|yes|bash tests/ci/run-all.sh --phase 0
tests/evidence-module|yes|python3 -m unittest tests/ci/live_evidence_test.py
tests/stability-fast|no|bash tests/ci/run-all.sh --phase 1,2,4,6,7
tests/stability-mock|no|node --test tests/ci/live-mjs.test.mjs
TABLE
if [ -z "$missing_parity" ]; then
	p7_ok "P7-CI-016 every CI gate command is advertised or run by the local gate"
else
	p7_fail "P7-CI-016 every CI gate command is advertised or run by the local gate (missing:$missing_parity)"
fi

# --- P7-CI-017..019: the inventory and its declared minimum ------------
metrics="$CI_WORK/inventory.metrics"
# Compare the phase inventories only. tests/ci/inventory.tsv is a generated
# aggregate of the same rows, so including it would make every phase 7 id a
# duplicate of itself.
other_inventories=()
for candidate in "$CI_REPO"/tests/ci/phase*/inventory.tsv; do
	[ -f "$candidate" ] || continue
	[ "$(cd "$(dirname "$candidate")" && pwd)" = "$HERE" ] && continue
	other_inventories+=("$candidate")
done
python3 "$PARSE" inventory "$HERE/inventory.tsv" "${other_inventories[@]}" \
	>"$metrics" 2>"$CI_WORK/inventory.err"
inventory_rc=$?
metric() { sed -n "s/^$2=//p" "$1" | head -n 1; }
inv_count="$(metric "$metrics" count)"
if [ "$inventory_rc" -eq 0 ] && [ "$inv_count" = "62" ] &&
	[ "$(metric "$metrics" 'group=PRE')" = "20" ] &&
	[ "$(metric "$metrics" 'group=MODE')" = "21" ] &&
	[ "$(metric "$metrics" 'group=CI')" = "21" ]; then
	p7_ok "P7-CI-017 the phase 7 inventory has 62 rows across PRE, MODE, and CI"
else
	p7_fail "P7-CI-017 the phase 7 inventory has 62 rows across PRE, MODE, and CI (rc=$inventory_rc count=$inv_count)"
	cat "$CI_WORK/inventory.err" >&2 || true
fi

if [ "$(metric "$metrics" columns_ok)" = "1" ] &&
	[ "$(metric "$metrics" ids_ok)" = "1" ] &&
	[ "$(metric "$metrics" unique)" = "1" ] &&
	[ "$(metric "$metrics" global_unique)" = "1" ]; then
	p7_ok "P7-CI-018 inventory rows have nine columns and unique well-formed ids"
else
	p7_fail "P7-CI-018 inventory rows have nine columns and unique well-formed ids"
fi

minimum="$(awk '!/^#/ && NF { print; exit }' "$HERE/minimum" 2>/dev/null)"
if [ "$minimum" = "60" ] && [ "$minimum" -le "$inv_count" ]; then
	p7_ok "P7-CI-019 the declared minimum is 60 and does not exceed the inventory"
else
	p7_fail "P7-CI-019 the declared minimum is 60 and does not exceed the inventory (minimum=$minimum count=$inv_count)"
fi

# --- P7-CI-020: the phase is wired into the inventory runner -----------
inv_out="$CI_WORK/run-all-inventory.out"
inv_rc=0
bash "$CI_REPO/tests/ci/run-all.sh" --inventory >"$inv_out" 2>&1 || inv_rc=$?
phase7_line=0
if awk '$1 == "7" && NF == 4 && $2 == "62" && $3 == "60" && $4 == "implemented" { found = 1 } END { exit(found ? 0 : 1) }' "$inv_out"; then
	phase7_line=1
fi
if [ -x "$HERE/run.sh" ] && [ "$inv_rc" -eq 0 ] && [ "$phase7_line" -eq 1 ]; then
	p7_ok "P7-CI-020 run.sh is executable and the inventory runner reports 62 cases"
else
	p7_fail "P7-CI-020 run.sh is executable and the inventory runner reports 62 cases (rc=$inv_rc line=$phase7_line)"
fi

# --- P7-CI-021: the aggregate inventory matches the fragments ----------
# tests/ci/inventory.tsv is generated from the phase fragments. Rebuild it into
# the case temp dir and compare byte for byte: a stale aggregate fails even when
# its ids look right. Also prove no id is duplicated and that every aggregate id
# has a fragment row behind it.
aggregate_out="$CI_WORK/inventory.aggregate.tsv"
build_rc=0
TERALAB_INVENTORY_OUT="$aggregate_out" bash "$CI_REPO/tests/ci/build-inventory.sh" \
	>"$CI_WORK/build-inventory.out" 2>&1 || build_rc=$?
cmp_rc=0
cmp -s "$aggregate_out" "$CI_REPO/tests/ci/inventory.tsv" || cmp_rc=1
fragments=()
for fragment in "$CI_REPO"/tests/ci/phase*/inventory.tsv; do
	[ -f "$fragment" ] && fragments+=("$fragment")
done
python3 "$PARSE" aggregate "$CI_REPO/tests/ci/inventory.tsv" "${fragments[@]}" \
	>"$CI_WORK/aggregate.metrics" 2>"$CI_WORK/aggregate.err"
aggregate_rc=$?
agg_metric() { sed -n "s/^$2=//p" "$1" | head -n 1; }
if [ "$build_rc" -eq 0 ] && [ "$cmp_rc" -eq 0 ] && [ "$aggregate_rc" -eq 0 ] &&
	[ "$(agg_metric "$CI_WORK/aggregate.metrics" rows)" -ge 62 ] &&
	[ "$(agg_metric "$CI_WORK/aggregate.metrics" phase7)" = "$inv_count" ] &&
	[ "$(agg_metric "$CI_WORK/aggregate.metrics" unique)" = "1" ] &&
	[ "$(agg_metric "$CI_WORK/aggregate.metrics" missing_fragment)" = "0" ] &&
	[ "$(agg_metric "$CI_WORK/aggregate.metrics" missing_aggregate)" = "0" ]; then
	p7_ok "P7-CI-021 tests/ci/inventory.tsv equals the aggregate built from the phase fragments"
else
	p7_fail "P7-CI-021 tests/ci/inventory.tsv equals the aggregate built from the phase fragments (build=$build_rc cmp=$cmp_rc aggregate=$aggregate_rc)"
	cat "$CI_WORK/aggregate.err" >&2 || true
	diff -u "$aggregate_out" "$CI_REPO/tests/ci/inventory.tsv" 2>&1 | head -40 >&2 || true
fi

if [ "$P7_N" -ne 62 ]; then
	printf '# phase 7 CI emitted %s cases, expected 21\n' "$((P7_N - ${P7_BASE:-0}))" >&2
	exit 1
fi
exit 0
