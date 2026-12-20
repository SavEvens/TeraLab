#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Regression tests for test-all suite/attempt timing, the optional PHPUnit
# JUnit timing summary, and failure propagation. Uses the phase 7 fake
# toolchain so no real dependency or repository suite runs.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/lib.sh"
# shellcheck disable=SC1091
source "$HERE/phase7/lib7.sh"

ci_init

REAL_PYTHON="$(command -v python3)"
[ -n "$REAL_PYTHON" ] || {
	printf 'python3 is required for the JUnit parser test\n' >&2
	exit 1
}

install_junit_composer() {
	local fix="$1"
	cat >"$fix/tools/composer" <<'SH'
#!/usr/bin/env bash
set -u
if [ -n "${TERALAB_P7_CALLS:-}" ]; then
	printf 'composer\t%s\n' "$*" >>"$TERALAB_P7_CALLS"
fi
report=""
previous=""
for arg in "$@"; do
	if [ "$previous" = "--log-junit" ]; then
		report="$arg"
	fi
	previous="$arg"
done

if [ "${1:-}" = "test" ] && [ -n "$report" ]; then
	mkdir -p "$(dirname "$report")" || exit 1
	cat >"$report" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="api" tests="2" time="1.500">
    <testcase name="testSlow" class="TeraLab\Api\Tests\ExampleTest" time="1.250"/>
    <testcase name="testFast" class="TeraLab\Api\Tests\ExampleTest" time="0.250">
      <failure>SECRET-FAILURE-MARKER</failure>
      <system-out>SECRET-XML-MARKER</system-out>
    </testcase>
  </testsuite>
</testsuites>
XML
fi

case "${TERALAB_P7_FAIL:-}" in
	*composer:test*)
		if [ "${1:-}" = "test" ]; then
			printf 'composer test failure marker\n' >&2
			exit 1
		fi
		;;
esac
exit 0
SH
	chmod 0755 "$fix/tools/composer"

	# Keep the fixture's fake python3 for unrelated suites, but let the
	# test-all JUnit diagnostic use the real stdlib parser.
	cat >"$fix/tools/python3" <<SH
#!/usr/bin/env bash
set -u
case "\${1:-} \${2:-}" in
	"- "*/phpunit-junit.xml)
		if [ -f "\${2:-}" ]; then
			exec "$REAL_PYTHON" "\$@"
		fi
		;;
esac
exit 0
SH
	chmod 0755 "$fix/tools/python3"
}

# 1. Fast fixture: suite table has elapsed times, skipped rows use '-', and
#    the summary/total formats stay intact.
fix="$CI_WORK/timing-fast"
out="$CI_WORK/timing-fast.out"
p7_build_fixture "$fix" || true
p7_gate "$out" "$fix" --fast
if [ "$P7_RC" -eq 0 ] &&
	grep -Eq '^PASS +api/test +[0-9]+\.[0-9]{3}s +API PHPUnit$' "$out" &&
	grep -Eq '^SKIP +ui/build +- +--fast$' "$out" &&
	grep -Eq '^-- api/test elapsed: [0-9]+\.[0-9]{3}s --$' "$out" &&
	grep -Eq '^Summary: [0-9]+ passed, 0 failed, [0-9]+ skipped \([0-9]+ total\)$' "$out" &&
	grep -Eq '^Total elapsed: [0-9]+\.[0-9]{3}s$' "$out"; then
	ok "timing: suite elapsed rows, skipped rows, summary and total"
else
	printf '# timing output:\n' >&2
	sed 's/^/#   /' "$out" >&2 || true
	fail "timing: suite elapsed rows, skipped rows, summary and total (rc=$P7_RC)"
fi

