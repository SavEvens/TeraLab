#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 8: Debian 13 VM integration scenarios.
#
# Runs 30 TAP cases against a disposable Debian 13 VM owned by
# tests/vm/provision.sh. The list and order come from
# tests/ci/phase8/inventory.tsv; each row dispatches p8_case_<nnn> below, so
# the inventory and the runner cannot drift.
#
# What the runner does, in order:
#   1. start the VM (TCG, user-mode networking) and wait for SSH;
#   2. purge any previous TeraLab install and remove /opt, /etc and /var state;
#   3. copy the candidate .deb and scripts/check-install-perms.sh;
#   4. fresh install, permission matrix, first-run setup, health/UI/headers;
#   5. VPCS lab start/stop/console and process identity;
#   6. logrotate, reboot persistence, reinstall, upgrade, rollback, purge.
#
# Secrets: the setup token, the agent secret, session cookies and the synthetic
# administrator password are never printed. Guest install/upgrade logs that can
# contain the one-time token are mode 0600 in /tmp/p8 and are never dumped;
# only dpkg/apt error lines are quoted on failure.
#
# The VM is disposable and lives outside the repository. Nothing here writes
# to the host outside $TERALAB_VM_DIR and a private temp directory.
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
PROV="$HERE/provision.sh"
INVENTORY="$ROOT/tests/ci/phase8/inventory.tsv"

[ -x "$PROV" ] || { printf 'phase8: missing %s\n' "$PROV" >&2; exit 2; }
[ -f "$INVENTORY" ] || { printf 'phase8: missing %s\n' "$INVENTORY" >&2; exit 2; }

# Single source of defaults: ask provision.sh for the resolved VM settings.
# shellcheck disable=SC2046
eval "$("$PROV" print-env)"
export TERALAB_VM_DIR TERALAB_VM_SSH_KEY TERALAB_VM_SSH_PORT TERALAB_VM_WEB_PORT
export TERALAB_VM_SSH_USER TERALAB_VM_SSH_TIMEOUT TERALAB_VM_BOOT_TIMEOUT
export TERALAB_VM_GUEST_DIR

API="http://127.0.0.1:$TERALAB_VM_WEB_PORT"
PRODUCT_VERSION="$(tr -d '[:space:]' <"$ROOT/TERALAB_VERSION")"
expected_deb_version() {
	local version="${PRODUCT_VERSION#v}"
	case "$version" in
		*-*) printf '%s~%s-1\n' "${version%%-*}" "${version#*-}" ;;
		*) printf '%s-1\n' "$version" ;;
	esac
}
DEB="${TERALAB_DEB:-$(find "$ROOT/dist" -maxdepth 1 -name 'teralab_*_amd64.deb' -print 2>/dev/null | sort | tail -n 1)}"
if [ -z "$DEB" ] || [ ! -f "$DEB" ]; then
	printf 'phase8: candidate .deb not found\n' >&2
	exit 2
fi

WORK="$(mktemp -d "${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}/teralab-p8.XXXXXX")"
chmod 700 "$WORK"
: >"$WORK/cookies"
chmod 600 "$WORK/cookies"
: >"$WORK/headers"
: >"$WORK/body"

TOTAL=0
FAILED=0

cleanup() {
	local rc=$?
	trap - EXIT INT TERM
	if [ -s "$WORK/cookies" ] && [ -f "$WORK/lab_id" ]; then
		local csrf=""
		[ -f "$WORK/csrf" ] && csrf="$(cat "$WORK/csrf")"
		timeout 20 curl -sS -o /dev/null -X POST \
			-b "$WORK/cookies" -H "X-CSRF-Token: $csrf" \
			"$API/api/v2/labs/$(cat "$WORK/lab_id")/stop" >/dev/null 2>&1 || true
	fi
	"$PROV" close >/dev/null 2>&1 || true
	if [ "${TERALAB_VM_STOP_ON_EXIT:-0}" = "1" ]; then
		"$PROV" stop >/dev/null 2>&1 || true
	fi
	rm -rf "$WORK"
	exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# ---------------------------------------------------------------------------
# TAP and assertions
# ---------------------------------------------------------------------------
ok() {
	TOTAL=$((TOTAL + 1))
	printf 'ok %d - %s\n' "$TOTAL" "$*"
}

fail() {
	TOTAL=$((TOTAL + 1))
	FAILED=$((FAILED + 1))
	printf 'not ok %d - %s\n' "$TOTAL" "$*"
}

run_case() {
	local id="$1" title="$2" fn="$3" out rc
	if out="$("$fn" </dev/null 2>&1)"; then
		rc=0
	else
		rc=$?
	fi
	TOTAL=$((TOTAL + 1))
	if [ "$rc" -eq 0 ]; then
		printf 'ok %d - %s %s\n' "$TOTAL" "$id" "$title"
		return 0
	fi
	FAILED=$((FAILED + 1))
	printf 'not ok %d - %s %s\n' "$TOTAL" "$id" "$title"
	if [ -n "$out" ]; then
		printf '%s\n' "$out" | sed 's/^/# /'
	fi
	return 0
}

die() {
	printf '%s\n' "$*" >&2
	return 1
}

check_eq() {
	local expected="$1" actual="$2" label="${3:-value}"
	[ "$expected" = "$actual" ] && return 0
	printf '%s: expected %q, got %q\n' "$label" "$expected" "$actual" >&2
	return 1
}

check_contains() {
	local haystack="$1" needle="$2" label="${3:-value}"
	case "$haystack" in
		*"$needle"*) return 0 ;;
	esac
	printf '%s: %q does not contain %q\n' "$label" "$haystack" "$needle" >&2
	return 1
}

