#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 7 group MODE: fast/full behaviour, isolation, cleanup, and optional
# suites (P7-MODE-001..021).
#
# Every case runs the fixture copy of scripts/test-all.sh. The checkout is a
# temp directory; nothing is written to the repository.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/lib7.sh"
set +e
ci_init

fast_fix="$CI_WORK/m-fast"
fast_out="$CI_WORK/m-fast.out"
fast_rc=0
full_fix="$CI_WORK/m-full"
full_out="$CI_WORK/m-full.out"
full_rc=0

# --- P7-MODE-001: the fixture is the tracked runner plus one PATH line ---
p7_build_fixture "$fast_fix" || true
diff -u "$CI_REPO/scripts/test-all.sh" "$fast_fix/repo/scripts/test-all.sh" \
	>"$CI_WORK/m-diff.txt" 2>&1
changed="$(grep -cE '^[+-][^+-]' "$CI_WORK/m-diff.txt" || true)"
# shellcheck disable=SC2016
if [ "$changed" = "2" ] &&
	grep -Fq '+PATH="${TERALAB_P7_TOOL_BIN:?}:${TERALAB_P7_CORE_BIN:?}"' \
		"$CI_WORK/m-diff.txt" &&
	grep -Fq -- '-PATH="$HOME/.local/go/bin:$HOME/.local/node/bin' \
		"$CI_WORK/m-diff.txt"; then
	p7_ok "P7-MODE-001 the fixture differs from test-all.sh only in the toolchain PATH line"
else
	p7_fail "P7-MODE-001 the fixture differs from test-all.sh only in the toolchain PATH line (changed=$changed)"
fi

p7_gate "$fast_out" "$fast_fix" --fast
fast_rc=$P7_RC

# --- P7-MODE-002..005: --fast skips exactly the build and the E2E -------
if [ "$fast_rc" -eq 0 ] && grep -Fq '== ui/build: SKIP: --fast' "$fast_out"; then
	p7_ok "P7-MODE-002 --fast SKIPs ui/build with the --fast reason"
else
	p7_fail "P7-MODE-002 --fast SKIPs ui/build with the --fast reason"
fi

if grep -Fq '== ui/e2e: SKIP: --fast' "$fast_out"; then
	p7_ok "P7-MODE-003 --fast SKIPs ui/e2e with the --fast reason"
else
	p7_fail "P7-MODE-003 --fast SKIPs ui/e2e with the --fast reason"
fi

if ! p7_calls_has "$fast_fix" "$(printf 'npm\trun build')" &&
	! p7_calls_has "$fast_fix" "$(printf 'npm\trun e2e')"; then
	p7_ok "P7-MODE-004 --fast invokes neither npm build nor npm e2e"
else
	p7_fail "P7-MODE-004 --fast invokes neither npm build nor npm e2e"
fi

if grep -Eq '^PASS +ui/test' "$fast_out" &&
	p7_calls_has "$fast_fix" "$(printf 'npm\ttest')"; then
	p7_ok "P7-MODE-005 --fast still runs the UI unit suite"
else
	p7_fail "P7-MODE-005 --fast still runs the UI unit suite"
fi