# 2. Full fixture with a flaky E2E: each attempt reports its own elapsed time
#    and the suite total covers both attempts.
fix="$CI_WORK/timing-full"
out="$CI_WORK/timing-full.out"
p7_build_fixture "$fix" || true
P7_FLAKY="npm:run e2e" p7_gate "$out" "$fix"
if [ "$P7_RC" -eq 0 ] &&
	grep -Eq '^-- ui/e2e attempt 1 elapsed: [0-9]+\.[0-9]{3}s \(exit 1\) --$' "$out" &&
	grep -Eq '^-- ui/e2e attempt 2 elapsed: [0-9]+\.[0-9]{3}s \(exit 0\) --$' "$out" &&
	grep -Eq '^-- ui/e2e elapsed: [0-9]+\.[0-9]{3}s --$' "$out" &&
	grep -Eq '^PASS +ui/e2e +[0-9]+\.[0-9]{3}s +UI mock browser E2E$' "$out" &&
	grep -Eq '^Summary: [0-9]+ passed, 0 failed, 0 skipped \([0-9]+ total\)$' "$out"; then
	ok "timing: per-attempt E2E retry elapsed times"
else
	printf '# retry timing output:\n' >&2
	sed 's/^/#   /' "$out" >&2 || true
	fail "timing: per-attempt E2E retry elapsed times (rc=$P7_RC)"
fi

# 3. Successful PHPUnit JUnit report: a sanitized timing summary is printed
#    and raw XML/failure/system-out content is never echoed.
fix="$CI_WORK/junit-ok"
out="$CI_WORK/junit-ok.out"
p7_build_fixture "$fix" || true
install_junit_composer "$fix"
p7_gate "$out" "$fix" --fast
if [ "$P7_RC" -eq 0 ] &&
	grep -Fq -- '-- api/test PHPUnit timing: 2 tests, 1.500s test time' "$out" &&
	grep -Fq -- '--   TeraLab\Api\Tests\ExampleTest: 1.500s (2 tests)' "$out" &&
	grep -Fq -- '--   TeraLab\Api\Tests\ExampleTest::testSlow: 1.250s' "$out" &&
	! grep -Fq -- 'SECRET-XML-MARKER' "$out" &&
	! grep -Fq -- 'SECRET-FAILURE-MARKER' "$out" &&
	! grep -Fq -- '<?xml' "$out" &&
	! grep -Fq -- '<testsuite' "$out" &&
	grep -Eq 'composer[[:space:]]test .*--log-junit /.*/phpunit-junit\.xml' "$fix/calls.log"; then
	ok "junit: sanitized timing summary and raw report stays hidden"
else
	printf '# junit output:\n' >&2
	sed 's/^/#   /' "$out" >&2 || true
	printf '# calls:\n' >&2
	sed 's/^/#   /' "$fix/calls.log" >&2 || true
	fail "junit: sanitized timing summary and raw report stays hidden (rc=$P7_RC)"
fi

# 4. A failing PHPUnit still prints the timing diagnostic and keeps the
#    suite FAIL/exit status; later suites and the failure tail are not hidden.
fix="$CI_WORK/junit-fail"
out="$CI_WORK/junit-fail.out"
p7_build_fixture "$fix" || true
install_junit_composer "$fix"
P7_FAIL="composer:test" p7_gate "$out" "$fix" --fast
if [ "$P7_RC" -eq 1 ] &&
	grep -Eq '^FAIL +api/test +[0-9]+\.[0-9]{3}s +API PHPUnit$' "$out" &&
	grep -Fq -- '-- api/test failed (exit 1); last log lines: --' "$out" &&
	grep -Fq -- 'composer test failure marker' "$out" &&
	grep -Fq -- '-- api/test PHPUnit timing: 2 tests, 1.500s test time' "$out" &&
	! grep -Fq -- 'SECRET-XML-MARKER' "$out" &&
	! grep -Fq -- 'SECRET-FAILURE-MARKER' "$out" &&
	grep -Eq '^PASS +ui/test ' "$out" &&
	grep -Eq '^Summary: [0-9]+ passed, 1 failed, [0-9]+ skipped \([0-9]+ total\)$' "$out" &&
	grep -Fq 'test-all: FAILED' "$out"; then
	ok "junit: failed API suite keeps failure status and still prints timing summary"
else
	printf '# junit failure output:\n' >&2
	sed 's/^/#   /' "$out" >&2 || true
	fail "junit: failed API suite keeps failure status and still prints timing summary (rc=$P7_RC)"
fi

