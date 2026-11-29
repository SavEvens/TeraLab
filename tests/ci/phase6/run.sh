#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 6 — diagnostics, redaction, and security (83 cases).
#
# Covers scripts/live-diagnostics.sh, the read-only root diagnostics helper:
#   RED-001..020  redaction of credentials in journal and checker output;
#   MUT-001..020  no mutating command and no changed file;
#   OUT-001..020  every report section, including SKIP for absent/denied tools;
#   SEC-001..020  secret and file access, privileges, and absent services.
#
# The helper hardcodes /opt/teralab, /var/lib/teralab, and /etc/teralab. Every
# case therefore runs a copy whose three path assignments point at a temp
# sandbox; p6_new_sandbox() refuses any other difference, and P6-SEC-020
# re-asserts that the copy and the product file differ on exactly those lines.
# No case reads the real install, needs root, or writes to the host.
#
# The redaction cases cover every form the helper redacts, including an
# `Authorization: Bearer <token>` header and quoted values (`"token":"abc"`,
# `token="abc"`).
#
# No root, no Docker, no network, no host writes.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck disable=SC1091
source "$HERE/p6lib.sh"
p6_install_shims

p6_verdict() {
	local id="$1" title="$2" rc="$3"
	if [ "$rc" -eq 0 ]; then
		ok "$id $title"
	else
		fail "$id $title"
	fi
}

# Commands whose second recorded field must be a specific read-only verb.
p6_calls_only_verb() {
	awk -F'\t' -v cmd="$1" -v verb="$2" '
		$1 == cmd && $2 != verb { bad = 1 }
		END { exit bad ? 1 : 0 }
	' "$TERALAB_TEST_CALLS"
}

# ---------------------------------------------------------------------------
# Redaction: extract the real redact() function from the product helper so the
# cases test the shipped sed expressions, not a copy embedded in the test.
# ---------------------------------------------------------------------------
p6_extract_redact() {
	python3 - "$P6_REAL_SCRIPT" "$CI_WORK/redact.sh" <<'PY'
import sys

src, dst = sys.argv[1:3]
lines = []
inside = False
for line in open(src, encoding="utf-8").read().splitlines():
    if line == "redact() {":
        inside = True
    if inside:
        lines.append(line)
    if inside and line == "}":
        break
if len(lines) < 4:
    raise SystemExit("redact() not found")
with open(dst, "w", encoding="utf-8") as handle:
    handle.write("\n".join(lines) + "\n")
print(len(lines))
PY
}

p6_extract_redact >/dev/null
# shellcheck disable=SC1091
p6_redact_text() {
	(
		source "$CI_WORK/redact.sh"
		redact
	)
}

# A complete, healthy set of fake-host answers used by the MUT and SEC cases.
p6_table_active() {
	local file="$CI_WORK/systemctl-active.tsv" unit
	: >"$file"
	for unit in "$@"; do
		{
			printf '%s\tActiveState\tactive\n' "$unit"
			printf '%s\tSubState\trunning\n' "$unit"
			printf '%s\tMainPID\t4242\n' "$unit"
			printf '%s\tExecMainStartTimestamp\tThu 2026-01-01 00:00:00 UTC\n' "$unit"
		} >>"$file"
	done
	printf '%s' "$file"
}

p6_stage_full() {
	P6_TABLE="$(p6_table_active teralab-agent apache2 php8.4-fpm)"
	P6_HEALTH="$(p6_health_ok)"
	P6_UI="$(p6_ui_ok)"
	P6_JOURNAL="$CI_WORK/journal.log"
	printf 'agent: service started\nweb: request served\n' >"$P6_JOURNAL"
	P6_DOCKER_NONE="$CI_WORK/docker-none.txt"
	: >"$P6_DOCKER_NONE"
	P6_IP_NONE="$CI_WORK/ip-none.txt"
	: >"$P6_IP_NONE"
	P6_FIND="$CI_WORK/find.txt"
	printf '%s\n' '-rw-r--r-- root:root README.md' >"$P6_FIND"
}

