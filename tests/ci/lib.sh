#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Shared harness for the TeraLab stability test layers.
#
# Source this file from a test script; do not execute it. It provides:
#   - TAP-ish assertions (ok/fail/skip) and a summary;
#   - unique temporary directories with an EXIT trap;
#   - fake PATH construction backed by tests/ci/shims/;
#   - call recording and ordered-expectation helpers;
#   - JSON mutation helpers (python3, standard library only);
#   - a process-group timeout helper;
#   - small assertion helpers used by the phase scripts.
#
# No root, no network, no host writes. Every path is under a temp directory.
set -Eeuo pipefail

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
	printf 'tests/ci/lib.sh is a library; source it from a test script\n' >&2
	exit 1
fi

CI_LIB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CI_REPO="$(cd "$CI_LIB_DIR/../.." && pwd)"
CI_SHIM_SRC="$CI_LIB_DIR/shims"
CI_FIXTURES="$CI_LIB_DIR/fixtures"
export CI_REPO CI_SHIM_SRC CI_FIXTURES

# Test mode is opt-in for the tools under test: the shell scripts honour the
# TERALAB_* command overrides and TERALAB_TEST_NOW only when it is set to 1.
TERALAB_TEST_MODE=1
export TERALAB_TEST_MODE

CI_TOTAL=0
CI_PASSED=0
CI_FAILED=0
CI_SKIPPED=0
CI_WORK=""
CI_TEMP_DIRS=()

ci_note() {
	printf '# %s\n' "$*"
}

tap_plan() {
	printf '1..%s\n' "$1"
}

ok() {
	CI_TOTAL=$((CI_TOTAL + 1))
	CI_PASSED=$((CI_PASSED + 1))
	printf 'ok %d - %s\n' "$CI_TOTAL" "$*"
}

fail() {
	CI_TOTAL=$((CI_TOTAL + 1))
	CI_FAILED=$((CI_FAILED + 1))
	printf 'not ok %d - %s\n' "$CI_TOTAL" "$*"
}

skip() {
	local title="$1"
	local reason="${2:-not run}"
	CI_TOTAL=$((CI_TOTAL + 1))
	CI_SKIPPED=$((CI_SKIPPED + 1))
	printf 'ok %d - %s # SKIP %s\n' "$CI_TOTAL" "$title" "$reason"
}

ci_summary() {
	printf '# total %d passed %d failed %d skipped %d\n' \
		"$CI_TOTAL" "$CI_PASSED" "$CI_FAILED" "$CI_SKIPPED"
	[ "$CI_FAILED" -eq 0 ]
}

# ---------------------------------------------------------------------------
# Temporary directories
# ---------------------------------------------------------------------------
ci_cleanup() {
	local dir
	if [ "${#CI_TEMP_DIRS[@]}" -gt 0 ]; then
		for dir in "${CI_TEMP_DIRS[@]}"; do
			[ -n "$dir" ] && rm -rf -- "$dir"
		done
	fi
	CI_TEMP_DIRS=()
}

ci_temp_base() {
	local base="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
	printf '%s' "$base"
}

# Print the worker count for parallel test runners. TERALAB_TEST_JOBS wins;
# otherwise use the available cores, capped at 8, with a portable fallback.
ci_jobs_default() {
	local jobs="${TERALAB_TEST_JOBS:-}"
	if [ -z "$jobs" ]; then
		if command -v nproc >/dev/null 2>&1; then
			jobs="$(nproc)"
		else
			jobs=4
		fi
		[ "$jobs" -gt 4 ] && jobs=4
	fi
	case "$jobs" in
		''|*[!0-9]*) jobs=1 ;;
	esac
	[ "$jobs" -ge 1 ] || jobs=1
	printf '%s' "$jobs"
}

# Create a temp directory and register it for cleanup. Sets CI_NEW_TMP; call it
# without command substitution so the registration stays in the caller shell.
ci_new_tmp() {
	local dir
	dir="$(mktemp -d "$(ci_temp_base)/teralab-test.XXXXXX")"
	CI_TEMP_DIRS+=("$dir")
	CI_NEW_TMP="$dir"
}

