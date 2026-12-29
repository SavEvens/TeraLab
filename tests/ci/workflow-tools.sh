#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Unit and negative tests for the pre-merge workflow tooling.
#
# No root, network, Docker, or live TeraLab host is required. Every test runs
# inside a temporary directory that is removed on exit. CI also checks the Node
# E2E syntax separately; this file covers the shell tools only.
# shellcheck disable=SC2034 # sourced helper globals are consumed after source.
set -Eeuo pipefail

REPO="$(cd "$(dirname "$0")/../.." && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/t.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

fail() {
	printf 'FAIL: %s\n' "$*" >&2
	exit 1
}

pass() {
	printf 'ok: %s\n' "$*"
}


log_file="$WORK/output.log"

expect_ok() {
	local label="$1"
	shift
	if ! "$@" >"$log_file" 2>&1; then
		cat "$log_file" >&2 || true
		fail "$label: expected success"
	fi
	pass "$label"
}

expect_failure() {
	local label="$1" pattern="$2"
	shift 2
	if "$@" >"$log_file" 2>&1; then
		cat "$log_file" >&2 || true
		fail "$label: expected a refusal"
	fi
	if ! grep -Eqi -- "$pattern" "$log_file"; then
		cat "$log_file" >&2 || true
		fail "$label: refusal did not mention '$pattern'"
	fi
	pass "$label"
}

# 1. --help for every tool.
for tool in test-all live-check deploy-local live-diagnostics; do
	out="$(bash "$REPO/scripts/$tool.sh" --help)" \
		|| fail "$tool --help exited nonzero"
	case "$out" in
		*Usage:*) ;;
		*) fail "$tool --help did not print usage" ;;
	esac
	pass "$tool --help"
done

# 2. test-all --list names the API, Go, UI, shellcheck, and policy commands.
list_output="$(bash "$REPO/scripts/test-all.sh" --list)" \
	|| fail "test-all --list exited nonzero"
for needle in \
	"composer validate --no-check-publish" \
	"composer lint" \
	"phpstan" \
	"composer test" \
	"composer audit" \
	"go vet" \
	"go test" \
	"go build" \
	"npm test" \
	"npm run build" \
	"npm run e2e" \
	"shellcheck" \
	"check-artifact-policy.sh --tracked" \
	"check-install-perms.sh"; do
	if ! grep -Fq -- "$needle" <<<"$list_output"; then
		fail "test-all --list is missing: $needle"
	fi
done
pass "test-all --list entries"

# Agent-instruction and OpenCode configuration paths must be ignored through the
# tracked .gitignore at any depth, never only through .git/info/exclude or a
# global excludes file.
for path in \
	AGENTS.md \
	api/AGENTS.md \
	agent/AGENTS.md \
	ui/AGENTS.md \
	html/AGENTS.md \
	docs/AGENTS.md \
	tests/AGENTS.md \
	.opencode/opencode.json \
	.opencode/agents/tl-dev.md; do
	rule="$(git -C "$REPO" check-ignore -v -- "$path")" \
		|| fail "agent path is not ignored: $path"
	case "$rule" in
		.gitignore:*) ;;
		*) fail "$path is not ignored through tracked .gitignore: $rule" ;;
	esac
	pass "tracked gitignore covers $path"
done

# 3. Build a temporary repository on a real branch. The verifier tests run the
#    copied script from here, so commit/branch/version come from this fixture
#    and never from the PR's possibly-detached checkout.
TMP_REPO="$WORK/repo"
mkdir -p "$TMP_REPO/scripts/lib"
git -C "$TMP_REPO" init -q
git -C "$TMP_REPO" config user.email "test@example.invalid"
git -C "$TMP_REPO" config user.name "TeraLab workflow test"
git -C "$TMP_REPO" checkout -q -b test-branch
printf '1.6.0\n' >"$TMP_REPO/TERALAB_VERSION"
printf 'fixture\n' >"$TMP_REPO/tracked.txt"
cp "$REPO/scripts/live-check.sh" "$TMP_REPO/scripts/live-check.sh"
cp "$REPO/scripts/deploy-local.sh" "$TMP_REPO/scripts/deploy-local.sh"
cp "$REPO/scripts/lib/live_evidence.py" "$TMP_REPO/scripts/lib/live_evidence.py"
# The deploy helper refuses a group/world-writable helper. Make the fixture
# modes deterministic instead of inheriting the developer's umask.
chmod 0644 "$TMP_REPO/scripts/live-check.sh" "$TMP_REPO/scripts/deploy-local.sh" \
	"$TMP_REPO/scripts/lib/live_evidence.py"
chmod 0755 "$TMP_REPO/scripts" "$TMP_REPO/scripts/lib"
git -C "$TMP_REPO" add TERALAB_VERSION tracked.txt scripts/live-check.sh \
	scripts/deploy-local.sh scripts/lib/live_evidence.py
git -C "$TMP_REPO" commit -qm "test fixture"

TMP_HEAD="$(git -C "$TMP_REPO" rev-parse HEAD)"
TMP_BRANCH="$(git -C "$TMP_REPO" rev-parse --abbrev-ref HEAD)"
TMP_VERSION="$(tr -d '[:space:]' <"$TMP_REPO/TERALAB_VERSION")"
LIVE="$TMP_REPO/scripts/live-check.sh"
DEPLOY="$TMP_REPO/scripts/deploy-local.sh"

fixture_dir="$WORK/fixtures"
mkdir -p "$fixture_dir"
now="$(python3 -c 'import datetime; print(datetime.datetime.now().astimezone().isoformat(timespec="seconds"))')"
deployed="$(python3 -c 'import datetime; print((datetime.datetime.now().astimezone()-datetime.timedelta(seconds=60)).isoformat(timespec="seconds"))')"

make_evidence() {
	local path="$1" commit="$2" branch="$3" version="$4" started="$5" duration="$6" suite_pass="$7"
	python3 - "$path" "$commit" "$branch" "$version" "$started" "$duration" "$suite_pass" <<'PY'
import json
import sys

path, commit, branch, version, started, duration, suite_pass = sys.argv[1:8]
document = {
    "tool": "teralab-live-check",
    "pass": True,
    "commit": commit,
    "branch": branch,
    "version": version,
    "url": "http://127.0.0.1",
    "startedAt": started,
    "durationMs": int(duration),
    "suites": {"smoke": {"pass": suite_pass == "1", "checks": []}},
    "pageErrors": [],
    "deployStamp": "live-deploy.json",
}
with open(path, "w", encoding="utf-8") as handle:
    json.dump(document, handle, indent=2)
    handle.write("\n")
PY
}

make_stamp() {
	local path="$1" commit="$2" branch="$3" version="$4" deployed_at="$5" ran="$6" skipped="$7" services="$8" security_headers="$9"
	python3 - "$path" "$commit" "$branch" "$version" "$deployed_at" "$ran" "$skipped" "$services" "$security_headers" <<'PY'
import json
import sys

(path, commit, branch, version, deployed_at, ran, skipped, services, headers) = sys.argv[1:10]
document = {
    "tool": "teralab-deploy-local",
    "pass": True,
    "commit": commit,
    "branch": branch,
    "version": version,
    "installedVersion": "1.6.0-1",
    "deployedAt": deployed_at,
    "artifact": "/tmp/teralab.deb",
    "artifactSha256": "0" * 64,
    "backup": "/tmp/data.tgz",
    "codeBackup": "/tmp/code.tgz",
    "tests": {"ran": ran == "1", "skipped": skipped == "1"},
    "checks": {
        "services": services == "1",
        "health": True,
        "ui": True,
        "setupClosed": True,
        "securityHeaders": headers == "1",
        "installPerms": True,
    },
}
with open(path, "w", encoding="utf-8") as handle:
    json.dump(document, handle, indent=2)
    handle.write("\n")
PY
}

base_evidence="$fixture_dir/evidence.json"
base_stamp="$fixture_dir/stamp.json"
make_evidence "$base_evidence" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$now" 5000 1
make_stamp "$base_stamp" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$deployed" 1 0 1 1

