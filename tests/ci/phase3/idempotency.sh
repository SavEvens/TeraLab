#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 idempotency (P3-IDEM-001..015).
#
# A redeploy of the same commit must behave like the first one, the canonical
# stamp and the per-commit mirror must be overwritten atomically, a new commit
# must get its own mirror, and a failure must never produce a temporary or
# partial document. P3-IDEM-014 proves that a failed redeploy removes the
# previous pass stamp so the verify gate fails closed; P3-IDEM-011 records that
# the helper has no concurrency lock.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck disable=SC1091
source "$HERE/lib3.sh"

# --- dry run ---------------------------------------------------------------
p3_world idem-dry
p3_deploy --dry-run
first_rc="$P3_RC"
cp -- "$P3_OUT" "$P3_W/dry1.out"
p3_deploy --dry-run
second_rc="$P3_RC"

# P3-IDEM-001: two dry runs are identical and change nothing.
if [ "$first_rc" -eq 0 ] && [ "$second_rc" -eq 0 ] &&
	cmp -s "$P3_W/dry1.out" "$P3_OUT" && p3_no_stamp &&
	[ -z "$(p3_dir_listing "$P3_W/backups")" ]; then
	ok "P3-IDEM-001 two dry runs print the same plan and write nothing"
else
	fail "P3-IDEM-001 two dry runs print the same plan and write nothing"
fi

# P3-IDEM-002: a dry run leaves no stamp, mirror, failure record or temp file.
if [ -z "$(p3_dir_listing "$P3_W/evidence")" ] && p3_no_temp_leftovers "$P3_W/evidence"; then
	ok "P3-IDEM-002 a dry run leaves the evidence directory empty"
else
	fail "P3-IDEM-002 a dry run leaves the evidence directory empty"
fi

# --- same commit twice -----------------------------------------------------
p3_world idem-same
p3_deploy
first_deploy_rc="$P3_RC"
first_deployed_at="$(ci_json_get "$(p3_stamp)" deployedAt)"
p3_extra "TERALAB_TEST_NOW=2026-11-29T02:00:00+00:00"
p3_deploy
second_deploy_rc="$P3_RC"

# P3-IDEM-003: the second deploy succeeds.
if [ "$first_deploy_rc" -eq 0 ] && [ "$second_deploy_rc" -eq 0 ]; then
	ok "P3-IDEM-003 a second deploy of the same commit succeeds"
else
	fail "P3-IDEM-003 a second deploy of the same commit succeeds (rc=$first_deploy_rc/$second_deploy_rc)"
fi

# P3-IDEM-004: the canonical stamp is replaced with the newer deploy.
if [ "$(ci_json_get "$(p3_stamp)" deployedAt)" != "$first_deployed_at" ] &&
	[ "$(ci_json_get "$(p3_stamp)" pass)" = "true" ]; then
	ok "P3-IDEM-004 the second deploy overwrites the canonical stamp"
else
	fail "P3-IDEM-004 the second deploy overwrites the canonical stamp"
fi

# P3-IDEM-005: the commit has exactly one mirror.
mirror_count="$(find "$P3_W/evidence" -maxdepth 1 -name "deploy-$P3_HEAD.json" | wc -l | tr -d ' ')"
if [ "$mirror_count" = "1" ] && [ -f "$(p3_mirror)" ]; then
	ok "P3-IDEM-005 the commit keeps exactly one evidence mirror"
else
	fail "P3-IDEM-005 the commit keeps exactly one evidence mirror ($mirror_count)"
fi

# --- a new commit ----------------------------------------------------------
p3_world idem-new
p3_deploy
old_head="$P3_HEAD"
old_mirror="$(p3_mirror)"
printf 'second commit\n' >"$P3_W/repo/second.txt"
git -C "$P3_W/repo" add second.txt
git -C "$P3_W/repo" commit -qm "second commit"
P3_HEAD="$(git -C "$P3_W/repo" rev-parse HEAD)"
p3_args
p3_deploy
new_rc="$P3_RC"

# P3-IDEM-006: the new commit gets its own mirror and the canonical stamp
# follows it.
if [ "$new_rc" -eq 0 ] && [ -f "$(p3_mirror)" ] &&
	[ "$(ci_json_get "$(p3_stamp)" commit)" = "$P3_HEAD" ] &&
	[ "$(ci_json_get "$(p3_mirror)" commit)" = "$P3_HEAD" ]; then
	ok "P3-IDEM-006 a new commit gets its own mirror and canonical stamp"
else
	fail "P3-IDEM-006 a new commit gets its own mirror and canonical stamp"
fi

# P3-IDEM-007: the previous commit's mirror is preserved.
if [ -f "$old_mirror" ] && [ "$(ci_json_get "$old_mirror" commit)" = "$old_head" ]; then
	ok "P3-IDEM-007 the previous commit's mirror is preserved"
else
	fail "P3-IDEM-007 the previous commit's mirror is preserved"
fi

# --- stale documents -------------------------------------------------------
p3_world idem-stale-mirror
printf 'not json\n' >"$(p3_mirror)"
p3_deploy
if [ "$P3_RC" -eq 0 ] && python3 -m json.tool "$(p3_mirror)" >/dev/null 2>&1 &&
	[ "$(ci_json_get "$(p3_mirror)" pass)" = "true" ]; then
	ok "P3-IDEM-008 a corrupt mirror is overwritten with a valid document"
else
	fail "P3-IDEM-008 a corrupt mirror is overwritten with a valid document"
fi

