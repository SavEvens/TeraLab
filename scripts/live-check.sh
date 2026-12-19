#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Run the live TeraLab regression suite and act as the pre-merge gate.
#
# A smoke run executes ui/e2e/live.mjs against the installed host. A full run
# adds ui/e2e/apache.mjs. Both write evidence to $EVIDENCE_DIR/<commit>.json.
# `--verify` runs no tests: it fails closed unless the deploy stamp at
# $EVIDENCE_DIR/live-deploy.json and the evidence describe the current commit,
# branch, and version, the evidence is fresh, the required suites passed, and
# the host is healthy. It is read-only and needs no root.
#
# The stamp and evidence are user-owned and self-attested: verify proves that a
# deploy and a suite run were recorded for a commit, not that the record cannot
# be forged. The merge gate is a process gate for the local developer, not a
# security boundary. `--stamp FILE` is a testing/diagnostic override of the
# stamp path and is never valid for a merge gate.
#
# `--validate-only` is an internal, unprivileged test mode used by the workflow
# tool tests. It validates explicit evidence/stamp files but is not a gate.
#
# Secrets are passed to the Node suite through the environment and are never
# printed or written to the evidence file.
#
# The stamp/evidence schema, timestamp, redaction, and atomic-write logic lives
# in scripts/lib/live_evidence.py so the shell and the Python tests share one
# implementation. When TERALAB_TEST_MODE=1 the tool commands and the clock can
# be overridden for the test suite; production runs always use the real ones.
if [ "${BASH_SOURCE[0]}" = "$0" ]; then
	set -Eeuo pipefail
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
EVIDENCE_PY="$ROOT/scripts/lib/live_evidence.py"

MODE="smoke"
VERIFY_COMMIT=""
EVIDENCE_DIR="${TERALAB_EVIDENCE_DIR:-/home/savanna/teralab-work/live-validation}"
OUT=""
URL="${TERALAB_LIVE_URL:-http://127.0.0.1}"
LIVE_MCP="${TERALAB_LIVE_MCP:-0}"
PASSWORD_FILE="${TERALAB_ADMIN_PASSWORD_FILE:-}"
ADMIN_USER="${TERALAB_ADMIN_USER:-admin}"
TIMEOUT=""
REQUIRE_FULL=0
ALLOW_SHORT=0
ALLOW_INSECURE_PASSWORD=0
VALIDATE_EVIDENCE=""
STAMP_OVERRIDE=""
SUITE_PID=""
EVIDENCE_WRITTEN=0

# Test-only command overrides, honoured only when TERALAB_TEST_MODE=1. The
# production defaults are the unchanged real commands.
if [ "${TERALAB_TEST_MODE:-0}" = "1" ]; then
	SYSTEMCTL="${TERALAB_SYSTEMCTL:-systemctl}"
	CURL="${TERALAB_CURL:-curl}"
	NPM="${TERALAB_NPM:-npm}"
else
	SYSTEMCTL=systemctl
	CURL=curl
	NPM=npm
fi

# Run each suite in its own session so an interrupt can kill the whole child
# group without touching the caller's terminal or the test harness.
SETSID=()
if command -v setsid >/dev/null 2>&1; then
	SETSID=(setsid)
fi