# shellcheck disable=SC2119,SC2120
p6_run_full() {
	p6_run \
		P6_SYSTEMCTL_TABLE="$P6_TABLE" \
		P6_HEALTH_FILE="$P6_HEALTH" \
		P6_UI_FILE="$P6_UI" \
		P6_JOURNAL_FILE="$P6_JOURNAL" \
		P6_DOCKER_FILE="$P6_DOCKER_NONE" \
		P6_IP_FILE="$P6_IP_NONE" \
		P6_FIND_FILE="$P6_FIND" \
		"$@"
}

# ===========================================================================
# RED — redaction (23 cases)
# ===========================================================================
p6_new_sandbox red
P6_RED="$CI_WORK/redacted.txt"

p6_redact_into() {
	printf '%s\n' "$1" | p6_redact_text >"$P6_RED" 2>/dev/null
}

rc=0
p6_redact_into 'api password=hunter2 user=admin'
assert_contains "$P6_RED" 'password=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'hunter2' || rc=1
p6_verdict P6-RED-001 "password= value is redacted" "$rc"

rc=0
p6_redact_into 'api Password=Hunter2 user=admin'
assert_contains "$P6_RED" 'Password=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'Hunter2' || rc=1
p6_verdict P6-RED-002 "Password= is redacted case-insensitively" "$rc"

rc=0
p6_redact_into 'login token=abc123 ok'
assert_contains "$P6_RED" 'token=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
p6_verdict P6-RED-003 "token= value is redacted" "$rc"

rc=0
p6_redact_into 'worker secret=s3cr3t-value done'
assert_contains "$P6_RED" 'secret=<redacted>' || rc=1
assert_not_contains "$P6_RED" 's3cr3t-value' || rc=1
p6_verdict P6-RED-004 "secret= value is redacted" "$rc"

rc=0
p6_redact_into 'form csrf=zzz999 field'
assert_contains "$P6_RED" 'csrf=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'zzz999' || rc=1
p6_verdict P6-RED-005 "csrf= value is redacted" "$rc"

rc=0
p6_redact_into 'config secret: s3cr3t-value'
assert_contains "$P6_RED" 'secret: <redacted>' || rc=1
assert_not_contains "$P6_RED" 's3cr3t-value' || rc=1
p6_verdict P6-RED-006 "colon separator before a secret is redacted" "$rc"

rc=0
p6_redact_into 'auth password = spacedvalue'
assert_contains "$P6_RED" 'password = <redacted>' || rc=1
assert_not_contains "$P6_RED" 'spacedvalue' || rc=1
p6_verdict P6-RED-007 "spaces around the assignment are redacted" "$rc"

rc=0
p6_redact_into 'Authorization: Bearer tok-abc123'
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'tok-abc123' || rc=1
p6_verdict P6-RED-008 "Authorization Bearer token is redacted" "$rc"

rc=0
p6_redact_into 'authorization: bearer tok-abc123'
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'tok-abc123' || rc=1
p6_verdict P6-RED-009 "lowercase authorization bearer token is redacted" "$rc"

rc=0
p6_redact_into 'cookie: session=deadbeef'
assert_contains "$P6_RED" 'cookie: <redacted>' || rc=1
assert_not_contains "$P6_RED" 'deadbeef' || rc=1
p6_verdict P6-RED-010 "cookie value is redacted" "$rc"

rc=0
p6_redact_into 'password=hunter2 token=abc123 secret=s3cr3t'
assert_not_contains "$P6_RED" 'hunter2' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
assert_not_contains "$P6_RED" 's3cr3t' || rc=1
[ "$(grep -o '<redacted>' "$P6_RED" | wc -l | tr -d ' ')" = "3" ] || rc=1
p6_verdict P6-RED-011 "every secret on a line is redacted" "$rc"

rc=0
p6_redact_into 'GET /ui/?token=abc123&page=2'
assert_contains "$P6_RED" '?token=<redacted>&page=2' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
p6_verdict P6-RED-012 "URL query token is redacted" "$rc"

rc=0
p6_redact_into 'GET /ui/?page=2&csrf=zzz999'
assert_contains "$P6_RED" '&csrf=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'zzz999' || rc=1
p6_verdict P6-RED-013 "URL query csrf is redacted" "$rc"

rc=0
p6_redact_into 'GET /ui/?secret=s3cr3t-value&page=2'
assert_contains "$P6_RED" '?secret=<redacted>&page=2' || rc=1
assert_not_contains "$P6_RED" 's3cr3t-value' || rc=1
p6_verdict P6-RED-014 "URL query secret is redacted" "$rc"