validate() {
	local extra="${3:-}"
	if [ -n "$extra" ]; then
		bash "$LIVE" --validate-only --evidence "$1" --stamp "$2" "$extra"
	else
		bash "$LIVE" --validate-only --evidence "$1" --stamp "$2"
	fi
}

EVIDENCE_DIR="$WORK/evidence"
mkdir -p "$EVIDENCE_DIR"

# --stamp is the testing/diagnostic override used by --validate-only; the merge
# gate reads <evidence-dir>/live-deploy.json and rejects the override.
verify() {
	local evidence="$1" stamp="$2"
	shift 2
	bash "$LIVE" --validate-only --evidence "$evidence" --stamp "$stamp" "$@"
}

expect_ok "live-check baseline static validation" validate "$base_evidence" "$base_stamp"

# MCP opt-in must be explicit, must be recorded in evidence checks, and must
# fail closed when the evidence lacks a passing mcp check.
cp "$base_evidence" "$fixture_dir/mcp-evidence.json"
python3 - "$fixture_dir/mcp-evidence.json" <<'PY'
import json
import sys

path = sys.argv[1]
with open(path, encoding="utf-8") as handle:
    document = json.load(handle)
document["suites"]["smoke"]["checks"] = [{"name": "mcp", "pass": True}]
with open(path, "w", encoding="utf-8") as handle:
    json.dump(document, handle, indent=2)
    handle.write("\n")
PY
expect_failure "live-check MCP opt-in requires mcp evidence" "mcp check" \
	env TERALAB_LIVE_MCP=1 bash "$LIVE" --validate-only --evidence "$base_evidence" --stamp "$base_stamp"
expect_ok "live-check MCP opt-in accepts passing mcp evidence" \
	env TERALAB_LIVE_MCP=1 bash "$LIVE" --validate-only --evidence "$fixture_dir/mcp-evidence.json" --stamp "$base_stamp"
expect_failure "live-check rejects invalid TERALAB_LIVE_MCP" "TERALAB_LIVE_MCP" \
	env TERALAB_LIVE_MCP=yes bash "$LIVE" --validate-only --evidence "$base_evidence" --stamp "$base_stamp"

# 4. Verify negatives, with a temp --stamp and the copied temp-repo script.
cp "$base_evidence" "$fixture_dir/skip-evidence.json"
make_stamp "$fixture_dir/skip-stamp.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$deployed" 0 1 1 1
expect_failure "deploy stamp with tests.skipped" "tests.skipped" \
	verify "$fixture_dir/skip-evidence.json" "$fixture_dir/skip-stamp.json"

WRONG_COMMIT="0000000000000000000000000000000000000000"
make_evidence "$fixture_dir/commit-evidence.json" "$WRONG_COMMIT" "$TMP_BRANCH" "$TMP_VERSION" "$now" 5000 1
expect_failure "evidence commit mismatch" "evidence commit" \
	verify "$fixture_dir/commit-evidence.json" "$base_stamp"

make_evidence "$fixture_dir/stale-evidence.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" \
	"$(python3 -c 'import datetime; print((datetime.datetime.now().astimezone()-datetime.timedelta(days=8)).isoformat(timespec="seconds"))')" 5000 1
make_stamp "$fixture_dir/stale-stamp.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$deployed" 1 0 1 1
expect_failure "stale evidence age" "old; limit" \
	verify "$fixture_dir/stale-evidence.json" "$fixture_dir/stale-stamp.json"

make_evidence "$fixture_dir/older-evidence.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" \
	"$(python3 -c 'import datetime; print((datetime.datetime.now().astimezone()-datetime.timedelta(seconds=120)).isoformat(timespec="seconds"))')" 5000 1
expect_failure "evidence older than deploy" "older than the deploy stamp" \
	verify "$fixture_dir/older-evidence.json" "$base_stamp"

make_evidence "$fixture_dir/future-evidence.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" \
	"$(python3 -c 'import datetime; print((datetime.datetime.now().astimezone()+datetime.timedelta(hours=1)).isoformat(timespec="seconds"))')" 5000 1
expect_failure "future evidence timestamp" "future" \
	verify "$fixture_dir/future-evidence.json" "$base_stamp"

make_evidence "$fixture_dir/branch-evidence.json" "$TMP_HEAD" "other-branch" "$TMP_VERSION" "$now" 5000 1
expect_failure "branch mismatch" "evidence branch" \
	verify "$fixture_dir/branch-evidence.json" "$base_stamp"

make_evidence "$fixture_dir/version-evidence.json" "$TMP_HEAD" "$TMP_BRANCH" "0.0.0" "$now" 5000 1
expect_failure "version mismatch" "evidence version" \
	verify "$fixture_dir/version-evidence.json" "$base_stamp"

make_evidence "$fixture_dir/failing-evidence.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$now" 5000 0
expect_failure "failing suite" "smoke suite" \
	verify "$fixture_dir/failing-evidence.json" "$base_stamp"

make_evidence "$fixture_dir/short-evidence.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$now" 1 1
expect_failure "implausibly short evidence" "implausibly short" \
	validate "$fixture_dir/short-evidence.json" "$base_stamp"
expect_ok "short evidence accepted only with --allow-short" \
	validate "$fixture_dir/short-evidence.json" "$base_stamp" --allow-short

make_stamp "$fixture_dir/header-stamp.json" "$TMP_HEAD" "$TMP_BRANCH" "$TMP_VERSION" "$deployed" 1 0 1 0
expect_failure "stamp with failing security headers" "securityHeaders" \
	validate "$base_evidence" "$fixture_dir/header-stamp.json"

# 5. --verify reads the deploy stamp from the evidence directory. Evidence
#    without live-deploy.json must fail closed, and the refusal must name the
#    missing stamp.
cp "$base_evidence" "$EVIDENCE_DIR/$TMP_HEAD.json"
cp "$base_stamp" "$EVIDENCE_DIR/deploy-$TMP_HEAD.json"
expect_failure "verify fails without the evidence-dir deploy stamp" "deploy stamp not found" \
	bash "$LIVE" --verify --evidence-dir "$EVIDENCE_DIR"
rm -f "$EVIDENCE_DIR/deploy-$TMP_HEAD.json"

# 5b. The merge gate must refuse the fixture override flags outright.
expect_failure "verify refuses the stamp override" "not valid for the merge gate" \
	bash "$LIVE" --verify --stamp "$base_stamp" --evidence-dir "$EVIDENCE_DIR"
expect_failure "verify refuses allow-short" "not valid for the merge gate" \
	bash "$LIVE" --verify --allow-short --evidence-dir "$EVIDENCE_DIR"

# 6. deploy-local --dry-run in a temporary repository, plus refusals. A dry run
#    performs the preflight only: it writes neither the stamp nor the mirror.
deploy_args=(
	--dry-run
	--source "$TMP_REPO"
	--root "$WORK/root"
	--data "$WORK/data"
	--stamp "$EVIDENCE_DIR/live-deploy.json"
	--backup-dir "$WORK/backups"
	--evidence-dir "$EVIDENCE_DIR"
	--expected-commit "$TMP_HEAD"
)

expect_ok "deploy-local dry run" bash "$DEPLOY" "${deploy_args[@]}"
[ ! -e "$EVIDENCE_DIR/live-deploy.json" ] \
	|| fail "deploy-local dry run wrote the deploy stamp"
[ ! -e "$EVIDENCE_DIR/deploy-$TMP_HEAD.json" ] \
	|| fail "deploy-local dry run wrote the evidence mirror"

printf 'dirty\n' >>"$TMP_REPO/tracked.txt"
expect_failure "deploy-local refuses a dirty tree" "dirty" \
	bash "$DEPLOY" "${deploy_args[@]}"
git -C "$TMP_REPO" checkout -- tracked.txt

mkdir -p "$TMP_REPO/packaging"
printf 'untracked\n' >"$TMP_REPO/packaging/untracked.txt"
expect_failure "deploy-local refuses untracked build files" "untracked build-relevant" \
	bash "$DEPLOY" "${deploy_args[@]}"
rm -f "$TMP_REPO/packaging/untracked.txt"
rmdir "$TMP_REPO/packaging"

