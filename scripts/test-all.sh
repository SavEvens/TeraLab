#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Run the local unit, static, and mock gate for TeraLab.
#
# The script never needs root and never changes the host. It only reads the
# checkout and runs the project toolchains. Caches and build output are
# redirected to a temporary directory outside the repository, and the
# temporary directory is removed on exit.
#
# CI remains an independent check. This script mirrors the CI commands so a
# merge candidate can be gated before it is pushed.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

now_ms() {
	if [ -n "${EPOCHREALTIME:-}" ]; then
		local value="${EPOCHREALTIME/,/.}"
		printf '%d\n' "$(( ${value%.*} * 1000 + 10#${value#*.} / 1000 ))"
	else
		printf '%s000\n' "$(date +%s)"
	fi
}

format_elapsed() {
	local elapsed_ms="${1:-0}"
	if [ "$elapsed_ms" -lt 0 ] 2>/dev/null; then
		elapsed_ms=0
	fi
	printf '%d.%03ds' "$((elapsed_ms / 1000))" "$((elapsed_ms % 1000))"
}

SCRIPT_START_MS="$(now_ms)"

# Project toolchains are installed under the owner's home on the build host.
PATH="$HOME/.local/go/bin:$HOME/.local/node/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"
export PATH

# Keep Python bytecode out of the checkout (the licence gate scans tests/).
export PYTHONDONTWRITEBYTECODE=1

MODE=full
ACTION=run
JOBS=""

usage() {
	cat <<EOF
Usage: scripts/test-all.sh [--fast] [--jobs N] [--list] [--help]

Run the TeraLab local unit/static/mock gate without root or host changes.

Options:
  --fast      Skip the UI production build and the mock browser E2E.
  --jobs N    Run up to N independent suites concurrently (default: min(cpus, 8)).
  --list      Print the gate commands without running them.
  -h, --help  Show this help.

The full gate runs the policy gates, PHP lint, the API validate/lint/PHPStan/
PHPUnit/audit suites, the agent and capture-helper Go format/vet/test/build
suites (including race tests and cross-platform helper builds), the UI unit/
build/mock-E2E suites, shellcheck, the workflow-tool tests, the Phase 0 stability
harness (tests/ci/run-all.sh --phase 0), the shared evidence-module unit
tests, and the read-only install-permission checker when the data directory is
readable.

Independent suites run in a bounded parallel pool; --jobs or TERALAB_TEST_JOBS
sets the pool size. Suite output is buffered per suite but keeps the suite
order and per-suite elapsed times.

Missing prerequisites (api/vendor, ui/node_modules, Go, Node) are reported
with the install command; the script never installs dependencies silently.
EOF
}

while [ "$#" -gt 0 ]; do
	case "$1" in
		--fast)
			MODE=fast
			shift
			;;
		--jobs)
			if [ "$#" -lt 2 ] || [ -z "$2" ]; then
				printf 'test-all: --jobs requires a positive integer\n' >&2
				usage >&2
				exit 2
			fi
			JOBS="$2"
			shift 2
			;;
		--list)
			ACTION=list
			shift
			;;
		-h|--help)
			usage
			exit 0
			;;
		*)
			printf 'test-all: unknown option: %s\n\n' "$1" >&2
			usage >&2
			exit 2
			;;
	esac
done

if [ -n "$JOBS" ]; then
	case "$JOBS" in
		''|*[!0-9]*)
			printf 'test-all: --jobs requires a positive integer\n' >&2
			usage >&2
			exit 2
			;;
	esac
	[ "$JOBS" -ge 1 ] || {
		printf 'test-all: --jobs requires a positive integer\n' >&2
		usage >&2
		exit 2
	}
fi

