#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 success path (P3-SUC-001..020).
#
# One clean deploy against the fake host, asserted step by step: the gate runs
# before the build, the build before any host change, both backups are taken
# after the services stop, apt gets --reinstall/--force-confold, the start
# order is FPM then Apache then agent, the stamp is written last, the mirror
# and canonical stamp agree, and the modes/owners match the installed tree.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
ci_init
# shellcheck disable=SC1091
source "$HERE/lib3.sh"

p3_world success

# Record what the pre-run tree looked like so "no unintended change" is exact.
root_before="$(p3_ns "$P3_W" find "$P3_W/root" -maxdepth 1 -printf '%f %s\n' | sort)"
data_before="$(cat "$P3_W/data/precious.txt")"

p3_deploy

# A clean deploy must succeed; when it does not, every assertion below still
# runs so the report names each broken invariant.
if [ "$P3_RC" -ne 0 ]; then
	printf '# clean deploy failed (rc=%s)\n' "$P3_RC" >&2
	tail -20 "$P3_OUT" >&2 || true
fi

tests_line="$(p3_order_line '^tests$')"
build_line="$(p3_order_line '^build$')"
stop_line="$(p3_order_line '^systemctl[[:space:]]stop teralab-agent apache2 php8.4-fpm$')"
backup_data_line="$(p3_order_line '^tar[[:space:]]backup-data$')"
backup_code_line="$(p3_order_line '^tar[[:space:]]backup-code$')"
start_fpm_line="$(p3_order_line '^systemctl[[:space:]]start php8.4-fpm$')"
start_apache_line="$(p3_order_line '^systemctl[[:space:]]start apache2$')"
restart_agent_line="$(p3_order_line '^systemctl[[:space:]]restart teralab-agent$')"
enable_line="$(p3_order_line '^systemctl[[:space:]]enable php8.4-fpm apache2 teralab-agent$')"
write_stamp_line="$(p3_order_line '^python3.*write-stamp')"

# P3-SUC-001: the local test gate runs before the package build.
if [ -n "$tests_line" ] && [ -n "$build_line" ] && [ "$tests_line" -lt "$build_line" ]; then
	ok "P3-SUC-001 the test gate runs before the build"
else
	fail "P3-SUC-001 the test gate runs before the build (tests=$tests_line build=$build_line)"
fi

# P3-SUC-002: no host change happens before the build completes.
if [ -n "$build_line" ] && [ -n "$stop_line" ] && [ "$build_line" -lt "$stop_line" ]; then
	ok "P3-SUC-002 the build completes before any service is stopped"
else
	fail "P3-SUC-002 the build completes before any service is stopped"
fi

# P3-SUC-003: the services stop before the data backup is taken.
if [ -n "$stop_line" ] && [ -n "$backup_data_line" ] && [ "$stop_line" -lt "$backup_data_line" ]; then
	ok "P3-SUC-003 the services stop before the data backup"
else
	fail "P3-SUC-003 the services stop before the data backup"
fi

# P3-SUC-004: the data backup is taken before the code backup, and both after
# the stop. The order is what makes the data snapshot write-free.
if [ -n "$backup_data_line" ] && [ -n "$backup_code_line" ] &&
	[ "$backup_data_line" -lt "$backup_code_line" ]; then
	ok "P3-SUC-004 the data backup precedes the code backup"
else
	fail "P3-SUC-004 the data backup precedes the code backup"
fi

data_tar="$(ci_json_get "$(p3_stamp)" backup)"
code_tar="$(ci_json_get "$(p3_stamp)" codeBackup)"

# P3-SUC-005: the two archives are named from the timestamp and branch, with
# the -code suffix identifying the installed tree.
case "${data_tar##*/}" in
	teralab-*-pre-p3-branch.tgz) data_name_ok=1 ;;
	*) data_name_ok=0 ;;
esac
case "${code_tar##*/}" in
	teralab-*-pre-p3-branch-code.tgz) code_name_ok=1 ;;
	*) code_name_ok=0 ;;
esac
if [ "$data_name_ok" -eq 1 ] && [ "$code_name_ok" -eq 1 ]; then
	ok "P3-SUC-005 both backups follow the documented naming scheme"
else
	fail "P3-SUC-005 both backups follow the documented naming scheme ($data_tar / $code_tar)"
fi