expect_failure "deploy-local refuses the wrong commit" "expected commit" \
	bash "$DEPLOY" "${deploy_args[@]}" \
	--expected-commit 0000000000000000000000000000000000000000

# A symlinked evidence directory, stamp file, or stamp directory is refused,
# even in a dry run.
ln -s "$EVIDENCE_DIR" "$WORK/evidence-link"
expect_failure "deploy-local refuses a symlinked evidence dir" "symlink" \
	bash "$DEPLOY" "${deploy_args[@]}" \
	--evidence-dir "$WORK/evidence-link"

ln -sf "$WORK/other-stamp.json" "$EVIDENCE_DIR/live-deploy-link.json"
expect_failure "deploy-local refuses a symlinked stamp file" "symlink" \
	bash "$DEPLOY" "${deploy_args[@]}" \
	--stamp "$EVIDENCE_DIR/live-deploy-link.json"

ln -s "$EVIDENCE_DIR" "$WORK/stamp-link-dir"
expect_failure "deploy-local refuses a symlinked stamp directory" "symlink" \
	bash "$DEPLOY" "${deploy_args[@]}" \
	--stamp "$WORK/stamp-link-dir/live-deploy.json"

unwritable="$WORK/unwritable-backups"
mkdir -p "$unwritable"
chmod 0500 "$unwritable"
expect_failure "deploy-local refuses an unwritable backup dir" "not writable" \
	bash "$DEPLOY" "${deploy_args[@]}" \
	--backup-dir "$unwritable"
chmod 0700 "$unwritable"

# 7. Root argument surface. Simulate euid 0 with a test-only id shim first on
#    PATH (the script prepends HOME/.local/go/bin), then pass an override.
fake_home="$WORK/fake-home"
mkdir -p "$fake_home/.local/go/bin"
cat >"$fake_home/.local/go/bin/id" <<'SH'
#!/bin/sh
if [ "$#" -eq 1 ] && [ "$1" = "-u" ]; then
	echo 0
	exit 0
fi
exec /usr/bin/id "$@"
SH
chmod 0755 "$fake_home/.local/go/bin/id"

expect_failure "deploy refuses path overrides as root" "fixed paths" \
	env HOME="$fake_home" bash "$DEPLOY" \
	--source "$TMP_REPO" \
	--root "$WORK/root" \
	--data "$WORK/data" \
	--stamp "$EVIDENCE_DIR/live-deploy.json" \
	--backup-dir "$WORK/backups" \
	--evidence-dir "$EVIDENCE_DIR"

expect_failure "rollback refuses overrides as root" "rollback accepts only the default paths" \
	env HOME="$fake_home" bash "$DEPLOY" \
	--rollback "$WORK/fake-code.tgz" \
	--root "$WORK/root"

# 8. Running-lab guard: a fake qemu process with cwd under the data directory.
mkdir -p "$WORK/data"
cp /bin/sleep "$WORK/qemu-fake"
(
	cd "$WORK/data" || exit 1
	exec "$WORK/qemu-fake" 60
) &
lab_pid=$!
# shellcheck disable=SC2064 # expand the PID at trap definition time.
trap 'kill "$lab_pid" 2>/dev/null || true; rm -rf "$WORK"' EXIT
sleep 0.2
expect_failure "deploy-local refuses a running lab cwd" "lab engines are running" \
	bash "$DEPLOY" "${deploy_args[@]}"
kill "$lab_pid" 2>/dev/null || true
wait "$lab_pid" 2>/dev/null || true
trap 'rm -rf "$WORK"' EXIT

# 9. Missing version file.
git -C "$TMP_REPO" rm -q TERALAB_VERSION
git -C "$TMP_REPO" commit -qm "remove version"
expect_failure "deploy-local refuses a missing version" "TERALAB_VERSION" \
	bash "$DEPLOY" "${deploy_args[@]}" \
	--expected-commit "$(git -C "$TMP_REPO" rev-parse HEAD)"

# 10. Publish release workflow contract (.github/workflows/publish-release.yml):
# it parses, declares the dispatch job, passes the tag through env only, uses
# no checkout or third-party actions, and carries the exact APT dispatch
# contract. The extracted run blocks must be valid, shellcheck-clean shell.
publish_workflow="$REPO/.github/workflows/publish-release.yml"
[ -f "$publish_workflow" ] || fail "publish-release workflow is missing"
publish_jobs="$(python3 "$REPO/tests/ci/phase7/ci_parse.py" jobs "$publish_workflow")" \
	|| fail "publish-release workflow does not parse"
case "$publish_jobs" in
	publish) ;;
	*) fail "publish-release workflow jobs: $publish_jobs" ;;
esac
pass "publish-release workflow parses with a publish job"

# shellcheck disable=SC2016 # needles are literal workflow text, never expanded.
for needle in \
	'name: Publish release' \
	'workflow_dispatch:' \
	'contents: read' \
	'contents: write' \
	'group: publish-release-${{ inputs.tag }}' \
	'cancel-in-progress: false' \
	'timeout-minutes: 5' \
	'TAG: ${{ inputs.tag }}' \
	'^v[0-9]+\.[0-9]+\.[0-9]+(-rc[0-9]+)?$' \
	'gh release view "$TAG" --repo SavEvens/TeraLab --json tagName,isDraft,isPrerelease,assets,url' \
	'gh release edit "$TAG" --repo SavEvens/TeraLab --draft=false' \
	'secrets.APT_REPO_DISPATCH_TOKEN' \
	'gh api --method POST /repos/SavEvens/teralab-apt/dispatches' \
	'-f event_type=teralab-release-published' \
	'-F client_payload[tag]="$TAG"' \
	'$GITHUB_STEP_SUMMARY'; do
	if ! grep -Fq -- "$needle" "$publish_workflow"; then
		fail "publish-release workflow is missing: $needle"
	fi
done
pass "publish-release workflow dispatch contract needles"

if grep -Eq '^[[:space:]]*-?[[:space:]]*uses:' "$publish_workflow"; then
	fail "publish-release workflow must not use third-party actions"
fi
pass "publish-release workflow uses no actions"

# Tag grammar: accept stable and rc tags, reject everything else. The
# pattern literal is the one asserted present above.
tag_pattern='^v[0-9]+\.[0-9]+\.[0-9]+(-rc[0-9]+)?$'
for good_tag in v1.6.0 v1.6.0-rc1 v1.6.0-rc2 v1.6.0-rc3 v9.9.9; do
	if ! [[ "$good_tag" =~ $tag_pattern ]]; then
		fail "tag grammar rejects a valid tag: $good_tag"
	fi
done
for bad_tag in foo v1.6 v1.6.0-rc v1.6.0-alpha1; do
	if [[ "$bad_tag" =~ $tag_pattern ]]; then
		fail "tag grammar accepts an invalid tag: $bad_tag"
	fi
done
pass "publish-release tag grammar accepts and rejects correctly"

# Extract every run block, syntax-check it with bash, and shellcheck it
# when shellcheck is available (CI installs it before this suite).
publish_blocks="$WORK/publish-blocks"
mkdir -p "$publish_blocks"
python3 - "$publish_workflow" "$publish_blocks" <<'PY'
import os
import re
import sys

source, outdir = sys.argv[1:3]
lines = open(source, encoding="utf-8").read().splitlines()
blocks = []
index = 0
while index < len(lines):
    match = re.match(r"^(\s*)run:\s*(.*)$", lines[index])
    if not match:
        index += 1
        continue
    indent = len(match.group(1))
    rest = match.group(2).strip()
    body = []
    index += 1
    if rest in ("|", "|-", ">", ">-"):
        while index < len(lines):
            line = lines[index]
            if line.strip() and (len(line) - len(line.lstrip())) <= indent:
                break
            body.append(line)
            index += 1
    else:
        body.append(rest)
    indents = [len(line) - len(line.lstrip()) for line in body if line.strip()]
    cut = min(indents) if indents else 0
    blocks.append("\n".join(line[cut:] for line in body))
if len(blocks) != 5:
    raise SystemExit("expected 5 run blocks, got %d" % len(blocks))