check_uint() {
	local value="$1" label="$2"
	case "$value" in
		''|*[!0-9]*) printf '%s: not a non-negative integer: %q\n' "$label" "$value" >&2; return 1 ;;
	esac
}

# ---------------------------------------------------------------------------
# Guest and HTTP helpers
# ---------------------------------------------------------------------------
vm() {
	local rc=0
	timeout "$TERALAB_VM_SSH_TIMEOUT" "$PROV" ssh "$@" </dev/null || rc=$?
	if [ "$rc" -ne 0 ]; then
		printf 'guest command failed (%s): %s\n' "$rc" "$*" >&2
	fi
	return "$rc"
}

vm_sh() {
	local rc=0
	timeout "$TERALAB_VM_SSH_TIMEOUT" "$PROV" ssh bash -s || rc=$?
	if [ "$rc" -ne 0 ]; then
		printf 'guest script failed (%s)\n' "$rc" >&2
	fi
	return "$rc"
}

# Package install, upgrade and purge legitimately take many minutes under TCG,
# where dpkg unpack and configure are CPU-bound (a bare VM dependency install
# can take 45 minutes). These wrappers use a longer timeout.
vm_sh_long() {
	local rc=0
	timeout "${TERALAB_VM_LONG_TIMEOUT:-5400}" "$PROV" ssh bash -s || rc=$?
	if [ "$rc" -ne 0 ]; then
		printf 'guest script failed (%s)\n' "$rc" >&2
	fi
	return "$rc"
}

# Guest script with positional arguments: vm_script ARG... <<'EOS'
vm_script() {
	local rc=0
	timeout "$TERALAB_VM_SSH_TIMEOUT" "$PROV" ssh bash -s -- "$@" || rc=$?
	if [ "$rc" -ne 0 ]; then
		printf 'guest script failed (%s)\n' "$rc" >&2
	fi
	return "$rc"
}

http() {
	local method="$1" path="$2" code rc=0
	shift 2
	code="$(curl -sS --max-time 60 -o "$WORK/body" -D "$WORK/headers" \
		-w '%{http_code}' -X "$method" -b "$WORK/cookies" -c "$WORK/cookies" \
		"$@" "$API$path")" || rc=$?
	if [ "$rc" -ne 0 ]; then
		printf 'http %s %s failed (%s)\n' "$method" "$path" "$rc" >&2
		return 1
	fi
	printf '%s' "$code"
}

json_get() {
	python3 - "$1" "$2" <<'PY'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as handle:
    node = json.load(handle)
for part in sys.argv[2].split("."):
    if isinstance(node, list):
        node = node[int(part)]
    else:
        node = node[part]
if isinstance(node, bool):
    print("true" if node else "false")
elif node is None:
    print("null")
else:
    print(node)
PY
}

header_value() {
	grep -i "^$1:" "$WORK/headers" | tail -n 1 \
		| cut -d: -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' \
		| tr -d '\r'
}

csrf() {
	[ -s "$WORK/csrf" ] || die 'no CSRF token captured'
	cat "$WORK/csrf"
}

save_csrf() {
	python3 - "$WORK/body" "$WORK/csrf" <<'PY'
import json
import os
import sys

with open(sys.argv[1], encoding="utf-8") as handle:
    document = json.load(handle)
token = document.get("csrf_token")
if not isinstance(token, str) or token == "":
    raise SystemExit("response has no csrf_token")
with open(sys.argv[2], "w", encoding="utf-8") as handle:
    handle.write(token)
os.chmod(sys.argv[2], 0o600)
PY
}

lab_id() {
	[ -s "$WORK/lab_id" ] || die 'no lab id captured'
	cat "$WORK/lab_id"
}

login_admin() {
	local code
	code="$(http POST /api/v2/auth/login \
		-H 'Content-Type: application/json' \
		--data-binary @"$WORK/admin.json")"
	if [ "$code" != "200" ]; then
		die "login returned $code"
		return 1
	fi
	save_csrf
}

api_me() {
	local code user role
	code="$(http GET /api/v2/auth/me)"
	if [ "$code" != "200" ]; then
		die "auth/me returned $code"
		return 1
	fi
	user="$(json_get "$WORK/body" user.username)" || return 1
	role="$(json_get "$WORK/body" user.role)" || return 1
	check_eq "admin" "$user" "auth/me user"
	check_eq "admin" "$role" "auth/me role"
	save_csrf
}

poll_node() {
	local want="$1" ready="${2:-}" timeout="${3:-180}"
	local deadline state="" current_ready="" code
	deadline=$(( $(date +%s) + timeout ))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		code="$(http GET "/api/v2/labs/$(lab_id)/nodes")" || return 1
		if [ "$code" = "200" ]; then
			state="$(json_get "$WORK/body" data.nodes.0.state 2>/dev/null || true)"
			current_ready="$(json_get "$WORK/body" data.nodes.0.ready 2>/dev/null || true)"
			if [ "$state" = "$want" ] \
				&& { [ -z "$ready" ] || [ "$current_ready" = "$ready" ]; }; then
				return 0
			fi
		fi
		sleep 2
	done
	printf 'node did not reach state=%s ready=%s (last state=%s ready=%s)\n' \
		"$want" "${ready:-any}" "${state:-?}" "${current_ready:-?}" >&2
	return 1
}

poll_no_vpcs() {
	local timeout="${1:-30}"
	local deadline
	deadline=$(( $(date +%s) + timeout ))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		if vm sudo -n pgrep -x vpcs >/dev/null 2>&1; then
			sleep 2
			continue
		fi
		return 0
	done
	die 'a vpcs process is still running'
}

