#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 7 fixture and reporting helpers for the test-all/CI meta-tests.
#
# Source this file from a phase 7 case script; do not execute it. It builds a
# throw-away checkout that contains a copy of scripts/test-all.sh plus fake
# suites and a fake toolchain, so the gate runner is exercised without touching
# the real repository, the real toolchains, root, the network, or Docker.
#
# The only edit applied to the copied runner is its toolchain PATH assignment:
# the copy resolves php/composer/go/gofmt/node/npm/git/python3/shellcheck from
# the fake tool directory, and everything else from a small allowlist of
# coreutils. That makes "missing prerequisite" and "shellcheck absent" cases
# deterministic on any host. P7-MODE-001 asserts the copy differs from the
# tracked script in that single line and nothing else.
set -u

P7_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
P7_STUB="$P7_DIR/stub.sh"
P7_N="${P7_BASE:-0}"
# Set by p7_gate and read by every case script.
# shellcheck disable=SC2034
P7_RC=0

# ---------------------------------------------------------------------------
# TAP emission with one continuous numbering across the three case scripts.
# Each script is started with P7_BASE set to the number of cases before it.
# ---------------------------------------------------------------------------
p7_ok() {
	P7_N=$((P7_N + 1))
	printf 'ok %d - %s\n' "$P7_N" "$*"
}

p7_fail() {
	P7_N=$((P7_N + 1))
	printf 'not ok %d - %s\n' "$P7_N" "$*"
}

# ---------------------------------------------------------------------------
# Fixture construction
# ---------------------------------------------------------------------------
# Rewrite only the toolchain PATH assignment of the copied runner. If the line
# cannot be found the copy is removed, so a stale fixture can never fall back to
# the real toolchain: a gate run against a missing runner fails loudly.
p7_rewrite_path() {
	local file="$1" tmp="$1.new"
	# The single quotes keep $HOME and ${...} literal in the pattern/replacement.
	# shellcheck disable=SC2016
	sed -E \
		's|^PATH="\$HOME/\.local/go/bin:\$HOME/\.local/node/bin:[^"]*"$|PATH="${TERALAB_P7_TOOL_BIN:?}:${TERALAB_P7_CORE_BIN:?}"|' \
		"$file" >"$tmp"
	# shellcheck disable=SC2016
	if ! grep -qxF 'PATH="${TERALAB_P7_TOOL_BIN:?}:${TERALAB_P7_CORE_BIN:?}"' "$tmp"; then
		printf 'phase7: cannot rewrite the toolchain PATH line in %s\n' "$file" >&2
		rm -f "$tmp" "$file"
		return 1
	fi
	mv "$tmp" "$file"
}

