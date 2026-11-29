#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 rollback (P3-RB-001..020).
#
# The refusal cases run the real CLI where possible and the sourced
# do_rollback() otherwise (see rollback-unit.sh). The valid-restore cases run
# the sourced function inside the namespace: the archive is extracted into a
# temporary installed tree, the services restart in order, and the runtime
# data is untouched.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck disable=SC1091
source "$HERE/lib3.sh"

p3_rb_world() {
	p3_world "rb-$1"
	: >"$P3_W/order"
	: >"$P3_W/calls"
}

# Create a valid code archive of the current installed tree, as root would.
p3_make_code_archive() {
	local archive="$1" root_rel="${P3_W#/}/root"
	p3_ns "$P3_W" tar -czf "$archive" -C / "$root_rel"
	p3_ns "$P3_W" chmod 0600 "$archive"
}

p3_rb_run() {
	local archive="$1"
	P3_OUT="$P3_W/rb.log"
	P3_RC=0
	p3_ns "$P3_W" env TERALAB_DEPLOY="$P3_DEPLOY" \
		TERALAB_TEST_CALLS="$P3_W/calls" TERALAB_TEST_ORDER="$P3_W/order" \
		bash "$HERE/rollback-unit.sh" "$P3_W" "$archive" >"$P3_OUT" 2>&1 || P3_RC=$?
}

# p3_rb_refusal ID description grep-pattern archive
p3_rb_refusal() {
	local id="$1" desc="$2" pattern="$3" archive="$4" rc=0
	p3_rb_run "$archive"
	[ "$P3_RC" -ne 0 ] || rc=1
	grep -Fq -- "$pattern" "$P3_OUT" || {
		printf '# output lacks: %s\n' "$pattern" >&2
		tail -3 "$P3_OUT" >&2 || true
		rc=1
	}
	[ "$(cat "$P3_W/root/marker")" = "installed-old" ] || rc=1
	p3_no_stamp || rc=1
	if [ "$rc" -eq 0 ]; then
		ok "$id $desc"
	else
		fail "$id $desc (rc=$P3_RC)"
	fi
}

# P3-RB-001: a non-root caller is refused before any archive access.
p3_rb_world 001
rc=0
env TERALAB_TEST_MODE=1 bash "$P3_DEPLOY" --rollback "$P3_W/backups/missing.tgz" \
	>"$P3_W/rb.log" 2>&1 || rc=$?
if [ "$rc" -eq 1 ] && grep -Fq "rollback requires root" "$P3_W/rb.log"; then
	ok "P3-RB-001 a non-root rollback is refused"
else
	fail "P3-RB-001 a non-root rollback is refused (rc=$rc)"
fi

# P3-RB-002: TERALAB_TEST_MODE refuses a real rollback on the production
# paths, so a test can never extract over /opt/teralab.
p3_rb_world 002
p3_make_code_archive "$P3_W/backups/valid.tgz"
rc=0
p3_ns "$P3_W" env TERALAB_TEST_MODE=1 bash "$P3_DEPLOY" \
	--rollback "$P3_W/backups/valid.tgz" >"$P3_W/rb.log" 2>&1 || rc=$?
if [ "$rc" -eq 2 ] && grep -Fq "TERALAB_TEST_MODE never deploys to the production paths" "$P3_W/rb.log" &&
	[ "$(cat "$P3_W/root/marker")" = "installed-old" ]; then
	ok "P3-RB-002 test mode refuses a real rollback on production paths"
else
	fail "P3-RB-002 test mode refuses a real rollback on production paths (rc=$rc)"
fi

# P3-RB-003: rollback refuses path overrides.
p3_rb_world 003
p3_make_code_archive "$P3_W/backups/valid.tgz"
rc=0
p3_ns "$P3_W" env TERALAB_TEST_MODE=1 bash "$P3_DEPLOY" \
	--rollback "$P3_W/backups/valid.tgz" --root "$P3_W/root" \
	>"$P3_W/rb.log" 2>&1 || rc=$?
if [ "$rc" -eq 2 ] && grep -Fq "rollback accepts only the default paths" "$P3_W/rb.log"; then
	ok "P3-RB-003 rollback refuses --root"
else
	fail "P3-RB-003 rollback refuses --root (rc=$rc)"
fi

# P3-RB-004: missing archive.
p3_rb_world 004
p3_rb_refusal "P3-RB-004" "a missing archive is refused" \
	"not a readable regular file" "$P3_W/backups/absent.tgz"

# P3-RB-005: symlinked archive.
p3_rb_world 005
p3_make_code_archive "$P3_W/backups/valid.tgz"
ln -s "$P3_W/backups/valid.tgz" "$P3_W/backups/link.tgz"
p3_rb_refusal "P3-RB-005" "a symlinked archive is refused" \
	"rollback archive must not be a symlink" "$P3_W/backups/link.tgz"

