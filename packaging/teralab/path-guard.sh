#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Canonical path validation shared by install.sh and apply-state.sh (including
# the Debian package postinst path).
#
# Source this file; do not execute it. Every check is read-only. Destinations
# must be absolute, already normalized, specific (never a broad system root),
# free of symlinks in every existing component, and non-overlapping with the
# other code/data/source trees they are paired with.

path_guard_error() {
	printf '%s\n' "$*" >&2
}

path_guard_require_absolute() {
	local label="$1" value="$2"
	case "$value" in
		/*) return 0 ;;
	esac
	path_guard_error "$label must be an absolute path: ${value:-<empty>}"
	return 2
}

path_guard_reject_broad() {
	local label="$1" value="$2" depth_parts
	case "$value" in
		/|/bin|/boot|/dev|/etc|/home|/lib|/lib32|/lib64|/libx32|/media|/mnt|/opt|/proc|/root|/run|/sbin|/srv|/sys|/tmp|/usr|/var|\
		/usr/local|/usr/lib|/usr/lib64|/usr/share|/usr/bin|/usr/sbin|/usr/libexec|/usr/src|/usr/include|\
		/var/lib|/var/log|/var/cache|/var/spool|/var/tmp|/var/backups|/var/run|/var/lock|/var/opt|/var/local|\
		/etc/apache2|/etc/php|/etc/systemd|/etc/ssh|/etc/ssl|/etc/teralab|/etc/cron.d|/etc/logrotate.d|\
		/opt/unetlab|/run/teralab)
			path_guard_error "refusing dangerous $label path: $value"
			return 2
			;;
	esac
	# Home directories are personal trees too: /home/<user> is broad, while a
	# dedicated /home/<user>/teralab is allowed.
	depth_parts="${value#/}"
	case "${depth_parts%%/*}" in
		home)
			case "${depth_parts#*/}" in
				*/*) ;;
				*)
					path_guard_error "refusing dangerous $label path: $value"
					return 2
					;;
			esac
			;;
	esac
	return 0
}

path_guard_require_normalized() {
	local label="$1" value="$2" rest probe count=0 part
	local -a parts=()
	probe="$value/"
	case "$probe" in
		*//*|*/./*|*/../*)
			path_guard_error "refusing $label path with empty, \".\" or \"..\" components: $value"
			return 2
			;;
	esac
	rest="${value#/}"
	IFS='/' read -r -a parts <<<"$rest"
	for part in "${parts[@]}"; do
		[ -n "$part" ] || continue
		count=$((count + 1))
		case "$part" in
			.|..)
				path_guard_error "refusing $label path with empty, \".\" or \"..\" components: $value"
				return 2
				;;
		esac
	done
	if [ "$count" -lt 2 ]; then
		path_guard_error "refusing dangerous $label path: $value"
		return 2
	fi
	return 0
}

# Walk every existing component without following symlinks. Existing
# ancestors must be real directories and an existing destination must be a
# real directory too; missing leaf/intermediate components are allowed so a
# first install can create a dedicated directory.
path_guard_check_components() {
	local label="$1" value="$2" prefix="" part
	local -a parts=()
	IFS='/' read -r -a parts <<<"${value#/}"
	for part in "${parts[@]}"; do
		prefix="$prefix/$part"
		if [ -L "$prefix" ]; then
			path_guard_error "refusing $label path that is or traverses a symlink: $value"
			return 2
		fi
		if [ -e "$prefix" ] && [ ! -d "$prefix" ]; then
			path_guard_error "refusing $label path that is not a directory: $value"
			return 2
		fi
	done
	return 0
}

path_guard_is_within() {
	local child="$1" parent="$2"
	[ "$child" = "$parent" ] && return 0
	case "$child" in
		"$parent"/*) return 0 ;;
	esac
	return 1
}

path_guard_paths_disjoint() {
	local label_a="$1" value_a="$2" label_b="$3" value_b="$4"
	if path_guard_is_within "$value_b" "$value_a"; then
		path_guard_error "$label_b must not equal or live under $label_a"
		return 2
	fi
	if path_guard_is_within "$value_a" "$value_b"; then
		path_guard_error "$label_a must not equal or live under $label_b"
		return 2
	fi
	return 0
}

# A destination root or data tree.
path_guard_validate_destination() {
	local label="$1" value="$2"
	path_guard_require_absolute "$label" "$value" || return $?
	path_guard_reject_broad "$label" "$value" || return $?
	path_guard_require_normalized "$label" "$value" || return $?
	path_guard_check_components "$label" "$value" || return $?
	return 0
}

# The source tree is read (and Composer may write its vendor directory), so it
# must also be a specific, existing, non-symlinked directory.
path_guard_validate_source() {
	local label="$1" value="$2"
	path_guard_require_absolute "$label" "$value" || return $?
	path_guard_reject_broad "$label" "$value" || return $?
	path_guard_require_normalized "$label" "$value" || return $?
	path_guard_check_components "$label" "$value" || return $?
	if [ ! -d "$value" ]; then
		printf 'source tree not found: %s\n' "$value" >&2
		return 2
	fi
	return 0
}

# A temporary base used only to create a fresh private mktemp directory may be
# /tmp or /var/tmp in addition to a specific destination path.
path_guard_validate_temp_parent() {
	local label="$1" value="$2"
	case "$value" in
		/tmp|/var/tmp)
			path_guard_check_components "$label" "$value" || return $?
			return 0
			;;
	esac
	path_guard_validate_destination "$label" "$value"
}