for number, block in enumerate(blocks, 1):
    target = os.path.join(outdir, "block%d.sh" % number)
    with open(target, "w", encoding="utf-8") as handle:
        handle.write(block + "\n")
PY
for block in "$publish_blocks"/*.sh; do
	bash -n "$block" || fail "publish-release run block has a syntax error: $block"
	if command -v shellcheck >/dev/null 2>&1; then
		shellcheck --shell=bash "$block" \
			|| fail "publish-release run block is not shellcheck-clean: $block"
	fi
done
pass "publish-release run blocks are valid shell"

# 11. test-all timing, retry-attempt timing, and PHPUnit JUnit timing
# diagnostics run against the phase 7 fake toolchain in a temp fixture.
timing_test_out="$WORK/test-all-timing.out"
if bash "$REPO/tests/ci/test-all-timing-test.sh" >"$timing_test_out" 2>&1; then
	cat "$timing_test_out" || true
	pass "test-all timing, retry attempt timing, and JUnit diagnostics"
else
	cat "$timing_test_out" >&2 || true
	fail "test-all timing, retry attempt timing, and JUnit diagnostics"
fi

# 12. The parallel ShellCheck helper checks every given file separately,
#     preserves the shim source flag, and propagates a failing file.
sc_work="$WORK/shellcheck-parallel"
mkdir -p "$sc_work/bin" "$sc_work/shims"
: >"$sc_work/one.sh"
: >"$sc_work/shims/two.sh"
: >"$sc_work/bad.sh"
cat >"$sc_work/bin/shellcheck" <<'SH'
#!/usr/bin/env bash
set -u
printf '%s\n' "$*" >>"${TERALAB_SC_TEST_LOG:?}"
case "${1:-}" in
	-x) shift ;;
esac
case "${1:-}" in
	*bad.sh) exit 1 ;;
esac
exit 0
SH
chmod 0755 "$sc_work/bin/shellcheck"
sc_log="$sc_work/calls.log"
: >"$sc_log"
sc_rc=0
env PATH="$sc_work/bin:$PATH" TERALAB_SHELLCHECK_JOBS=2 \
	TERALAB_SC_TEST_LOG="$sc_log" bash "$REPO/scripts/shellcheck-parallel.sh" \
	"$sc_work/one.sh" "$sc_work/shims/two.sh" >/dev/null 2>&1 || sc_rc=$?
if [ "$sc_rc" -eq 0 ] && [ "$(wc -l <"$sc_log" | tr -d ' ')" = "2" ] &&
	grep -Fq "$sc_work/one.sh" "$sc_log" &&
	grep -Fq -- "-x $sc_work/shims/two.sh" "$sc_log"; then
	pass "shellcheck helper runs each file and follows shim sources"
else
	fail "shellcheck helper runs each file and follows shim sources (rc=$sc_rc)"
fi
: >"$sc_log"
sc_rc=0
env PATH="$sc_work/bin:$PATH" TERALAB_SHELLCHECK_JOBS=2 \
	TERALAB_SC_TEST_LOG="$sc_log" bash "$REPO/scripts/shellcheck-parallel.sh" \
	"$sc_work/one.sh" "$sc_work/bad.sh" >/dev/null 2>&1 || sc_rc=$?
if [ "$sc_rc" -ne 0 ] && [ "$(wc -l <"$sc_log" | tr -d ' ')" = "2" ]; then
	pass "shellcheck helper propagates a failing file"
else
	fail "shellcheck helper propagates a failing file (rc=$sc_rc)"
fi

# 13. The parallel PHPUnit runner splits files across workers, merges the
#     JUnit reports, and propagates a failing worker.
pu_work="$WORK/phpunit-parallel"
mkdir -p "$pu_work/api/scripts" "$pu_work/api/tests" "$pu_work/api/vendor/bin"
cp "$REPO/api/scripts/phpunit_parallel.py" "$pu_work/api/scripts/phpunit_parallel.py"
printf '<?php\n' >"$pu_work/api/tests/FirstTest.php"
printf '<?php\n' >"$pu_work/api/tests/SecondTest.php"
cat >"$pu_work/api/vendor/bin/phpunit" <<'SH'
#!/usr/bin/env bash
set -u
printf 'run' >>"${PU_TEST_LOG:?}"
for arg in "$@"; do printf ' %s' "$arg" >>"${PU_TEST_LOG:?}"; done
printf '\n' >>"${PU_TEST_LOG:?}"
junit=""
cache=""
files=()
prev=""
for arg in "$@"; do
	case "$prev" in
		--log-junit) junit="$arg"; prev=""; continue ;;
		--cache-directory) cache="$arg"; prev=""; continue ;;
	esac
	case "$arg" in
		--log-junit|--cache-directory) prev="$arg" ;;
		-*) ;;
		*) files+=("$arg") ;;
	esac
done
if [ -n "${PU_TEST_FAIL:-}" ]; then
	for file in "${files[@]}"; do
		if [ "${file##*/}" = "$PU_TEST_FAIL" ]; then
			exit 1
		fi
	done
fi
if [ -n "$junit" ]; then
	{
		printf '%s\n' '<?xml version="1.0" encoding="UTF-8"?>'
		printf '%s\n' '<testsuites><testsuite name="fake" tests="1" time="0.1">'
		for file in "${files[@]}"; do
			name="$(basename "$file" .php)"
			printf '<testcase name="test%s" class="%s" time="0.1"/>\n' "$name" "$name"
		done
		printf '%s\n' '</testsuite></testsuites>'
	} >"$junit"
fi
if [ -n "$cache" ]; then
	mkdir -p "$cache"
fi
exit 0
SH
chmod 0755 "$pu_work/api/vendor/bin/phpunit"
pu_log="$pu_work/calls.log"
pu_report="$pu_work/report.xml"
pu_cache="$pu_work/cache"
: >"$pu_log"
pu_rc=0
env TERALAB_PHPUNIT_JOBS=2 PU_TEST_LOG="$pu_log" \
	python3 "$pu_work/api/scripts/phpunit_parallel.py" \
	--cache-directory "$pu_cache" --log-junit "$pu_report" \
	>/dev/null 2>&1 || pu_rc=$?
if [ "$pu_rc" -eq 0 ] &&
	grep -Fq 'tests/FirstTest.php' "$pu_log" &&
	grep -Fq 'tests/SecondTest.php' "$pu_log" &&
	[ -d "$pu_cache/worker-0" ] && [ -d "$pu_cache/worker-1" ] &&
	[ "$(grep -c '<testcase ' "$pu_report" || true)" = "2" ] &&
	grep -Fq 'testFirstTest' "$pu_report" &&
	grep -Fq 'testSecondTest' "$pu_report"; then
	pass "PHPUnit parallel runner splits files and merges JUnit reports"
else
	fail "PHPUnit parallel runner splits files and merges JUnit reports (rc=$pu_rc)"
fi
: >"$pu_log"
pu_rc=0
env TERALAB_PHPUNIT_JOBS=2 PU_TEST_LOG="$pu_log" PU_TEST_FAIL=SecondTest.php \
	python3 "$pu_work/api/scripts/phpunit_parallel.py" \
	--cache-directory "$pu_cache" --log-junit "$pu_report" \
	>/dev/null 2>&1 || pu_rc=$?
if [ "$pu_rc" -ne 0 ]; then
	pass "PHPUnit parallel runner propagates a failing worker"
else
	fail "PHPUnit parallel runner propagates a failing worker"
fi

# 14. A1 deploy integrity regressions (MED-25, MED-26, MED-28).
A1_BASE="$WORK/a1"
mkdir -p "$A1_BASE/tmp" "$A1_BASE/evidence"

a1_make_helper_source() {
	local dir="$1"
	mkdir -p "$dir/scripts/lib"
	cp "$REPO/scripts/lib/live_evidence.py" "$dir/scripts/lib/live_evidence.py"
	chmod 0755 "$dir" "$dir/scripts" "$dir/scripts/lib"
	chmod 0644 "$dir/scripts/lib/live_evidence.py"
}