# P3-RB-006: directory instead of an archive.
p3_rb_world 006
mkdir -p "$P3_W/backups/dir.tgz"
p3_rb_refusal "P3-RB-006" "a directory is not an archive" \
	"not a readable regular file" "$P3_W/backups/dir.tgz"

# P3-RB-007: an archive outside the backup directory.
p3_rb_world 007
tar -czf "$P3_W/outside.tgz" -C / "${P3_W#/}/root"
p3_rb_refusal "P3-RB-007" "an archive outside the backup directory is refused" \
	"rollback archive must be under" "$P3_W/outside.tgz"

# P3-RB-008: a corrupt tarball.
p3_rb_world 008
printf 'this is not a tarball\n' >"$P3_W/backups/corrupt.tgz"
chmod 0600 "$P3_W/backups/corrupt.tgz"
p3_rb_refusal "P3-RB-008" "a corrupt archive is refused" \
	"not a valid tarball" "$P3_W/backups/corrupt.tgz"

# P3-RB-009: an empty tarball.
p3_rb_world 009
python3 - "$P3_W/backups/empty.tgz" <<'PY'
import sys, tarfile
with tarfile.open(sys.argv[1], "w:gz"):
    pass
PY
chmod 0600 "$P3_W/backups/empty.tgz"
p3_rb_refusal "P3-RB-009" "an empty archive is refused" \
	"rollback archive is empty" "$P3_W/backups/empty.tgz"

# P3-RB-010: an entry containing `..`.
p3_rb_world 010
python3 - "$P3_W/backups/traversal.tgz" "${P3_W#/}/root/sub/../evil" <<'PY'
import io, sys, tarfile
with tarfile.open(sys.argv[1], "w:gz") as archive:
    data = b"escape\n"
    info = tarfile.TarInfo(sys.argv[2])
    info.size = len(data)
    archive.addfile(info, io.BytesIO(data))
PY
chmod 0600 "$P3_W/backups/traversal.tgz"
p3_rb_refusal "P3-RB-010" "an archive entry with .. is refused" \
	"refusing rollback entry with .." "$P3_W/backups/traversal.tgz"

# P3-RB-011: an entry outside the installed tree.
p3_rb_world 011
python3 - "$P3_W/backups/outside-entry.tgz" <<'PY'
import io, sys, tarfile
with tarfile.open(sys.argv[1], "w:gz") as archive:
    data = b"x\n"
    info = tarfile.TarInfo("etc/passwd")
    info.size = len(data)
    archive.addfile(info, io.BytesIO(data))
PY
chmod 0600 "$P3_W/backups/outside-entry.tgz"
p3_rb_refusal "P3-RB-011" "an archive entry outside the root is refused" \
	"refusing rollback entry outside" "$P3_W/backups/outside-entry.tgz"

# P3-RB-012: a world-writable archive.
p3_rb_world 012
p3_make_code_archive "$P3_W/backups/valid.tgz"
chmod 0666 "$P3_W/backups/valid.tgz"
p3_rb_refusal "P3-RB-012" "a world-writable archive is refused" \
	"must not be group or world writable" "$P3_W/backups/valid.tgz"

# P3-RB-013: a group-writable archive.
p3_rb_world 013
p3_make_code_archive "$P3_W/backups/valid.tgz"
chmod 0660 "$P3_W/backups/valid.tgz"
p3_rb_refusal "P3-RB-013" "a group-writable archive is refused" \
	"must not be group or world writable" "$P3_W/backups/valid.tgz"

# P3-RB-014: an archive owned by a user other than root. Every file in the
# namespace is root-owned, so the stat shim reports the foreign owner for this
# one path (the ownership branch is the same line of do_rollback).
p3_rb_world 014
p3_make_code_archive "$P3_W/backups/valid.tgz"
rc=0
P3_OUT="$P3_W/rb.log"
P3_RC=0
p3_ns "$P3_W" env TERALAB_DEPLOY="$P3_DEPLOY" \
	TERALAB_TEST_CALLS="$P3_W/calls" TERALAB_TEST_ORDER="$P3_W/order" \
	TERALAB_TEST_FAKE_OWNER_PATH="$P3_W/backups/valid.tgz" \
	TERALAB_TEST_FAKE_OWNER_UID=1000 \
	bash "$HERE/rollback-unit.sh" "$P3_W" "$P3_W/backups/valid.tgz" >"$P3_OUT" 2>&1 || P3_RC=$?
[ "$P3_RC" -ne 0 ] || rc=1
grep -Fq "rollback archive must be owned by root" "$P3_OUT" || rc=1
grep -Fq 'fake-owner' "$P3_W/order" || rc=1
[ "$(cat "$P3_W/root/marker")" = "installed-old" ] || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-RB-014 an archive not owned by root is refused"
else
	fail "P3-RB-014 an archive not owned by root is refused (rc=$P3_RC)"