# 5. An unparseable JUnit report only warns; it must not turn a passing suite
#    into a failure or hide the suite result.
fix="$CI_WORK/junit-bad"
out="$CI_WORK/junit-bad.out"
p7_build_fixture "$fix" || true
install_junit_composer "$fix"
cat >"$fix/tools/composer" <<'SH'
#!/usr/bin/env bash
set -u
report=""
previous=""
for arg in "$@"; do
	if [ "$previous" = "--log-junit" ]; then
		report="$arg"
	fi
	previous="$arg"
done
if [ "${1:-}" = "test" ] && [ -n "$report" ]; then
	printf '<testsuite><broken' >"$report"
fi
exit 0
SH
chmod 0755 "$fix/tools/composer"
p7_gate "$out" "$fix" --fast
if [ "$P7_RC" -eq 0 ] &&
	grep -Fq -- '-- api/test timing summary unavailable (could not parse JUnit report) --' "$out" &&
	grep -Eq '^PASS +api/test ' "$out" &&
	grep -Fq 'test-all: PASS' "$out"; then
	ok "junit: unparseable report warns without changing the suite result"
else
	printf '# bad junit output:\n' >&2
	sed 's/^/#   /' "$out" >&2 || true
	fail "junit: unparseable report warns without changing the suite result (rc=$P7_RC)"
fi

# 6. The stability phase runner reports per-phase and total elapsed time while
#    keeping its minimum-case and TAP semantics.
phase_root="$CI_WORK/phase-timing"
mkdir -p "$phase_root/phase0"
cp "$CI_REPO/tests/ci/run-all.sh" "$phase_root/run-all.sh"
cat >"$phase_root/phase0/run.sh" <<'SH'
#!/usr/bin/env bash
printf 'ok 1 - synthetic phase case\n'
exit 0
SH
printf '1\n' >"$phase_root/phase0/minimum"
out="$CI_WORK/phase-timing.out"
phase_rc=0
bash "$phase_root/run-all.sh" --phase 0 >"$out" 2>&1 || phase_rc=$?
if [ "$phase_rc" -eq 0 ] &&
	grep -Eq '^# phase 0: 1 cases, 0 failed, 0 skipped \(minimum 1 executed\)$' "$out" &&
	grep -Eq '^# phase 0 elapsed: [0-9]+\.[0-9]{3}s$' "$out" &&
	grep -Eq '^# total elapsed: [0-9]+\.[0-9]{3}s$' "$out" &&
	grep -Fq 'run-all: PASS' "$out"; then
	ok "timing: stability phase runner reports per-phase and total elapsed"
else
	printf '# phase timing output:\n' >&2
	sed 's/^/#   /' "$out" >&2 || true
	fail "timing: stability phase runner reports per-phase and total elapsed (rc=$phase_rc)"
fi

# 7. test-all --jobs runs independent suites concurrently and --jobs 1
#    serializes them. A sleeping fake composer records overlapping spans.
events_overlap() {
	"$REAL_PYTHON" - "$1" <<'PY'
import sys

events = {}
with open(sys.argv[1], encoding="utf-8") as handle:
    for line in handle:
        parts = line.split()
        if len(parts) != 3:
            continue
        kind, pid, stamp = parts
        events.setdefault(pid, {})[kind] = int(stamp)

spans = [
    (item["start"], item["end"])
    for item in events.values()
    if "start" in item and "end" in item
]
overlap = any(
    start < other_end and other_start < end
    for index, (start, end) in enumerate(spans)
    for other_start, other_end in spans[index + 1 :]
)
print("yes" if overlap else "no")
PY
}

fix="$CI_WORK/jobs-test-all"
parallel_out="$CI_WORK/jobs-test-all-parallel.out"
serial_out="$CI_WORK/jobs-test-all-serial.out"
events="$fix/composer-events.log"
p7_build_fixture "$fix" || true
cat >"$fix/tools/composer" <<SH
#!/usr/bin/env bash
set -u
printf 'start %s %s\n' "\$\$" "\$(date +%s%N)" >>"$events"
sleep 0.25
printf 'end %s %s\n' "\$\$" "\$(date +%s%N)" >>"$events"
exit 0
SH
chmod 0755 "$fix/tools/composer"
: >"$events"
p7_gate "$parallel_out" "$fix" --fast --jobs 2
parallel_rc=$P7_RC
parallel_overlap="$(events_overlap "$events")"
: >"$events"
p7_gate "$serial_out" "$fix" --fast --jobs 1
serial_rc=$P7_RC
serial_overlap="$(events_overlap "$events")"
if [ "$parallel_rc" -eq 0 ] && [ "$parallel_overlap" = "yes" ] &&
	[ "$serial_rc" -eq 0 ] && [ "$serial_overlap" = "no" ] &&
	grep -Fq 'test-all: PASS' "$parallel_out" &&
	grep -Fq 'test-all: PASS' "$serial_out"; then
	ok "parallelism: test-all --jobs runs suites concurrently and 1 serializes"