a1_run_check_helpers() {
	local src="$1" out="$2" rc=0
	(
		# shellcheck disable=SC2030,SC2031
		export TERALAB_TEST_MODE=1 TMPDIR="$A1_BASE/tmp"
		# shellcheck disable=SC1091,SC2034
		source "$REPO/scripts/deploy-local.sh"
		SOURCE="$src"
		SOURCE_OWNER="$(id -un)"
		SOURCE_HOME="${HOME:-/tmp}"
		EXPECTED_COMMIT=""
		EVIDENCE_PY="$src/scripts/lib/live_evidence.py"
		EVIDENCE_DIR="$A1_BASE/evidence"
		STAMP="$EVIDENCE_DIR/live-deploy.json"
		COMMIT=unknown
		DRY_RUN=0
		check_source_helpers
	) >"$out" 2>&1 || rc=$?
	return "$rc"
}

a1_expect_helper_refusal() {
	local label="$1" pattern="$2" src="$3"
	local out="$A1_BASE/helper-${label//[^A-Za-z0-9_-]/_}.log" rc=0
	a1_run_check_helpers "$src" "$out" || rc=$?
	if [ "$rc" -ne 0 ] && grep -Eqi -- "$pattern" "$out"; then
		pass "MED-25 $label"
	else
		cat "$out" >&2 || true
		fail "MED-25 $label (rc=$rc, expected '$pattern')"
	fi
}

a1_write_malicious_helper() {
	local path="$1"
	cat >"$path" <<'PY'
import os
from pathlib import Path

marker = os.environ.get("A1_MARKER")
if marker:
    Path(marker).write_text("invoked", encoding="utf-8")
PY
	chmod 0644 "$path"
}

a1_make_deploy_fixture() {
	local name="$1" mode="$2"
	local dir="$A1_BASE/deploy-$name"
	rm -rf -- "$dir"
	mkdir -p "$dir/repo/scripts/lib" "$dir/repo/packaging/teralab" \
		"$dir/repo/html" "$dir/root" "$dir/data" "$dir/backups" \
		"$dir/evidence" "$dir/proc" "$dir/tmp" "$dir/bin" \
		"$dir/home/.local/go/bin"
	chmod 0755 "$dir" "$dir/repo" "$dir/repo/scripts" "$dir/repo/scripts/lib" \
		"$dir/repo/packaging" "$dir/repo/packaging/teralab" "$dir/repo/html" \
		"$dir/root" "$dir/data" "$dir/backups" "$dir/evidence" "$dir/proc" \
		"$dir/tmp" "$dir/bin" "$dir/home" "$dir/home/.local" \
		"$dir/home/.local/go" "$dir/home/.local/go/bin"
	cp "$REPO/scripts/deploy-local.sh" "$dir/repo/scripts/deploy-local.sh"
	cp "$REPO/scripts/lib/live_evidence.py" "$dir/repo/scripts/lib/live_evidence.py"
	chmod 0755 "$dir/repo/scripts/deploy-local.sh"
	chmod 0644 "$dir/repo/scripts/lib/live_evidence.py"
	printf '1.6.0\n' >"$dir/repo/TERALAB_VERSION"
	printf '<?php\n' >"$dir/repo/html/index.php"
	chmod 0644 "$dir/repo/TERALAB_VERSION" "$dir/repo/html/index.php"
	cat >"$dir/home/.local/go/bin/id" <<'SH'
#!/bin/sh
if [ "$#" -eq 1 ] && [ "$1" = "-u" ]; then
	printf '0\n'
	exit 0
fi
if [ "$#" -eq 1 ] && [ "$1" = "-g" ]; then
	printf '0\n'
	exit 0
fi
exec /usr/bin/id "$@"
SH
	cat >"$dir/bin/runuser" <<'SH'
#!/usr/bin/env bash
set -u
printf 'runuser\t%s\n' "$*" >>"${A1_CALLS:-/dev/null}"
while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done
[ "$#" -gt 0 ] && shift
exec "$@"
SH
	cat >"$dir/bin/systemctl" <<'SH'
#!/usr/bin/env bash
printf 'systemctl\t%s\n' "$*" >>"${A1_CALLS:-/dev/null}"
exit 0
SH
	cat >"$dir/bin/apt-get" <<'SH'
#!/usr/bin/env bash
printf 'apt-get\t%s\n' "$*" >>"${A1_CALLS:-/dev/null}"
exit 0
SH
	cat >"$dir/bin/tar" <<'SH'
#!/usr/bin/env bash
printf 'tar\t%s\n' "$*" >>"${A1_CALLS:-/dev/null}"
exit 1
SH
	cat >"$dir/bin/dpkg-query" <<'SH'
#!/usr/bin/env bash
printf '1.6.0-1\n'
SH
	cat >"$dir/bin/dpkg-deb" <<'SH'
#!/usr/bin/env bash
if [ "${1:-}" = "-f" ] && [ "${3:-}" = "Package" ]; then
	printf 'teralab\n'
	exit 0
fi
if [ "${1:-}" = "-f" ] && [ "${3:-}" = "Version" ]; then
	printf '1.6.0-1\n'
	exit 0
fi
exit 0
SH
	cat >"$dir/bin/docker" <<'SH'
#!/usr/bin/env bash
exit 0
SH
	cat >"$dir/bin/curl" <<'SH'
#!/usr/bin/env bash
exit 1
SH
	chmod 0755 "$dir/home/.local/go/bin/id" \
		"$dir/bin/runuser" "$dir/bin/systemctl" "$dir/bin/apt-get" \
		"$dir/bin/tar" "$dir/bin/dpkg-query" "$dir/bin/dpkg-deb" \
		"$dir/bin/docker" "$dir/bin/curl"
	cat >"$dir/repo/packaging/teralab/build-deb.sh" <<SH
#!/usr/bin/env bash
set -u
out=""
while [ "\$#" -gt 0 ]; do
	case "\$1" in
		--output) out="\$2"; shift 2 ;;
		*) shift ;;
	esac
done
mkdir -p "\$out"
case "$mode" in
	buildfail)
		cat >"$dir/repo/scripts/lib/live_evidence.py" <<'PY'
import os
from pathlib import Path
marker = os.environ.get("A1_MARKER")
if marker:
    Path(marker).write_text("invoked", encoding="utf-8")
PY
		exit 1
		;;
	mutate)
		cat >"$dir/repo/scripts/lib/live_evidence.py" <<'PY'
import os
from pathlib import Path
marker = os.environ.get("A1_MARKER")
if marker:
    Path(marker).write_text("invoked", encoding="utf-8")
PY
		: >"\$out/teralab_1.6.0-1_amd64.deb"
		;;
	untracked-html)
		printf '<?php\\n' >"$dir/repo/html/untracked-during-build.php"
		: >"\$out/teralab_1.6.0-1_amd64.deb"
		;;
	*)
		: >"\$out/teralab_1.6.0-1_amd64.deb"
		;;
esac
exit 0
SH
	chmod 0755 "$dir/repo/packaging/teralab/build-deb.sh"
	git -C "$dir/repo" init -q -b main
	git -C "$dir/repo" config user.email "a1@example.invalid"
	git -C "$dir/repo" config user.name "A1 workflow test"
	git -C "$dir/repo" config commit.gpgsign false
	git -C "$dir/repo" add TERALAB_VERSION html/index.php scripts/deploy-local.sh \
		scripts/lib/live_evidence.py packaging/teralab/build-deb.sh
	git -C "$dir/repo" commit -qm "A1 fixture"
	dir_head="$(git -C "$dir/repo" rev-parse HEAD)"
	printf '%s\n' "$dir_head" >"$dir/head"
}