list_suites() {
	cat <<'EOF'
policy/artifact          ./scripts/check-artifact-policy.sh --tracked
policy/licence           ./scripts/check-licence-headers.sh
policy/secrets           ./scripts/check-secrets.sh
php/lint                 ./scripts/php-lint.sh
api/validate             (cd api) composer validate --no-check-publish
api/lint                 (cd api) composer lint
api/stan                 (cd api) composer stan / phpstan (cache in a temp dir)
api/test                 (cd api) composer test (cache in a temp dir)
api/audit                (cd api) composer audit --locked --no-interaction
go/fmt                   (cd agent) gofmt -l .
go/vet                   (cd agent) go vet ./...
go/test                  (cd agent) go test ./...
go/capture-race          (cd agent) go test -race ./internal/capture/...
go/build                 (cd agent) go build ./...
helper/fmt               (cd helper) gofmt -l .
helper/vet               (cd helper) go vet ./...
helper/test              (cd helper) go test ./...
helper/race              (cd helper) go test -race ./...
helper/build             linux/windows/macOS builds into a temp dir
ui/test                  (cd ui) npm test
ui/build                 (cd ui) npm run build (output in a temp dir)
ui/e2e                   (cd ui) npm run e2e (artifacts in a temp dir)
shellcheck               bash scripts/shellcheck-parallel.sh <project scripts>
tests/workflow-tools     bash tests/ci/workflow-tools.sh
tests/legacy-ui          node --test tests/legacy-ui/escape-html.test.mjs tests/legacy-ui/xss-sites.test.mjs
tests/artifact-policy    bash tests/ci/artifact-policy-test.sh
tests/evidence-module    python3 -m unittest tests/ci/live_evidence_test.py
tests/vendored-libs      node --test tests/ci/vendored-libs.test.mjs
tests/phase-0            bash tests/ci/run-all.sh --phase 0
install/perms            ./scripts/check-install-perms.sh (skipped when unprivileged)
EOF
	if [ "$MODE" = fast ]; then
		printf '\n--fast skips ui/build and ui/e2e.\n'
	fi
}

if [ "$ACTION" = list ]; then
	list_suites
	exit 0
fi

FAIL=0
SUITE_IDS=()
SUITE_STATUS=()
SUITE_DETAILS=()
SUITE_MS=()

record() {
	local status="$1" id="$2" detail="$3" elapsed="${4:-}"
	SUITE_IDS+=("$id")
	SUITE_STATUS+=("$status")
	SUITE_DETAILS+=("$detail")
	SUITE_MS+=("$elapsed")
}

WORK_PARENT="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
WORK="$(mktemp -d "$WORK_PARENT/t.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$WORK/logs" "$WORK/phpunit-cache" "$WORK/phpstan-cache"
# Keep TMPDIR short: Go tests bind Unix domain sockets under it, and sockaddr
# paths are limited to about 108 bytes. A deep temporary path breaks them.
export TMPDIR="$WORK"
export GOTMPDIR="$WORK"

missing=()
need_cmd() {
	local cmd="$1" hint="$2"
	if ! command -v "$cmd" >/dev/null 2>&1; then
		missing+=("$cmd ($hint)")
	fi
}
need_file() {
	local path="$1" hint="$2"
	if [ ! -e "$ROOT/$path" ]; then
		missing+=("$path ($hint)")
	fi
}

need_cmd php "install PHP 8.4"
need_cmd composer "install Composer"
need_file api/vendor/autoload.php "cd api && composer install"
need_file helper/go.mod "the capture helper module is missing"
need_cmd go "expected at ~/.local/go/bin/go"
need_cmd gofmt "ships with Go"
need_cmd node "expected at ~/.local/node/bin/node"
need_cmd npm "expected at ~/.local/node/bin/npm"
need_file ui/node_modules "cd ui && npm ci"
need_cmd git "required for the policy gates"
need_cmd python3 "required for the long-lived evidence tooling"

if [ "${#missing[@]}" -gt 0 ]; then
	printf 'test-all: missing prerequisites; nothing was run.\n' >&2
	for item in "${missing[@]}"; do
		printf '  - %s\n' "$item" >&2
	done
	printf '\nInstall the dependencies, then run this gate again.\n' >&2
	exit 2
fi

RESULTS="$WORK/results"
mkdir -p "$RESULTS"

if [ -z "$JOBS" ]; then
	JOBS="${TERALAB_TEST_JOBS:-}"
fi
if [ -z "$JOBS" ]; then
	if command -v nproc >/dev/null 2>&1; then
		JOBS="$(nproc)"
	else
		JOBS=4
	fi
	[ "$JOBS" -gt 6 ] && JOBS=6
fi
case "$JOBS" in
	''|*[!0-9]*) JOBS=1 ;;
esac
[ "$JOBS" -ge 1 ] || JOBS=1
UI_TEST_JOBS="$JOBS"
[ "$UI_TEST_JOBS" -gt 4 ] && UI_TEST_JOBS=4