rc=0
p6_redact_into 'agent_secret=abc123'
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
p6_verdict P6-RED-015 "agent_secret value is redacted" "$rc"

rc=0
printf 'password=hunter2\ntoken=abc123\nplain line kept\n' | p6_redact_text >"$P6_RED" 2>/dev/null
assert_not_contains "$P6_RED" 'hunter2' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
assert_contains "$P6_RED" 'plain line kept' || rc=1
[ "$(grep -c '<redacted>' "$P6_RED" | tr -d ' ')" = "2" ] || rc=1
p6_verdict P6-RED-016 "multiline output is redacted line by line" "$rc"

rc=0
p6_redact_into 'login token=héllo-wörld café'
assert_contains "$P6_RED" 'token=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'héllo-wörld' || rc=1
assert_contains "$P6_RED" 'café' || rc=1
p6_verdict P6-RED-017 "Unicode secret value is redacted, context kept" "$rc"

rc=0
printf 'header token=abc123 \377\376 tail\n' | p6_redact_text >"$P6_RED" 2>/dev/null
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
p6_verdict P6-RED-018 "binary line loses the ASCII secret value" "$rc"

rc=0
p6_redact_into 'PASSWORD=Hunter2 user=admin'
assert_contains "$P6_RED" 'PASSWORD=<redacted>' || rc=1
assert_not_contains "$P6_RED" 'Hunter2' || rc=1
p6_verdict P6-RED-019 "PASSWORD= is redacted in upper case" "$rc"

rc=0
p6_redact_into 'GET /ui/?password=pw-123&page=2'
assert_contains "$P6_RED" '?password=<redacted>&page=2' || rc=1
assert_not_contains "$P6_RED" 'pw-123' || rc=1
p6_verdict P6-RED-020 "URL query password is redacted" "$rc"

rc=0
p6_redact_into '{"token":"abc123"}'
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
p6_verdict P6-RED-021 "quoted JSON token value is redacted" "$rc"

rc=0
p6_redact_into 'token="abc123"'
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'abc123' || rc=1
p6_verdict P6-RED-022 "quoted assignment token value is redacted" "$rc"

rc=0
p6_redact_into '{"password":"hunter2"}'
assert_contains "$P6_RED" '<redacted>' || rc=1
assert_not_contains "$P6_RED" 'hunter2' || rc=1
p6_verdict P6-RED-023 "quoted JSON password value is redacted" "$rc"

# ===========================================================================
# MUT — no mutation (20 cases)
# ===========================================================================
p6_new_sandbox mut
p6_make_trees
p6_seed_secrets
p6_stage_full

rc=0
p6_run_full
[ "$P6_RC" -eq 0 ] || rc=1
p6_calls_dont_match '^systemctl	(start|stop|restart|reload|try-restart|force-reload|enable|disable|mask|unmask|kill|isolate|set-property|daemon-reload)' || rc=1
[ ! -s "$TERALAB_TEST_FAILURES" ] || rc=1
p6_verdict P6-MUT-001 "no mutating systemctl verb is invoked" "$rc"

rc=0
p6_run_full
p6_calls_only_verb systemctl show || rc=1
p6_calls_dont_match '^systemctl	(start|stop|restart)' || rc=1
p6_verdict P6-MUT-002 "systemctl is only queried with show" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^ip	.*link	(add|del|delete)' || rc=1
p6_verdict P6-MUT-003 "no ip link add or delete is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^ip	.*(link	del|link	delete|addr	(add|del)|route	(add|del))' || rc=1
p6_verdict P6-MUT-004 "no ip address, route, or link deletion is invoked" "$rc"

rc=0
p6_run_full
grep -Eq '^ip	-br	link	show$' "$TERALAB_TEST_CALLS" || rc=1
[ "$(grep -c '^ip	' "$TERALAB_TEST_CALLS" | tr -d ' ')" = "1" ] || rc=1
p6_verdict P6-MUT-005 "ip is queried once with -br link show" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^docker	run' || rc=1
p6_verdict P6-MUT-006 "no docker run is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^docker	exec' || rc=1
p6_verdict P6-MUT-007 "no docker exec is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^docker	(rm|rmi|prune|pull|create|start|stop|kill|restart)' || rc=1
p6_verdict P6-MUT-008 "no destructive docker verb is invoked" "$rc"