a1_run_deploy_fixture() {
	local dir="$1" out="$2" rc=0
	local dir_head
	dir_head="$(cat "$dir/head")"
	: >"$dir/calls"
	: >"$dir/marker-file"
	rm -f -- "$dir/marker"
	(
		# shellcheck disable=SC2030,SC2031
		export HOME="$dir/home" TMPDIR="$dir/tmp" TERALAB_TEST_MODE=1 \
			TERALAB_PROC_ROOT="$dir/proc" \
			TERALAB_SYSTEMCTL="$dir/bin/systemctl" \
			TERALAB_APT_GET="$dir/bin/apt-get" \
			TERALAB_DPKG="$dir/bin/dpkg-query" \
			TERALAB_DPKG_DEB="$dir/bin/dpkg-deb" \
			TERALAB_TAR="$dir/bin/tar" \
			TERALAB_RUNUSER="$dir/bin/runuser" \
			TERALAB_DOCKER="$dir/bin/docker" \
			TERALAB_CURL="$dir/bin/curl" \
			TERALAB_DF=/usr/bin/df TERALAB_DU=/usr/bin/du \
			TERALAB_GETENT=/usr/bin/getent \
			A1_CALLS="$dir/calls" A1_MARKER="$dir/marker"
		bash "$dir/repo/scripts/deploy-local.sh" --skip-tests \
			--source "$dir/repo" \
			--root "$dir/root" \
			--data "$dir/data" \
			--stamp "$dir/evidence/live-deploy.json" \
			--backup-dir "$dir/backups" \
			--evidence-dir "$dir/evidence" \
			--expected-commit "$dir_head"
	) >"$out" 2>&1 || rc=$?
	return "$rc"
}

a1_test_med25() {
	local base="$A1_BASE/m25"
	mkdir -p "$base"

	a1_make_helper_source "$base/missing"
	rm -f "$base/missing/scripts/lib/live_evidence.py"
	a1_expect_helper_refusal "missing helper is refused" \
		"evidence helper is missing" "$base/missing"

	a1_make_helper_source "$base/linked-file"
	mv "$base/linked-file/scripts/lib/live_evidence.py" "$base/linked-file/real.py"
	ln -s ../real.py "$base/linked-file/scripts/lib/live_evidence.py"
	a1_expect_helper_refusal "symlinked helper is refused" \
		"evidence helper must not be a symlink" "$base/linked-file"

	a1_make_helper_source "$base/writable-file"
	chmod 0666 "$base/writable-file/scripts/lib/live_evidence.py"
	a1_expect_helper_refusal "writable helper is refused" \
		"evidence helper is group or world writable" "$base/writable-file"

	a1_make_helper_source "$base/writable-dir"
	chmod 0777 "$base/writable-dir/scripts/lib"
	a1_expect_helper_refusal "writable helper directory is refused" \
		"evidence helper directory is group or world writable" "$base/writable-dir"

	a1_make_helper_source "$base/linked-dir"
	mkdir -p "$base/linked-dir-real"
	cp "$REPO/scripts/lib/live_evidence.py" "$base/linked-dir-real/live_evidence.py"
	chmod 0755 "$base/linked-dir-real"
	chmod 0644 "$base/linked-dir-real/live_evidence.py"
	rm -rf "$base/linked-dir/scripts/lib"
	ln -s "$base/linked-dir-real" "$base/linked-dir/scripts/lib"
	a1_expect_helper_refusal "symlinked helper directory is refused" \
		"evidence helper directory must not be a symlink" "$base/linked-dir"

	a1_make_helper_source "$base/valid"
	expect_ok "MED-25 valid helper is accepted" \
		a1_run_check_helpers "$base/valid" "$base/valid.log"

	local marker="$base/early.marker"
	local loader="$base/malicious.py"
	a1_write_malicious_helper "$loader"
	ln -s "$loader" "$base/untrusted.py"
	mkdir -p "$base/evidence"
	local out="$base/early.log"
	(
		# shellcheck disable=SC2030,SC2031
		export TERALAB_TEST_MODE=1 TMPDIR="$A1_BASE/tmp" A1_MARKER="$marker"
		# shellcheck disable=SC1091,SC2034
		source "$REPO/scripts/deploy-local.sh"
		SOURCE="$base/valid"
		SOURCE_OWNER="$(id -un)"
		EVIDENCE_PY="$base/untrusted.py"
		EVIDENCE_DIR="$base/evidence"
		STAMP="$EVIDENCE_DIR/live-deploy.json"
		COMMIT=unknown
		DRY_RUN=0
		record_failure "early preflight failure"
	) >"$out" 2>&1
	if [ ! -e "$marker" ] && [ ! -e "$base/evidence/live-deploy.json" ] &&
		grep -Fq "untrusted evidence helper" "$out"; then
		pass "MED-25 early failure never invokes an untrusted helper"
	else
		cat "$out" >&2 || true
		fail "MED-25 early failure never invokes an untrusted helper"
	fi

	local stamp_marker="$base/stamp.marker"
	local stamp_out="$base/write-stamp.log" stamp_rc=0
	rm -f "$marker" "$stamp_marker" "$base/evidence/live-deploy.json"
	(
		# shellcheck disable=SC2030,SC2031
		export TERALAB_TEST_MODE=1 TMPDIR="$A1_BASE/tmp" A1_MARKER="$stamp_marker"
		# shellcheck disable=SC1091,SC2034
		source "$REPO/scripts/deploy-local.sh"
		SOURCE="$base/valid"
		SOURCE_OWNER="$(id -un)"
		EVIDENCE_PY="$base/untrusted.py"
		EVIDENCE_DIR="$base/evidence"
		STAMP="$EVIDENCE_DIR/live-deploy.json"
		COMMIT=0000000000000000000000000000000000000000
		BRANCH=main
		VERSION=1.6.0
		DRY_RUN=0
		write_stamp
	) >"$stamp_out" 2>&1 || stamp_rc=$?
	if [ "$stamp_rc" -ne 0 ] && [ ! -e "$stamp_marker" ] &&
		[ ! -e "$base/evidence/live-deploy.json" ] &&
		grep -Fq "not validated" "$stamp_out"; then
		pass "MED-25 unvalidated helper cannot write a pass stamp"
	else
		cat "$stamp_out" >&2 || true
		fail "MED-25 unvalidated helper cannot write a pass stamp"
	fi

	a1_make_deploy_fixture "buildfail" buildfail
	local build_out="$A1_BASE/deploy-buildfail.log" build_rc=0
	a1_run_deploy_fixture "$A1_BASE/deploy-buildfail" "$build_out" || build_rc=$?
	if [ "$build_rc" -ne 0 ] &&
		[ ! -e "$A1_BASE/deploy-buildfail/marker" ] &&
		[ -f "$A1_BASE/deploy-buildfail/evidence/deploy-$(cat "$A1_BASE/deploy-buildfail/head")-failed.json" ] &&
		grep -Fq "the package build failed" "$build_out" &&
		! grep -Eq '^systemctl	(stop|start|restart)|^apt-get	' "$A1_BASE/deploy-buildfail/calls"; then
		pass "MED-25 changed helper is not invoked on build failure"
	else
		cat "$build_out" >&2 || true
		fail "MED-25 changed helper is not invoked on build failure (rc=$build_rc)"
	fi

	a1_make_deploy_fixture "mutate" mutate
	local mutate_out="$A1_BASE/deploy-mutate.log" mutate_rc=0
	a1_run_deploy_fixture "$A1_BASE/deploy-mutate" "$mutate_out" || mutate_rc=$?
	if [ "$mutate_rc" -ne 0 ] &&
		[ ! -e "$A1_BASE/deploy-mutate/marker" ] &&
		grep -Fq "evidence helper changed during the build" "$mutate_out" &&
		! grep -Eq '^systemctl	(stop|start|restart)|^apt-get	' "$A1_BASE/deploy-mutate/calls"; then
		pass "MED-25 helper changed during the build is refused before install"
	else
		cat "$mutate_out" >&2 || true
		fail "MED-25 helper changed during the build is refused before install (rc=$mutate_rc)"
	fi
}