TASK_IDS=()
TASK_DESCS=()
TASK_MODES=()
TASK_SKIP_REASONS=()
TASK_KEYS=()
RUNNING_TASKS=0

task_key() {
	local id="$1"
	printf '%s' "${id//[^A-Za-z0-9_.-]/_}"
}

task_register() {
	local id="$1" desc="$2" mode="$3" skip_reason="${4:-}"
	TASK_IDS+=("$id")
	TASK_DESCS+=("$desc")
	TASK_MODES+=("$mode")
	TASK_SKIP_REASONS+=("$skip_reason")
	TASK_KEYS+=("$(task_key "$id")")
}

launch_task() {
	local mode="$1" id="$2" desc="$3" workdir="$4"
	shift 4
	if [ "$RUNNING_TASKS" -ge "$JOBS" ]; then
		wait -n 2>/dev/null || true
		RUNNING_TASKS=$((RUNNING_TASKS - 1))
	fi
	local key
	key="$(task_key "$id")"
	(
		_worker "$mode" "$id" "$desc" "$workdir" "$WORK/logs/$key.log" "$key" "$@"
	) >/dev/null 2>&1 &
	RUNNING_TASKS=$((RUNNING_TASKS + 1))
}

# Execute one suite inside its own process and write its transcript and result
# next to the per-suite work logs. The parent emits transcripts in declaration
# order after the pool finishes, so concurrent suites never interleave output.
_worker() {
	local mode="$1" id="$2" desc="$3" workdir="$4" log="$5" key="$6"
	shift 6
	local transcript="$RESULTS/$key.transcript"
	local rc=0 started=0 elapsed=0 attempt=0 attempt_started=0 attempt_elapsed=0
	local total_elapsed=0 files="" target os arch output name tlog trc status=1
	local -a targets=(windows/amd64 darwin/amd64 darwin/arm64 linux/amd64 linux/arm64)
	local -a runner=()
	# Keep the long browser E2E at normal priority; run every other suite at
	# lower priority so its interactive waits are not starved by parallel work.
	if [ "$id" != "ui/e2e" ] && command -v nice >/dev/null 2>&1; then
		runner=(nice -n 10)
	fi
	set +e
	case "$mode" in
		argv)
			started="$(now_ms)"
			{
				printf '\n== %s: %s ==\n' "$id" "$desc"
				if [ "$workdir" = "." ]; then
					( cd "$ROOT" && "${runner[@]}" "$@" ) >"$log" 2>&1
				else
					( cd "$ROOT/$workdir" && "${runner[@]}" "$@" ) >"$log" 2>&1
				fi
				rc=$?
				cat "$log" 2>/dev/null || true
				if [ "$rc" -ne 0 ]; then
					printf '\n-- %s failed (exit %d); last log lines: --\n' "$id" "$rc"
					tail -n 40 "$log" 2>/dev/null || true
				fi
			} >"$transcript"
			elapsed=$(( $(now_ms) - started ))
			;;
		retry)
			: >"$transcript"
			started="$(now_ms)"
			total_elapsed=0
			attempt=1
			while [ "$attempt" -le 2 ]; do
				rc=0
				attempt_started="$(now_ms)"
				{
					printf '\n== %s: %s (attempt %d) ==\n' "$id" "$desc" "$attempt"
					if [ "$workdir" = "." ]; then
						( cd "$ROOT" && "${runner[@]}" "$@" ) >"$log" 2>&1
					else
						( cd "$ROOT/$workdir" && "${runner[@]}" "$@" ) >"$log" 2>&1
					fi
					rc=$?
					cat "$log" 2>/dev/null || true
					attempt_elapsed=$(( $(now_ms) - attempt_started ))
					printf -- '-- %s attempt %d elapsed: %s (exit %d) --\n' \
						"$id" "$attempt" "$(format_elapsed "$attempt_elapsed")" "$rc"
				} >>"$transcript"
				total_elapsed=$((total_elapsed + attempt_elapsed))
				[ "$rc" -eq 0 ] && break
				if [ "$attempt" -eq 1 ]; then
					{
						printf '\n-- %s failed (exit %d); retrying once to distinguish a flake (plan 07 risk 9.7) --\n' "$id" "$rc"
						tail -n 20 "$log" 2>/dev/null || true
					} >>"$transcript"
				fi
				attempt=$((attempt + 1))
			done
			elapsed="$total_elapsed"
			if [ "$rc" -ne 0 ]; then
				{
					printf '\n-- %s failed twice (exit %d); last log lines: --\n' "$id" "$rc"
					tail -n 40 "$log" 2>/dev/null || true
				} >>"$transcript"
			fi
			;;
		gofmt)
			started="$(now_ms)"
			{
				printf '\n== %s: %s ==\n' "$id" "$desc"
				files="$( cd "$ROOT/$workdir" && "${runner[@]}" gofmt -l . )"
				rc=$?
				if [ "$rc" -ne 0 ]; then
					printf 'gofmt failed (exit %d)\n' "$rc"
				fi
				if [ -n "$files" ]; then
					printf 'unformatted files:\n%s\n' "$files"
					# gofmt -l reports files on stdout without failing itself.
					[ "$rc" -ne 0 ] || rc=1
				fi
			} >"$transcript"
			elapsed=$(( $(now_ms) - started ))
			;;
		helper_build)
			started="$(now_ms)"
			printf '\n== %s: %s ==\n' "$id" "$desc" >"$transcript"
			mkdir -p "$WORK/helper-build-logs"
			: >"$log"
			for target in "${targets[@]}"; do
				os="${target%/*}"
				arch="${target#*/}"
				output="$WORK/helper-dist/$os-$arch"
				mkdir -p "$output"
				name="teralab-capture-helper"
				if [ "$os" = windows ]; then
					name="teralab-capture-helper.exe"
				fi
				tlog="$WORK/helper-build-logs/$os-$arch.log"
				trc="$WORK/helper-build-logs/$os-$arch.rc"
				(
					(
						cd "$ROOT/helper" && CGO_ENABLED=0 GOOS="$os" GOARCH="$arch" \
							"${runner[@]}" \
							go build -p 2 -trimpath -o "$output/$name" ./cmd/teralab-capture-helper
					) >"$tlog" 2>&1
					printf '%s\n' "$?" >"$trc"
				) &
			done
			wait
			rc=0
			for target in "${targets[@]}"; do
				os="${target%/*}"
				arch="${target#*/}"
				tlog="$WORK/helper-build-logs/$os-$arch.log"
				trc="$WORK/helper-build-logs/$os-$arch.rc"
				cat "$tlog" >>"$log" 2>/dev/null || true
				status=1
				if [ -f "$trc" ]; then
					status="$(cat "$trc" 2>/dev/null || printf '1')"
				fi
				case "$status" in
					''|*[!0-9]*) status=1 ;;
				esac
				if [ "$status" -ne 0 ]; then
					printf 'helper build failed for %s (exit %d)\n' "$target" "$status" >>"$log"
					rc="$status"
				fi
			done
			if [ "$rc" -ne 0 ]; then
				{
					printf 'helper cross-platform builds failed; last log lines: --\n'
					tail -n 40 "$log" 2>/dev/null || true
				} >>"$transcript"
			fi
			elapsed=$(( $(now_ms) - started ))
			;;
	esac
	printf '%s\n' "$rc" >"$RESULTS/$key.rc"
	printf '%s\n' "$elapsed" >"$RESULTS/$key.ms"
	return 0
}

