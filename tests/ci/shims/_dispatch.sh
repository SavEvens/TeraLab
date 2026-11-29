#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Common implementation for the fake host commands in tests/ci/shims/.
#
# Contract (v1.6 stability program, section 5.3):
#   - every invocation and its arguments are appended to $TERALAB_TEST_CALLS;
#   - $TERALAB_TEST_EXIT_<CMD>, $TERALAB_TEST_STDOUT_<CMD>, and
#     $TERALAB_TEST_STDERR_<CMD> configure the result (global defaults:
#     $TERALAB_TEST_EXIT, $TERALAB_TEST_STDOUT, $TERALAB_TEST_STDERR);
#   - $TERALAB_TEST_EXPECT holds an ordered list of expected invocations, one
#     "command arg arg" glob per line, consumed from the top;
#   - $TERALAB_TEST_FORBIDDEN names commands that must never be called;
#   - failures are recorded in $TERALAB_TEST_FAILURES with distinct exit
#     codes (97 forbidden, 98 unexpected order).
#
# An "@file:PATH" stdout/stderr value emits the contents of PATH. A shim never
# touches the host: it only records, prints, and exits.
set -u

cmd="$1"
shift

record() {
	local line="$1"
	if [ -n "${TERALAB_TEST_CALLS:-}" ]; then
		printf '%s\n' "$line" >>"$TERALAB_TEST_CALLS"
	fi
}

fail_case() {
	local reason="$1"
	if [ -n "${TERALAB_TEST_FAILURES:-}" ]; then
		printf '%s\n' "$reason" >>"$TERALAB_TEST_FAILURES"
	fi
}

observed="$cmd"
for arg in "$@"; do
	observed="$observed $arg"
done
record "$(printf '%s' "$observed" | tr ' ' '\t')"

if [ -n "${TERALAB_TEST_FORBIDDEN:-}" ]; then
	for forbidden in $TERALAB_TEST_FORBIDDEN; do
		if [ "$forbidden" = "$cmd" ]; then
			printf 'shim: forbidden command invoked: %s\n' "$observed" >&2
			fail_case "FORBIDDEN	$observed"
			exit 97
		fi
	done
fi

if [ -n "${TERALAB_TEST_EXPECT:-}" ]; then
	if [ -s "$TERALAB_TEST_EXPECT" ]; then
		expected="$(head -n 1 -- "$TERALAB_TEST_EXPECT")"
		# The expectation is a glob so a case can match argument patterns.
		# shellcheck disable=SC2254
		case "$observed" in
			$expected) ;;
			*)
				printf 'shim: expected "%s", got "%s"\n' "$expected" "$observed" >&2
				fail_case "UNEXPECTED	$observed	expected $expected"
				exit 98
				;;
		esac
		if [ "$(wc -l <"$TERALAB_TEST_EXPECT")" -le 1 ]; then
			: >"$TERALAB_TEST_EXPECT"
		else
			tail -n +2 -- "$TERALAB_TEST_EXPECT" >"$TERALAB_TEST_EXPECT.tmp"
			mv -f -- "$TERALAB_TEST_EXPECT.tmp" "$TERALAB_TEST_EXPECT"
		fi
	elif [ "${TERALAB_TEST_EXPECT_STRICT:-0}" = "1" ]; then
		printf 'shim: unexpected extra invocation: %s\n' "$observed" >&2
		fail_case "UNEXPECTED	$observed	no expectation left"
		exit 98
	fi
fi

upper="$(printf '%s' "$cmd" | tr '[:lower:]-' '[:upper:]_')"
exit_var="TERALAB_TEST_EXIT_${upper}"
stdout_var="TERALAB_TEST_STDOUT_${upper}"
stderr_var="TERALAB_TEST_STDERR_${upper}"

exit_code="${!exit_var-}"
[ -n "$exit_code" ] || exit_code="${TERALAB_TEST_EXIT:-0}"
stdout_value="${!stdout_var-}"
[ -n "$stdout_value" ] || stdout_value="${TERALAB_TEST_STDOUT:-}"
stderr_value="${!stderr_var-}"
[ -n "$stderr_value" ] || stderr_value="${TERALAB_TEST_STDERR:-}"

emit() {
	local value="$1"
	case "$value" in
		'') ;;
		@file:*) cat -- "${value#@file:}" ;;
		*) printf '%s\n' "$value" ;;
	esac
}

emit "$stdout_value"
emit "$stderr_value" >&2
exit "$exit_code"