rc=0
p6_run_full
p6_calls_only_verb docker ps || rc=1
p6_verdict P6-MUT-009 "docker is only queried with ps" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^apt-get(	|$)' || rc=1
p6_calls_dont_match '^apt(	|$)' || rc=1
p6_verdict P6-MUT-010 "no apt command is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^dpkg(	|$)' || rc=1
p6_verdict P6-MUT-011 "no dpkg command is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^rm(	|$)' || rc=1
p6_verdict P6-MUT-012 "no rm command is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^tar(	|$)' || rc=1
p6_verdict P6-MUT-013 "no tar command is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^(chmod|chown|mv|cp|tee|dd|mount|umount|sysctl|kill|service|systemd-run|iptables|nft|modprobe)(	|$)' || rc=1
p6_verdict P6-MUT-014 "no other host-changing command is invoked" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^check-install-perms(	|$)' || rc=1
p6_out_has '[SKIP] install perms: needs root; re-run with sudo' || rc=1
p6_verdict P6-MUT-015 "an unprivileged run never executes the permission checker" "$rc"

rc=0
before="$(p6_sandbox_digest)"
p6_run_full
after="$(p6_sandbox_digest)"
[ "$before" = "$after" ] || rc=1
p6_verdict P6-MUT-016 "the sandbox tree is byte-identical after a run" "$rc"

rc=0
p6_run P6_HEALTH_EXIT=7 P6_UI_EXIT=7 P6_JOURNAL_EXIT=1 \
	P6_STAT_EXIT=1 P6_FIND_EXIT=1 P6_DOCKER_EXIT=1 P6_IP_EXIT=1
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[FAIL] health:' || rc=1
p6_calls_dont_match '^(rm|tar|apt-get|dpkg|chmod|chown|mv|cp|tee|dd|mount|kill|cat)(	|$)' || rc=1
p6_calls_dont_match '^systemctl	(start|stop|restart|enable|disable|mask)' || rc=1
[ ! -s "$TERALAB_TEST_FAILURES" ] || rc=1
p6_verdict P6-MUT-017 "the failure path is still read-only and exits 0" "$rc"

rc=0
p6_run_full
first_calls="$(cat "$TERALAB_TEST_CALLS")"
cp -- "$P6_OUT" "$CI_WORK/mut018-first.out"
p6_run_full
second_calls="$(cat "$TERALAB_TEST_CALLS")"
[ "$first_calls" = "$second_calls" ] || rc=1
cmp -s "$CI_WORK/mut018-first.out" "$P6_OUT" || rc=1
p6_verdict P6-MUT-018 "a second run repeats the same read-only call sequence" "$rc"

rc=0
product_before="$(sha256sum "$P6_REAL_SCRIPT" | awk '{print $1}')"
copy_before="$(sha256sum "$P6_SCRIPT" | awk '{print $1}')"
p6_run_full
product_after="$(sha256sum "$P6_REAL_SCRIPT" | awk '{print $1}')"
copy_after="$(sha256sum "$P6_SCRIPT" | awk '{print $1}')"
[ "$product_before" = "$product_after" ] || rc=1
[ "$copy_before" = "$copy_after" ] || rc=1
p6_verdict P6-MUT-019 "neither the product helper nor the sandbox copy is modified" "$rc"

rc=0
chmod -R a-w "$P6_SANDBOX"
p6_run_full
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[OK]   health: status=ok version=1.5.1' || rc=1
chmod -R u+w "$P6_SANDBOX"
p6_verdict P6-MUT-020 "the helper runs with a read-only sandbox tree" "$rc"

# ===========================================================================
# OUT — report sections (20 cases)
# ===========================================================================
p6_new_sandbox out
p6_make_trees
health_ok="$(p6_health_ok)"
ui_ok="$(p6_ui_ok)"
docker_none="$(p6_empty)"
ip_none="$(p6_empty)"