guest_db_idle() {
	vm_sh <<'EOS' >/dev/null 2>&1
test ! -e /var/lib/teralab/database.sdb-wal
test ! -e /var/lib/teralab/database.sdb-shm
EOS
}

wait_db_idle() {
	local _
	for _ in $(seq 1 20); do
		guest_db_idle && return 0
		sleep 1
	done
	return 0
}

refresh_guest_tools() {
	"$PROV" copy-artifact "$DEB" >/dev/null || die 'artifact copy failed'
	"$PROV" copy-scripts >/dev/null || die 'script copy failed'
}

sha_guest() {
	vm sudo -n sha256sum "$1" | awk '{print $1}'
}

# The remote shell re-parses an ssh command, so arguments with spaces or a
# bare ${...} must be sent inside a quoted guest script, not as ssh argv.
# stat_line prints "mode owner group" for one path.
stat_line() {
	vm_script "$1" <<'EOS'
set -e
sudo -n stat -c '%a %U %G' "$1"
EOS
}

# The remote shell re-parses an ssh command, so a bare -f=${Version} would
# expand to an empty string. Run dpkg-query inside a quoted guest script.
installed_version() {
	vm_sh <<'EOS'
set -e
dpkg-query -W -f='${Version}' teralab
EOS
}

package_installed() {
	vm_sh <<'EOS'
dpkg-query -W -f='${Status}' teralab 2>/dev/null | grep -qx 'install ok installed'
EOS
}

lab_exists_in_list() {
	local id="$1" code
	code="$(http GET /api/v2/labs)" || return 1
	[ "$code" = "200" ] || die "labs list returned $code"
	python3 - "$WORK/body" "$id" <<'PY'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as handle:
    document = json.load(handle)
rows = document.get("data", [])
if isinstance(rows, dict):
    rows = rows.get("labs", [])
sys.exit(0 if any(str(row.get("id")) == sys.argv[2] for row in rows) else 1)
PY
}

lab_absent_from_list() {
	local id="$1" code
	code="$(http GET /api/v2/labs)" || return 1
	[ "$code" = "200" ] || die "labs list returned $code"
	python3 - "$WORK/body" "$id" <<'PY'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as handle:
    document = json.load(handle)
rows = document.get("data", [])
if isinstance(rows, dict):
    rows = rows.get("labs", [])
sys.exit(1 if any(str(row.get("id")) == sys.argv[2] for row in rows) else 0)
PY
}

# ---------------------------------------------------------------------------
# Case 001-011: fresh install, permission matrix, health, UI, headers
# ---------------------------------------------------------------------------
p8_case_001() {
	vm_sh <<'EOS'
set -e
cd /tmp/p8
# A freshly built cloud image ships no package lists. Fetch them once; the
# dependency resolution under test is the simulation below, not apt update.
if ! ls /var/lib/apt/lists/*_Packages >/dev/null 2>&1; then
	sudo -n apt-get update >apt-update.log 2>&1 || {
		printf 'apt-get update failed; retrying once\n'
		sudo -n apt-get update >apt-update.log 2>&1
	}
	chmod 600 apt-update.log
fi
out="$(sudo -n apt-get install -s ./teralab-candidate.deb 2>&1)" || {
	printf 'apt simulation failed:\n%s\n' "$out"
	exit 1
}
printf '%s\n' "$out" | grep -Eq '^Inst teralab ' || {
	printf 'apt did not plan a teralab install:\n%s\n' "$out"
	exit 1
}
if printf '%s\n' "$out" | grep -Eq '^E:|unmet dependencies|Unable to correct'; then
	printf 'apt simulation reported an error:\n%s\n' "$out"
	exit 1
fi
sudo -n apt-get check >/dev/null
EOS
}

p8_case_002() {
	vm_sh_long <<'EOS'
set -e
cd /tmp/p8
if ! sudo -n env DEBIAN_FRONTEND=noninteractive apt-get install -y ./teralab-candidate.deb \
	>install.log 2>&1; then
	chmod 600 install.log 2>/dev/null || true
	printf 'apt-get install failed; error lines follow (token lines filtered):\n'
	grep -iE '^(E:|dpkg: error|Errors were|Setting up )' install.log | tail -n 10 || true
	exit 1
fi
chmod 600 install.log
grep -q 'Setting up teralab' install.log
dpkg-query -W -f='${Status}' teralab | grep -qx 'install ok installed'
EOS
}

p8_case_003() {
	local installed deb expected
	installed="$(installed_version)"
	deb="$(vm dpkg-deb -f /tmp/p8/teralab-candidate.deb Version)"
	expected="$(expected_deb_version)"
	check_eq "$deb" "$installed" "installed version"
	check_eq "$expected" "$installed" "artifact version derived from TERALAB_VERSION"
}

p8_case_004() {
	local line len groups
	line="$(stat_line /etc/teralab/setup.token)"
	check_eq "640 root teralab" "$line" "setup token mode/owner"
	vm sudo -n -u teralab-api test -r /etc/teralab/setup.token \
		|| die 'teralab-api cannot read the setup token'
	len="$(vm sudo -n wc -c < /etc/teralab/setup.token)"
	check_uint "$len" "setup token length"
	[ "$len" -ge 32 ] || die "setup token is too short ($len bytes)"
	groups="$(vm id -nG www-data)"
	case " $groups " in
		*" teralab "*) die 'www-data is a member of the teralab group' ;;
	esac
	if vm sudo -n -u www-data test -r /etc/teralab/setup.token; then
		die 'www-data can read the setup token'
	fi
}

p8_case_005() {
	local line
	line="$(stat_line /etc/teralab/agent.secret)"
	check_eq "640 root teralab" "$line" "agent secret mode/owner"
	vm_sh <<'EOS'
set -e
sudo -n test -s /etc/teralab/agent.secret
if sudo -n cmp -s /etc/teralab/agent.secret /etc/teralab/setup.token; then
	printf 'the agent secret equals the setup token\n'
	exit 1
fi
EOS
}

p8_case_006() {
	vm_sh <<'EOS'
set -e
rc=0
for unit in teralab-agent.service teralab-firewall.service php8.4-fpm.service apache2.service; do
	if ! systemctl is-active --quiet "$unit"; then
		printf '%s is not active\n' "$unit"
		rc=1
	fi
	if ! systemctl is-enabled --quiet "$unit"; then
		printf '%s is not enabled\n' "$unit"
		rc=1
	fi
done
exit "$rc"
EOS
}

p8_case_007() {
	vm_sh <<'EOS'
set -e
sudo -n test -S /run/php/php8.4-fpm-teralab.sock
sudo -n test -S /run/teralab/agent.sock
grep -Eq '^user[[:space:]]*=[[:space:]]*teralab-api$' /etc/php/8.4/fpm/pool.d/teralab.conf
grep -Eq '^listen[[:space:]]*=[[:space:]]*/run/php/php8.4-fpm-teralab\.sock$' /etc/php/8.4/fpm/pool.d/teralab.conf
EOS
}

