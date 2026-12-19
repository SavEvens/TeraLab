#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Lint every tracked PHP file, excluding the documented baseline allowlist.
set -Eeuo pipefail

cd "$(dirname "$0")/.."

allowlist="tests/ci/php-lint-allowlist.txt"
[ -f "$allowlist" ] || {
	printf 'missing allowlist: %s\n' "$allowlist" >&2
	exit 1
}

command -v php >/dev/null 2>&1 || {
	printf 'php is not installed\n' >&2
	exit 1
}

declare -A allowlisted=()
while IFS= read -r line || [ -n "$line" ]; do
	[ -n "$line" ] || continue
	allowlisted["$line"]=1
done <"$allowlist"

# PHP 8.4 `php -l` accepts several files and reports every failure, so lint in
# bounded batches instead of starting one interpreter per file. Prefix paths
# with ./ so a tracked name beginning with '-' is never parsed as a PHP flag;
# `php -l -- ...` must not be used because this PHP reads stdin for `--`.
BATCH_MAX_FILES=128
BATCH_MAX_BYTES=32768
batch=()
batch_bytes=0
checked=0
failed=0

lint_batch() {
	local output="" rc=0
	[ "${#batch[@]}" -gt 0 ] || return 0
	output="$(php -l "${batch[@]}" 2>&1)" || rc=$?
	if [ "$rc" -ne 0 ]; then
		# Keep all errors; drop only the per-file "No syntax errors" chatter.
		printf '%s\n' "$output" | awk '!/^No syntax errors detected in /' >&2
		failed=1
	fi
	batch=()
	batch_bytes=0
}

while IFS= read -r -d '' file; do
	[ -n "$file" ] || continue
	if [ -n "${allowlisted["$file"]:-}" ]; then
		continue
	fi
	checked=$((checked + 1))
	safe="./$file"
	if [ "${#batch[@]}" -gt 0 ] &&
		{ [ "${#batch[@]}" -ge "$BATCH_MAX_FILES" ] ||
			[ $((batch_bytes + ${#safe} + 1)) -gt "$BATCH_MAX_BYTES" ]; }; then
		lint_batch
	fi
	batch+=("$safe")
	batch_bytes=$((batch_bytes + ${#safe} + 1))
done < <(git ls-files -z -- '*.php')
lint_batch

if [ "$failed" -ne 0 ]; then
	printf 'PHP lint failed\n' >&2
	exit 1
fi

printf 'PHP lint OK (%d files checked, allowlisted baseline failures excluded)\n' "$checked"
