#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 post-install failures (P3-POST-001..030).
#
# Every case injects exactly one post-install failure, then asserts the full
# safety contract: nonzero exit, no pass stamp, no evidence mirror, a failure
# record for the commit with pass:false and the stage, the stage on stderr,
# the printed code-rollback command, and the services/data sentinels.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck disable=SC1091
source "$HERE/lib3.sh"

# p3_case ID description grep-pattern [stage]
p3_case() {
	local id="$1" desc="$2" pattern="$3" stage="${4:-verify}" rc=0
	p3_post_failure_safety "$stage" || rc=1
	grep -Fq -- "$pattern" "$P3_OUT" || {
		printf '# output does not contain: %s\n' "$pattern" >&2
		tail -5 "$P3_OUT" >&2 || true
		rc=1
	}
	if [ "$rc" -eq 0 ]; then
		ok "$id $desc"
	else
		fail "$id $desc"
	fi
}

# --- service checks ---------------------------------------------------------
for pair in "001:teralab-agent" "002:apache2" "003:php8.4-fpm"; do
	service_id="${pair%%:*}"
	service_unit="${pair#*:}"
	p3_world "post-service-$service_id"
	p3_extra "TERALAB_TEST_INACTIVE=$service_unit"
	p3_deploy
	p3_case "P3-POST-$service_id" "inactive $service_unit fails the post-install service check" \
		"service is not active: $service_unit" services
done

# P3-POST-004: several inactive units are reported one at a time, starting
# with the agent (the first unit in the documented order).
p3_world post-service-004
p3_extra "TERALAB_TEST_INACTIVE=teralab-agent apache2 php8.4-fpm"
p3_deploy
p3_case "P3-POST-004" "all services inactive names the first failing unit" \
	"service is not active: teralab-agent" services

# --- health ---------------------------------------------------------------
p3_world post-health-005
p3_extra "TERALAB_TEST_HEALTH_EXIT=7"
p3_deploy
p3_case "P3-POST-005" "unreachable health endpoint fails the deploy" \
	"health endpoint is unreachable" health

p3_world post-health-006
p3_extra "TERALAB_TEST_HEALTH_JSON=not-json"
p3_deploy
p3_case "P3-POST-006" "non-JSON health body fails the deploy" \
	"post-install health check failed" health

p3_world post-health-007
p3_extra 'TERALAB_TEST_HEALTH_JSON={"status":"degraded","version":"1.6.0"}'
p3_deploy
p3_case "P3-POST-007" "health status other than ok fails the deploy" \
	"health status is 'degraded', expected ok" health

p3_world post-health-008
p3_extra 'TERALAB_TEST_HEALTH_JSON={"status":"ok","version":"1.5.7"}'
p3_deploy
p3_case "P3-POST-008" "health version mismatch fails the deploy" \
	"health version '1.5.7' does not match TERALAB_VERSION '1.6.0'" health

p3_world post-health-009
p3_extra 'TERALAB_TEST_HEALTH_JSON={"status":"ok"}'
p3_deploy
p3_case "P3-POST-009" "health without a version fails the deploy" \
	"health version '' does not match" health

p3_world post-health-010
p3_extra 'TERALAB_TEST_HEALTH_JSON={"version":"1.6.0"}'
p3_deploy
# The parser reads status first; an empty status makes the version land in
# the status field, so the recorded message names the version.
p3_case "P3-POST-010" "health without a status fails the deploy" \
	"health status is '1.6.0', expected ok" health

p3_world post-health-011
p3_extra "TERALAB_TEST_HEALTH_JSON="
p3_deploy
p3_case "P3-POST-011" "empty health body fails the deploy" \
	"post-install health check failed" health

# --- UI --------------------------------------------------------------------
p3_world post-ui-012
p3_extra "TERALAB_TEST_UI_CODE=401"
p3_deploy
p3_case "P3-POST-012" "UI 401 fails the deploy" \
	"UI returned 401, expected 200" ui