p7_build_fixture() {
	local dest="$1"
	shift
	local omit=" $* "
	local util path tool suite

	rm -rf -- "$dest"
	mkdir -p "$dest/repo/scripts" "$dest/repo/api/vendor/bin" \
		"$dest/repo/agent" "$dest/repo/helper" "$dest/repo/ui/node_modules" \
		"$dest/repo/tests/ci" \
		"$dest/tools" "$dest/core" "$dest/home" "$dest/data" "$dest/tmp" \
		"$dest/attempts"

	# Coreutils allowlist. Deliberately excludes php, composer, go, node, npm,
	# git, python3, and shellcheck so the fake toolchain is authoritative.
	for util in bash sh env dirname basename mktemp mkdir cat tee tail head rm \
		cp mv ln chmod id date grep sed awk tr wc sort uniq find xargs cut \
		touch true false readlink expr seq sleep ls stat; do
		path="$(command -v "$util" 2>/dev/null)" || continue
		ln -sfn "$path" "$dest/core/$util"
	done

	for tool in php composer go gofmt node npm git python3 shellcheck; do
		case "$omit" in
			*" $tool "*) continue ;;
		esac
		cp "$P7_STUB" "$dest/tools/$tool"
		chmod 0755 "$dest/tools/$tool"
	done

	# The gate prepends $HOME/.local/{go,node}/bin for the stability suites, so
	# the fake toolchain must win there too even on a host with real toolchains.
	mkdir -p "$dest/home/.local/node/bin" "$dest/home/.local/go/bin"
	for tool in node npm; do
		case "$omit" in
			*" $tool "*) continue ;;
		esac
		cp "$P7_STUB" "$dest/home/.local/node/bin/$tool"
		chmod 0755 "$dest/home/.local/node/bin/$tool"
	done
	for tool in go gofmt; do
		case "$omit" in
			*" $tool "*) continue ;;
		esac
		cp "$P7_STUB" "$dest/home/.local/go/bin/$tool"
		chmod 0755 "$dest/home/.local/go/bin/$tool"
	done

	cp "$CI_REPO/scripts/test-all.sh" "$dest/repo/scripts/test-all.sh"
	if ! p7_rewrite_path "$dest/repo/scripts/test-all.sh"; then
		return 1
	fi
	cp "$CI_REPO/scripts/shellcheck-parallel.sh" \
		"$dest/repo/scripts/shellcheck-parallel.sh"
	chmod 0755 "$dest/repo/scripts/shellcheck-parallel.sh"

	for suite in check-artifact-policy check-licence-headers check-secrets \
		php-lint check-install-perms; do
		cp "$P7_STUB" "$dest/repo/scripts/$suite.sh"
		chmod 0755 "$dest/repo/scripts/$suite.sh"
	done

	cp "$P7_STUB" "$dest/repo/api/vendor/bin/phpstan"
	chmod 0755 "$dest/repo/api/vendor/bin/phpstan"
	: >"$dest/repo/api/vendor/autoload.php"
	: >"$dest/repo/api/phpstan.neon"
	# test-all.sh requires the separate capture-helper module as a gate
	# prerequisite; a throwaway empty go.mod is enough for the fixture.
	: >"$dest/repo/helper/go.mod"

	cp "$P7_STUB" "$dest/repo/tests/ci/workflow-tools.sh"
	chmod 0755 "$dest/repo/tests/ci/workflow-tools.sh"
	cp "$P7_STUB" "$dest/repo/tests/ci/run-all.sh"
	chmod 0755 "$dest/repo/tests/ci/run-all.sh"
	cp "$P7_STUB" "$dest/repo/tests/ci/artifact-policy-test.sh"
	chmod 0755 "$dest/repo/tests/ci/artifact-policy-test.sh"
	: >"$dest/repo/tests/ci/live_evidence_test.py"
	: >"$dest/repo/tests/ci/live-mjs.test.mjs"
	: >"$dest/repo/tests/ci/vendored-libs.test.mjs"
	mkdir -p "$dest/repo/tests/legacy-ui"
	: >"$dest/repo/tests/legacy-ui/escape-html.test.mjs"
	: >"$dest/repo/tests/legacy-ui/xss-sites.test.mjs"

	return 0
}

# Run the fixture gate. The exit status lands in P7_RC; the function itself
# always succeeds so a case body can keep running under `set +e`.
p7_gate() {
	local out="$1" fix="$2"
	shift 2
	local -a envs=(
		"PATH=$fix/core"
		"HOME=$fix/home"
		"LC_ALL=C"
		"TMPDIR=$fix/tmp"
		"TERALAB_P7_TOOL_BIN=$fix/tools"
		"TERALAB_P7_CORE_BIN=$fix/core"
		"TERALAB_P7_CALLS=$fix/calls.log"
		"TERALAB_P7_ATTEMPTS=$fix/attempts"
		"TERALAB_DATA_DIR=${P7_DATA_DIR:-$fix/data}"
	)
	if [ -n "${P7_FAIL:-}" ]; then
		envs+=("TERALAB_P7_FAIL=$P7_FAIL")
	fi
	if [ -n "${P7_FLAKY:-}" ]; then
		envs+=("TERALAB_P7_FLAKY=$P7_FLAKY")
	fi
	mkdir -p "$fix/tmp" "$fix/attempts" "$fix/data"
	: >"$fix/calls.log"
	P7_RC=0
	# shellcheck disable=SC2034
	ci_run_with_timeout 120 env -i "${envs[@]}" \
		bash "$fix/repo/scripts/test-all.sh" "$@" >"$out" 2>&1 || P7_RC=$?
	return 0
}

# Read the first non-empty value for one key out of the p7-probe lines.
p7_probe() {
	awk -v key="$2" '
		$1 == "p7-probe" {
			for (i = 2; i <= NF; i++) {
				eq = index($i, "=")
				if (!eq) continue
				if (substr($i, 1, eq - 1) != key) continue
				value = substr($i, eq + 1)
				if (value != "") { print value; exit }
			}
		}' "$1"
}

p7_calls_has() {
	grep -Fq -- "$2" "$1/calls.log"
}

p7_paths() {
	( cd "$1" && find . -print | LC_ALL=C sort )
}

p7_hashes() {
	( cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum )
}