p8_case_008() {
	local code status version time
	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "health status code"
	status="$(json_get "$WORK/body" status)"
	version="$(json_get "$WORK/body" version)"
	time="$(json_get "$WORK/body" time)"
	check_eq "ok" "$status" "health status"
	check_eq "$PRODUCT_VERSION" "$version" "health version"
	check_uint "$time" "health time"
	[ "$time" -gt 0 ] || die 'health time is not positive'
	# Public health keeps version/time/setup/demo/Turnstile but never the exact
	# PHP version; /api/v2/system/status is where admins may see it.
	python3 - "$WORK/body" <<'PY' || die 'public health contract (php must be absent, other fields present)'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as handle:
    body = json.load(handle)
if "php" in body:
    raise SystemExit("public health still exposes php")
for key in ("status", "version", "time", "setup", "demo", "turnstile"):
    if key not in body:
        raise SystemExit("public health is missing " + key)
PY
}

check_root_redirect() {
	local path="$1" code location body
	code="$(http GET "$path")"
	check_eq "302" "$code" "$path status code"
	location="$(header_value location)"
	# mod_alias absolutizes a relative Redirect target, so a correct same-origin
	# answer may be either "/ui/" or "${API}/ui/". Normalise the absolute form
	# before comparison; foreign hosts and other paths still fail the check.
	case "$location" in
		"${API%/}/ui/") location='/ui/' ;;
	esac
	check_eq "/ui/" "$location" "$path redirect target"
	# Following the redirect reaches the SPA, never the Debian Apache page.
	code="$(http GET /ui/)"
	check_eq "200" "$code" "/ui/ after redirect"
	body="$(cat "$WORK/body")"
	check_contains "$body" '<div id="app">' "/ui/ SPA mount point"
	check_contains "$body" '<title>TeraLab</title>' "/ui/ title"
	if printf '%s' "$body" | grep -qi 'Apache2 Debian Default Page'; then
		die "$path served the Apache default page"
	fi
}

p8_case_009() {
	local code body
	check_root_redirect /
	check_root_redirect /index.html
	code="$(http GET /ui/)"
	check_eq "200" "$code" "/ui/ status code"
	check_contains "$(header_value content-type)" "text/html" "/ui/ content type"
	body="$(cat "$WORK/body")"
	check_contains "$body" '<div id="app">' "/ui/ SPA mount point"
	check_contains "$body" '<title>TeraLab</title>' "/ui/ title"
}

p8_case_010() {
	local code
	code="$(http GET /ui/)"
	check_eq "200" "$code" "/ui/ status code"
	check_eq "DENY" "$(header_value x-frame-options)" "X-Frame-Options"
	check_eq "nosniff" "$(header_value x-content-type-options)" "X-Content-Type-Options"
	check_eq "no-referrer" "$(header_value referrer-policy)" "Referrer-Policy"
	check_contains "$(header_value permissions-policy)" "geolocation=()" "Permissions-Policy"
	check_contains "$(header_value content-security-policy)" "default-src 'self'" "UI CSP"

	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "API status code"
	check_contains "$(header_value content-security-policy)" "default-src 'none'" "API CSP"
	check_eq "no-store" "$(header_value cache-control)" "API Cache-Control"
}

p8_case_011() {
	local out
	wait_db_idle
	out="$(vm sudo -n bash /tmp/p8/check-install-perms.sh)" || {
		printf '%s\n' "$out"
		return 1
	}
	check_contains "$out" "install perms OK" "permission matrix"
}

# ---------------------------------------------------------------------------
# Case 012-016: first-run setup and authentication
# ---------------------------------------------------------------------------
p8_case_012() {
	local code message
	code="$(http POST /api/v2/setup -H 'Content-Type: application/json' \
		--data-binary @"$WORK/admin.json")"
	check_eq "401" "$code" "setup without token"
	message="$(json_get "$WORK/body" message)"
	check_contains "$message" "setup token is required" "setup refusal message"
}

p8_case_013() {
	local code message
	code="$(http POST /api/v2/setup -H 'Content-Type: application/json' \
		-H 'X-TeraLab-Setup-Token: p8-wrong-token-not-the-operator-secret' \
		--data-binary @"$WORK/admin.json")"
	check_eq "403" "$code" "setup with a wrong token"
	message="$(json_get "$WORK/body" message)"
	check_contains "$message" "Invalid setup token" "setup refusal message"
}

