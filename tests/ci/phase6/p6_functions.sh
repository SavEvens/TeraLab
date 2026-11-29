#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Exported wrappers used by tests/ci/phase6/p6_bootstrap.sh.
#
# scripts/live-diagnostics.sh prepends the real system directories to PATH, so
# a fake command directory alone cannot shadow /usr/bin/systemctl on a host
# that has systemd installed. Bash resolves functions before PATH, so the
# bootstrap exports one wrapper per fake command; each wrapper execs the
# recording shim. The `command` shadow adds a controllable "tool is absent"
# answer for `command -v`, which is how the helper detects missing systemd,
# journalctl, Docker, and ip.
#
# This file is never sourced by the product; it exists only inside the test
# process tree.

p6_systemctl() { "$P6_SHIM_DIR/systemctl" "$@"; }
p6_journalctl() { "$P6_SHIM_DIR/journalctl" "$@"; }
p6_curl() { "$P6_SHIM_DIR/curl" "$@"; }
p6_docker() { "$P6_SHIM_DIR/docker" "$@"; }
p6_ip() { "$P6_SHIM_DIR/ip" "$@"; }
p6_id() { "$P6_SHIM_DIR/id" "$@"; }
p6_stat() { "$P6_SHIM_DIR/stat" "$@"; }
p6_find() { "$P6_SHIM_DIR/find" "$@"; }
p6_hostname() { "$P6_SHIM_DIR/hostname" "$@"; }
p6_date() { "$P6_SHIM_DIR/date" "$@"; }

systemctl() { p6_systemctl "$@"; }
journalctl() { p6_journalctl "$@"; }
curl() { p6_curl "$@"; }
docker() { p6_docker "$@"; }
ip() { p6_ip "$@"; }
id() { p6_id "$@"; }
stat() { p6_stat "$@"; }
find() { p6_find "$@"; }
hostname() { p6_hostname "$@"; }
date() { p6_date "$@"; }

p6_tripwire() { "$P6_SHIM_DIR/$1" "${@:2}"; }

rm() { p6_tripwire rm "$@"; }
rmdir() { p6_tripwire rmdir "$@"; }
mkdir() { p6_tripwire mkdir "$@"; }
touch() { p6_tripwire touch "$@"; }
truncate() { p6_tripwire truncate "$@"; }
ln() { p6_tripwire ln "$@"; }
mv() { p6_tripwire mv "$@"; }
cp() { p6_tripwire cp "$@"; }
tee() { p6_tripwire tee "$@"; }
dd() { p6_tripwire dd "$@"; }
kill() { p6_tripwire kill "$@"; }
pkill() { p6_tripwire pkill "$@"; }
killall() { p6_tripwire killall "$@"; }
tar() { p6_tripwire tar "$@"; }
apt() { p6_tripwire apt "$@"; }
apt-get() { p6_tripwire apt-get "$@"; }
dpkg() { p6_tripwire dpkg "$@"; }
service() { p6_tripwire service "$@"; }
systemd-run() { p6_tripwire systemd-run "$@"; }
chmod() { p6_tripwire chmod "$@"; }
chown() { p6_tripwire chown "$@"; }
mount() { p6_tripwire mount "$@"; }
umount() { p6_tripwire umount "$@"; }
sysctl() { p6_tripwire sysctl "$@"; }
iptables() { p6_tripwire iptables "$@"; }
nft() { p6_tripwire nft "$@"; }
modprobe() { p6_tripwire modprobe "$@"; }
cat() { p6_tripwire cat "$@"; }

command() {
	if [ "${1:-}" = "-v" ] && [ -n "${2:-}" ] && [ -n "${P6_ABSENT:-}" ]; then
		case ",${P6_ABSENT}," in
			*",$2,"*) return 1 ;;
		esac
	fi
	builtin command "$@"
}

export -f p6_systemctl p6_journalctl p6_curl p6_docker p6_ip p6_id p6_stat
export -f p6_find p6_hostname p6_date p6_tripwire
export -f systemctl journalctl curl docker ip id stat find hostname date
export -f rm rmdir mkdir touch truncate ln mv cp tee dd kill pkill killall
export -f tar apt apt-get dpkg service systemd-run chmod chown mount umount
export -f sysctl iptables nft modprobe cat
export -f command
