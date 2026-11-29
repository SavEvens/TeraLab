# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck shell=bash
# Copyright (C) 2026 TeraLab contributors
#
# Shared helpers for the Phase 3 fake host commands.
#
# The Phase 3 shims extend the tests/ci/shims contract: they record every
# invocation, keep a semantic order log, can pause so a test can deliver a
# signal at a named stage, and can prove that the deploy stamp did not exist
# while a post-install check was running. They never touch the host: every
# path they read or write belongs to the scenario's temp world.
set -u

p3_call() {
	printf '%s\t%s\n' "$1" "${2:-}" >>"${TERALAB_TEST_CALLS:-/dev/null}"
}

p3_order() {
	printf '%s\t%s\n' "$1" "${2:-}" >>"${TERALAB_TEST_ORDER:-/dev/null}"
}

# Fail closed if a pass stamp exists while a post-install check runs. The
# deploy helper must write the stamp last, after every check passed.
p3_stamp_sentinel() {
	if [ -n "${TERALAB_TEST_STAMP:-}" ] && [ -e "$TERALAB_TEST_STAMP" ]; then
		printf 'PREMATURE\tstamp present during %s\n' "$1" >>"${TERALAB_TEST_ORDER:-/dev/null}"
	fi
}

# Pause at a named stage so the test can deliver SIGINT/SIGTERM or a timeout.
p3_pause() {
	if [ -n "${TERALAB_TEST_PAUSE:-}" ] && [ "$TERALAB_TEST_PAUSE" = "$1" ]; then
		: >"${TERALAB_TEST_PAUSE_READY:-/dev/null}"
		sleep 30
	fi
}

p3_emit() {
	local value="$1"
	case "$value" in
		@file:*) cat -- "${value#@file:}" ;;
		*) printf '%s' "$value" ;;
	esac
}