p8_case_014() {
	local token code user
	token="$(vm sudo -n cat /etc/teralab/setup.token)"
	[ -n "$token" ] || die 'setup token is empty'
	code="$(http POST /api/v2/setup -H 'Content-Type: application/json' \
		-H "X-TeraLab-Setup-Token: $token" \
		--data-binary @"$WORK/admin.json")"
	check_eq "201" "$code" "first-run setup"
	user="$(json_get "$WORK/body" user.username)"
	check_eq "admin" "$user" "created administrator"
	save_csrf
}

p8_case_015() {
	local token code message
	token="$(vm sudo -n cat /etc/teralab/setup.token)"
	[ -n "$token" ] || die 'setup token is empty'
	code="$(http POST /api/v2/setup -H 'Content-Type: application/json' \
		-H "X-TeraLab-Setup-Token: $token" \
		--data-binary @"$WORK/admin.json")"
	check_eq "409" "$code" "second setup attempt"
	message="$(json_get "$WORK/body" message)"
	check_contains "$message" "already been completed" "setup replay message"
}

check_status_matrix() {
	local code
	code="$(http GET /api/v2/system/status)"
	check_eq "200" "$code" "admin system status"
	check_eq "ok" "$(json_get "$WORK/body" status)" "admin system status body"

	code="$(curl -sS --max-time 60 -o "$WORK/status-body" -w '%{http_code}' \
		"$API/api/v2/system/status")"
	check_eq "401" "$code" "unauthenticated system status"

	code="$(http POST /api/v2/users -H 'Content-Type: application/json' \
		-H "X-CSRF-Token: $(csrf)" \
		--data-binary '{"username":"p8-status-user","password":"Teralab-Status-2026!","role":"user"}')"
	[ "$code" = "201" ] || die "status matrix user creation returned $code"
	code="$(curl -sS --max-time 60 -o "$WORK/status-body" -c "$WORK/status-cookies" \
		-X POST -H 'Content-Type: application/json' \
		--data-binary '{"username":"p8-status-user","password":"Teralab-Status-2026!"}' \
		-w '%{http_code}' "$API/api/v2/auth/login")"
	[ "$code" = "200" ] || die "status matrix login returned $code"
	code="$(curl -sS --max-time 60 -o "$WORK/status-body" -b "$WORK/status-cookies" \
		-w '%{http_code}' "$API/api/v2/system/status")"
	check_eq "403" "$code" "non-admin system status"
}

p8_case_016() {
	local code
	login_admin
	api_me
	code="$(http GET /api/v2/auth/me)"
	check_eq "200" "$code" "auth/me"
	save_csrf
	check_status_matrix
}

# ---------------------------------------------------------------------------
# Case 017-022: VPCS lab lifecycle and console
# ---------------------------------------------------------------------------
p8_case_017() {
	local code id
	code="$(http POST /api/v2/labs -H 'Content-Type: application/json' \
		-H "X-CSRF-Token: $(csrf)" --data-binary @"$WORK/lab.json")"
	check_eq "201" "$code" "create lab"
	id="$(json_get "$WORK/body" data.id)"
	[ -n "$id" ] || die 'create response has no lab id'
	printf '%s' "$id" >"$WORK/lab_id"
	chmod 600 "$WORK/lab_id"
	lab_exists_in_list "$id"
}

p8_case_018() {
	local code id
	id="$(lab_id)"
	code="$(http POST "/api/v2/labs/$id/start" -H "X-CSRF-Token: $(csrf)")"
	if [ "$code" != "202" ]; then
		printf '# retry: lab start returned %s\n' "$code"
		code="$(http POST "/api/v2/labs/$id/start" -H "X-CSRF-Token: $(csrf)")"
	fi
	check_eq "202" "$code" "lab start"
	poll_node running true 240
}

p8_case_019() {
	local code id token ws sub
	id="$(lab_id)"
	code="$(http POST "/api/v2/labs/$id/nodes/1/console" -H "X-CSRF-Token: $(csrf)")"
	if [ "$code" != "200" ]; then
		printf '# retry: console endpoint returned %s\n' "$code"
		code="$(http POST "/api/v2/labs/$id/nodes/1/console" -H "X-CSRF-Token: $(csrf)")"
	fi
	check_eq "200" "$code" "console endpoint"
	token="$(json_get "$WORK/body" data.token)"
	ws="$(json_get "$WORK/body" data.ws_path)"
	sub="$(json_get "$WORK/body" data.subprotocol)"
	[ "${#token}" -ge 16 ] || die 'console token is missing or too short'
	case "$ws" in
		*"$token"*) die 'console token is present in ws_path' ;;
	esac
	case "$sub" in
		"teralab.console.$token") ;;
		*) die 'console subprotocol does not wrap the token' ;;
	esac
	check_contains "$ws" "/ws/console" "console ws_path"
}

p8_case_020() {
	vm_sh <<'EOS'
set -e
pids="$(pgrep -x vpcs || true)"
if [ -z "$pids" ]; then
	printf 'no vpcs process is running\n'
	exit 1
fi
vm_user="$(id -u teralab-vm 2>/dev/null || echo 0)"
rc=0
for pid in $pids; do
	uid="$(ps -o uid= -p "$pid" | tr -d ' ')"
	if [ -z "$uid" ]; then
		continue
	fi
	if [ "$uid" = "0" ]; then
		printf 'vpcs pid %s runs as root\n' "$pid"
		rc=1
		continue
	fi
	if [ "$uid" -lt 200000 ] && [ "$uid" != "$vm_user" ]; then
		printf 'vpcs pid %s runs as uid %s (expected a lab identity or teralab-vm)\n' "$pid" "$uid"
		rc=1
	fi
	if ! ps -o args= -p "$pid" | grep -q '127\.0\.0\.1'; then
		printf 'vpcs pid %s has unexpected arguments\n' "$pid"
		rc=1
	fi
done
exit "$rc"
EOS
}