rc=0
table="$(p6_table_active teralab-agent apache2 php8.4-fpm)"
p6_run P6_SYSTEMCTL_TABLE="$table" P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok" \
	P6_DOCKER_FILE="$docker_none" P6_IP_FILE="$ip_none"
p6_out_has '[OK]   service teralab-agent: active/running pid=4242' || rc=1
p6_out_has '[OK]   service apache2: active/running pid=4242' || rc=1
p6_out_has '[OK]   service php8.4-fpm: active/running pid=4242' || rc=1
p6_verdict P6-OUT-001 "active services are reported with state and PID" "$rc"

rc=0
table="$(p6_table_active teralab-agent php8.4-fpm)"
printf 'apache2\tActiveState\tfailed\napache2\tSubState\tfailed\napache2\tMainPID\t0\n' >>"$table"
p6_run P6_SYSTEMCTL_TABLE="$table" P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] service apache2: failed/failed pid=0' || rc=1
p6_out_has '[OK]   service teralab-agent: active/running' || rc=1
p6_verdict P6-OUT-002 "an inactive service is reported as FAIL" "$rc"

rc=0
p6_run P6_SYSTEMCTL_EMPTY=1 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] service teralab-agent: no state' || rc=1
[ "$(grep -c 'no state (unit missing or systemd unavailable)' "$P6_OUT" | tr -d ' ')" = "3" ] || rc=1
p6_verdict P6-OUT-003 "missing unit state is reported for every service" "$rc"

rc=0
p6_run P6_ABSENT=systemctl P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[SKIP] systemd is unavailable; service state not checked' || rc=1
p6_out_lacks '[OK]   service ' || rc=1
p6_verdict P6-OUT-004 "an absent systemd produces one clear SKIP" "$rc"

rc=0
printf 'api password=hunter2 token=abc123\nweb: request served\nworker: idle\n' >"$CI_WORK/out-journal.log"
p6_run P6_JOURNAL_FILE="$CI_WORK/out-journal.log" P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[OK]   journal: 3 recent lines (redacted)' || rc=1
p6_out_has '       | web: request served' || rc=1
p6_out_lacks 'hunter2' || rc=1
p6_out_lacks 'abc123' || rc=1
p6_verdict P6-OUT-005 "the journal section is bounded, prefixed, and redacted" "$rc"

rc=0
p6_run P6_JOURNAL_EXIT=1 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[SKIP] journal: not readable (journalctl failed)' || rc=1
p6_verdict P6-OUT-006 "an unreadable journal is a SKIP, not a crash" "$rc"

rc=0
p6_run P6_ABSENT=journalctl P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[SKIP] journal: journalctl is unavailable' || rc=1
p6_verdict P6-OUT-007 "an absent journalctl is a SKIP" "$rc"

rc=0
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[OK]   health: status=ok version=1.5.1' || rc=1
p6_verdict P6-OUT-008 "health ok reports the status and version" "$rc"

rc=0
printf '%s\n' '{"status":"degraded","version":"1.5.1"}' >"$CI_WORK/out-health-bad.json"
p6_run P6_HEALTH_FILE="$CI_WORK/out-health-bad.json" P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] health: status=degraded (expected ok)' || rc=1
p6_verdict P6-OUT-009 "a non-ok health status is a FAIL" "$rc"

rc=0
p6_run P6_HEALTH_EXIT=7 P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] health: http://127.0.0.1/api/v2/health is not reachable' || rc=1
p6_verdict P6-OUT-010 "an unreachable health endpoint is a FAIL" "$rc"

rc=0
printf 'this is not json\n' >"$CI_WORK/out-health-text.txt"
p6_run P6_HEALTH_FILE="$CI_WORK/out-health-text.txt" P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] health: status=unknown' || rc=1
p6_verdict P6-OUT-011 "a non-JSON health body is a FAIL, not invented data" "$rc"

rc=0
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[OK]   ui: HTTP 200 at http://127.0.0.1/ui/' || rc=1
p6_out_has '[OK]   header: content-security-policy present' || rc=1
p6_out_has '[OK]   header: x-content-type-options present' || rc=1
p6_out_has '[OK]   header: x-frame-options present' || rc=1
p6_verdict P6-OUT-012 "UI 200 and all three security headers are OK" "$rc"