usage() {
	cat <<EOF
Usage: scripts/live-check.sh [--smoke|--full] [options]
       scripts/live-check.sh --verify [commit] [options]

Run the live regression suite, or verify existing evidence for the merge gate.

Modes:
  --smoke            Live smoke suite (default).
  --full             Smoke plus the browser-free Apache suite.
  --verify [commit]  Run no tests; validate the stamp and evidence for the
                     commit (default: HEAD).

Options:
  --url URL              Base URL for health and suites (default: $URL)
  --password-file FILE   File containing the admin password
                         (default: \$TERALAB_ADMIN_PASSWORD_FILE)
  --evidence-dir DIR     Evidence directory
                         (default: $EVIDENCE_DIR)
  --out FILE             Override the evidence JSON path
  --timeout SECONDS      Per-suite timeout (default: 600 smoke, 1800 full)
  --require-full         Require (or run) the full suite
  --allow-short          Internal test flag: accept durationMs < 1000
  --stamp FILE           --validate-only fixture stamp override;
                         never valid for a merge gate
                         (default: <evidence-dir>/live-deploy.json)
  -h, --help             Show this help

Internal test options (never a merge gate):
  --validate-only        Validate explicit --evidence/--stamp files and exit.
  --evidence FILE        Evidence file for --validate-only.
  --allow-insecure-password-file
                         Accept a group/world-readable password file; only
                         valid with TERALAB_TEST_MODE=1.

Environment:
  TERALAB_ADMIN_PASSWORD       Admin password, when no file is used
  TERALAB_LIVE_MCP=1           Add the optional remote MCP scenario (enabled host);
                                requires a passing mcp check in evidence
  TERALAB_TEST_IMAGE           qcow2 fixture for --full
  TERALAB_TEST_ISO             ISO fixture for --full
  TERALAB_EVIDENCE_MAX_AGE     Maximum evidence age for --verify (default 7d)

The smoke run requires a clean tracked tree, active teralab-agent/apache2/
php8.4-fpm services, a password source, and a health version equal to
TERALAB_VERSION. --verify needs no password and no root. It reads the deploy
stamp at <evidence-dir>/live-deploy.json; the stamp and evidence are
user-owned and self-attested (a process gate, not a security boundary).
EOF
}

die() {
	printf 'live-check: %s\n' "$*" >&2
	exit 1
}

need_value() {
	if [ "$#" -lt 2 ] || [ -z "$2" ]; then
		printf 'live-check: %s requires a value\n\n' "$1" >&2
		usage >&2
		exit 2
	fi
}

# SIGINT/SIGTERM: kill the active suite's process group and remove a partial
# or stale evidence file, so an interrupted run can never be mistaken for a
# pass. The final evidence is written atomically; only a complete run keeps it.
cleanup_on_signal() {
	local sig="$1" code="$2"
	trap - INT TERM
	if [ -n "${SUITE_PID:-}" ]; then
		kill -TERM -- "-$SUITE_PID" 2>/dev/null || kill -TERM "$SUITE_PID" 2>/dev/null || true
	fi
	if [ "${MODE:-}" != "verify" ] && [ "${MODE:-}" != "validate-only" ] &&
		[ "${EVIDENCE_WRITTEN:-0}" -ne 1 ]; then
		if [ -n "${OUT:-}" ]; then
			rm -f -- "$OUT"
		fi
		if [ -n "${EVIDENCE_DIR:-}" ] && [ -d "$EVIDENCE_DIR" ]; then
			find "$EVIDENCE_DIR" -maxdepth 1 -type f -name '.live-check-*' -delete 2>/dev/null || true
		fi
	fi
	printf 'live-check: interrupted by SIG%s; no evidence written\n' "$sig" >&2
	exit "$code"
}

evidence_py() {
	[ -f "$EVIDENCE_PY" ] || die "shared evidence module is missing: $EVIDENCE_PY"
	printf '%s' "$EVIDENCE_PY"
}

parse_args() {
	while [ "$#" -gt 0 ]; do
		case "$1" in
			--smoke)
				MODE="smoke"
				shift
				;;
			--full)
				MODE="full"
				shift
				;;
			--verify)
				MODE="verify"
				if [ "$#" -ge 2 ] && [ "${2#-}" = "$2" ]; then
					VERIFY_COMMIT="$2"
					shift 2
				else
					shift
				fi
				;;
			--url)
				need_value "$@"
				URL="$2"
				shift 2
				;;
			--password-file)
				need_value "$@"
				PASSWORD_FILE="$2"
				shift 2
				;;
			--evidence-dir)
				need_value "$@"
				EVIDENCE_DIR="$2"
				shift 2
				;;
			--out)
				need_value "$@"
				OUT="$2"
				shift 2
				;;
			--timeout)
				need_value "$@"
				TIMEOUT="$2"
				shift 2
				;;
			--require-full)
				REQUIRE_FULL=1
				shift
				;;
			--allow-short)
				ALLOW_SHORT=1
				shift
				;;
			--allow-insecure-password-file)
				ALLOW_INSECURE_PASSWORD=1
				shift
				;;
			--validate-only)
				MODE="validate-only"
				shift
				;;
			--evidence)
				need_value "$@"
				VALIDATE_EVIDENCE="$2"
				shift 2
				;;
			--stamp)
				need_value "$@"
				STAMP_OVERRIDE="$2"
				shift 2
				;;
			-h|--help)
				usage
				exit 0
				;;
			*)
				printf 'live-check: unknown option: %s\n\n' "$1" >&2
				usage >&2
				exit 2
				;;
		esac
	done
}

