#!/bin/bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 7 fake tool / fake suite stub.
#
# The phase 7 fixture copies this file to $fixture/tools/<tool> for the
# toolchain (php, composer, go, gofmt, node, npm, git, python3, shellcheck) and
# to $fixture/repo/scripts/<suite>.sh for the project scripts the gate invokes.
# The file name decides the identity, so one implementation covers both.
#
# Behaviour:
#   - appends "<name>\t<argv>" to $TERALAB_P7_CALLS when set;
#   - prints one p7-probe line to stderr (never stdout, so `gofmt -l .` stays
#     empty and a passing probe cannot be mistaken for unformatted files);
#   - exits 1 when the name/argv matches the comma-separated TERALAB_P7_FAIL
#     list ("composer" or "composer:test" style);
#   - exits 1 on the first matching call of TERALAB_P7_FLAKY (retry tests);
#   - never reads, writes, or execs anything outside the fixture.
set -u

name="${0##*/}"
argv="$*"
rc=0

if [ -n "${TERALAB_P7_CALLS:-}" ]; then
	printf '%s\t%s\n' "$name" "$argv" >>"$TERALAB_P7_CALLS"
fi

# p7_matches LIST TOOL ARGV
p7_matches() {
	local list="$1" tool="$2" args="$3" token tn tm
	local IFS=,
	[ -n "$list" ] || return 1
	for token in $list; do
		[ -n "$token" ] || continue
		tn="$token"
		tm=""
		case "$token" in
			*:*) tn="${token%%:*}"; tm="${token#*:}" ;;
		esac
		if [ "$tn" != "$tool" ] && [ "$tn" != "${tool%.sh}" ]; then
			continue
		fi
		if [ -z "$tm" ]; then
			return 0
		fi
		case "$args" in
			*"$tm"*) return 0 ;;
		esac
	done
	return 1
}

if p7_matches "${TERALAB_P7_FAIL:-}" "$name" "$argv"; then
	rc=1
fi

if [ -n "${TERALAB_P7_ATTEMPTS:-}" ] &&
	p7_matches "${TERALAB_P7_FLAKY:-}" "$name" "$argv"; then
	key="$(printf '%s' "$name" | tr -c 'A-Za-z0-9.-' '_')"
	count_file="$TERALAB_P7_ATTEMPTS/$key.count"
	n=0
	if [ -f "$count_file" ]; then
		n="$(cat "$count_file" 2>/dev/null || printf '0')"
	fi
	case "$n" in
		''|*[!0-9]*) n=0 ;;
	esac
	n=$((n + 1))
	printf '%s\n' "$n" >"$count_file" 2>/dev/null || true
	if [ "$n" -le 1 ]; then
		rc=1
	fi
fi

logs=no
if [ -n "${TMPDIR:-}" ] && [ -d "${TMPDIR}/logs" ]; then
	logs=yes
fi
printf 'p7-probe tool=%s cwd=%s tmpdir=%s gotmpdir=%s pybc=%s logs=%s e2eout=%s\n' \
	"$name" "$PWD" "${TMPDIR:-}" "${GOTMPDIR:-}" \
	"${PYTHONDONTWRITEBYTECODE:-}" "$logs" "${TERALAB_E2E_OUT:-}" >&2

if [ "$name" = "phpstan" ]; then
	cfg=""
	prev=""
	for arg in "$@"; do
		if [ "$prev" = "-c" ]; then
			cfg="$arg"
		fi
		prev="$arg"
	done
	if [ -n "$cfg" ] && [ -f "$cfg" ]; then
		printf 'p7-phpstan-cfg=%s\n' "$cfg" >&2
		printf 'p7-phpstan-tmpdir=%s\n' \
			"$(awk '/tmpDir:/ {print $2; exit}' "$cfg" 2>/dev/null || true)" >&2
	fi
fi

if [ "$rc" -ne 0 ]; then
	printf 'p7-fail tool=%s argv=%s\n' "$name" "$argv" >&2
fi

exit "$rc"