rc=0
ui500="$(p6_ui_status 500)"
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui500"
p6_out_has '[FAIL] ui: HTTP 500 at http://127.0.0.1/ui/' || rc=1
p6_verdict P6-OUT-013 "a non-200 UI status is a FAIL" "$rc"

rc=0
cat >"$CI_WORK/out-ui-no-frame.txt" <<'EOF'
HTTP/1.1 200 OK
Content-Security-Policy: default-src 'self'
X-Content-Type-Options: nosniff
EOF
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$CI_WORK/out-ui-no-frame.txt"
p6_out_has '[OK]   header: content-security-policy present' || rc=1
p6_out_has '[FAIL] header: x-frame-options missing' || rc=1
p6_verdict P6-OUT-014 "a missing security header is a FAIL" "$rc"

rc=0
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_EXIT=7
p6_out_has '[FAIL] ui: http://127.0.0.1/ui/ is not reachable' || rc=1
p6_verdict P6-OUT-015 "an unreachable UI is a FAIL" "$rc"

rc=0
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[SKIP] install perms: needs root; re-run with sudo' || rc=1
p6_calls_dont_match '^check-install-perms(	|$)' || rc=1
p6_verdict P6-OUT-016 "install perms is a SKIP for an unprivileged run" "$rc"

rc=0
p6_run P6_FAKE_EUID=0 P6_PE_TEXT='all checks passed' \
	P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[OK]   install perms: all checks passed' || rc=1
[ "$(grep -c '^check-install-perms	' "$TERALAB_TEST_CALLS" | tr -d ' ')" = "1" ] || rc=1
p6_verdict P6-OUT-017 "root install perms OK is reported" "$rc"

rc=0
p6_run P6_FAKE_EUID=0 P6_PE_EXIT=1 P6_PE_TEXT='database is world readable' \
	P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] install perms: database is world readable' || rc=1
p6_verdict P6-OUT-018 "root install perms failure is a FAIL" "$rc"

rc=0
stat_line='drwxr-x--- root:teralab'
printf '%s\n' '-rw-r----- root:teralab README.md' >"$CI_WORK/out-find.txt"
printf 'abc123%slab-one%steralab-lab-1%srunning%slab-1%s<no value>\n' \
	$'\t' $'\t' $'\t' $'\t' $'\t' >"$CI_WORK/out-docker-lab.txt"
printf 'tl0%sUP%stl0: <BROADCAST,MULTICAST,UP>\n' $'\t' $'\t' >"$CI_WORK/out-ip-tl.txt"
p6_run P6_STAT_LINE="$stat_line" P6_FIND_FILE="$CI_WORK/out-find.txt" \
	P6_DOCKER_FILE="$CI_WORK/out-docker-lab.txt" P6_IP_FILE="$CI_WORK/out-ip-tl.txt" \
	P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has "[OK]   mode matrix: $stat_line $P6_SANDBOX/opt/teralab" || rc=1
p6_out_has '       | -rw-r----- root:teralab README.md' || rc=1
p6_out_has '[FAIL] containers: TeraLab-labelled containers are running' || rc=1
p6_out_has '       | abc123' || rc=1
p6_out_has '[OK]   network: TeraLab link(s) present' || rc=1
p6_out_has '       | tl0' || rc=1
p6_verdict P6-OUT-019 "present inventory state is listed for modes, containers, and links" "$rc"

rc=0
rm -rf -- "$P6_SANDBOX/opt/teralab" "$P6_SANDBOX/var/lib/teralab" "$P6_SANDBOX/etc/teralab"
p6_run P6_DOCKER_FILE="$docker_none" P6_IP_FILE="$ip_none" \
	P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$(grep -c 'is absent' "$P6_OUT" | tr -d ' ')" = "3" ] || rc=1
p6_out_has '[OK]   containers: no TeraLab-labelled containers' || rc=1
p6_out_has '[OK]   network: no tl* links' || rc=1
p6_verdict P6-OUT-020 "absent trees and empty inventories are marked SKIP/OK" "$rc"

# ===========================================================================
# SEC — secret and file access (20 cases)
# ===========================================================================
p6_new_sandbox sec
p6_make_trees
p6_seed_secrets
p6_stage_full