# P3-SUC-006: the backups are 0600 and root-owned.
if [ -f "$data_tar" ] && [ -f "$code_tar" ] &&
	[ "$(p3_mode "$data_tar")" = "600" ] && [ "$(p3_mode "$code_tar")" = "600" ] &&
	[ "$(p3_owner_uid "$data_tar")" = "0" ] && [ "$(p3_owner_uid "$code_tar")" = "0" ]; then
	ok "P3-SUC-006 the backups are private and root-owned"
else
	fail "P3-SUC-006 the backups are private and root-owned"
fi

# P3-SUC-007: the code backup really contains the installed tree.
code_listing="$(p3_ns "$P3_W" tar -tzf "$code_tar" 2>/dev/null || true)"
if grep -Fq -- "root/marker" <<<"$code_listing" && grep -Fq -- "root/sub/site.conf" <<<"$code_listing"; then
	ok "P3-SUC-007 the code backup contains the installed tree"
else
	fail "P3-SUC-007 the code backup contains the installed tree"
fi

# P3-SUC-008: the data backup contains configuration and the database, not
# just the runtime directory.
data_listing="$(p3_ns "$P3_W" tar -tzf "$data_tar" 2>/dev/null || true)"
if grep -Fq -- "etc/teralab/setup.token" <<<"$data_listing" &&
	grep -Fq -- "database.sdb" <<<"$data_listing" &&
	grep -Fq -- "labs/lab-1/state.txt" <<<"$data_listing"; then
	ok "P3-SUC-008 the data backup contains configuration and database state"
else
	fail "P3-SUC-008 the data backup contains configuration and database state"
fi

# P3-SUC-009: the stop call names the three units in the documented order.
if [ "$(grep -c $'^systemctl\tstop ' "$P3_W/calls")" -eq 1 ] &&
	[ "$(awk -F'\t' '$1=="systemctl" && $2 ~ /^stop / {print $2; exit}' "$P3_W/calls")" = \
		"stop teralab-agent apache2 php8.4-fpm" ]; then
	ok "P3-SUC-009 the stop order is agent, Apache, PHP-FPM in one call"
else
	fail "P3-SUC-009 the stop order is agent, Apache, PHP-FPM in one call"
fi

# P3-SUC-010: apt-get gets --reinstall and --force-confold for the artifact.
apt_args="$(awk -F'\t' '$1=="apt-get" {print $2; exit}' "$P3_W/calls")"
artifact="$(ci_json_get "$(p3_stamp)" artifact)"
if grep -Fq -- "install -y --reinstall" <<<"$apt_args" &&
	grep -Fq -- "-o Dpkg::Options::=--force-confold" <<<"$apt_args" &&
	grep -Fq -- "$artifact" <<<"$apt_args"; then
	ok "P3-SUC-010 apt-get reinstalls the artifact with --force-confold"
else
	fail "P3-SUC-010 apt-get reinstalls the artifact with --force-confold ($apt_args)"
fi

# P3-SUC-011: the install is non-interactive.
if p3_has_order $'apt-get-env\tnoninteractive'; then
	ok "P3-SUC-011 the install runs with DEBIAN_FRONTEND=noninteractive"
else
	fail "P3-SUC-011 the install runs with DEBIAN_FRONTEND=noninteractive"
fi

# P3-SUC-012: enable, then PHP-FPM, then Apache, then the agent restart.
if [ -n "$enable_line" ] && [ -n "$start_fpm_line" ] && [ -n "$start_apache_line" ] &&
	[ -n "$restart_agent_line" ] && [ "$enable_line" -lt "$start_fpm_line" ] &&
	[ "$start_fpm_line" -lt "$start_apache_line" ] &&
	[ "$start_apache_line" -lt "$restart_agent_line" ]; then
	ok "P3-SUC-012 the start order is enable, FPM, Apache, agent restart"
else
	fail "P3-SUC-012 the start order is enable, FPM, Apache, agent restart"
fi

# P3-SUC-013: the stamp is the last action and no check saw a stamp.
last_line="$(tail -n 1 "$P3_W/order" 2>/dev/null || true)"
if [ -n "$write_stamp_line" ] &&
	[ "$(wc -l <"$P3_W/order")" = "$write_stamp_line" ] &&
	grep -Fq 'write-stamp' <<<"$last_line" && p3_no_premature_stamp; then
	ok "P3-SUC-013 the pass stamp is written last, after every check"
else
	fail "P3-SUC-013 the pass stamp is written last, after every check"
fi