ci_init() {
	if [ -z "$CI_WORK" ]; then
		ci_new_tmp
		CI_WORK="$CI_NEW_TMP"
	fi
	trap ci_cleanup EXIT
	trap 'exit 130' INT
	trap 'exit 143' TERM
	TERALAB_TEST_CALLS="$CI_WORK/calls.log"
	TERALAB_TEST_FAILURES="$CI_WORK/failures.log"
	TERALAB_TEST_EXPECT="$CI_WORK/expect.log"
	: >"$TERALAB_TEST_CALLS"
	: >"$TERALAB_TEST_FAILURES"
	: >"$TERALAB_TEST_EXPECT"
	export TERALAB_TEST_CALLS TERALAB_TEST_FAILURES TERALAB_TEST_EXPECT
}

# ---------------------------------------------------------------------------
# Fake PATH and call recording
# ---------------------------------------------------------------------------
ci_install_shims() {
	local target="${1:-}"
	local src
	if [ -z "$target" ]; then
		target="$CI_WORK/bin"
	fi
	mkdir -p "$target"
	for src in "$CI_SHIM_SRC"/*; do
		[ -f "$src" ] || continue
		cp -f -- "$src" "$target/${src##*/}"
		chmod 0755 "$target/${src##*/}"
	done
	printf '%s' "$target"
}

ci_use_shims() {
	local dir
	dir="$(ci_install_shims "${1:-}")"
	PATH="$dir:$PATH"
	export PATH
}

ci_calls() {
	cat -- "$TERALAB_TEST_CALLS"
}

ci_call_count() {
	if [ ! -f "$TERALAB_TEST_CALLS" ]; then
		printf '0'
		return 0
	fi
	wc -l <"$TERALAB_TEST_CALLS" | tr -d ' '
}

ci_calls_reset() {
	: >"$TERALAB_TEST_CALLS"
	: >"$TERALAB_TEST_FAILURES"
}

ci_has_call() {
	grep -Eq -- "^$1(	|\$)" "$TERALAB_TEST_CALLS"
}

ci_no_call() {
	! ci_has_call "$1"
}

ci_expect_calls() {
	printf '%s\n' "$@" >"$TERALAB_TEST_EXPECT"
}

ci_shim_failures() {
	cat -- "$TERALAB_TEST_FAILURES"
}

# ---------------------------------------------------------------------------
# JSON helpers
# ---------------------------------------------------------------------------
ci_json_set() {
	local file="$1" dotted="$2" raw="$3"
	python3 - "$file" "$dotted" "$raw" <<'PY'
import json
import sys

path, dotted, raw = sys.argv[1:4]
try:
    value = json.loads(raw)
except json.JSONDecodeError:
    value = raw
with open(path, encoding="utf-8") as handle:
    document = json.load(handle)
node = document
parts = dotted.split(".")
for part in parts[:-1]:
    child = node.get(part)
    if not isinstance(child, dict):
        child = {}
    node[part] = child
    node = child
node[parts[-1]] = value
with open(path, "w", encoding="utf-8") as handle:
    json.dump(document, handle, indent=2, sort_keys=True)
    handle.write("\n")
PY
}

ci_json_del() {
	local file="$1" dotted="$2"
	python3 - "$file" "$dotted" <<'PY'
import json
import sys

path, dotted = sys.argv[1:3]
with open(path, encoding="utf-8") as handle:
    document = json.load(handle)
node = document
parts = dotted.split(".")
for part in parts[:-1]:
    node = node.get(part, {})
node.pop(parts[-1], None)
with open(path, "w", encoding="utf-8") as handle:
    json.dump(document, handle, indent=2, sort_keys=True)
    handle.write("\n")
PY
}