rc=0
p6_run_full
p6_out_lacks 'synthetic-agent-secret-7f3a91c2' || rc=1
p6_err_lacks 'synthetic-agent-secret-7f3a91c2' || rc=1
p6_calls_dont_match 'agent\.secret' || rc=1
grep -q 'synthetic-agent-secret-7f3a91c2' "$P6_SANDBOX/var/lib/teralab/agent.secret" || rc=1
p6_verdict P6-SEC-001 "the agent secret file is never read" "$rc"

rc=0
p6_run_full
p6_out_lacks 'synthetic-setup-token-9c1b44de' || rc=1
p6_err_lacks 'synthetic-setup-token-9c1b44de' || rc=1
p6_calls_dont_match 'setup\.token' || rc=1
p6_verdict P6-SEC-002 "the first-run setup token is never read" "$rc"

rc=0
p6_run_full
p6_out_lacks 'synthetic-db-row-5d2e7a10' || rc=1
p6_calls_dont_match 'teralab\.db' || rc=1
p6_calls_dont_match '(sqlite|\.sqlite)' || rc=1
p6_verdict P6-SEC-003 "the database file is never read" "$rc"

rc=0
p6_run_full
p6_out_lacks 'synthetic-lab-token-4a8c63ff' || rc=1
p6_out_lacks 'synthetic-image-token-2b6d90ee' || rc=1
p6_calls_dont_match 'labs/' || rc=1
p6_calls_dont_match 'images/' || rc=1
p6_verdict P6-SEC-004 "lab and image contents are never read" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^docker	(exec|inspect|logs|env)' || rc=1
p6_calls_dont_match 'docker.*(exec|--env|environment)' || rc=1
p6_verdict P6-SEC-005 "container environments are never inspected" "$rc"

rc=0
p6_run_full
p6_calls_dont_match '^journalctl	.*(--file|-D|--directory)' || rc=1
p6_calls_dont_match '^cat(	|$)' || rc=1
p6_calls_match '^journalctl	--no-pager	--quiet	-n	40	-o	cat	-u	teralab-agent' || rc=1
p6_verdict P6-SEC-006 "journal content is read only through unit-scoped journalctl" "$rc"

rc=0
p6_run P6_STAT_EXIT=13 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[FAIL] mode matrix: cannot stat' || rc=1
p6_out_lacks 'synthetic-agent-secret-7f3a91c2' || rc=1
p6_verdict P6-SEC-007 "stat permission denial is a FAIL and does not crash" "$rc"

rc=0
p6_run P6_FIND_EXIT=13 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[SKIP] mode matrix: cannot list' || rc=1
p6_verdict P6-SEC-008 "find permission denial is a SKIP" "$rc"

rc=0
p6_run P6_JOURNAL_EXIT=13 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[SKIP] journal: not readable (journalctl failed)' || rc=1
p6_err_lacks 'permission denied' || rc=1
p6_verdict P6-SEC-009 "journal permission denial is a SKIP without leaking errors" "$rc"

rc=0
p6_run P6_DOCKER_EXIT=13 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[SKIP] containers: docker ps is not permitted' || rc=1
p6_out_lacks 'permission denied while trying' || rc=1
p6_verdict P6-SEC-010 "docker permission denial is a SKIP" "$rc"

rc=0
p6_run P6_IP_EXIT=13 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[SKIP] network: ip link is not readable' || rc=1
p6_verdict P6-SEC-011 "ip permission denial is a SKIP" "$rc"

rc=0
p6_run P6_FAKE_EUID=1000 P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_calls_dont_match '^check-install-perms(	|$)' || rc=1
p6_out_has '[SKIP] install perms: needs root; re-run with sudo' || rc=1
p6_verdict P6-SEC-012 "an unprivileged run is the normal path and skips the checker" "$rc"

rc=0
p6_run P6_FAKE_EUID=0 P6_PE_TEXT='install perms: all checks passed' \
	P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
[ "$(grep -c '^check-install-perms	' "$TERALAB_TEST_CALLS" | tr -d ' ')" = "1" ] || rc=1
p6_calls_match "^check-install-perms	--root	$P6_SANDBOX/opt/teralab	--data	$P6_SANDBOX/var/lib/teralab	--etc	$P6_SANDBOX/etc/teralab$" || rc=1
p6_calls_dont_match '^check-install-perms	.*(--helper|agent\.secret|setup\.token)' || rc=1
p6_verdict P6-SEC-013 "the root checker gets only the three path options" "$rc"

