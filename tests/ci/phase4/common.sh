#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Shared fixtures for the Phase 4 (`live-check` modes, suites, verify) cases.
#
# Everything runs unprivileged and offline: a temp git repository stands in for
# the checkout through GIT_DIR/GIT_WORK_TREE, the host commands are the
# recording shims from tests/ci/shims in a temp HOME, `npm` is a fake, and
# evidence lives in a temp directory outside the repository. No real service,
# Docker daemon, bridge, lab, or host file is touched.
#
# Source this file, call p4_init once, then use p4_start/p4_expect_*/p4_finish
# around each case.

# shellcheck disable=SC2034 # values are consumed by the phase scripts that source this file
P4_BIN="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/bin"

# Fixed, injected clock values. The suite runner records startedAt from the
# injected clock; verify cases choose their own reference time.
P4_NOW="2026-11-29T12:00:00+00:00"
P4_DEPLOY_AT="2026-11-29T11:00:00+00:00"
P4_START_AT="2026-11-29T12:00:00+00:00"
P4_VERIFY_NOW="2026-11-29T12:10:00+00:00"
P4_STALE_DEPLOY_AT="2026-09-30T12:00:00+00:00"
P4_STALE_START_AT="2026-10-01T12:00:00+00:00"
P4_FUTURE_DEPLOY_AT="2026-11-28T00:00:00+00:00"
P4_FUTURE_START_AT="2027-01-01T00:00:00+00:00"
P4_PASSWORD="P4-synthetic-password-not-a-secret"

p4_init() {
	P4_ROOT="$CI_REPO"
	P4_LC="$P4_ROOT/scripts/live-check.sh"
	P4_PY="$P4_ROOT/scripts/lib/live_evidence.py"
	P4_VERSION="$(tr -d '[:space:]' <"$P4_ROOT/TERALAB_VERSION")"
	P4_SHA="$(printf 'a%.0s' {1..64})"
	P4_HEALTH_OK="{\"status\":\"ok\",\"version\":\"$P4_VERSION\"}"

	ci_init
	P4_WORK="$CI_WORK"
	P4_PATH="/usr/local/bin:/usr/bin:/bin"
	P4_PYTHON="$(command -v python3)"

	P4_HOME="$P4_WORK/home"
	p4_build_home "$P4_HOME"

	P4_PW="$P4_WORK/password"
	printf '%s\n' "$P4_PASSWORD" >"$P4_PW"
	chmod 0600 "$P4_PW"
	P4_IMG="$P4_WORK/test-image.qcow2"
	P4_ISO="$P4_WORK/test-image.iso"
	printf 'synthetic-image\n' >"$P4_IMG"
	printf 'synthetic-iso\n' >"$P4_ISO"
	P4_DETAILS="$P4_WORK/details-empty.json"
	printf '{}\n' >"$P4_DETAILS"

	P4_NODE="$(command -v node 2>/dev/null || true)"
	if [ -z "$P4_NODE" ] && [ -x "$HOME/.local/node/bin/node" ]; then
		P4_NODE="$HOME/.local/node/bin/node"
	fi

	P4_CALLS="$P4_WORK/calls.log"
	P4_FAILS="$P4_WORK/shim-failures.log"
	P4_EXPECT="$P4_WORK/expect.log"
	P4_NPM_CALLS="$P4_WORK/npm-calls.log"
	: >"$P4_CALLS"
	: >"$P4_FAILS"
	: >"$P4_EXPECT"
	: >"$P4_NPM_CALLS"

	P4_ENV=()
	P4_CLOCK=""
	P4_BG_PID=""
	P4_MOCK_PID=""
	P4_MOCK_URL=""
	P4_LAST_RC=0
	P4_LAST_OUT=""
	P4_LAST_ERR=""

	p4_new_repo main test/p4-fixture
	P4_CASE_ERRORS=()

	# Keep the library cleanup and also stop the mock server or an interrupted
	# background suite.
	# shellcheck disable=SC2064
	trap 'p4_cleanup_extra; ci_cleanup' EXIT
}