p8_case_021() {
	local code id
	id="$(lab_id)"
	code="$(http POST "/api/v2/labs/$id/stop" -H "X-CSRF-Token: $(csrf)")"
	check_eq "200" "$code" "lab stop"
	poll_node stopped "" 120
	poll_no_vpcs 60
	vm_sh <<'EOS'
set -e
if sudo -n ip link show type bridge | grep -q ' tl'; then
	echo 'a TeraLab bridge remains after stop'
	exit 1
fi
EOS
}

p8_case_022() {
	local code id id2
	code="$(http POST /api/v2/labs -H 'Content-Type: application/json' \
		-H "X-CSRF-Token: $(csrf)" \
		--data-binary '{"name":"p8 delete lab","networks":[{"id":"0","name":"Net-1"}],"nodes":[{"id":"1","name":"PC1","type":"vpcs","template":"vpcs","interfaces":[{"id":0,"network_id":"0"}]}]}')"
	check_eq "201" "$code" "create deletable lab"
	id2="$(json_get "$WORK/body" data.id)"
	[ -n "$id2" ] || die 'no id for the deletable lab'

	code="$(http DELETE "/api/v2/labs/$id2" -H "X-CSRF-Token: $(csrf)")"
	[ "$code" = "200" ] || [ "$code" = "204" ] || die "delete returned $code"
	lab_absent_from_list "$id2"

	vm sudo -n test ! -e /var/lib/teralab/labs/p8-delete-lab.unl \
		|| die 'the deleted lab file remains on disk'
	vm sudo -n test -f /var/lib/teralab/labs/p8-vpcs-lab.unl \
		|| die 'the retained lab file is missing'
	id="$(lab_id)"
	lab_exists_in_list "$id"
}

# ---------------------------------------------------------------------------
# Case 023-025: logrotate, reboot persistence, permission matrix after setup
# ---------------------------------------------------------------------------
p8_case_023() {
	vm_sh <<'EOS'
set -e
sudo -n logrotate -d /etc/logrotate.d/teralab >/tmp/p8/logrotate.out 2>&1
chmod 600 /tmp/p8/logrotate.out
grep -q 'rotating pattern: /var/lib/teralab/logs/\*\.log' /tmp/p8/logrotate.out
grep -q 'considering log /var/lib/teralab/logs/' /tmp/p8/logrotate.out
EOS
}

p8_case_024() {
	local old_boot new_boot deadline code
	old_boot="$(vm cat /proc/sys/kernel/random/boot_id)"
	[ -n "$old_boot" ] || die 'cannot read the pre-reboot boot id'

	"$PROV" close </dev/null
	if timeout 30 "$PROV" ssh sudo -n systemctl reboot </dev/null >/dev/null 2>&1; then
		:
	else
		printf '# the reboot command dropped the SSH connection, as expected\n'
	fi

	deadline=$(( $(date +%s) + TERALAB_VM_BOOT_TIMEOUT ))
	new_boot=""
	while [ "$(date +%s)" -lt "$deadline" ]; do
		if new_boot="$(timeout 30 "$PROV" ssh cat /proc/sys/kernel/random/boot_id </dev/null 2>/dev/null)" \
			&& [ -n "$new_boot" ] && [ "$new_boot" != "$old_boot" ]; then
			break
		fi
		sleep 5
	done
	if [ -z "$new_boot" ] || [ "$new_boot" = "$old_boot" ]; then
		die 'the guest did not reboot within the timeout'
	fi

	deadline=$(( $(date +%s) + 180 ))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		if vm systemctl is-active --quiet teralab-agent.service \
			&& vm systemctl is-active --quiet apache2.service \
			&& vm systemctl is-active --quiet php8.4-fpm.service; then
			break
		fi
		sleep 3
	done
	vm systemctl is-active --quiet teralab-agent.service || die 'the agent did not return after reboot'
	vm systemctl is-active --quiet teralab-firewall.service || die 'the firewall unit did not return after reboot'

	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "health after reboot"
	login_admin
	api_me
	vm sudo -n test -f /var/lib/teralab/labs/p8-vpcs-lab.unl \
		|| die 'the lab file is missing after reboot'
}

p8_case_025() {
	local out stat
	# /tmp is a tmpfs and the reboot dropped the copied helper.
	refresh_guest_tools
	wait_db_idle
	out="$(vm sudo -n bash /tmp/p8/check-install-perms.sh)" || {
		printf '%s\n' "$out"
		return 1
	}
	check_contains "$out" "install perms OK" "permission matrix after setup"
	stat="$(stat_line /var/lib/teralab/database.sdb)"
	check_eq "600 teralab-api teralab" "$stat" "database mode/owner"
}