rc=0
p6_run P6_ABSENT=systemctl P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok" \
	P6_DOCKER_FILE="$docker_none" P6_IP_FILE="$ip_none"
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_has '[SKIP] systemd is unavailable; service state not checked' || rc=1
p6_out_has '[OK]   health: status=ok version=1.5.1' || rc=1
p6_out_has 'Diagnostics complete (read-only).' || rc=1
p6_verdict P6-SEC-014 "an absent systemd leaves a complete, useful report" "$rc"

rc=0
p6_run P6_ABSENT=docker P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[SKIP] containers: docker is unavailable' || rc=1
p6_out_has '[OK]   health: status=ok version=1.5.1' || rc=1
p6_verdict P6-SEC-015 "an absent Docker client is a SKIP" "$rc"

rc=0
p6_run P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok" \
	TERALAB_AGENT_SECRET=synthetic-env-secret-1a2b3c \
	TERALAB_TOKEN=synthetic-env-token-4d5e6f
p6_out_lacks 'synthetic-env-secret-1a2b3c' || rc=1
p6_out_lacks 'synthetic-env-token-4d5e6f' || rc=1
p6_err_lacks 'synthetic-env-secret-1a2b3c' || rc=1
p6_verdict P6-SEC-016 "secret environment variables are not printed" "$rc"

rc=0
p6_run_full
for token in synthetic-agent-secret-7f3a91c2 synthetic-setup-token-9c1b44de \
	synthetic-db-row-5d2e7a10 synthetic-lab-token-4a8c63ff synthetic-image-token-2b6d90ee; do
	if grep -Fq -- "$token" "$P6_OUT" || grep -Fq -- "$token" "$P6_ERR"; then
		printf '# leaked synthetic token: %s\n' "$token" >&2
		rc=1
	fi
done
p6_verdict P6-SEC-017 "no seeded secret value appears in stdout or stderr" "$rc"

rc=0
p6_run P6_FAKE_EUID=0 P6_PE_EXIT=1 \
	P6_PE_TEXT='password=hunter2 token=abc123 sqlite world readable' \
	P6_HEALTH_FILE="$health_ok" P6_UI_FILE="$ui_ok"
p6_out_has '[FAIL] install perms: password=<redacted> token=<redacted> sqlite world readable' || rc=1
p6_out_lacks 'hunter2' || rc=1
p6_out_lacks 'abc123' || rc=1
p6_verdict P6-SEC-018 "checker output is redacted on the FAIL path" "$rc"

rc=0
chmod 000 "$P6_SANDBOX/var/lib/teralab/agent.secret" \
	"$P6_SANDBOX/var/lib/teralab/setup.token" "$P6_SANDBOX/var/lib/teralab/teralab.db"
p6_run_full
[ "$P6_RC" -eq 0 ] || rc=1
p6_out_lacks 'synthetic-agent-secret-7f3a91c2' || rc=1
p6_out_lacks 'synthetic-setup-token-9c1b44de' || rc=1
p6_verdict P6-SEC-019 "an unreadable secret file does not change the report" "$rc"
chmod 600 "$P6_SANDBOX/var/lib/teralab/agent.secret" \
	"$P6_SANDBOX/var/lib/teralab/setup.token" "$P6_SANDBOX/var/lib/teralab/teralab.db"

rc=0
diff_out="$CI_WORK/sec020.diff"
diff -u "$P6_REAL_SCRIPT" "$P6_SCRIPT" >"$diff_out" || true
[ "$(grep -cE '^[+-](ROOT|DATA|ETC_DIR)=' "$diff_out" | tr -d ' ')" = "6" ] || rc=1
[ "$(grep -cE '^[+-][^+-]' "$diff_out" | tr -d ' ')" = "6" ] || rc=1
grep -q -- '^-ROOT="/opt/teralab"$' "$diff_out" || rc=1
grep -q -- "^-ETC_DIR=\"/etc/teralab\"$" "$diff_out" || rc=1
p6_verdict P6-SEC-020 "the sandbox copy differs from the product only in the three paths" "$rc"

ci_summary