else
	printf '# parallel output:\n' >&2
	sed 's/^/#   /' "$parallel_out" >&2 || true
	fail "parallelism: test-all --jobs runs suites concurrently and 1 serializes (parallel_rc=$parallel_rc overlap=$parallel_overlap serial_rc=$serial_rc serial_overlap=$serial_overlap)"
fi

# 8. run-all --jobs runs independent phases concurrently and --jobs 1
#    serializes them while preserving per-phase output order.
phase_root="$CI_WORK/phase-parallel"
mkdir -p "$phase_root/phase0" "$phase_root/phase1"
cp "$CI_REPO/tests/ci/run-all.sh" "$phase_root/run-all.sh"
for phase in 0 1; do
	cat >"$phase_root/phase$phase/run.sh" <<'SH'
#!/usr/bin/env bash
printf 'start %s %s\n' "$$" "$(date +%s%N)" >>"${TERALAB_PHASE_TEST_LOG:?}"
sleep 0.3
printf 'end %s %s\n' "$$" "$(date +%s%N)" >>"${TERALAB_PHASE_TEST_LOG:?}"
printf 'ok 1 - synthetic phase case\n'
exit 0
SH
	printf '1\n' >"$phase_root/phase$phase/minimum"
done
phase_log="$CI_WORK/phase-parallel-events.log"
parallel_out="$CI_WORK/phase-parallel.out"
serial_out="$CI_WORK/phase-parallel-serial.out"
: >"$phase_log"
parallel_rc=0
TERALAB_PHASE_TEST_LOG="$phase_log" bash "$phase_root/run-all.sh" \
	--phase 0,1 --jobs 2 >"$parallel_out" 2>&1 || parallel_rc=$?
parallel_overlap="$(events_overlap "$phase_log")"
: >"$phase_log"
serial_rc=0
TERALAB_PHASE_TEST_LOG="$phase_log" bash "$phase_root/run-all.sh" \
	--phase 0,1 --jobs 1 >"$serial_out" 2>&1 || serial_rc=$?
serial_overlap="$(events_overlap "$phase_log")"
if [ "$parallel_rc" -eq 0 ] && [ "$parallel_overlap" = "yes" ] &&
	[ "$serial_rc" -eq 0 ] && [ "$serial_overlap" = "no" ] &&
	grep -Eq '^# phase 0: 1 cases' "$parallel_out" &&
	grep -Eq '^# phase 1: 1 cases' "$parallel_out" &&
	grep -Fq 'run-all: PASS' "$parallel_out"; then
	ok "parallelism: run-all --jobs runs phases concurrently and 1 serializes"
else
	printf '# phase parallel output:\n' >&2
	sed 's/^/#   /' "$parallel_out" >&2 || true
	fail "parallelism: run-all --jobs runs phases concurrently and 1 serializes (parallel_rc=$parallel_rc overlap=$parallel_overlap serial_rc=$serial_rc serial_overlap=$serial_overlap)"
fi

# 9. Both runners reject a non-positive/non-numeric --jobs with exit 2.
testall_bad_rc=0
bash "$CI_REPO/scripts/test-all.sh" --jobs 0 >/dev/null 2>&1 || testall_bad_rc=$?
phase_bad_rc=0
bash "$CI_REPO/tests/ci/run-all.sh" --jobs nope >/dev/null 2>&1 || phase_bad_rc=$?
if [ "$testall_bad_rc" -eq 2 ] && [ "$phase_bad_rc" -eq 2 ]; then
	ok "parallelism: invalid --jobs values are refused with exit 2"
else
	fail "parallelism: invalid --jobs values are refused with exit 2 (testall=$testall_bad_rc phase=$phase_bad_rc)"
fi

ci_summary