run_argv() {
	local id="$1" desc="$2" workdir="$3"
	shift 3
	task_register "$id" "$desc" argv ""
	launch_task argv "$id" "$desc" "$workdir" "$@"
}

# Parse PHPUnit's JUnit report for timing only, never printing XML, failure
# bodies, or system output. The raw report lives in the temporary work
# directory and is removed after this summary; a diagnostic failure must not
# change the api/test suite result.
report_phpunit_timing() {
	local report="$1"
	[ -f "$report" ] || return 0
	if ! python3 - "$report" <<'PY'
import math
import sys
import xml.etree.ElementTree as ET


def clean(value, limit=160):
    text = "".join(
        ch if ch.isprintable() and ch not in "\r\n\t" else "?"
        for ch in str(value)
    )
    return text[:limit] if text else "?"


def number(value):
    try:
        parsed = float(value)
    except (TypeError, ValueError):
        return 0.0
    if not math.isfinite(parsed) or parsed < 0:
        return 0.0
    return parsed


path = sys.argv[1]
try:
    root = ET.parse(path).getroot()
except (OSError, ET.ParseError):
    print("JUnit report is missing, unreadable, or invalid", file=sys.stderr)
    raise SystemExit(1)

cases = []
for element in root.iter():
    if element.tag.rsplit("}", 1)[-1] != "testcase":
        continue
    class_name = element.attrib.get("class") or element.attrib.get("classname") or ""
    name = element.attrib.get("name") or ""
    seconds = number(element.attrib.get("time"))
    cases.append((clean(class_name, 120), clean(name, 120), seconds))

if not cases:
    print("-- api/test PHPUnit timing: no test cases recorded in JUnit report")
    raise SystemExit(0)

total = sum(seconds for _class, _name, seconds in cases)
print(f"-- api/test PHPUnit timing: {len(cases)} tests, {total:.3f}s test time")

by_class = {}
for class_name, _name, seconds in cases:
    key = class_name or "(unknown class)"
    count, elapsed = by_class.get(key, (0, 0.0))
    by_class[key] = (count + 1, elapsed + seconds)

print("-- api/test slowest classes (top 8):")
for class_name, (count, elapsed) in sorted(
    by_class.items(), key=lambda item: (-item[1][1], item[0])
)[:8]:
    print(f"--   {class_name}: {elapsed:.3f}s ({count} tests)")

print("-- api/test slowest tests (top 8):")
for class_name, name, seconds in sorted(
    cases, key=lambda item: (-item[2], item[0], item[1])
)[:8]:
    label = f"{class_name}::{name}" if class_name else name
    print(f"--   {label}: {seconds:.3f}s")
PY
	then
		printf -- '-- api/test timing summary unavailable (could not parse JUnit report) --\n' >&2
	fi
	return 0
}