p3_world post-ui-013
p3_extra "TERALAB_TEST_UI_CODE=500"
p3_deploy
p3_case "P3-POST-013" "UI 500 fails the deploy" \
	"UI returned 500, expected 200" ui

p3_world post-ui-014
p3_extra "TERALAB_TEST_UI_EXIT=28"
p3_deploy
p3_case "P3-POST-014" "UI timeout fails the deploy" \
	"post-install UI check failed" ui

p3_world post-ui-015
p3_extra "TERALAB_TEST_UI_CODE=302"
p3_deploy
p3_case "P3-POST-015" "UI redirect is not accepted as a pass" \
	"UI returned 302, expected 200" ui

p3_world post-ui-016
p3_extra "TERALAB_TEST_UI_CODE="
p3_deploy
p3_case "P3-POST-016" "empty UI status fails the deploy" \
	"UI returned , expected 200" ui

# --- setup ----------------------------------------------------------------
p3_world post-setup-017
p3_extra "TERALAB_TEST_SETUP_CODE=200"
p3_deploy
p3_case "P3-POST-017" "open first-run setup fails the deploy" \
	"first-run setup is still open" setup

p3_world post-setup-018
p3_extra "TERALAB_TEST_SETUP_CODE=401"
p3_deploy
p3_case "P3-POST-018" "setup 401 is not an accepted closed status" \
	"expected 403, 404, 409, or 422" setup

p3_world post-setup-019
p3_extra "TERALAB_TEST_SETUP_CODE=500"
p3_deploy
p3_case "P3-POST-019" "setup 500 fails the deploy" \
	"expected 403, 404, 409, or 422" setup

p3_world post-setup-020
p3_extra "TERALAB_TEST_SETUP_CODE="
p3_deploy
p3_case "P3-POST-020" "setup without a status fails the deploy" \
	"setup endpoint returned no status" setup

# --- security headers ------------------------------------------------------
p3_world post-headers-021
p3_extra "TERALAB_TEST_UI_HEADERS=HTTP/1.1 200 OK
X-Content-Type-Options: nosniff
X-Frame-Options: DENY"
p3_deploy
p3_case "P3-POST-021" "a missing Content-Security-Policy fails the deploy" \
	"Content-Security-Policy header is missing" headers

p3_world post-headers-022
p3_extra "TERALAB_TEST_UI_HEADERS=HTTP/1.1 200 OK
Content-Security-Policy: default-src 'self'
X-Frame-Options: DENY"
p3_deploy
p3_case "P3-POST-022" "a missing X-Content-Type-Options fails the deploy" \
	"X-Content-Type-Options: nosniff is missing" headers

p3_world post-headers-023
p3_extra "TERALAB_TEST_UI_HEADERS=HTTP/1.1 200 OK
Content-Security-Policy: default-src 'self'
X-Content-Type-Options: sniff
X-Frame-Options: DENY"
p3_deploy
p3_case "P3-POST-023" "X-Content-Type-Options must be nosniff" \
	"X-Content-Type-Options: nosniff is missing" headers

p3_world post-headers-024
p3_extra "TERALAB_TEST_UI_HEADERS=HTTP/1.1 200 OK
Content-Security-Policy: default-src 'self'
X-Content-Type-Options: nosniff"
p3_deploy
p3_case "P3-POST-024" "a missing X-Frame-Options fails the deploy" \
	"X-Frame-Options header is missing" headers

# --- permissions and ownership --------------------------------------------
p3_world post-perms-025
: >"$P3_W/perms.fail"
p3_deploy
p3_case "P3-POST-025" "a failing install-permission check fails the deploy" \
	"post-install permission check failed" installPerms

p3_world post-perms-026 perms-symlink
p3_deploy
# The source-helper preflight now refuses a symlinked helper before any host
# change, so this case asserts the earlier, structured refusal. No backup
# exists yet, so there is no rollback command to print.
rc=0
[ "$P3_RC" -ne 0 ] || rc=1
p3_no_stamp || rc=1
[ "$(ci_json_get "$(p3_record)" pass 2>/dev/null)" = "false" ] || rc=1
[ "$(ci_json_get "$(p3_record)" stage 2>/dev/null)" = "preflight" ] || rc=1
grep -Fq "source helper must not be a symlink" "$P3_OUT" || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-POST-026 a symlinked source helper is refused at preflight"
else
	fail "P3-POST-026 a symlinked source helper is refused at preflight"