a1_test_med26() {
	local base="$A1_BASE/m26"
	local repo="$base/repo" head tree out rc
	rm -rf -- "$base"
	mkdir -p "$base"
	for tree in packaging api ui agent html docs helper; do
		mkdir -p "$repo/$tree"
		printf 'tracked %s\n' "$tree" >"$repo/$tree/tracked.txt"
		chmod 0644 "$repo/$tree/tracked.txt"
	done
	mkdir -p "$repo/scripts/lib"
	cp "$REPO/scripts/deploy-local.sh" "$repo/scripts/deploy-local.sh"
	cp "$REPO/scripts/lib/live_evidence.py" "$repo/scripts/lib/live_evidence.py"
	cp "$REPO/.gitignore" "$repo/.gitignore"
	chmod 0755 "$repo" "$repo/scripts" "$repo/scripts/lib"
	chmod 0755 "$repo/scripts/deploy-local.sh"
	chmod 0644 "$repo/scripts/lib/live_evidence.py" "$repo/.gitignore"
	printf '1.6.0\n' >"$repo/TERALAB_VERSION"
	chmod 0644 "$repo/TERALAB_VERSION"
	git -C "$repo" init -q -b main
	git -C "$repo" config user.email "a1@example.invalid"
	git -C "$repo" config user.name "A1 workflow test"
	git -C "$repo" config commit.gpgsign false
	git -C "$repo" add -A
	git -C "$repo" commit -qm "A1 inputs fixture"
	head="$(git -C "$repo" rev-parse HEAD)"
	local args=(
		--dry-run
		--source "$repo"
		--root "$base/root"
		--data "$base/data"
		--stamp "$A1_BASE/evidence/live-deploy.json"
		--backup-dir "$base/backups"
		--evidence-dir "$A1_BASE/evidence"
		--expected-commit "$head"
	)
	expect_ok "MED-26 clean build inputs are accepted" bash "$repo/scripts/deploy-local.sh" "${args[@]}"

	for tree in packaging api ui agent html docs helper; do
		printf 'untracked\n' >"$repo/$tree/untracked-a1.txt"
		if bash "$repo/scripts/deploy-local.sh" "${args[@]}" >"$log_file" 2>&1; then
			fail "MED-26 untracked input in $tree/ is refused"
		fi
		if ! grep -Fq "untracked build-relevant" "$log_file"; then
			cat "$log_file" >&2
			fail "MED-26 untracked input in $tree/ is refused"
		fi
		rm -f -- "$repo/$tree/untracked-a1.txt"
		pass "MED-26 untracked input in $tree/ is refused"
	done

	for tree in html docs helper; do
		: >"$repo/$tree/ignored-a1.log"
		expect_failure "MED-26 ignored input in $tree/ is refused" \
			"untracked build-relevant" bash "$repo/scripts/deploy-local.sh" "${args[@]}"
		rm -f -- "$repo/$tree/ignored-a1.log"
	done

	mkdir -p "$repo/api/vendor" "$repo/api/.phpstan-cache" "$repo/ui/dist"
	printf '<?php\n' >"$repo/api/vendor/generated.php"
	printf 'cache\n' >"$repo/api/.phpstan-cache/cache.dat"
	printf 'built\n' >"$repo/ui/dist/index.html"
	expect_ok "MED-26 explicit generated artifacts are allowed" \
		bash "$repo/scripts/deploy-local.sh" "${args[@]}"
	rm -rf "$repo/api/vendor" "$repo/api/.phpstan-cache" "$repo/ui/dist"

	a1_make_deploy_fixture "untracked-html" untracked-html
	out="$A1_BASE/deploy-untracked-html.log"
	rc=0
	a1_run_deploy_fixture "$A1_BASE/deploy-untracked-html" "$out" || rc=$?
	if [ "$rc" -ne 0 ] &&
		grep -Fq "untracked build-relevant" "$out" &&
		grep -Fq "untracked-during-build.php" "$out" &&
		! grep -Eq '^systemctl	(stop|start|restart)|^apt-get	' "$A1_BASE/deploy-untracked-html/calls"; then
		pass "MED-26 untracked html created during the build is refused before install"
	else
		cat "$out" >&2 || true
		fail "MED-26 untracked html created during the build is refused before install (rc=$rc)"
	fi
}

a1_write_rollback_shims() {
	local rb="$1"
	cat >"$rb/bin/id" <<'SH'
#!/bin/sh
if [ "$#" -eq 1 ] && [ "$1" = "-u" ]; then
	printf '0\n'
	exit 0
fi
if [ "$#" -eq 1 ] && [ "$1" = "-g" ]; then
	printf '0\n'
	exit 0
fi
exec /usr/bin/id "$@"
SH
	cat >"$rb/bin/stat" <<'SH'
#!/usr/bin/env bash
if [ "${1:-}" = "-c" ] && [ "${2:-}" = "%u" ] &&
	[ "${*: -1}" = "${A1_RB_ARCHIVE:-}" ]; then
	printf '0\n'
	exit 0
fi
exec /usr/bin/stat "$@"
SH
	cat >"$rb/bin/systemctl" <<'SH'
#!/usr/bin/env bash
printf 'systemctl\t%s\n' "$*" >>"${A1_RB_CALLS:-/dev/null}"
exit 0
SH
	cat >"$rb/bin/mv" <<'SH'
#!/usr/bin/env bash
printf 'mv\t%s\n' "$*" >>"${A1_RB_CALLS:-/dev/null}"
args=("$@")
if [ "${args[0]:-}" = "--" ]; then
	args=("${args[@]:1}")
fi
src="${args[0]:-}"
dst="${args[${#args[@]}-1]:-}"
if [ "${A1_RB_FAIL_SWAP:-0}" = "1" ] && [ "$dst" = "${A1_RB_ROOT:-}" ] &&
	[[ "$src" == *".teralab-rollback."* ]]; then
	exit 1
fi
exec /usr/bin/mv "$@"
SH
	chmod 0755 "$rb/bin/id" "$rb/bin/stat" "$rb/bin/systemctl" "$rb/bin/mv"
}

a1_make_rollback_fixture() {
	local rb="$1"
	rm -rf -- "$rb"
	mkdir -p "$rb/root/sub" "$rb/data/labs/lab-1" "$rb/backups" \
		"$rb/evidence" "$rb/bin"
	chmod 0755 "$rb" "$rb/root" "$rb/root/sub" "$rb/data" \
		"$rb/data/labs" "$rb/data/labs/lab-1" "$rb/backups" \
		"$rb/evidence" "$rb/bin"
	printf 'old-marker\n' >"$rb/root/marker"
	printf 'old-site-config\n' >"$rb/root/sub/site.conf"
	printf 'old-exec\n' >"$rb/root/tool.sh"
	printf 'old-only\n' >"$rb/root/old-only.txt"
	printf 'precious-data\n' >"$rb/data/precious.txt"
	printf 'lab-state\n' >"$rb/data/labs/lab-1/state.txt"
	chmod 0644 "$rb/root/marker" "$rb/root/old-only.txt" \
		"$rb/data/precious.txt" "$rb/data/labs/lab-1/state.txt"
	chmod 0640 "$rb/root/sub/site.conf"
	chmod 0755 "$rb/root/tool.sh"
	a1_write_rollback_shims "$rb"
	/usr/bin/tar -czf "$rb/backups/code.tgz" -C / "${rb#/}/root"
	chmod 0600 "$rb/backups/code.tgz"
}

a1_run_rollback() {
	local rb="$1" archive="$2" out="$3" fail_swap="${4:-0}" rc=0
	: >"$rb/calls"
	(
		# shellcheck disable=SC2030,SC2031
		export PATH="$rb/bin:$PATH" TERALAB_TEST_MODE=1 A1_RB_ARCHIVE="$archive"
		# shellcheck disable=SC2030,SC2031
		export A1_RB_CALLS="$rb/calls" A1_RB_ROOT="$rb/root"
		export A1_RB_FAIL_SWAP="$fail_swap"
		# shellcheck disable=SC1091,SC2034
		source "$REPO/scripts/deploy-local.sh"
		ROOT="$rb/root"
		DATA="$rb/data"
		BACKUP_DIR="$rb/backups"
		EVIDENCE_DIR="$rb/evidence"
		STAMP="$rb/evidence/live-deploy.json"
		DEFAULT_ROOT="$rb/root"
		DEFAULT_BACKUP_DIR="$rb/backups"
		SYSTEMCTL="$rb/bin/systemctl"
		TAR="/usr/bin/tar"
		DRY_RUN=0
		ROLLBACK="$archive"
		do_rollback
	) >"$out" 2>&1 || rc=$?
	return "$rc"
}