p4_build_home() {
	local bin="$1/.local/node/bin"
	mkdir -p "$bin"
	cp -f -- "$CI_SHIM_SRC"/* "$bin/"
	cp -f -- "$P4_BIN/npm" "$P4_BIN/iptables" "$bin/"
	p4_install_systemctl_unit_shim "$bin/systemctl"
	cat >"$bin/python3" <<'SH'
#!/usr/bin/env bash
set -eu
if [ "${1:-}" = "$P4_FIXTURE_EVIDENCE_PY" ]; then
	exec "$P4_FIXTURE_PYTHON" "$P4_FIXTURE_CLOCK_SCRIPT" "$P4_FIXTURE_NOW" "$@"
fi
exec "$P4_FIXTURE_PYTHON" "$@"
SH
	chmod 0755 "$bin"/*
}

# systemctl-unit fails `is-active` for exactly one configured unit and
# delegates everything else to the shared recording shim.
p4_install_systemctl_unit_shim() {
	cat >"$1" <<'SH'
#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -u
unit="${P4_SYSTEMCTL_FAIL_UNIT:-}"
current=""
for arg in "$@"; do
	case "$arg" in
		is-active|--quiet) ;;
		*) current="$arg" ;;
	esac
done
if [ -n "$unit" ] && [ "$current" = "$unit" ]; then
	export TERALAB_TEST_EXIT_SYSTEMCTL=1
fi
exec bash "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_dispatch.sh" systemctl "$@"
SH
}

p4_cleanup_extra() {
	if [ -n "${P4_MOCK_PID:-}" ]; then
		kill "$P4_MOCK_PID" 2>/dev/null || true
		wait "$P4_MOCK_PID" 2>/dev/null || true
		P4_MOCK_PID=""
	fi
	if [ -n "${P4_BG_PID:-}" ]; then
		kill -KILL -- "-$P4_BG_PID" 2>/dev/null || kill -KILL "$P4_BG_PID" 2>/dev/null || true
		wait "$P4_BG_PID" 2>/dev/null || true
		P4_BG_PID=""
	fi
}

# p4_new_repo NAME BRANCH : create a throwaway repository and record its
# commit and branch. Nothing outside the temp directory is read or written.
p4_new_repo() {
	local name="$1" branch="$2" dir
	dir="$P4_WORK/repo-$name"
	git init -q -b "$branch" "$dir"
	git -C "$dir" -c user.name="P4 fixture" -c user.email="p4@example.invalid" \
		-c commit.gpgsign=false commit -q --allow-empty -m "p4 fixture"
	P4_REPO="$dir"
	P4_COMMIT="$(git -C "$dir" rev-parse HEAD)"
	P4_BRANCH="$(git -C "$dir" rev-parse --abbrev-ref HEAD)"
}

# p4_case_dir NAME : fresh evidence directory and call logs for one case.
p4_case_dir() {
	P4_EV="$P4_WORK/ev-$1"
	mkdir -p "$P4_EV"
	: >"$P4_CALLS"
	: >"$P4_FAILS"
	: >"$P4_NPM_CALLS"
	P4_ENV=()
	P4_CLOCK=""
	P4_HEALTH="$P4_HEALTH_OK"
	P4_LAST_OUT="$P4_WORK/$1.out"
	P4_LAST_ERR="$P4_WORK/$1.err"
	: >"$P4_LAST_OUT"
	: >"$P4_LAST_ERR"
}

p4_env_set() {
	P4_ENV+=("$1=$2")
}

# p4_invoke TAG REPO [live-check args...]
p4_invoke() {
	local tag="$1" repo="$2"
	shift 2
	: >"$P4_CALLS"
	: >"$P4_NPM_CALLS"
	P4_LAST_OUT="$P4_WORK/$tag.out"
	P4_LAST_ERR="$P4_WORK/$tag.err"
	P4_LAST_RC=0
	env -u TERALAB_TEST_IMAGE -u TERALAB_TEST_ISO -u TERALAB_ADMIN_PASSWORD \
		-u TERALAB_ADMIN_PASSWORD_FILE -u TERALAB_LIVE_URL \
		-u TERALAB_TEST_MODE -u TERALAB_TEST_NOW -u TERALAB_SYSTEMCTL -u TERALAB_CURL -u TERALAB_NPM \
		-u TERALAB_EVIDENCE_MAX_AGE -u TERALAB_EVIDENCE_DIR \
		-u TERALAB_TEST_EXIT_CURL -u TERALAB_TEST_EXIT_SYSTEMCTL \
		-u P4_NPM_LIVE_EXIT -u P4_NPM_APACHE_EXIT -u P4_NPM_SLEEP_LIVE \
		-u P4_NPM_SLEEP_FULL -u P4_NPM_CHILD_PIDFILE -u P4_NPM_CHILD_SECONDS \
		-u P4_NPM_SCENARIO -u P4_NPM_DETAILS -u P4_NPM_RECORD -u P4_NPM_PROBE \
		-u P4_NPM_STARTED -u P4_EVIDENCE_PROBE -u P4_EVIDENCE_MUST_NOT_EXIST \
		-u P4_SETUP_PROBE -u P4_SYSTEMCTL_FAIL_UNIT \
		GIT_DIR="$repo/.git" GIT_WORK_TREE="$repo" \
		HOME="$P4_HOME" PATH="$P4_PATH" PYTHONDONTWRITEBYTECODE=1 \
		P4_FIXTURE_EVIDENCE_PY="$P4_PY" P4_FIXTURE_PYTHON="$P4_PYTHON" \
		P4_FIXTURE_CLOCK_SCRIPT="$CI_FIXTURES/evidence_clock.py" P4_FIXTURE_NOW="${P4_CLOCK:-$P4_NOW}" \
		TERALAB_TEST_CALLS="$P4_CALLS" \
		TERALAB_TEST_FAILURES="$P4_FAILS" \
		TERALAB_TEST_EXPECT="$P4_EXPECT" \
		TERALAB_TEST_STDOUT_CURL="$P4_HEALTH" \
		TERALAB_EVIDENCE_DIR="$P4_EV" \
		P4_NPM_CALLS="$P4_NPM_CALLS" \
		"${P4_ENV[@]}" \
		bash "$P4_LC" "$@" >"$P4_LAST_OUT" 2>"$P4_LAST_ERR" || P4_LAST_RC=$?
}

# p4_spawn TAG REPO [args...] : run live-check in the background in its own
# session so a test can interrupt it. Sets P4_BG_PID.
p4_spawn() {
	local tag="$1" repo="$2"
	shift 2
	: >"$P4_CALLS"
	: >"$P4_NPM_CALLS"
	P4_LAST_OUT="$P4_WORK/$tag.out"
	P4_LAST_ERR="$P4_WORK/$tag.err"
	P4_LAST_RC=0
	# Reset the SIGINT disposition the non-interactive shell gives background
	# jobs so the interrupted run sees a normal Ctrl-C.
	setsid env --default-signal=INT \
		-u TERALAB_TEST_IMAGE -u TERALAB_TEST_ISO -u TERALAB_ADMIN_PASSWORD \
		-u TERALAB_ADMIN_PASSWORD_FILE -u TERALAB_LIVE_URL \
		-u TERALAB_TEST_MODE -u TERALAB_TEST_NOW -u TERALAB_SYSTEMCTL -u TERALAB_CURL -u TERALAB_NPM \
		-u TERALAB_EVIDENCE_MAX_AGE -u TERALAB_EVIDENCE_DIR \
		-u TERALAB_TEST_EXIT_CURL -u TERALAB_TEST_EXIT_SYSTEMCTL \
		-u P4_NPM_LIVE_EXIT -u P4_NPM_APACHE_EXIT -u P4_NPM_SLEEP_LIVE \
		-u P4_NPM_SLEEP_FULL -u P4_NPM_CHILD_PIDFILE -u P4_NPM_CHILD_SECONDS \
		-u P4_NPM_SCENARIO -u P4_NPM_DETAILS -u P4_NPM_RECORD -u P4_NPM_PROBE \
		-u P4_NPM_STARTED -u P4_EVIDENCE_PROBE -u P4_EVIDENCE_MUST_NOT_EXIST \
		-u P4_SETUP_PROBE -u P4_SYSTEMCTL_FAIL_UNIT \
		GIT_DIR="$repo/.git" GIT_WORK_TREE="$repo" \
		HOME="$P4_HOME" PATH="$P4_PATH" PYTHONDONTWRITEBYTECODE=1 \
		P4_FIXTURE_EVIDENCE_PY="$P4_PY" P4_FIXTURE_PYTHON="$P4_PYTHON" \
		P4_FIXTURE_CLOCK_SCRIPT="$CI_FIXTURES/evidence_clock.py" P4_FIXTURE_NOW="${P4_CLOCK:-$P4_NOW}" \
		TERALAB_TEST_CALLS="$P4_CALLS" \
		TERALAB_TEST_FAILURES="$P4_FAILS" \
		TERALAB_TEST_EXPECT="$P4_EXPECT" \
		TERALAB_TEST_STDOUT_CURL="$P4_HEALTH" \
		TERALAB_EVIDENCE_DIR="$P4_EV" \
		P4_NPM_CALLS="$P4_NPM_CALLS" \
		"${P4_ENV[@]}" \
		bash "$P4_LC" "$@" >"$P4_LAST_OUT" 2>"$P4_LAST_ERR" &
	P4_BG_PID=$!
}

p4_wait_for_file() {
	local path="$1" limit="${2:-100}" tick=0
	while [ ! -e "$path" ] && [ "$tick" -lt "$limit" ]; do
		sleep 0.05
		tick=$((tick + 1))
	done
	[ -e "$path" ]
}

p4_wait_bg() {
	local tick=0
	while kill -0 "$P4_BG_PID" 2>/dev/null && [ "$tick" -lt 100 ]; do
		sleep 0.05
		tick=$((tick + 1))
	done
	kill -KILL -- "-$P4_BG_PID" 2>/dev/null || true
	P4_LAST_RC=0
	wait "$P4_BG_PID" 2>/dev/null || P4_LAST_RC=$?
	P4_BG_PID=""
}

# ---------------------------------------------------------------------------
# Evidence and stamp fixtures (written by the real shared module)
# ---------------------------------------------------------------------------
p4_write_stamp() {
	local dir="$1" commit="$2" branch="$3" at="${4:-$P4_DEPLOY_AT}"
	"$P4_PYTHON" "$CI_FIXTURES/evidence_clock.py" "$at" "$P4_PY" write-stamp \
		--stamp "$dir/live-deploy.json" \
		--mirror "$dir/mirror-live-deploy.json" \
		--commit "$commit" --branch "$branch" \
		--version "$P4_VERSION" --installed-version "$P4_VERSION" \
		--artifact /tmp/p4/deploy.deb --artifact-sha256 "$P4_SHA" \
		--backup /tmp/p4/backup --code-backup /tmp/p4/code \
		--check services=1 --check health=1 --check ui=1 \
		--check setupClosed=1 --check securityHeaders=1 \
		--check installPerms=1
}

p4_write_evidence() {
	local dir="$1" commit="$2" branch="$3" started="$4" overall="${5:-pass}"
	shift 5
	local -a args=(
		--path "$dir/$commit.json"
		--commit "$commit" --branch "$branch"
		--version "$P4_VERSION" --url http://127.0.0.1
		--started-at "$started" --duration-ms 5000
		--overall "$overall"
	)
	local suite
	for suite in "$@"; do
		args+=(--suite "$suite=$P4_DETAILS")
	done
	"$P4_PYTHON" "$P4_PY" write-evidence "${args[@]}"
}

# p4_write_pair DIR COMMIT BRANCH [SUITE...]
p4_write_pair() {
	local dir="$1" commit="$2" branch="$3"
	shift 3
	[ "$#" -gt 0 ] || set -- smoke=pass
	p4_write_stamp "$dir" "$commit" "$branch" "$P4_DEPLOY_AT"
	p4_write_evidence "$dir" "$commit" "$branch" "$P4_START_AT" pass "$@"
}

# ---------------------------------------------------------------------------
# Mock live server
# ---------------------------------------------------------------------------
p4_mock_start() {
	local modes="{}"
	if [ "$#" -gt 0 ]; then
		modes="$1"
	fi
	[ -n "$P4_NODE" ] || return 1
	P4_MOCK_LOG="$P4_WORK/mock.log"
	: >"$P4_MOCK_LOG"
	TERALAB_MOCK_LIVE_MODES="$modes" "$P4_NODE" \
		"$CI_LIB_DIR/mock-live-server.mjs" >"$P4_MOCK_LOG" 2>&1 &
	P4_MOCK_PID=$!
	local tick=0
	while [ "$tick" -lt 100 ]; do
		P4_MOCK_URL="$(awk '$1=="MOCK_LIVE_URL"{print $2; exit}' "$P4_MOCK_LOG" 2>/dev/null || true)"
		if [ -n "$P4_MOCK_URL" ]; then
			return 0
		fi
		sleep 0.05
		tick=$((tick + 1))
	done
	return 1
}

p4_mock_stop() {
	[ -n "$P4_MOCK_PID" ] || return 0
	kill "$P4_MOCK_PID" 2>/dev/null || true
	wait "$P4_MOCK_PID" 2>/dev/null || true
	P4_MOCK_PID=""
	P4_MOCK_URL=""
}

# ---------------------------------------------------------------------------
# Case bookkeeping and assertions
# ---------------------------------------------------------------------------
p4_start() {
	P4_CASE_ID="$1"
	P4_CASE_TITLE="$2"
	P4_CASE_ERRORS=()
}

p4_fail_note() {
	P4_CASE_ERRORS+=("$*")
}

p4_finish() {
	if [ "${#P4_CASE_ERRORS[@]}" -eq 0 ]; then
		ok "$P4_CASE_ID - $P4_CASE_TITLE"
		return 0
	fi
	fail "$P4_CASE_ID - $P4_CASE_TITLE"
	local error
	for error in "${P4_CASE_ERRORS[@]}"; do
		printf '#   %s\n' "$error"
	done
}

p4_expect_rc() {
	local want="$1"
	if [ "$P4_LAST_RC" -ne "$want" ]; then
		p4_fail_note "exit $P4_LAST_RC, expected $want (stderr: $(tail -n 2 "$P4_LAST_ERR" 2>/dev/null | tr '\n' ' '))"
	fi
}

p4_expect_file() {
	[ -f "$1" ] || p4_fail_note "missing file: $1"
}

p4_expect_no_file() {
	[ ! -e "$1" ] || p4_fail_note "unexpected path exists: $1"
}

p4_expect_out() {
	grep -Fq -- "$1" "$P4_LAST_OUT" 2>/dev/null || p4_fail_note "stdout is missing: $1"
}

p4_expect_no_out() {
	if grep -Fq -- "$1" "$P4_LAST_OUT" 2>/dev/null; then
		p4_fail_note "stdout unexpectedly contains: $1"
	fi
}

p4_expect_err() {
	grep -Fq -- "$1" "$P4_LAST_ERR" 2>/dev/null || p4_fail_note "stderr is missing: $1"
}

p4_expect_no_err() {
	if grep -Fq -- "$1" "$P4_LAST_ERR" 2>/dev/null; then
		p4_fail_note "stderr unexpectedly contains: $1"
	fi
}

p4_expect_contains() {
	local file="$1" needle="$2"
	grep -Fq -- "$needle" "$file" 2>/dev/null || p4_fail_note "$(basename "$file") is missing: $needle"
}

p4_expect_not_contains() {
	local file="$1" needle="$2"
	if grep -Fq -- "$needle" "$file" 2>/dev/null; then
		p4_fail_note "$(basename "$file") contains: $needle"
	fi
}

p4_expect_json() {
	local file="$1" key="$2" want="$3" got
	got="$(ci_json_get "$file" "$key" 2>/dev/null)" || got="<missing>"
	[ "$got" = "$want" ] || p4_fail_note "$key is '$got', expected '$want'"
}

p4_expect_json_absent() {
	local file="$1" key="$2"
	if ci_json_has "$file" "$key" 2>/dev/null; then
		p4_fail_note "$key should be absent"
	fi
}

p4_expect_mode() {
	local file="$1" want="$2" got
	got="$(stat -c '%a' "$file" 2>/dev/null || true)"
	[ "$got" = "$want" ] || p4_fail_note "$(basename "$file") mode is '$got', expected '$want'"
}

p4_expect_no_pass_evidence() {
	local file="$1" pass=""
	if [ -e "$file" ]; then
		pass="$(ci_json_get "$file" pass 2>/dev/null || true)"
		[ "$pass" = "true" ] && p4_fail_note "pass evidence exists at $(basename "$file")"
	fi
	return 0
}

p4_expect_no_docker_call() {
	if grep -Eq '^docker(	|$)' "$P4_CALLS" 2>/dev/null; then
		p4_fail_note "a docker command was invoked"
	fi
}

# Only read-only host commands: curl requests and systemctl is-active.
p4_expect_readonly_calls() {
	if [ ! -s "$P4_CALLS" ]; then
		p4_fail_note "no host calls were recorded"
		return 0
	fi
	local unexpected
	unexpected="$(grep -Ev '^(curl|systemctl)	' "$P4_CALLS" | head -n 1 || true)"
	[ -n "$unexpected" ] && p4_fail_note "an unexpected host command was invoked: $unexpected"
	if grep -Eq '^curl	.*	-X(	|$)' "$P4_CALLS"; then
		p4_fail_note "curl made a mutating request"
	fi
	if ! awk -F'\t' '$1=="systemctl" && $2!="is-active" {exit 1} END {exit 0}' "$P4_CALLS"; then
		p4_fail_note "systemctl was called with a mutating verb"
	fi
}

p4_dir_snapshot() {
	find "$1" -type f -printf '%P %s %T@\n' 2>/dev/null | sort | sha256sum
}

p4_stray_process() {
	command -v pgrep >/dev/null 2>&1 || return 1
	pgrep -f -- "live-check.sh.*$(basename "$P4_EV")" >/dev/null 2>&1
}

# Convenience: the default suite invocation for a case.
p4_live() {
	local tag="$1"
	shift
	p4_invoke "$tag" "$P4_REPO" --evidence-dir "$P4_EV" --password-file "$P4_PW" "$@"
}

p4_evidence_path() {
	printf '%s/%s.json' "$P4_EV" "$P4_COMMIT"
}

# Compare an evidence timestamp against an expected instant. The writer records
# the injected clock in local time, so the textual offset may differ while the
# instant is identical.
p4_expect_timestamp() {
	local file="$1" key="$2" want="$3" got
	got="$(ci_json_get "$file" "$key" 2>/dev/null)" || got=""
	if [ -z "$got" ]; then
		p4_fail_note "$key is missing"
		return 0
	fi
	if ! python3 -c 'import sys
from datetime import datetime
parse = lambda value: datetime.fromisoformat(value.replace("Z", "+00:00"))
sys.exit(0 if parse(sys.argv[1]) == parse(sys.argv[2]) else 1)' "$got" "$want"; then
		p4_fail_note "$key is '$got', expected the instant $want"
	fi
}
# Run `live-check --verify` at the fixed verify clock. An optional leading
# positional argument is the candidate commit; anything else is an option.
p4_verify() {
	local tag="$1"
	shift
	local commit=""
	if [ "$#" -gt 0 ] && [ "${1#-}" = "$1" ]; then
		commit="$1"
		shift
	fi
	P4_CLOCK="$P4_VERIFY_NOW"
	if [ -n "$commit" ]; then
		p4_invoke "$tag" "$P4_REPO" --verify "$commit" --evidence-dir "$P4_EV" "$@"
	else
		p4_invoke "$tag" "$P4_REPO" --verify --evidence-dir "$P4_EV" "$@"
	fi
}