p3_world idem-stale-stamp
printf '{"tool":"stale"}\n' >"$(p3_stamp)"
p3_deploy
if [ "$P3_RC" -eq 0 ] && python3 -m json.tool "$(p3_stamp)" >/dev/null 2>&1 &&
	[ "$(ci_json_get "$(p3_stamp)" pass)" = "true" ] &&
	p3_no_temp_leftovers "$P3_W/evidence"; then
	ok "P3-IDEM-009 a stale canonical stamp is replaced atomically"
else
	fail "P3-IDEM-009 a stale canonical stamp is replaced atomically"
fi

# P3-IDEM-010: after a success the evidence directory holds exactly the
# canonical stamp and the mirror.
p3_world idem-clean
p3_deploy
listing="$(p3_dir_listing "$P3_W/evidence")"
if [ "$listing" = "$(printf 'deploy-%s.json\nlive-deploy.json' "$P3_HEAD")" ]; then
	ok "P3-IDEM-010 a success leaves only the stamp and one mirror"
else
	fail "P3-IDEM-010 a success leaves only the stamp and one mirror ($listing)"
fi

# P3-IDEM-011: the helper has no concurrency lock; concurrent deploys are
# serialised only by the operator. If a lock is added, update this case.
if ! grep -Fq 'flock' "$P3_DEPLOY" &&
	[ -z "$(find "$P3_W" -maxdepth 2 -name '*.lock' -print -quit)" ]; then
	ok "P3-IDEM-011 no concurrency lock is claimed or left behind"
else
	fail "P3-IDEM-011 no concurrency lock is claimed or left behind"
fi

# --- second deploy details -------------------------------------------------
p3_world idem-backups
p3_deploy
first_backup="$(ci_json_get "$(p3_stamp)" backup)"
p3_deploy
second_backup="$(ci_json_get "$(p3_stamp)" backup)"
backup_count="$(find "$P3_W/backups" -maxdepth 1 -name '*.tgz' | wc -l | tr -d ' ')"

# P3-IDEM-012: every deploy gets its own backup names (no overwrite).
if [ "$P3_RC" -eq 0 ] && [ "$first_backup" != "$second_backup" ] && [ "$backup_count" = "4" ]; then
	ok "P3-IDEM-012 every deploy writes a fresh pair of backups"
else
	fail "P3-IDEM-012 every deploy writes a fresh pair of backups ($backup_count)"
fi

# P3-IDEM-013: the artifact is rebuilt on every deploy, not reused.
if [ "$(cat "$P3_W/buildcount")" = "2" ] &&
	grep -Fq 'synthetic artifact 2' "$(ci_json_get "$(p3_stamp)" artifact)"; then
	ok "P3-IDEM-013 the artifact is rebuilt on the second deploy"
else
	fail "P3-IDEM-013 the artifact is rebuilt on the second deploy"
fi

# --- failed redeploy -------------------------------------------------------
p3_world idem-stale-green
p3_deploy
first_stamp_deployed_at="$(ci_json_get "$(p3_stamp)" deployedAt)"
p3_extra 'TERALAB_TEST_HEALTH_JSON={"status":"ok","version":"0.0.0"}'
p3_deploy
failed_rc="$P3_RC"

# P3-IDEM-014: a failed redeploy invalidates the previous pass stamp and
# mirror, and the real verify gate then refuses the commit. The failure record
# remains as the audit trail.
rc=0
[ "$failed_rc" -ne 0 ] || rc=1
[ ! -e "$(p3_stamp)" ] || rc=1
[ ! -e "$(p3_mirror)" ] || rc=1
[ "$(ci_json_get "$(p3_record)" pass)" = "false" ] || rc=1
[ "$(ci_json_get "$(p3_record)" commit)" = "$P3_HEAD" ] || rc=1
p3_live_check_verify
[ "$P3_VERIFY_RC" -ne 0 ] || rc=1
grep -Fq "deploy stamp not found" "$P3_VERIFY_OUT" || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-IDEM-014 a failed redeploy removes the pass stamp and verify refuses"
else
	fail "P3-IDEM-014 a failed redeploy removes the pass stamp and verify refuses"
fi

# P3-IDEM-015: a later success replaces the stamp and keeps the failure
# record as an audit trail.
p3_extra "TERALAB_TEST_NOW=2026-11-29T03:00:00+00:00"
p3_deploy
if [ "$P3_RC" -eq 0 ] && [ "$(ci_json_get "$(p3_stamp)" pass)" = "true" ] &&
	[ "$(ci_json_get "$(p3_stamp)" deployedAt)" != "$first_stamp_deployed_at" ] &&
	[ -f "$(p3_record)" ]; then
	ok "P3-IDEM-015 a later success replaces the stamp and keeps the failure record"
else
	fail "P3-IDEM-015 a later success replaces the stamp and keeps the failure record"
fi

# P3-IDEM-016: test mode refuses the real apt-get before it stops a service.
# The relocated paths alone are not enough to make a test-mode run safe.
p3_world idem-guard
p3_extra "TERALAB_APT_GET=apt-get"
p3_deploy
rc=0
[ "$P3_RC" -eq 1 ] || rc=1
grep -Fq "TERALAB_TEST_MODE=1 refuses the real apt-get" "$P3_OUT" || rc=1
if grep -Eq 'systemctl[[:space:]]+stop|apt-get[[:space:]]+install' "$P3_W/order" 2>/dev/null; then
	rc=1
fi
[ ! -e "$(p3_stamp)" ] || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-IDEM-016 test mode refuses the real apt-get before stopping a service"
else
	fail "P3-IDEM-016 test mode refuses the real apt-get before stopping a service"
fi

ci_summary
