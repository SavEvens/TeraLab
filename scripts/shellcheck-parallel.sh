#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Run ShellCheck over the given files with one ShellCheck process per file.
#
# ShellCheck 0.10 is markedly slower when a large file list is passed to one
# process than when the same files are checked separately. Running the files
# through a bounded parallel pool keeps each invocation small and uses the
# available cores without changing the files that are checked or the exit
# status contract (non-zero when any file fails).
#
# Usage: scripts/shellcheck-parallel.sh FILE...
#
# TERALAB_SHELLCHECK_JOBS (or TERALAB_TEST_JOBS) overrides the worker count.
set -Eeuo pipefail

if [ "$#" -eq 0 ]; then
	exit 0
fi

jobs="${TERALAB_SHELLCHECK_JOBS:-${TERALAB_TEST_JOBS:-}}"
if [ -z "$jobs" ]; then
	if command -v nproc >/dev/null 2>&1; then
		jobs="$(nproc)"
	else
		jobs=4
	fi
	[ "$jobs" -gt 4 ] && jobs=4
fi
case "$jobs" in
	''|*[!0-9]*) jobs=1 ;;
esac
[ "$jobs" -ge 1 ] || jobs=1
if [ "$jobs" -gt "$#" ]; then
	jobs="$#"
fi

# -n 1 keeps every ShellCheck invocation to one file; -P bounds the pool.
# Shim trees source sibling helpers by runtime path, so use -x only there;
# following sources for every file would re-analyse shared libraries per file.
# shellcheck disable=SC2016 # the inner script is intentionally single-quoted.
printf '%s\0' "$@" | xargs -0 -P "$jobs" -n 1 bash -c '
	file="$1"
	case "$file" in
		*/shims/*) shellcheck -x "$file" ;;
		*) shellcheck "$file" ;;
	esac
' bash