# --- P7-MODE-006..007: full mode builds and runs the E2E outside the repo
p7_build_fixture "$full_fix" || true
p7_gate "$full_out" "$full_fix"
full_rc=$P7_RC
full_work="$(p7_probe "$full_out" tmpdir)"
build_dir="$(awk -F'\t' '$1 == "npm" && $2 ~ /^run build/ {
	n = split($2, part, " ")
	for (i = 1; i <= n; i++) if (part[i] == "--outDir") { print part[i + 1]; exit }
}' "$full_fix/calls.log")"
if [ "$full_rc" -eq 0 ] && [ -n "$build_dir" ] &&
	case "$build_dir" in "$full_work"/*) true ;; *) false ;; esac &&
	case "$build_dir" in "$full_fix/repo"*) false ;; *) true ;; esac; then
	p7_ok "P7-MODE-006 full mode builds the UI into an outDir outside the repo"
else
	p7_fail "P7-MODE-006 full mode builds the UI into an outDir outside the repo (dir=$build_dir work=$full_work)"
fi

e2e_dir="$(p7_probe "$full_out" e2eout)"
if [ "$full_rc" -eq 0 ] && [ -n "$e2e_dir" ] &&
	case "$e2e_dir" in "$full_work"/*) true ;; *) false ;; esac &&
	grep -Eq '^PASS +ui/e2e' "$full_out"; then
	p7_ok "P7-MODE-007 full mode runs the e2e with an output dir outside the repo"
else
	p7_fail "P7-MODE-007 full mode runs the e2e with an output dir outside the repo (dir=$e2e_dir)"
fi

# --- P7-MODE-008..009: retry and failure tail --------------------------
retry_fix="$CI_WORK/m-retry"
retry_out="$CI_WORK/m-retry.out"
p7_build_fixture "$retry_fix" || true
P7_FAIL="npm:run e2e" p7_gate "$retry_out" "$retry_fix"
retry_rc=$P7_RC
unset P7_FAIL
attempts="$(grep -Fc "$(printf 'npm\trun e2e')" "$retry_fix/calls.log" || true)"
rows="$(grep -cE '^FAIL +ui/e2e' "$retry_out" || true)"
if [ "$retry_rc" -eq 1 ] && [ "$attempts" = "2" ] && [ "$rows" = "1" ] &&
	grep -Fq '== ui/e2e: UI mock browser E2E (attempt 1)' "$retry_out" &&
	grep -Fq '== ui/e2e: UI mock browser E2E (attempt 2)' "$retry_out"; then
	p7_ok "P7-MODE-008 a failing e2e is attempted twice and recorded once"
else
	p7_fail "P7-MODE-008 a failing e2e is attempted twice and recorded once (rc=$retry_rc attempts=$attempts rows=$rows)"
fi

no_logs=1
if find "$retry_fix/repo" -name '*.log' -print | grep -q .; then
	no_logs=0
fi
if grep -Fq -- '-- ui/e2e failed twice (exit 1); last log lines: --' "$retry_out" &&
	grep -Fq 'p7-fail tool=npm' "$retry_out" && [ "$no_logs" -eq 1 ]; then
	p7_ok "P7-MODE-009 the retry failure tail is echoed and the log stays outside the checkout"
else
	p7_fail "P7-MODE-009 the retry failure tail is echoed and the log stays outside the checkout"
fi

# --- P7-MODE-010..014: cache isolation, log paths, bytecode -------------
fast_work="$(p7_probe "$fast_out" tmpdir)"
phpstan_tmp="$(sed -n 's/^p7-phpstan-tmpdir=//p' "$fast_out" | head -n 1)"
if [ -n "$phpstan_tmp" ] && [ -n "$fast_work" ] &&
	case "$phpstan_tmp" in "$fast_work"/*) true ;; *) false ;; esac; then
	p7_ok "P7-MODE-010 PHPStan tmpDir is written outside the repo"
else
	p7_fail "P7-MODE-010 PHPStan tmpDir is written outside the repo (tmp=$phpstan_tmp work=$fast_work)"
fi

phpunit_dir="$(awk -F'\t' '$1 == "composer" && $2 ~ /--cache-directory/ {
	n = split($2, part, " ")
	for (i = 1; i <= n; i++) if (part[i] == "--cache-directory") { print part[i + 1]; exit }
}' "$fast_fix/calls.log")"
if [ -n "$phpunit_dir" ] &&
	case "$phpunit_dir" in "$fast_work"/*) true ;; *) false ;; esac; then
	p7_ok "P7-MODE-011 the PHPUnit cache directory is outside the repo"
else
	p7_fail "P7-MODE-011 the PHPUnit cache directory is outside the repo (dir=$phpunit_dir)"
fi

probe_tmp="$(p7_probe "$fast_out" tmpdir)"
probe_gotmp="$(p7_probe "$fast_out" gotmpdir)"
if [ -n "$probe_tmp" ] && [ "$probe_tmp" = "$probe_gotmp" ] &&
	case "$probe_tmp" in "$fast_fix/repo"*) false ;; *) true ;; esac; then
	p7_ok "P7-MODE-012 TMPDIR and GOTMPDIR point at the work dir, not the repo"
else
	p7_fail "P7-MODE-012 TMPDIR and GOTMPDIR point at the work dir, not the repo (tmp=$probe_tmp gotmp=$probe_gotmp)"
fi

if [ "$(p7_probe "$fast_out" logs)" = "yes" ]; then
	p7_ok "P7-MODE-013 suite logs are created under the work dir"
else
	p7_fail "P7-MODE-013 suite logs are created under the work dir"
fi

probes="$(grep -c '^p7-probe ' "$fast_out" || true)"
bytecode_bad="$(grep -o 'pybc=[^ ]*' "$fast_out" | grep -vc '^pybc=1$' || true)"
if [ "$probes" -gt 0 ] && [ "$bytecode_bad" = "0" ]; then
	p7_ok "P7-MODE-014 PYTHONDONTWRITEBYTECODE is exported to every suite"
else
	p7_fail "P7-MODE-014 PYTHONDONTWRITEBYTECODE is exported to every suite (probes=$probes bad=$bytecode_bad)"
fi

# --- P7-MODE-015..017: the checkout is untouched and the work dir is gone
snap_fix="$CI_WORK/m-snap"
snap_out="$CI_WORK/m-snap.out"
p7_build_fixture "$snap_fix" || true
p7_paths "$snap_fix/repo" >"$CI_WORK/m-before.paths"
p7_hashes "$snap_fix/repo" >"$CI_WORK/m-before.hashes"
p7_gate "$snap_out" "$snap_fix" --fast
snap_rc=$P7_RC
p7_paths "$snap_fix/repo" >"$CI_WORK/m-after.paths"
p7_hashes "$snap_fix/repo" >"$CI_WORK/m-after.hashes"

created="$(diff "$CI_WORK/m-before.paths" "$CI_WORK/m-after.paths" | wc -l | tr -d ' ')"
if [ "$created" = "0" ]; then
	p7_ok "P7-MODE-015 the gate creates no files in the checkout"
else
	p7_fail "P7-MODE-015 the gate creates no files in the checkout ($created diff lines)"
fi

modified="$(diff "$CI_WORK/m-before.hashes" "$CI_WORK/m-after.hashes" | wc -l | tr -d ' ')"
artifacts="$(find "$snap_fix/repo" \( -name '*.log' -o -name 'ui-dist' -o -name 'ui-e2e' \
	-o -name 'phpstan-cache' -o -name 'phpunit-cache' -o -name '*.pyc' \) -print | wc -l | tr -d ' ')"
if [ "$snap_rc" -eq 0 ] && [ "$modified" = "0" ] && [ "$artifacts" = "0" ]; then
	p7_ok "P7-MODE-016 the gate modifies no file and leaves no artifact in the checkout"
else
	p7_fail "P7-MODE-016 the gate modifies no file and leaves no artifact in the checkout (modified=$modified artifacts=$artifacts rc=$snap_rc)"
fi

snap_work="$(p7_probe "$snap_out" tmpdir)"
if [ -n "$snap_work" ] && [ ! -d "$snap_work" ]; then
	p7_ok "P7-MODE-017 the work directory is removed on exit"
else
	p7_fail "P7-MODE-017 the work directory is removed on exit ($snap_work)"
fi

# --- P7-MODE-018..019: shellcheck is optional --------------------------
if p7_calls_has "$fast_fix" "$(printf 'shellcheck\t')" &&
	grep -Eq '^PASS +shellcheck' "$fast_out"; then
	p7_ok "P7-MODE-018 shellcheck present: the suite runs and passes"
else
	p7_fail "P7-MODE-018 shellcheck present: the suite runs and passes"
fi

noshell_fix="$CI_WORK/m-noshell"
p7_build_fixture "$noshell_fix" shellcheck || true
p7_gate "$CI_WORK/m-noshell.out" "$noshell_fix" --fast
noshell_rc=$P7_RC
if [ "$noshell_rc" -eq 0 ] &&
	grep -Fq '== shellcheck: SKIP: shellcheck is not installed (CI runs it)' \
		"$CI_WORK/m-noshell.out" &&
	grep -Eq '^SKIP +shellcheck' "$CI_WORK/m-noshell.out"; then
	p7_ok "P7-MODE-019 shellcheck absent: the suite SKIPs and the run still passes"
else
	p7_fail "P7-MODE-019 shellcheck absent: the suite SKIPs and the run still passes (rc=$noshell_rc)"
fi

# --- P7-MODE-020: install-permission SKIP depends on readability --------
perm_fix="$CI_WORK/m-perms"
p7_build_fixture "$perm_fix" || true
mkdir -p "$perm_fix/locked"
chmod 000 "$perm_fix/locked"
P7_DATA_DIR="$perm_fix/locked" p7_gate "$CI_WORK/m-perms-locked.out" "$perm_fix" --fast
locked_rc=$P7_RC
P7_DATA_DIR="$perm_fix/data" p7_gate "$CI_WORK/m-perms-open.out" "$perm_fix" --fast
open_rc=$P7_RC
chmod 0755 "$perm_fix/locked"
if [ "$locked_rc" -eq 0 ] && [ "$open_rc" -eq 0 ] &&
	grep -Fq '== install/perms: SKIP: unprivileged cannot read' \
		"$CI_WORK/m-perms-locked.out" &&
	grep -Eq '^SKIP +install/perms' "$CI_WORK/m-perms-locked.out" &&
	grep -Fq '== install/perms: install permission matrix (read-only) ==' \
		"$CI_WORK/m-perms-open.out" &&
	grep -Eq '^PASS +install/perms' "$CI_WORK/m-perms-open.out" &&
	p7_calls_has "$perm_fix" 'check-install-perms.sh'; then
	p7_ok "P7-MODE-020 install/perms SKIPs when the data dir is unreadable and runs otherwise"
else
	p7_fail "P7-MODE-020 install/perms SKIPs when the data dir is unreadable and runs otherwise (locked=$locked_rc open=$open_rc)"
fi

# --- P7-MODE-021: a flaky suite passes on the retry -------------------
# The retry runner must reset the exit status per attempt; a suite that fails
# once and passes on attempt two is recorded PASS, not FAIL.
flaky_fix="$CI_WORK/m-flaky"
flaky_out="$CI_WORK/m-flaky.out"
p7_build_fixture "$flaky_fix" || true
P7_FLAKY="npm:run e2e" p7_gate "$flaky_out" "$flaky_fix"
flaky_rc=$P7_RC
flaky_attempts="$(grep -Fc "$(printf 'npm\trun e2e')" "$flaky_fix/calls.log" || true)"
if [ "$flaky_rc" -eq 0 ] && [ "$flaky_attempts" = "2" ] &&
	grep -Eq '^PASS +ui/e2e' "$flaky_out" &&
	! grep -Eq '^FAIL +ui/e2e' "$flaky_out" &&
	grep -Fq '== ui/e2e: UI mock browser E2E (attempt 1)' "$flaky_out" &&
	grep -Fq '== ui/e2e: UI mock browser E2E (attempt 2)' "$flaky_out"; then
	p7_ok "P7-MODE-021 a suite that fails once and passes on retry is recorded PASS"
else
	p7_fail "P7-MODE-021 a suite that fails once and passes on retry is recorded PASS (rc=$flaky_rc attempts=$flaky_attempts)"
fi

if [ "$P7_N" -ne 41 ]; then
	printf '# phase 7 MODE emitted %s cases, expected 21\n' "$((P7_N - ${P7_BASE:-0}))" >&2
	exit 1
fi
exit 0