# ---------------------------------------------------------------------------
# Case 026-029: reinstall, upgrade, preservation, rollback
# ---------------------------------------------------------------------------
p8_case_026() {
	local version code
	refresh_guest_tools
	sha_guest /etc/teralab/agent.secret >"$WORK/pre-secret.sha"
	sha_guest /etc/teralab/setup.token >"$WORK/pre-token.sha"
	sha_guest /var/lib/teralab/labs/p8-vpcs-lab.unl >"$WORK/pre-lab.sha"

	vm_sh_long <<'EOS'
set -e
cd /tmp/p8
sudo -n env DEBIAN_FRONTEND=noninteractive apt-get install -y --reinstall \
	./teralab-candidate.deb >reinstall.log 2>&1 || {
	chmod 600 reinstall.log 2>/dev/null || true
	printf 'reinstall failed; error lines follow:\n'
	grep -iE '^(E:|dpkg: error|Errors were)' reinstall.log | tail -n 10 || true
	exit 1
}
chmod 600 reinstall.log
if grep -Eq 'did not start|could not restart teralab-agent|dpkg: error|^E:' reinstall.log; then
	printf 'the reinstall reported a broken-service warning\n'
	grep -E 'did not start|could not restart teralab-agent|dpkg: error|^E:' reinstall.log | tail -n 5
	exit 1
fi
EOS

	version="$(installed_version)"
	check_eq "$(expected_deb_version)" "$version" "version after reinstall"
	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "health after reinstall"
	login_admin
	lab_exists_in_list "$(lab_id)"

	check_eq "$(cat "$WORK/pre-secret.sha")" "$(sha_guest /etc/teralab/agent.secret)" \
		"agent secret after reinstall"
	check_eq "$(cat "$WORK/pre-token.sha")" "$(sha_guest /etc/teralab/setup.token)" \
		"setup token after reinstall"
	check_eq "$(cat "$WORK/pre-lab.sha")" "$(sha_guest /var/lib/teralab/labs/p8-vpcs-lab.unl)" \
		"lab file after reinstall"
}

p8_case_027() {
	local version code
	vm_sh_long <<'EOS'
set -e
cd /tmp/p8
rm -rf newdeb teralab_1.6.1-1_amd64.deb
dpkg-deb -R teralab-candidate.deb newdeb
sed -i 's/^Version: .*/Version: 1.6.1-1/' newdeb/DEBIAN/control
dpkg-deb --build newdeb teralab_1.6.1-1_amd64.deb >/dev/null
sudo -n env DEBIAN_FRONTEND=noninteractive apt-get install -y \
	./teralab_1.6.1-1_amd64.deb >upgrade.log 2>&1 || {
	chmod 600 upgrade.log 2>/dev/null || true
	printf 'upgrade failed; error lines follow:\n'
	grep -iE '^(E:|dpkg: error|Errors were)' upgrade.log | tail -n 10 || true
	exit 1
}
chmod 600 upgrade.log
if grep -Eq 'did not start|could not restart teralab-agent|dpkg: error|^E:' upgrade.log; then
	printf 'the upgrade reported a broken-service warning\n'
	grep -E 'did not start|could not restart teralab-agent|dpkg: error|^E:' upgrade.log | tail -n 5
	exit 1
fi
EOS

	version="$(installed_version)"
	check_eq "1.6.1-1" "$version" "version after upgrade"
	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "health after upgrade"
	check_eq "ok" "$(json_get "$WORK/body" status)" "health status after upgrade"
	vm systemctl is-active --quiet teralab-agent.service \
		|| die 'the agent is not active after the upgrade'
}

p8_case_028() {
	local stat code
	check_eq "1.6.1-1" "$(installed_version)" "upgraded version"
	check_eq "$(cat "$WORK/pre-secret.sha")" "$(sha_guest /etc/teralab/agent.secret)" \
		"agent secret after upgrade"
	check_eq "$(cat "$WORK/pre-token.sha")" "$(sha_guest /etc/teralab/setup.token)" \
		"setup token after upgrade"
	check_eq "$(cat "$WORK/pre-lab.sha")" "$(sha_guest /var/lib/teralab/labs/p8-vpcs-lab.unl)" \
		"lab file after upgrade"

	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "health after upgrade"
	login_admin
	api_me
	lab_exists_in_list "$(lab_id)"

	stat="$(stat_line /var/lib/teralab/database.sdb)"
	check_eq "600 teralab-api teralab" "$stat" "database mode/owner after upgrade"
}

p8_case_029() {
	local version code
	vm_sh_long <<'EOS'
set -e
cd /tmp/p8
sudo -n env DEBIAN_FRONTEND=noninteractive apt-get install -y --allow-downgrades \
	./teralab-candidate.deb >rollback.log 2>&1 || {
	chmod 600 rollback.log 2>/dev/null || true
	printf 'rollback failed; error lines follow:\n'
	grep -iE '^(E:|dpkg: error|Errors were)' rollback.log | tail -n 10 || true
	exit 1
}
chmod 600 rollback.log
EOS

	version="$(installed_version)"
	check_eq "$(expected_deb_version)" "$version" "version after rollback"
	code="$(http GET /api/v2/health)"
	check_eq "200" "$code" "health after rollback"
	check_eq "ok" "$(json_get "$WORK/body" status)" "health status after rollback"
	login_admin
	api_me
	lab_exists_in_list "$(lab_id)"
	vm systemctl is-active --quiet teralab-agent.service \
		|| die 'the agent is not active after the rollback'
}