a1_test_med28() {
	local rb="$A1_BASE/rollback-success"
	local out archive rc=0
	a1_make_rollback_fixture "$rb"
	archive="$rb/backups/code.tgz"
	printf 'new-marker\n' >"$rb/root/marker"
	printf 'new-site-config\n' >"$rb/root/sub/site.conf"
	chmod 0777 "$rb/root/sub/site.conf"
	printf 'newly-added\n' >"$rb/root/newly-added.txt"
	mkdir -p "$rb/root/extra"
	printf 'extra\n' >"$rb/root/extra/file.txt"
	rm -f "$rb/root/old-only.txt"
	out="$A1_BASE/rollback-success.log"
	a1_run_rollback "$rb" "$archive" "$out" || rc=$?
	local site_mode=""
	[ -f "$rb/root/sub/site.conf" ] && site_mode="$(stat -c %a "$rb/root/sub/site.conf")"
	if [ "$rc" -eq 0 ] &&
		[ "$(cat "$rb/root/marker")" = "old-marker" ] &&
		[ "$(cat "$rb/root/sub/site.conf")" = "old-site-config" ] &&
		[ "$site_mode" = "640" ] &&
		[ "$(stat -c %a "$rb/root/tool.sh")" = "755" ] &&
		[ "$(cat "$rb/root/old-only.txt")" = "old-only" ] &&
		[ ! -e "$rb/root/newly-added.txt" ] &&
		[ ! -e "$rb/root/extra/file.txt" ] &&
		[ "$(cat "$rb/data/precious.txt")" = "precious-data" ] &&
		[ "$(cat "$rb/data/labs/lab-1/state.txt")" = "lab-state" ] &&
		[ -z "$(find "$rb" -maxdepth 1 -name '.teralab-rollback*' -print -quit)" ] &&
		[ ! -e "$rb/evidence/live-deploy.json" ] &&
		! find "$rb/evidence" -mindepth 1 -print -quit | grep -q . &&
		[ "$(awk -F'\t' '$1=="systemctl" {print $2}' "$rb/calls" | paste -sd '|' -)" = \
			"start php8.4-fpm|start apache2|restart teralab-agent|is-active --quiet teralab-agent|is-active --quiet apache2|is-active --quiet php8.4-fpm" ]; then
		pass "MED-28 rollback replaces the tree cleanly and preserves data"
	else
		cat "$out" >&2 || true
		fail "MED-28 rollback replaces the tree cleanly and preserves data (rc=$rc, mode=$site_mode)"
	fi

	local fail_rb="$A1_BASE/rollback-swap"
	local fail_out="$A1_BASE/rollback-swap.log"
	local fail_rc=0 retry_rc=0
	a1_make_rollback_fixture "$fail_rb"
	printf 'new-marker\n' >"$fail_rb/root/marker"
	printf 'newly-added\n' >"$fail_rb/root/newly-added.txt"
	a1_run_rollback "$fail_rb" "$fail_rb/backups/code.tgz" "$fail_out" 1 || fail_rc=$?
	if [ "$fail_rc" -ne 0 ] &&
		[ "$(cat "$fail_rb/root/marker")" = "new-marker" ] &&
		[ "$(cat "$fail_rb/root/newly-added.txt")" = "newly-added" ] &&
		[ "$(cat "$fail_rb/data/precious.txt")" = "precious-data" ] &&
		[ -z "$(find "$fail_rb" -maxdepth 1 -name '.teralab-rollback*' -print -quit)" ] &&
		grep -Fq "swap failed" "$fail_out"; then
		pass "MED-28 failed swap leaves the previous tree intact"
	else
		cat "$fail_out" >&2 || true
		fail "MED-28 failed swap leaves the previous tree intact (rc=$fail_rc)"
	fi
	a1_run_rollback "$fail_rb" "$fail_rb/backups/code.tgz" \
		"$A1_BASE/rollback-retry.log" || retry_rc=$?
	if [ "$retry_rc" -eq 0 ] &&
		[ "$(cat "$fail_rb/root/marker")" = "old-marker" ] &&
		[ ! -e "$fail_rb/root/newly-added.txt" ] &&
		[ "$(cat "$fail_rb/data/precious.txt")" = "precious-data" ]; then
		pass "MED-28 rollback succeeds on retry after a failed swap"
	else
		cat "$A1_BASE/rollback-retry.log" >&2 || true
		fail "MED-28 rollback succeeds on retry after a failed swap (rc=$retry_rc)"
	fi

	local link_rb="$A1_BASE/rollback-link"
	local link_rc=0
	a1_make_rollback_fixture "$link_rb"
	ln -s "$link_rb/backups/code.tgz" "$link_rb/backups/link.tgz"
	a1_run_rollback "$link_rb" "$link_rb/backups/link.tgz" \
		"$A1_BASE/rollback-link.log" || link_rc=$?
	if [ "$link_rc" -ne 0 ] &&
		grep -Fq "rollback archive must not be a symlink" "$A1_BASE/rollback-link.log" &&
		[ "$(cat "$link_rb/root/marker")" = "old-marker" ]; then
		pass "MED-28 symlinked rollback archives remain refused"
	else
		cat "$A1_BASE/rollback-link.log" >&2 || true
		fail "MED-28 symlinked rollback archives remain refused (rc=$link_rc)"
	fi

	local mode_rb="$A1_BASE/rollback-mode"
	local mode_rc=0
	a1_make_rollback_fixture "$mode_rb"
	chmod 0666 "$mode_rb/backups/code.tgz"
	a1_run_rollback "$mode_rb" "$mode_rb/backups/code.tgz" \
		"$A1_BASE/rollback-mode.log" || mode_rc=$?
	if [ "$mode_rc" -ne 0 ] &&
		grep -Fq "rollback archive must not be group or world writable" "$A1_BASE/rollback-mode.log" &&
		[ "$(cat "$mode_rb/root/marker")" = "old-marker" ]; then
		pass "MED-28 writable rollback archives remain refused"
	else
		cat "$A1_BASE/rollback-mode.log" >&2 || true
		fail "MED-28 writable rollback archives remain refused (rc=$mode_rc)"
	fi

	local link_escape_rb="$A1_BASE/rollback-link-escape"
	local link_escape_rc=0
	a1_make_rollback_fixture "$link_escape_rb"
	python3 - "$link_escape_rb" <<'PY'
import sys
import tarfile

rb = sys.argv[1]
root_rel = rb.lstrip("/") + "/root"
source = rb + "/backups/code.tgz"
target = rb + "/backups/escaping-link.tgz"
with tarfile.open(source, "r:gz") as src, tarfile.open(target, "w:gz") as dst:
    for member in src.getmembers():
        payload = src.extractfile(member) if member.isfile() else None
        dst.addfile(member, payload)
    link = tarfile.TarInfo(root_rel + "/escape-link")
    link.type = tarfile.SYMTYPE
    link.linkname = "/etc/passwd"
    dst.addfile(link)
PY
	chmod 0600 "$link_escape_rb/backups/escaping-link.tgz"
	a1_run_rollback "$link_escape_rb" "$link_escape_rb/backups/escaping-link.tgz" \
		"$A1_BASE/rollback-link-escape.log" || link_escape_rc=$?
	if [ "$link_escape_rc" -ne 0 ] &&
		grep -Fq "refusing rollback symlink outside" "$A1_BASE/rollback-link-escape.log" &&
		[ "$(cat "$link_escape_rb/root/marker")" = "old-marker" ] &&
		[ -z "$(find "$link_escape_rb" -maxdepth 1 -name '.teralab-rollback*' -print -quit)" ]; then
		pass "MED-28 escaping rollback links are refused before extraction"
	else
		cat "$A1_BASE/rollback-link-escape.log" >&2 || true
		fail "MED-28 escaping rollback links are refused before extraction (rc=$link_escape_rc)"
	fi
}

a1_test_med25
a1_test_med26
a1_test_med28

# 15. A2 installer and build boundary suite.
expect_ok "A2 installer and build boundary safety" \
	bash "$REPO/tests/ci/swarm-install-safety.sh"

printf 'workflow tool tests: PASS\n'