# P3-SUC-014: canonical and mirror are byte-identical.
if [ -f "$(p3_stamp)" ] && [ -f "$(p3_mirror)" ] &&
	cmp -s "$(p3_stamp)" "$(p3_mirror)"; then
	ok "P3-SUC-014 the canonical stamp and the per-commit mirror agree"
else
	fail "P3-SUC-014 the canonical stamp and the per-commit mirror agree"
fi

# P3-SUC-015: the mirror is named after the commit.
if [ "$(basename "$(p3_mirror)")" = "deploy-$P3_HEAD.json" ]; then
	ok "P3-SUC-015 the mirror is deploy-<commit>.json"
else
	fail "P3-SUC-015 the mirror is deploy-<commit>.json"
fi

# P3-SUC-016: pass, six checks and a real test gate are recorded.
stamp="$(p3_stamp)"
checks_ok=1
for key in services health ui setupClosed securityHeaders installPerms; do
	[ "$(ci_json_get "$stamp" "checks.$key")" = "true" ] || checks_ok=0
done
if [ "$(ci_json_get "$stamp" pass)" = "true" ] && [ "$checks_ok" -eq 1 ] &&
	[ "$(ci_json_get "$stamp" tests.ran)" = "true" ] &&
	[ "$(ci_json_get "$stamp" tests.skipped)" = "false" ]; then
	ok "P3-SUC-016 the stamp records pass with all six checks and the test gate"
else
	fail "P3-SUC-016 the stamp records pass with all six checks and the test gate"
fi

# P3-SUC-017: identity fields name this commit, branch and version.
if [ "$(ci_json_get "$stamp" commit)" = "$P3_HEAD" ] &&
	[ "$(ci_json_get "$stamp" branch)" = "$P3_BRANCH" ] &&
	[ "$(ci_json_get "$stamp" version)" = "$P3_VERSION" ] &&
	[ "$(ci_json_get "$stamp" installedVersion)" = "$P3_DEB_VERSION" ]; then
	ok "P3-SUC-017 the stamp identity matches the deployed commit"
else
	fail "P3-SUC-017 the stamp identity matches the deployed commit"
fi

# P3-SUC-018: the artifact path exists and its digest is the file's digest.
stamp_sha="$(ci_json_get "$stamp" artifactSha256)"
actual_sha="$(sha256sum -- "$artifact" | awk '{print $1}')"
if [ -f "$artifact" ] && [ "$stamp_sha" = "$actual_sha" ]; then
	ok "P3-SUC-018 the stamp digests the artifact it installed"
else
	fail "P3-SUC-018 the stamp digests the artifact it installed"
fi

# P3-SUC-019: the stamp points at the two archives that exist on disk.
if [ -f "$data_tar" ] && [ -f "$code_tar" ] && [ -s "$data_tar" ] && [ -s "$code_tar" ]; then
	ok "P3-SUC-019 the stamp names the two backups that were created"
else
	fail "P3-SUC-019 the stamp names the two backups that were created"
fi

# P3-SUC-020: the summary prints PASS and the next live-check command, the
# evidence modes match the contract, and the installed tree/data sentinels are
# unchanged (the dpkg install is simulated, so no host state may move).
root_after="$(p3_ns "$P3_W" find "$P3_W/root" -maxdepth 1 -printf '%f %s\n' | sort)"
if grep -Fq 'deploy-local: PASS' "$P3_OUT" &&
	grep -Fq "Next: ./scripts/live-check.sh --verify $P3_HEAD" "$P3_OUT" &&
	grep -Eq 'deploy-local: test gate elapsed: [0-9]+\.[0-9]{3}s' "$P3_OUT" &&
	grep -Eq 'deploy-local: package build elapsed: [0-9]+\.[0-9]{3}s' "$P3_OUT" &&
	grep -Eq 'deploy-local: deploy elapsed: [0-9]+\.[0-9]{3}s' "$P3_OUT" &&
	[ "$(p3_mode "$P3_W/evidence")" = "750" ] &&
	[ "$(p3_mode "$stamp")" = "644" ] &&
	[ "$(p3_owner_uid "$stamp")" = "0" ] &&
	[ "$root_before" = "$root_after" ] &&
	[ "$(cat "$P3_W/data/precious.txt")" = "$data_before" ]; then
	ok "P3-SUC-020 the summary, evidence modes and host sentinels are correct"
else
	fail "P3-SUC-020 the summary, evidence modes and host sentinels are correct"
fi

ci_summary