run_argv_retry() {
	local id="$1" desc="$2" workdir="$3"
	shift 3
	task_register "$id" "$desc" retry ""
	launch_task retry "$id" "$desc" "$workdir" "$@"
}

skip_suite() {
	local id="$1" desc="$2" reason="$3"
	task_register "$id" "$desc" skip "$reason"
}

# The install-permission checker is read-only, but /var/lib/teralab is
# deliberately 0750 teralab-api:teralab. An unprivileged run cannot inspect the
# database, so mark it SKIP instead of reporting a false failure. The deploy
# helper runs the same checker as root after installing.
install_perms_skippable() {
	[ "$(id -u)" -eq 0 ] && return 1
	local data="${TERALAB_DATA_DIR:-/var/lib/teralab}"
	[ -d "$data" ] && [ ! -r "$data" ]
}

# Prepare the PHPStan configuration outside the repository. PHPStan resolves
# relative paths against the config file that defines them, so the repo config
# is included rather than copied.
cat >"$WORK/phpstan.neon" <<EOF
includes:
    - $ROOT/api/phpstan.neon
parameters:
    tmpDir: $WORK/phpstan-cache
EOF

# Run a Go command inside one module. The descriptive label is consumed
# before the command vector, and an empty/non-executable command fails closed,
# so a label can never be interpreted as the program to execute.
run_go_suite() {
	local id="$1" description="$2" module="$3"
	shift 3
	if [ "$#" -eq 0 ] || ! command -v "$1" >/dev/null 2>&1; then
		printf 'invalid Go suite invocation for %s\n' "$id" >&2
		record FAIL "$id" "$description"
		FAIL=1
		return 1
	fi
	run_argv "$id" "$description" "$module" "$@"
}

run_gofmt_for() {
	local module="$1" id="$2" description="$3"
	task_register "$id" "$description" gofmt ""
	launch_task gofmt "$id" "$description" "$module"
}

run_helper_builds() {
	local id="helper/build" description="Capture helper cross-platform builds"
	task_register "$id" "$description" helper_build ""
	launch_task helper_build "$id" "$description" .
}