ci_json_get() {
	local file="$1" dotted="$2"
	python3 - "$file" "$dotted" <<'PY'
import json
import sys

path, dotted = sys.argv[1:3]
with open(path, encoding="utf-8") as handle:
    node = json.load(handle)
for part in dotted.split("."):
    if isinstance(node, list):
        node = node[int(part)]
    elif isinstance(node, dict):
        node = node[part]
    else:
        raise SystemExit(1)
if isinstance(node, bool):
    print("true" if node else "false")
elif node is None:
    print("null")
else:
    print(node)
PY
}

ci_json_has() {
	local file="$1" dotted="$2"
	python3 - "$file" "$dotted" <<'PY'
import json
import sys

path, dotted = sys.argv[1:3]
with open(path, encoding="utf-8") as handle:
    node = json.load(handle)
for part in dotted.split("."):
    if not isinstance(node, dict) or part not in node:
        raise SystemExit(1)
    node = node[part]
PY
}

# ---------------------------------------------------------------------------
# Timeout and process groups
# ---------------------------------------------------------------------------
# Run a command in its own session and kill the whole process group when the
# timeout expires. Returns 124 on timeout (the timeout(1) convention).
ci_run_with_timeout() {
	local seconds="$1"
	shift
	local pid rc=0 ticks=0 limit=$((seconds * 10))
	if command -v setsid >/dev/null 2>&1; then
		setsid "$@" &
	else
		"$@" &
	fi
	pid=$!
	while kill -0 "$pid" 2>/dev/null; do
		if [ "$ticks" -ge "$limit" ]; then
			kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
			sleep 1
			kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
			wait "$pid" 2>/dev/null || true
			return 124
		fi
		sleep 0.1
		ticks=$((ticks + 1))
	done
	wait "$pid" || rc=$?
	return "$rc"
}

# ---------------------------------------------------------------------------
# Assertions
# ---------------------------------------------------------------------------
assert_eq() {
	local expected="$1" actual="$2" label="${3:-values differ}"
	if [ "$expected" = "$actual" ]; then
		return 0
	fi
	printf '# %s: expected %s, got %s\n' "$label" "$expected" "$actual" >&2
	return 1
}

assert_ne() {
	local unexpected="$1" actual="$2" label="${3:-values should differ}"
	if [ "$unexpected" != "$actual" ]; then
		return 0
	fi
	printf '# %s: did not expect %s\n' "$label" "$actual" >&2
	return 1
}

assert_ok() {
	local rc=0
	"$@" >/dev/null 2>&1 || rc=$?
	assert_eq 0 "$rc" "expected success: $*"
}

assert_fail() {
	local rc=0
	"$@" >/dev/null 2>&1 || rc=$?
	assert_ne 0 "$rc" "expected failure: $*"
}

assert_status() {
	local expected="$1"
	shift
	local rc=0
	"$@" >/dev/null 2>&1 || rc=$?
	assert_eq "$expected" "$rc" "exit status of: $*"
}

assert_file() {
	[ -f "$1" ] || {
		printf '# missing file: %s\n' "$1" >&2
		return 1
	}
}

assert_no_file() {
	[ ! -e "$1" ] || {
		printf '# unexpected path exists: %s\n' "$1" >&2
		return 1
	}
}

assert_contains() {
	local file="$1" needle="$2"
	grep -Fq -- "$needle" "$file" || {
		printf '# %s does not contain: %s\n' "$file" "$needle" >&2
		return 1
	}
}

assert_not_contains() {
	local file="$1" needle="$2"
	if grep -Fq -- "$needle" "$file"; then
		printf '# %s contains forbidden text: %s\n' "$file" "$needle" >&2
		return 1
	fi
}

assert_json() {
	local file="$1" dotted="$2" expected="$3"
	local actual
	actual="$(ci_json_get "$file" "$dotted")" || {
		printf '# %s has no %s\n' "$file" "$dotted" >&2
		return 1
	}
	assert_eq "$expected" "$actual" "$dotted in $file"
}
