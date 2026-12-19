#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Unit and negative tests for the pre-merge workflow tooling.
#
# No root, network, Docker, or live TeraLab host is required. Every test runs
# inside a temporary directory that is removed on exit. CI also checks the Node
# E2E syntax separately; this file covers the shell tools only.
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
# The deploy helper refuses a group/world-writable helper. Make the fixture
# mode deterministic instead of inheriting the developer's umask.
chmod 0644 "$TMP_REPO/scripts/live-check.sh" "$TMP_REPO/scripts/deploy-local.sh"
cp "$REPO/scripts/lib/live_evidence.py" "$TMP_REPO/scripts/lib/live_evidence.py"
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

printf 'workflow tool tests: PASS\n'