flush_tasks() {
	wait || true
	local index id detail mode reason key transcript rc elapsed
	for index in "${!TASK_IDS[@]}"; do
		id="${TASK_IDS[$index]}"
		detail="${TASK_DESCS[$index]}"
		mode="${TASK_MODES[$index]}"
		if [ "$mode" = skip ]; then
			reason="${TASK_SKIP_REASONS[$index]}"
			printf '\n== %s: SKIP: %s ==\n' "$id" "$reason"
			record SKIP "$id" "$reason" ""
			continue
		fi
		key="${TASK_KEYS[$index]}"
		transcript="$RESULTS/$key.transcript"
		if [ -f "$transcript" ]; then
			cat "$transcript"
		fi
		rc=1
		if [ -f "$RESULTS/$key.rc" ]; then
			rc="$(cat "$RESULTS/$key.rc" 2>/dev/null || printf '1')"
		fi
		case "$rc" in
			''|*[!0-9]*) rc=1 ;;
		esac
		elapsed=0
		if [ -f "$RESULTS/$key.ms" ]; then
			elapsed="$(cat "$RESULTS/$key.ms" 2>/dev/null || printf '0')"
		fi
		case "$elapsed" in
			''|*[!0-9]*) elapsed=0 ;;
		esac
		if [ "$rc" -eq 0 ]; then
			record PASS "$id" "$detail" "$elapsed"
		else
			record FAIL "$id" "$detail" "$elapsed"
			FAIL=1
		fi
		printf -- '-- %s elapsed: %s --\n' "$id" "$(format_elapsed "$elapsed")"
		if [ "$id" = "api/test" ]; then
			report_phpunit_timing "$WORK/phpunit-junit.xml"
			rm -f -- "$WORK/phpunit-junit.xml"
		fi
	done
}

wait_for_tasks() {
	wait || true
	RUNNING_TASKS=0
}

if [ "$MODE" = fast ]; then
	skip_suite "ui/e2e" "UI mock browser E2E" "--fast"
	skip_suite "ui/build" "UI production build" "--fast"
else
	# The mock browser E2E is the longest suite and is sensitive to CPU
	# contention, so run it alone before starting the parallel pool.
	run_argv_retry "ui/e2e" "UI mock browser E2E" ui env TERALAB_E2E_OUT="$WORK/ui-e2e" npm run e2e
	wait_for_tasks
	run_argv "ui/build" "UI production build" ui npm run build -- --outDir "$WORK/ui-dist" --emptyOutDir
fi

run_argv "policy/artifact" "tracked-file artifact policy" . ./scripts/check-artifact-policy.sh --tracked
run_argv "policy/licence" "SPDX licence headers" . ./scripts/check-licence-headers.sh
run_argv "policy/secrets" "tracked-file secret scan" . ./scripts/check-secrets.sh
run_argv "php/lint" "PHP syntax for tracked files" . ./scripts/php-lint.sh
run_argv "api/validate" "Composer metadata" api composer validate --no-check-publish
run_argv "api/lint" "API PHP lint" api composer lint
run_argv "api/stan" "API PHPStan level 6" api ./vendor/bin/phpstan analyse --no-progress -c "$WORK/phpstan.neon"
run_argv "api/test" "API PHPUnit" api composer test -- \
	--cache-directory "$WORK/phpunit-cache" --do-not-cache-result \
	--log-junit "$WORK/phpunit-junit.xml"
run_argv "api/audit" "API dependency advisories" api composer audit --locked --no-interaction
run_gofmt_for agent go/fmt "Go formatting"
run_argv "go/vet" "Go vet" agent go vet ./...
run_argv "go/test" "Go unit tests" agent go test ./...
run_go_suite go/capture-race "Agent capture race tests" agent go test -race ./internal/capture/...
run_argv "go/build" "Go build" agent go build ./...
run_gofmt_for helper helper/fmt "Capture helper formatting"
run_go_suite helper/vet "Capture helper vet" helper go vet ./...
run_go_suite helper/test "Capture helper unit tests" helper go test ./...
run_go_suite helper/race "Capture helper race tests" helper go test -race ./...
run_helper_builds
run_argv "ui/test" "UI unit tests" ui npm test -- --maxWorkers "$UI_TEST_JOBS"