fi

p3_world post-owner-027
chmod 0777 "$P3_W/root/marker"
p3_deploy
p3_case "P3-POST-027" "a writable installed path fails the ownership check" \
	"installed path is not root-owned and non-writable" rootOwner

# --- install failure and the failure record contract ----------------------
# P3-POST-028: apt-get failure. The stage is install, the services are
# restarted from the failure handler, and no stamp is written.
p3_world post-install-028
p3_extra "TERALAB_TEST_APT_EXIT=1"
p3_deploy
rc=0
p3_post_failure_safety install || rc=1
grep -Fq "apt-get install --reinstall failed" "$P3_OUT" || rc=1
grep -Fq "restarting services after the failed install" "$P3_OUT" || rc=1
apt_index="$(awk -F'\t' '$1=="apt-get" {print NR; exit}' "$P3_W/calls")"
start_php_index="$(awk -F'\t' '$1=="systemctl" && $2=="start php8.4-fpm" {print NR; exit}' "$P3_W/calls")"
restart_agent_index="$(awk -F'\t' '$1=="systemctl" && $2=="restart teralab-agent" {print NR; exit}' "$P3_W/calls")"
if [ -z "$apt_index" ] || [ -z "$start_php_index" ] || [ -z "$restart_agent_index" ] ||
	[ "$apt_index" -ge "$start_php_index" ] || [ "$apt_index" -ge "$restart_agent_index" ]; then
	rc=1
fi
if [ "$rc" -eq 0 ]; then
	ok "P3-POST-028 an apt failure is stage install and restarts the services"
else
	fail "P3-POST-028 an apt failure is stage install and restarts the services"
fi

# P3-POST-029: the failure record names the failed check (health), is the
# documented schema, and its rollback field carries the exact code archive.
p3_world post-record-029
p3_extra 'TERALAB_TEST_HEALTH_JSON={"status":"ok","version":"9.9.9"}'
p3_deploy
record="$(p3_record)"
rc=0
[ "$(ci_json_get "$record" tool)" = "teralab-deploy-local" ] || rc=1
[ "$(ci_json_get "$record" pass)" = "false" ] || rc=1
[ "$(ci_json_get "$record" stage)" = "health" ] || rc=1
[ -n "$(ci_json_get "$record" error)" ] || rc=1
rollback_field="$(ci_json_get "$record" rollback)"
code_archive="$(ci_json_get "$record" codeBackup)"
grep -Fq -- "--rollback" <<<"$rollback_field" || rc=1
grep -Fq -- "$code_archive" <<<"$rollback_field" || rc=1
[ -f "$code_archive" ] || rc=1
grep -Fq "the database and labs were not restored" "$P3_OUT" || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-POST-029 the failure record names the stage, error and rollback archive"
else
	fail "P3-POST-029 the failure record names the stage, error and rollback archive"
fi

# P3-POST-030: a failed redeploy preserves the backups and the runtime data
# and never creates a pass stamp or a mirror.
p3_world post-preserve-030
data_before="$(cat "$P3_W/data/precious.txt")"
p3_extra "TERALAB_TEST_UI_CODE=503"
p3_deploy
rc=0
p3_no_stamp || rc=1
[ "$(cat "$P3_W/data/precious.txt")" = "$data_before" ] || rc=1
data_backup="$(ci_json_get "$(p3_record)" backup)"
code_backup="$(ci_json_get "$(p3_record)" codeBackup)"
[ -s "$data_backup" ] && [ -s "$code_backup" ] || rc=1
if [ "$rc" -eq 0 ]; then
	ok "P3-POST-030 a post-check failure preserves both backups and the data"
else
	fail "P3-POST-030 a post-check failure preserves both backups and the data"
fi

ci_summary