# ---------------------------------------------------------------------------
# Case 030: purge retention
# ---------------------------------------------------------------------------
p8_case_030() {
	# /tmp/p8 holds only scratch logs; recreate the directory if it is gone.
	vm mkdir -p /tmp/p8
	vm chmod 700 /tmp/p8
	vm_sh_long <<'EOS'
set -e
cd /tmp/p8
if ! sudo -n env DEBIAN_FRONTEND=noninteractive apt-get purge -y teralab \
	>purge.log 2>&1; then
	chmod 600 purge.log 2>/dev/null || true
	printf 'purge failed; error lines follow:\n'
	grep -iE '^(E:|dpkg: error|Errors were)' purge.log | tail -n 10 || true
	exit 1
fi
chmod 600 purge.log
test ! -e /opt/teralab || { echo '/opt/teralab still exists'; exit 1; }
test ! -e /opt/unetlab || { echo '/opt/unetlab still exists'; exit 1; }
test ! -e /etc/systemd/system/teralab-agent.service \
	|| { echo 'the agent unit still exists'; exit 1; }
test ! -e /etc/apache2/conf-available/teralab.conf \
	|| { echo 'the Apache configuration still exists'; exit 1; }
test ! -e /etc/php/8.4/fpm/pool.d/teralab.conf \
	|| { echo 'the FPM pool still exists'; exit 1; }
if systemctl is-active --quiet teralab-agent.service; then
	echo 'the agent is still active after purge'
	exit 1
fi
sudo -n test -f /var/lib/teralab/database.sdb \
	|| { echo 'purge removed the database'; exit 1; }
sudo -n test -f /var/lib/teralab/labs/p8-vpcs-lab.unl \
	|| { echo 'purge removed the lab files'; exit 1; }
sudo -n test -f /etc/teralab/agent.secret \
	|| { echo 'purge removed the agent secret'; exit 1; }
sudo -n test -f /etc/teralab/setup.token \
	|| { echo 'purge removed the setup token'; exit 1; }
grep -q 'was not deleted' purge.log
if dpkg-query -W -f='${Status}' teralab 2>/dev/null | grep -qx 'install ok installed'; then
	echo 'dpkg still reports teralab installed'
	exit 1
fi
EOS
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------
prepare_credentials() {
	python3 - "$WORK" <<'PY'
import json
import os
import secrets
import string
import sys

work = sys.argv[1]
alphabet = string.ascii_letters + string.digits + "!@%^*-_"
password = "Aa1!" + "".join(secrets.choice(alphabet) for _ in range(28))
body = {"username": "admin", "password": password, "email": "admin@example.test"}
path = os.path.join(work, "admin.json")
with open(path, "w", encoding="utf-8") as handle:
    json.dump(body, handle)
os.chmod(path, 0o600)

lab = {
    "name": "p8 vpcs lab",
    "networks": [{"id": "0", "name": "Net-1"}],
    "nodes": [{
        "id": "1",
        "name": "PC1",
        "type": "vpcs",
        "template": "vpcs",
        "cpu": 1,
        "ram": 64,
        "interfaces": [{"id": 0, "network_id": "0"}],
    }],
}
path = os.path.join(work, "lab.json")
with open(path, "w", encoding="utf-8") as handle:
    json.dump(lab, handle)
os.chmod(path, 0o600)
PY
}

main() {
	local id phase _group title _rest fn expected counted

	command -v curl >/dev/null 2>&1 || { printf 'phase8: curl is required\n' >&2; exit 2; }
	command -v python3 >/dev/null 2>&1 || { printf 'phase8: python3 is required\n' >&2; exit 2; }
	command -v flock >/dev/null 2>&1 || { printf 'phase8: flock is required\n' >&2; exit 2; }

	# The VM is shared by every caller (CI, an operator, a review run). A
	# run resets the guest, so two runs would destroy each other's install mid
	# flight. Hold one lock per VM directory until exit.
	mkdir -p "$TERALAB_VM_DIR"
	exec 9>"$TERALAB_VM_DIR/phase8.lock"
	if ! flock -w "${TERALAB_VM_LOCK_WAIT:-7200}" 9; then
		printf 'phase8: timed out waiting for %s/phase8.lock\n' "$TERALAB_VM_DIR" >&2
		exit 2
	fi
	printf '# phase8: lock acquired on %s/phase8.lock\n' "$TERALAB_VM_DIR"

	printf '# phase8: VM %s (ssh port %s, http port %s)\n' \
		"$TERALAB_VM_DIR" "$TERALAB_VM_SSH_PORT" "$TERALAB_VM_WEB_PORT"
	printf '# phase8: candidate %s\n' "$DEB"

	"$PROV" start || { printf 'phase8: the VM did not start\n' >&2; exit 2; }
	if [ "${TERALAB_VM_NO_RESET:-0}" != "1" ]; then
		printf '# phase8: purging any previous install and clearing /opt, /etc and /var\n'
		"$PROV" reset || { printf 'phase8: the guest reset failed\n' >&2; exit 2; }
	fi
	"$PROV" copy-artifact "$DEB" || { printf 'phase8: artifact copy failed\n' >&2; exit 2; }
	"$PROV" copy-scripts || { printf 'phase8: script copy failed\n' >&2; exit 2; }
	prepare_credentials

	expected="$(awk -F '\t' '!/^#/ && NF && $1 != "ID" && $2 == 8 { n++ } END { print n + 0 }' "$INVENTORY")"
	if [ "$expected" -eq 0 ]; then
		printf 'phase8: the inventory has no phase 8 rows\n' >&2
		exit 2
	fi

	while IFS=$'\t' read -r id phase _group title _rest; do
		case "$id" in
			''|'#'*) continue ;;
		esac
		[ "$id" = "ID" ] && continue
		[ "$phase" = "8" ] || continue
		fn="p8_case_${id##*-}"
		if ! declare -F "$fn" >/dev/null 2>&1; then
			fail "$id $title (no runner function)"
			continue
		fi
		run_case "$id" "$title" "$fn"
	done <"$INVENTORY"

	counted=$((TOTAL - FAILED))
	# A loop that hits EOF early would otherwise look like a clean, short run.
	if [ "$TOTAL" -ne "$expected" ]; then
		fail "phase8 accounting: ran $TOTAL of $expected inventory cases"
	fi

	printf '# phase8: %d cases, %d failed (%d passed of %d inventory rows)\n' \
		"$TOTAL" "$FAILED" "$counted" "$expected"
	[ "$FAILED" -eq 0 ] && [ "$TOTAL" -eq "$expected" ]
}

main "$@"
