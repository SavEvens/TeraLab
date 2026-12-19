#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Regression tests for the root-file allowlist in
# scripts/check-artifact-policy.sh.
#
# README was renamed to README.md (commit 0a7a9743) but the allowlist
# still named the stale `README` entry, so `check-artifact-policy.sh
# --tracked` failed on the tracked README.md. The policy must accept
# README.md, must not keep the stale entry once README no longer
# exists, and must still reject other unexpected root files.
#
# Run from the repository root:
#   bash tests/ci/artifact-policy-test.sh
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

# The tracked tree must pass the policy.
if ! output="$("$REPO/scripts/check-artifact-policy.sh" --tracked 2>&1)"; then
	printf '%s\n' "$output" >&2
	fail "check-artifact-policy.sh --tracked fails on the tracked tree"
fi
case "$output" in
	*"artifact policy OK"*) pass "tracked tree passes artifact policy" ;;
	*) fail "unexpected artifact policy output: $output" ;;
esac

# The allowlist must name README.md.
if grep -q 'README\.md' "$REPO/scripts/check-artifact-policy.sh"; then
	pass "allowlist includes README.md"
else
	fail "allowlist does not include README.md"
fi

# The MCP user documentation path is intentionally public.
if grep -q 'docs/MCP\.md' "$REPO/scripts/check-artifact-policy.sh"; then
	pass "allowlist includes docs/MCP.md"
else
	fail "allowlist does not include docs/MCP.md"
fi

# The AI assistant user documentation path is intentionally public.
if grep -q 'docs/AI-ASSISTANT\.md' "$REPO/scripts/check-artifact-policy.sh"; then
	pass "allowlist includes docs/AI-ASSISTANT.md"
else
	fail "allowlist does not include docs/AI-ASSISTANT.md"
fi

# And the allowlisted paths are accepted by the policy itself.
if docs_scratch="$WORK/docs-repo" && mkdir -p "$docs_scratch/scripts" "$docs_scratch/docs" &&
	cp "$REPO/scripts/check-artifact-policy.sh" "$docs_scratch/scripts/check-artifact-policy.sh" &&
	printf 'mcp docs\n' >"$docs_scratch/docs/MCP.md" &&
	printf 'ai assistant docs\n' >"$docs_scratch/docs/AI-ASSISTANT.md" &&
	git -C "$docs_scratch" init -q && git -C "$docs_scratch" add -A &&
	output="$("$docs_scratch/scripts/check-artifact-policy.sh" --tracked 2>&1)"; then
	case "$output" in
		*"artifact policy OK"*) pass "docs/MCP.md and docs/AI-ASSISTANT.md accepted by artifact policy" ;;
		*) fail "docs/MCP.md/docs/AI-ASSISTANT.md policy check failed: $output" ;;
	esac
else
	fail "docs/MCP.md/docs/AI-ASSISTANT.md scratch policy check failed"
fi

# With README gone, the stale standalone README entry must be removed.
if [ ! -e "$REPO/README" ]; then
	if grep -qE '\|README\|' "$REPO/scripts/check-artifact-policy.sh"; then
		fail "stale README allowlist entry remains although README no longer exists"
	fi
	pass "stale README allowlist entry removed"
fi

# Negative test in a scratch repository: README.md is accepted while an
# unexpected root file is still rejected.
scratch="$WORK/repo"
mkdir -p "$scratch/scripts"
cp "$REPO/scripts/check-artifact-policy.sh" "$scratch/scripts/check-artifact-policy.sh"
printf 'readme\n' >"$scratch/README.md"
printf 'license\n' >"$scratch/LICENSE"
printf 'stray\n' >"$scratch/UNEXPECTED-ROOT.txt"
git -C "$scratch" init -q
git -C "$scratch" add -A

set +e
output="$("$scratch/scripts/check-artifact-policy.sh" --tracked 2>&1)"
status=$?
set -e

if [ "$status" -eq 0 ]; then
	fail "scratch policy accepted the unexpected root file"
fi
case "$output" in
	*"unexpected repository path: UNEXPECTED-ROOT.txt"*)
		pass "unexpected root file still rejected" ;;
	*)
		printf '%s\n' "$output" >&2
		fail "scratch policy did not reject UNEXPECTED-ROOT.txt" ;;
esac
case "$output" in
	*"unexpected repository path: README.md"*)
		printf '%s\n' "$output" >&2
		fail "scratch policy rejected tracked README.md" ;;
	*) pass "README.md accepted in scratch repository" ;;
esac

printf 'artifact-policy-test: PASS\n'