validate_cli() {
	if [ "$MODE" != "validate-only" ] && [ -n "$VALIDATE_EVIDENCE" ]; then
		die "--evidence is only valid with --validate-only"
	fi
	if [ "$MODE" = "smoke" ] || [ "$MODE" = "full" ]; then
		[ -z "$STAMP_OVERRIDE" ] || die "--stamp is a validate-only testing override"
	fi
	if [ "$MODE" = "verify" ] && [ -n "$STAMP_OVERRIDE" ]; then
		die "--stamp is not valid for the merge gate; use --validate-only for fixtures"
	fi
	if [ "$MODE" = "verify" ] && [ "$ALLOW_SHORT" -eq 1 ]; then
		die "--allow-short is not valid for the merge gate"
	fi
	if [ "$MODE" = "validate-only" ] && { [ -z "$VALIDATE_EVIDENCE" ] || [ -z "$STAMP_OVERRIDE" ]; }; then
		die "--validate-only requires --evidence and --stamp"
	fi
	if [ "$ALLOW_SHORT" -eq 1 ] && { [ "$MODE" = "smoke" ] || [ "$MODE" = "full" ]; }; then
		die "--allow-short is a validate-only test flag"
	fi
	if [ "$ALLOW_INSECURE_PASSWORD" -eq 1 ] && [ "${TERALAB_TEST_MODE:-0}" != "1" ]; then
		die "--allow-insecure-password-file is a test-only flag"
	fi
	case "$LIVE_MCP" in
		0|1) ;;
		*) die "TERALAB_LIVE_MCP must be 0 or 1: $LIVE_MCP" ;;
	esac

	case "$URL" in
		http://*|https://*) ;;
		*) die "URL must start with http:// or https://: $URL" ;;
	esac
	URL="${URL%/}"

	case "$EVIDENCE_DIR" in
		/*) ;;
		*) die "--evidence-dir must be absolute: $EVIDENCE_DIR" ;;
	esac
	case "$EVIDENCE_DIR" in
		"$ROOT"|"$ROOT"/*) die "--evidence-dir must be outside the repository" ;;
	esac
	if [ -n "$OUT" ]; then
		case "$OUT" in
			/*) ;;
			*) die "--out must be absolute: $OUT" ;;
		esac
		case "$OUT" in
			"$ROOT"|"$ROOT"/*) die "--out must be outside the repository" ;;
		esac
	fi
	if [ -n "$TIMEOUT" ]; then
		case "$TIMEOUT" in
			''|*[!0-9]*) die "--timeout must be a positive integer: $TIMEOUT" ;;
		esac
	fi
}

git_ro() {
	git -c "safe.directory=$ROOT" -C "$ROOT" "$@"
}

load_repo_state() {
	CURRENT_COMMIT="$(git_ro rev-parse HEAD)"
	CURRENT_BRANCH="$(git_ro rev-parse --abbrev-ref HEAD)"
	local version_file="$ROOT/TERALAB_VERSION"
	[ -f "$version_file" ] || die "TERALAB_VERSION is missing from $ROOT"
	VERSION="$(tr -d '[:space:]' <"$version_file")"
	[ -n "$VERSION" ] || die "TERALAB_VERSION is empty"
}

compute_max_age() {
	local raw="${TERALAB_EVIDENCE_MAX_AGE:-7d}"
	local number unit
	case "$raw" in
		*d) number="${raw%d}" unit=86400 ;;
		*h) number="${raw%h}" unit=3600 ;;
		*m) number="${raw%m}" unit=60 ;;
		*s) number="${raw%s}" unit=1 ;;
		*) number="$raw" unit=1 ;;
	esac
	case "$number" in
		''|*[!0-9]*) die "invalid TERALAB_EVIDENCE_MAX_AGE: $raw" ;;
	esac
	MAX_AGE=$(( number * unit ))
	[ "$MAX_AGE" -gt 0 ] || die "TERALAB_EVIDENCE_MAX_AGE must be positive"
}

# validate_static is shared by the real --verify gate and the internal
# --validate-only test mode. It never contacts the host.
validate_static() {
	local evidence_path="$1" stamp_path="$2" commit="$3" branch="$4"
	local version="$5" max_age="$6" require_full="$7" allow_short="$8"
	local py
	py="$(evidence_py)"
	local args=(
		validate
		--evidence "$evidence_path"
		--stamp "$stamp_path"
		--commit "$commit"
		--branch "$branch"
		--version "$version"
		--max-age "$max_age"
	)
	[ "$require_full" = "1" ] && args+=(--require-full)
	[ "$allow_short" = "1" ] && args+=(--allow-short)
	python3 "$py" "${args[@]}"
}

# mcp_evidence_recorded accepts either a live runner details file (top-level
# checks) or a live-check evidence document (suites.smoke.checks) and requires
# a passing check named "mcp".
mcp_evidence_recorded() {
	local path="$1"
	python3 - "$path" <<'PY'
import json
import sys

try:
    with open(sys.argv[1], encoding="utf-8") as handle:
        document = json.load(handle)
except (OSError, ValueError):
    raise SystemExit(1)
checks = document.get("checks") if isinstance(document, dict) else None
if not isinstance(checks, list):
    suites = document.get("suites") if isinstance(document, dict) else None
    smoke = suites.get("smoke") if isinstance(suites, dict) else None
    checks = smoke.get("checks") if isinstance(smoke, dict) else None
if not isinstance(checks, list):
    raise SystemExit(1)
for check in checks:
    if isinstance(check, dict) and check.get("name") == "mcp" and check.get("pass") is True:
        raise SystemExit(0)
raise SystemExit(1)
PY
}

run_validate_only() {
	if [ ! -f "$VALIDATE_EVIDENCE" ] || [ ! -r "$VALIDATE_EVIDENCE" ]; then
		die "validate-only evidence is not readable: $VALIDATE_EVIDENCE"
	fi
	if [ ! -f "$STAMP_OVERRIDE" ] || [ ! -r "$STAMP_OVERRIDE" ]; then
		die "validate-only stamp is not readable: $STAMP_OVERRIDE"
	fi
	if ! validate_static "$VALIDATE_EVIDENCE" "$STAMP_OVERRIDE" \
		"$CURRENT_COMMIT" "$CURRENT_BRANCH" "$VERSION" "$MAX_AGE" \
		"$REQUIRE_FULL" "$ALLOW_SHORT"; then
		die "validate-only rejected the evidence/stamp pair"
	fi
	if [ "$LIVE_MCP" = "1" ] && ! mcp_evidence_recorded "$VALIDATE_EVIDENCE"; then
		die "validate-only: TERALAB_LIVE_MCP=1 requires a passing mcp check in evidence"
	fi
	printf 'live-check: validate-only OK (not a merge gate)\n'
	exit 0
}

health_fields() {
	local json="$1"
	printf '%s' "$json" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("status",""), d.get("version",""))'
}

run_verify() {
	[ -n "$CURRENT_BRANCH" ] || die "cannot determine the current branch"
	[ "$CURRENT_BRANCH" != "HEAD" ] || die "detached HEAD; check out the candidate branch"

	TARGET_COMMIT="${VERIFY_COMMIT:-$CURRENT_COMMIT}"
	case "$TARGET_COMMIT" in
		*[!0-9a-f]*) die "not a commit id: $TARGET_COMMIT" ;;
	esac
	[ "${#TARGET_COMMIT}" -eq 40 ] || die "expected a full 40-character commit id: $TARGET_COMMIT"
	[ "$TARGET_COMMIT" = "$CURRENT_COMMIT" ] \
		|| die "candidate $TARGET_COMMIT is not the checked-out HEAD $CURRENT_COMMIT"

	[ -d "$EVIDENCE_DIR" ] || die "evidence directory does not exist: $EVIDENCE_DIR"
	EVIDENCE="${OUT:-$EVIDENCE_DIR/$TARGET_COMMIT.json}"
	[ -f "$EVIDENCE" ] || die "evidence not found for $TARGET_COMMIT: $EVIDENCE"
	[ -r "$EVIDENCE" ] || die "evidence is not readable: $EVIDENCE"

	STAMP="$EVIDENCE_DIR/live-deploy.json"
	if [ -L "$STAMP" ] || [ ! -f "$STAMP" ] || [ ! -r "$STAMP" ]; then
		die "deploy stamp not found at $STAMP; run: sudo scripts/deploy-local.sh"
	fi

	printf 'live-check: verifying %s\n' "$TARGET_COMMIT"
	printf '  evidence: %s\n' "$EVIDENCE"
	printf '  stamp:    %s (evidence dir, self-attested)\n' "$STAMP"

	REQUIRE_FULL_FLAG=0
	[ "$REQUIRE_FULL" -eq 1 ] && REQUIRE_FULL_FLAG=1

	if ! validate_static "$EVIDENCE" "$STAMP" "$TARGET_COMMIT" "$CURRENT_BRANCH" \
		"$VERSION" "$MAX_AGE" "$REQUIRE_FULL_FLAG" "$ALLOW_SHORT"; then
		die "evidence/stamp validation failed for $TARGET_COMMIT"
	fi
	if [ "$LIVE_MCP" = "1" ] && ! mcp_evidence_recorded "$EVIDENCE"; then
		die "evidence has no passing mcp check while TERALAB_LIVE_MCP=1"
	fi

	HEALTH_JSON="$("$CURL" -fsS --max-time 15 "$URL/api/v2/health" 2>/dev/null)" \
		|| die "health endpoint is not reachable at $URL/api/v2/health"
	read -r HEALTH_STATUS HEALTH_VERSION <<<"$(health_fields "$HEALTH_JSON")"
	[ "$HEALTH_STATUS" = "ok" ] || die "health status is '$HEALTH_STATUS', expected ok"
	[ "$HEALTH_VERSION" = "$VERSION" ] \
		|| die "running version '$HEALTH_VERSION' does not match TERALAB_VERSION '$VERSION'"

	for unit in teralab-agent apache2 php8.4-fpm; do
		if ! "$SYSTEMCTL" is-active --quiet "$unit"; then
			die "required service is not active: $unit"
		fi
	done

	printf 'live-check: PASS: %s is deployed and validated\n' "$TARGET_COMMIT"
	exit 0
}

# run_suite runs one Node suite and sets SUITE_RESULT to pass or fail.
run_suite() {
	local name="$1" log="$2" details="$3" out="$4"
	shift 4
	local rc=0
	printf '\n== live suite: %s ==\n' "$name"
	(
		cd "$ROOT/ui" || exit 1
		exec "${SETSID[@]}" env \
			TERALAB_LIVE_URL="$URL" \
			TERALAB_APACHE_URL="$URL" \
			TERALAB_ADMIN_USER="$ADMIN_USER" \
			TERALAB_ADMIN_PASSWORD="$PASSWORD" \
			TERALAB_EXPECT_VERSION="$VERSION" \
			TERALAB_E2E_OUT="$out" \
			TERALAB_EVIDENCE="$details" \
			TERALAB_LIVE_MCP="$LIVE_MCP" \
			"${TIMEOUT_CMD[@]}" "$@"
	) > >(tee "$log") 2>&1 &
	SUITE_PID=$!
	wait "$SUITE_PID" || rc=$?
	SUITE_PID=""
	if [ "$rc" -eq 0 ]; then
		printf 'live suite %s: PASS\n' "$name"
		SUITE_RESULT="pass"
	else
		printf 'live suite %s: FAIL (exit %d)\n' "$name" "$rc"
		SUITE_RESULT="fail"
	fi
}

run_suites() {
	if [ "$MODE" = "smoke" ] && [ "$REQUIRE_FULL" -eq 1 ]; then
		MODE="full"
	fi
	[ -n "$TIMEOUT" ] || {
		if [ "$MODE" = "full" ]; then TIMEOUT=1800; else TIMEOUT=600; fi
	}

	DIRTY="$(git_ro status --porcelain --untracked-files=no)"
	[ -z "$DIRTY" ] || die "tracked tree is dirty; commit or stash before a live run"

	[ "$CURRENT_BRANCH" != "HEAD" ] || die "detached HEAD; check out the candidate branch"

	for unit in teralab-agent apache2 php8.4-fpm; do
		"$SYSTEMCTL" is-active --quiet "$unit" || die "required service is not active: $unit"
	done

	if [ -n "$PASSWORD_FILE" ]; then
		if [ ! -f "$PASSWORD_FILE" ] || [ ! -r "$PASSWORD_FILE" ]; then
			die "password file is not readable: $PASSWORD_FILE"
		fi
		if [ "$ALLOW_INSECURE_PASSWORD" -ne 1 ]; then
			local file_mode
			file_mode="$(stat -c '%a' -- "$PASSWORD_FILE" 2>/dev/null)" \
				|| die "cannot determine the password file mode: $PASSWORD_FILE"
			case "$file_mode" in
				''|*[!0-7]*) die "cannot determine the password file mode: $PASSWORD_FILE" ;;
			esac
			if (( 8#$file_mode & 044 )); then
				die "password file is group or world readable: $PASSWORD_FILE (use chmod 600)"
			fi
		fi
		PASSWORD="$(head -n 1 "$PASSWORD_FILE" | tr -d '\r')"
	else
		PASSWORD="${TERALAB_ADMIN_PASSWORD:-}"
		[ -n "$PASSWORD" ] || die "no password source; use --password-file or TERALAB_ADMIN_PASSWORD"
	fi
	[ -n "$PASSWORD" ] || die "the password source is empty"

	HEALTH_JSON="$("$CURL" -fsS --max-time 15 "$URL/api/v2/health" 2>/dev/null)" \
		|| die "health endpoint is not reachable at $URL/api/v2/health"
	read -r HEALTH_STATUS HEALTH_VERSION <<<"$(health_fields "$HEALTH_JSON")"
	[ "$HEALTH_STATUS" = "ok" ] || die "health status is '$HEALTH_STATUS', expected ok"
	[ "$HEALTH_VERSION" = "$VERSION" ] \
		|| die "running version '$HEALTH_VERSION' does not match TERALAB_VERSION '$VERSION'"

	[ -d "$ROOT/ui/node_modules" ] || die "ui/node_modules is missing; run: cd ui && npm ci"
	command -v "$NPM" >/dev/null 2>&1 \
		|| die "npm is not available: $NPM (expected ~/.local/node/bin/npm)"

	mkdir -p "$EVIDENCE_DIR"
	[ -w "$EVIDENCE_DIR" ] || die "evidence directory is not writable: $EVIDENCE_DIR"
	OUT="${OUT:-$EVIDENCE_DIR/$CURRENT_COMMIT.json}"
	TIMEOUT_CMD=()
	if command -v timeout >/dev/null 2>&1; then
		TIMEOUT_CMD=(timeout --signal=TERM --kill-after=30 "$TIMEOUT")
	fi

	ARTIFACT_DIR="$EVIDENCE_DIR/artifacts-$CURRENT_COMMIT"
	mkdir -p "$ARTIFACT_DIR"

	local py
	py="$(evidence_py)"
	STARTED_AT="$(python3 "$py" now)"
	START_NS="$(date +%s%N)"
	SMOKE_STATUS="notrun"
	FULL_STATUS="notrun"
	SMOKE_DETAILS="$EVIDENCE_DIR/$CURRENT_COMMIT-smoke-details.json"
	FULL_DETAILS="$EVIDENCE_DIR/$CURRENT_COMMIT-full-details.json"
	SMOKE_LOG="$EVIDENCE_DIR/$CURRENT_COMMIT-smoke.log"
	FULL_LOG="$EVIDENCE_DIR/$CURRENT_COMMIT-full.log"
	SMOKE_OUT="$ARTIFACT_DIR/smoke"
	FULL_OUT="$ARTIFACT_DIR/full"
	mkdir -p "$SMOKE_OUT" "$FULL_OUT"

	SUITE_RESULT=""
	if [ "$MODE" = "full" ]; then
		[ -n "${TERALAB_TEST_IMAGE:-}" ] || die "--full requires TERALAB_TEST_IMAGE"
		[ -n "${TERALAB_TEST_ISO:-}" ] || die "--full requires TERALAB_TEST_ISO"
		if [ ! -f "$TERALAB_TEST_IMAGE" ] || [ ! -r "$TERALAB_TEST_IMAGE" ]; then
			die "TERALAB_TEST_IMAGE is not a readable file: $TERALAB_TEST_IMAGE"
		fi
		if [ ! -f "$TERALAB_TEST_ISO" ] || [ ! -r "$TERALAB_TEST_ISO" ]; then
			die "TERALAB_TEST_ISO is not a readable file: $TERALAB_TEST_ISO"
		fi
	fi

	run_suite smoke "$SMOKE_LOG" "$SMOKE_DETAILS" "$SMOKE_OUT" "$NPM" run e2e:live
	SMOKE_STATUS="$SUITE_RESULT"
	if [ "$LIVE_MCP" = "1" ] && [ "$SMOKE_STATUS" = "pass" ] &&
		! mcp_evidence_recorded "$SMOKE_DETAILS"; then
		printf 'live-check: TERALAB_LIVE_MCP=1 requires a passing mcp check in smoke details\n' >&2
		SMOKE_STATUS="fail"
	fi

	if [ "$MODE" = "full" ]; then
		run_suite full "$FULL_LOG" "$FULL_DETAILS" "$FULL_OUT" \
			env TERALAB_TEST_IMAGE="$TERALAB_TEST_IMAGE" TERALAB_TEST_ISO="$TERALAB_TEST_ISO" "$NPM" run e2e:apache
		FULL_STATUS="$SUITE_RESULT"
	fi

	END_NS="$(date +%s%N)"
	DURATION_MS=$(( (END_NS - START_NS) / 1000000 ))
	OVERALL="fail"
	if [ "$SMOKE_STATUS" = "pass" ] && { [ "$FULL_STATUS" = "notrun" ] || [ "$FULL_STATUS" = "pass" ]; }; then
		OVERALL="pass"
	fi

	local suites=()
	[ "$SMOKE_STATUS" != "notrun" ] && suites+=(--suite "smoke=$SMOKE_STATUS=$SMOKE_DETAILS")
	[ "$FULL_STATUS" != "notrun" ] && suites+=(--suite "full=$FULL_STATUS=$FULL_DETAILS")

	if ! python3 "$py" write-evidence \
		--path "$OUT" \
		--commit "$CURRENT_COMMIT" \
		--branch "$CURRENT_BRANCH" \
		--version "$VERSION" \
		--url "$URL" \
		--started-at "$STARTED_AT" \
		--duration-ms "$DURATION_MS" \
		--overall "$OVERALL" \
		"${suites[@]}"; then
		die "could not write evidence: $OUT"
	fi
	EVIDENCE_WRITTEN=1

	printf '\nEvidence: %s\n' "$OUT"
	if [ "$OVERALL" != "pass" ]; then
		printf 'live-check: FAILED (smoke=%s full=%s)\n' "$SMOKE_STATUS" "$FULL_STATUS" >&2
		exit 1
	fi
	printf 'live-check: PASS (smoke=%s full=%s)\n' "$SMOKE_STATUS" "$FULL_STATUS"
}

main() {
	PATH="$HOME/.local/go/bin:$HOME/.local/node/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"
	export PATH

	trap 'cleanup_on_signal INT 130' INT
	trap 'cleanup_on_signal TERM 143' TERM

	parse_args "$@"
	validate_cli
	load_repo_state
	compute_max_age

	case "$MODE" in
		validate-only) run_validate_only ;;
		verify) run_verify ;;
		*) run_suites ;;
	esac
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
	main "$@"
fi
