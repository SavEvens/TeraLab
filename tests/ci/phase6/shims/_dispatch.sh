#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 6 fake host dispatcher for scripts/live-diagnostics.sh.
#
# Every invocation is appended to $TERALAB_TEST_CALLS as command<TAB>arg...
# (the same format as tests/ci/shims/_dispatch.sh) before any output is
# produced. Configured output is read from files so the fixtures never need to
# be embedded in the shim:
#
#   systemctl   P6_SYSTEMCTL_TABLE (unit/property/value TSV), P6_SYSTEMCTL_UNITS
#               (comma list; other units report an empty state),
#               P6_SYSTEMCTL_EMPTY=1 (no output at all), P6_SYSTEMCTL_EXIT
#   journalctl  P6_JOURNAL_FILE, P6_JOURNAL_EXIT
#   curl        P6_HEALTH_FILE / P6_HEALTH_EXIT, P6_UI_FILE / P6_UI_EXIT
#   docker      P6_DOCKER_FILE, P6_DOCKER_EXIT
#   ip          P6_IP_FILE, P6_IP_EXIT
#   id          P6_FAKE_EUID (default 1000), P6_FAKE_USER, P6_FAKE_GID
#   stat        P6_STAT_LINE, P6_STAT_EXIT
#   find        P6_FIND_FILE, P6_FIND_EXIT
#   hostname    P6_HOSTNAME
#   date        P6_DATE
#
# A mutating command (rm, apt-get, chmod, ...) is a tripwire: it records the
# call, writes a FORBIDDEN line to $TERALAB_TEST_FAILURES, and exits 97. The
# diagnostics helper must never invoke one.
#
# The shim only records, prints a file, and exits. It never touches host state.
set -u

cmd="${1:-}"
shift || true

calls="${TERALAB_TEST_CALLS:-}"
if [ -n "$calls" ]; then
	{
		printf '%s' "$cmd"
		for arg in "$@"; do
			printf '\t%s' "$arg"
		done
		printf '\n'
	} >>"$calls"
fi

# Absolute-path cat: the exported `cat` tripwire would otherwise recurse.
emit_file() {
	local path="${1:-}"
	if [ -n "$path" ] && [ -f "$path" ] && [ -r "$path" ]; then
		builtin command -p cat -- "$path"
	fi
	return 0
}

tripwire() {
	printf 'p6-shim: mutating command invoked: %s\n' "$cmd" >&2
	if [ -n "${TERALAB_TEST_FAILURES:-}" ]; then
		printf 'FORBIDDEN\t%s\n' "$cmd" >>"$TERALAB_TEST_FAILURES"
	fi
	exit 97
}

case "$cmd" in
	rm|rmdir|mkdir|touch|truncate|ln|mv|cp|tee|dd|kill|pkill|killall)
		tripwire
		;;
	tar|apt|apt-get|dpkg|service|systemd-run|chmod|chown|mount|umount|sysctl|iptables|iptables-legacy|nft|modprobe|cat)
		tripwire
		;;
	systemctl)
		unit="${2:-}"
		property=""
		for arg in "$@"; do
			case "$arg" in
				--property=*) property="${arg#--property=}" ;;
			esac
		done
		if [ -n "${P6_SYSTEMCTL_EXIT:-}" ]; then
			exit "$P6_SYSTEMCTL_EXIT"
		fi
		if [ "${P6_SYSTEMCTL_EMPTY:-0}" = "1" ]; then
			exit 0
		fi
		if [ -n "${P6_SYSTEMCTL_UNITS:-}" ]; then
			case ",${P6_SYSTEMCTL_UNITS}," in
				*",$unit,"*) ;;
				*) exit 0 ;;
			esac
		fi
		if [ -n "${P6_SYSTEMCTL_TABLE:-}" ] && [ -f "$P6_SYSTEMCTL_TABLE" ]; then
			value=""
			while IFS=$'\t' read -r row_unit row_property row_value; do
				if [ "$row_unit" = "$unit" ] && [ "$row_property" = "$property" ]; then
					value="$row_value"
					break
				fi
			done <"$P6_SYSTEMCTL_TABLE"
			printf '%s\n' "$value"
			exit 0
		fi
		case "$property" in
			ActiveState) printf 'active\n' ;;
			SubState) printf 'running\n' ;;
			MainPID) printf '4242\n' ;;
			ExecMainStartTimestamp) printf 'Thu 2026-01-01 00:00:00 UTC\n' ;;
			*) printf '\n' ;;
		esac
		exit 0
		;;
	journalctl)
		if [ "${P6_JOURNAL_EXIT:-0}" -ne 0 ]; then
			exit "$P6_JOURNAL_EXIT"
		fi
		emit_file "${P6_JOURNAL_FILE:-}"
		exit 0
		;;
	curl)
		kind=""
		for arg in "$@"; do
			case "$arg" in
				*/api/v2/health*) kind="health" ;;
				*/ui/*) kind="ui" ;;
			esac
		done
		case "$kind" in
			health)
				if [ "${P6_HEALTH_EXIT:-0}" -ne 0 ]; then
					exit "$P6_HEALTH_EXIT"
				fi
				emit_file "${P6_HEALTH_FILE:-}"
				exit 0
				;;
			ui)
				if [ "${P6_UI_EXIT:-0}" -ne 0 ]; then
					exit "$P6_UI_EXIT"
				fi
				emit_file "${P6_UI_FILE:-}"
				exit 0
				;;
			*)
				exit 6
				;;
		esac
		;;
	docker)
		if [ "${P6_DOCKER_EXIT:-0}" -ne 0 ]; then
			exit "$P6_DOCKER_EXIT"
		fi
		emit_file "${P6_DOCKER_FILE:-}"
		exit 0
		;;
	ip)
		if [ "${P6_IP_EXIT:-0}" -ne 0 ]; then
			exit "$P6_IP_EXIT"
		fi
		emit_file "${P6_IP_FILE:-}"
		exit 0
		;;
	id)
		case "${1:-}" in
			-u) printf '%s\n' "${P6_FAKE_EUID:-1000}" ;;
			-un) printf '%s\n' "${P6_FAKE_USER:-tester}" ;;
			-g) printf '%s\n' "${P6_FAKE_GID:-1000}" ;;
			*) printf '%s\n' "${P6_FAKE_USER:-tester}" ;;
		esac
		exit 0
		;;
	stat)
		if [ "${P6_STAT_EXIT:-0}" -ne 0 ]; then
			exit "$P6_STAT_EXIT"
		fi
		printf '%s\n' "${P6_STAT_LINE:-drwxr-xr-x root:root}"
		exit 0
		;;
	find)
		if [ "${P6_FIND_EXIT:-0}" -ne 0 ]; then
			exit "$P6_FIND_EXIT"
		fi
		emit_file "${P6_FIND_FILE:-}"
		exit 0
		;;
	hostname)
		printf '%s\n' "${P6_HOSTNAME:-teralab-test-host}"
		exit 0
		;;
	date)
		printf '%s\n' "${P6_DATE:-2026-01-01T00:00:00+00:00}"
		exit 0
		;;
	*)
		printf 'p6-shim: unrecognised fake command: %s\n' "$cmd" >&2
		exit 127
		;;
esac