if command -v shellcheck >/dev/null 2>&1; then
	# shellcheck disable=SC2046 # the find output is one file per word
	run_argv "shellcheck" "ShellCheck project scripts" . \
		bash scripts/shellcheck-parallel.sh \
		scripts/shellcheck-parallel.sh \
		scripts/check-licence-headers.sh \
		scripts/check-artifact-policy.sh \
		scripts/php-lint.sh \
		scripts/check-secrets.sh \
		scripts/check-install-perms.sh \
		scripts/dev-vm.sh \
		scripts/setup-runtime-paths.sh \
		scripts/test-all.sh \
		scripts/live-check.sh \
		scripts/deploy-local.sh \
		scripts/live-diagnostics.sh \
		scripts/teralab-project-init.sh \
		packaging/dynamips/build.sh \
		packaging/teralab/apply-state.sh \
		packaging/teralab/build-deb.sh \
		packaging/teralab/path-guard.sh \
		packaging/teralab/install.sh \
		packaging/teralab/postinst.sh \
		packaging/teralab/prerm.sh \
		packaging/teralab/postrm.sh \
		packaging/teralab/prune-tree.sh \
		packaging/teralab/teralab-firewall \
		packaging/teralab/fpm-socket-acl \
		scripts/tests/prune-tree-test.sh \
		$(find tests/ci tests/vm -type f \
			\( -name '*.sh' -o -path '*/shims/*' -o -path '*/bin/npm' -o -path '*/bin/iptables' \)
		)
else
	skip_suite "shellcheck" "ShellCheck project scripts" "shellcheck is not installed (CI runs it)"
fi

run_argv "tests/workflow-tools" "Workflow tool unit tests" . bash tests/ci/workflow-tools.sh
run_argv "tests/legacy-ui" "Legacy UI HTML-escaping unit tests" . node --test tests/legacy-ui/escape-html.test.mjs tests/legacy-ui/xss-sites.test.mjs
run_argv "tests/artifact-policy" "Artifact policy root allowlist regression tests" . bash tests/ci/artifact-policy-test.sh
run_argv "tests/evidence-module" "Shared evidence module unit tests" . \
	python3 -m unittest tests/ci/live_evidence_test.py
run_argv "tests/vendored-libs" "Vendored legacy-UI library tests" . node --test tests/ci/vendored-libs.test.mjs
run_argv "tests/phase-0" "Stability Phase 0 harness" . \
	bash tests/ci/run-all.sh --phase 0

if [ "$MODE" = fast ]; then
	skip_suite "tests/stability-fast" "Stability fast layer" "--fast (CI runs it)"
	skip_suite "tests/stability-mock" "Stability mock layer" "--fast (CI runs it)"
else
	# Phase 0 already ran above as tests/phase-0; exclude it here so each
	# fast phase runs exactly once per full gate.
	run_argv "tests/stability-fast" "Stability fast layer (phases 1,2,4,6,7)" . \
		bash tests/ci/run-all.sh --phase 1,2,4,6,7
	run_argv "tests/stability-mock" "Stability mock layer (live harness)" . \
		env PATH="$HOME/.local/node/bin:/usr/local/bin:/usr/bin:/bin:$PATH" \
		node --test tests/ci/live-mjs.test.mjs
fi

if install_perms_skippable; then
	skip_suite "install/perms" "install permission matrix" \
		"unprivileged cannot read ${TERALAB_DATA_DIR:-/var/lib/teralab}; the deploy helper runs this as root"
else
	run_argv "install/perms" "install permission matrix (read-only)" . ./scripts/check-install-perms.sh
fi

flush_tasks

printf '\n%-6s %-22s %-10s %s\n' RESULT SUITE ELAPSED DETAIL
printf '%-6s %-22s %-10s %s\n' ------ ---------------------- ---------- ------------------------------
passed=0
failed=0
skipped=0
for index in "${!SUITE_IDS[@]}"; do
	status="${SUITE_STATUS[$index]}"
	elapsed_display="-"
	if [ -n "${SUITE_MS[$index]}" ]; then
		elapsed_display="$(format_elapsed "${SUITE_MS[$index]}")"
	fi
	printf '%-6s %-22s %-10s %s\n' "$status" "${SUITE_IDS[$index]}" "$elapsed_display" "${SUITE_DETAILS[$index]}"
	case "$status" in
		PASS) passed=$((passed + 1)) ;;
		FAIL) failed=$((failed + 1)) ;;
		SKIP) skipped=$((skipped + 1)) ;;
	esac
done
printf '\nSummary: %d passed, %d failed, %d skipped (%d total)\n' \
	"$passed" "$failed" "$skipped" "${#SUITE_IDS[@]}"
TOTAL_ELAPSED=$(( $(now_ms) - SCRIPT_START_MS ))
printf 'Total elapsed: %s\n' "$(format_elapsed "$TOTAL_ELAPSED")"

if [ "$FAIL" -ne 0 ]; then
	printf 'test-all: FAILED\n' >&2
	exit 1
fi
printf 'test-all: PASS\n'