fi

# P3-RB-015: a valid code archive restores the installed tree.
p3_rb_world 015
p3_make_code_archive "$P3_W/backups/valid.tgz"
printf 'installed-new\n' >"$P3_W/root/marker"
rm -f "$P3_W/root/sub/site.conf"
p3_rb_run "$P3_W/backups/valid.tgz"
rc=0
[ "$P3_RC" -eq 0 ] || rc=1
[ "$(cat "$P3_W/root/marker")" = "installed-old" ] || rc=1
[ "$(cat "$P3_W/root/sub/site.conf" 2>/dev/null)" = "old-site-config" ] || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-RB-015 a valid code archive restores the installed tree"
else
	fail "P3-RB-015 a valid code archive restores the installed tree (rc=$P3_RC)"
fi

# P3-RB-016: a code rollback never touches the runtime data directory.
p3_rb_world 016
p3_make_code_archive "$P3_W/backups/valid.tgz"
printf 'installed-new\n' >"$P3_W/root/marker"
printf 'new-runtime\n' >"$P3_W/data/precious.txt"
p3_rb_run "$P3_W/backups/valid.tgz"
if [ "$P3_RC" -eq 0 ] && [ "$(cat "$P3_W/data/precious.txt")" = "new-runtime" ] &&
	[ -f "$P3_W/data/database.sdb" ]; then
	ok "P3-RB-016 a code rollback leaves the database and labs untouched"
else
	fail "P3-RB-016 a code rollback leaves the database and labs untouched"
fi

# P3-RB-017: after extracting, the services restart in FPM, Apache, agent
# order (the agent last, because it depends on the web stack).
p3_rb_world 017
p3_make_code_archive "$P3_W/backups/valid.tgz"
p3_rb_run "$P3_W/backups/valid.tgz"
restore_line="$(p3_order_line '^tar[[:space:]]restore$')"
fpm_line="$(p3_order_line '^systemctl[[:space:]]start php8.4-fpm$')"
apache_line="$(p3_order_line '^systemctl[[:space:]]start apache2$')"
agent_line="$(p3_order_line '^systemctl[[:space:]]restart teralab-agent$')"
if [ "$P3_RC" -eq 0 ] && [ -n "$restore_line" ] && [ -n "$fpm_line" ] &&
	[ -n "$apache_line" ] && [ -n "$agent_line" ] &&
	[ "$restore_line" -lt "$fpm_line" ] && [ "$fpm_line" -lt "$apache_line" ] &&
	[ "$apache_line" -lt "$agent_line" ]; then
	ok "P3-RB-017 the services restart in order after the restore"
else
	fail "P3-RB-017 the services restart in order after the restore"
fi

# P3-RB-018: a data backup (var/lib entries) is not a valid code archive.
p3_rb_world 018
tar -czf "$P3_W/backups/data-backup.tgz" -C / "${P3_W#/}/data"
chmod 0600 "$P3_W/backups/data-backup.tgz"
p3_rb_refusal "P3-RB-018" "a database backup cannot be used as a code rollback" \
	"refusing rollback entry outside" "$P3_W/backups/data-backup.tgz"

# P3-RB-019: a rollback writes no pass stamp and no failure record.
p3_rb_world 019
p3_make_code_archive "$P3_W/backups/valid.tgz"
p3_rb_run "$P3_W/backups/valid.tgz"
if [ "$P3_RC" -eq 0 ] && [ -z "$(p3_dir_listing "$P3_W/evidence")" ]; then
	ok "P3-RB-019 a rollback writes no stamp and no failure record"
else
	fail "P3-RB-019 a rollback writes no stamp and no failure record"
fi

# P3-RB-020: a failed deploy does not auto-restore; the printed command does.
p3_rb_world 020
p3_extra "TERALAB_TEST_APT_MARKER=$P3_W/root/marker"
P3_EXTRA+=('TERALAB_TEST_HEALTH_JSON={"status":"ok","version":"9.9.9"}')
p3_deploy
code_archive="$(ci_json_get "$(p3_record)" codeBackup)"
rc=0
[ "$P3_RC" -ne 0 ] || rc=1
[ "$(cat "$P3_W/root/marker")" = "installed-new" ] || rc=1
grep -Fq -- "sudo $P3_W/repo/scripts/deploy-local.sh --rollback $code_archive" "$P3_OUT" || rc=1
p3_rb_run "$code_archive"
[ "$(cat "$P3_W/root/marker")" = "installed-old" ] || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-RB-020 a failed deploy leaves the code installed until the printed rollback runs"
else
	fail "P3-RB-020 a failed deploy leaves the code installed until the printed rollback runs"
fi

ci_summary
