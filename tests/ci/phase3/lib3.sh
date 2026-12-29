#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# shellcheck disable=SC2119,SC2120 # optional leading arguments are forwarded
# Copyright (C) 2026 TeraLab contributors
#
# Phase 3 harness: deploy-local lifecycle, failure, rollback.
#
# Every case runs against a throw-away "deploy world" (a fake source repo, an
# installed tree, a data directory, a backup directory, an evidence directory
# and a fake configuration directory) inside a private user/mount namespace.
# The namespace maps the unprivileged test user to root, so the checks that
# need root ownership (chown, find -user root, 0600 backups, the install
# permission helper) run their real code instead of a bypass. It is not host
# root: the three fixed paths the helper touches (/etc/teralab,
# /opt/teralab, /var/backups) are bind mounts of scenario fixtures and
# disappear with the process. Nothing outside the temp world is written.
#
# Services, apt, dpkg, curl, tar, df, du, docker, runuser and date are the
# Phase 3 shims, which record every call, keep a semantic order log, and can
# fail or pause on demand.
#
# Source this file after tests/ci/lib.sh; call ci_init first.
set -Eeuo pipefail
# The world must look like an installed tree: root-owned, not group writable.
umask 022

P3_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
P3_DEPLOY="$CI_REPO/scripts/deploy-local.sh"

P3_VERSION="1.6.0"
P3_DEB_VERSION="1.6.0-1"
P3_BRANCH="p3-branch"

P3_W=""
P3_HEAD=""
P3_RC=0
P3_OUT=""
P3_RUNS=0
P3_PID=""
P3_ENV=()
P3_EXTRA=()
P3_ARGS=()

# ---------------------------------------------------------------------------
# World construction
# ---------------------------------------------------------------------------
p3_shims() {
	printf '%s' "$CI_REPO/tests/ci/phase3/shims"
}

# p3_world NAME [perms-ok|perms-symlink]
p3_world() {
	local name="$1" perms="${2:-perms-ok}"
	P3_W="$CI_WORK/$name"
	P3_RUNS=0
	P3_EXTRA=()
	rm -rf -- "$P3_W"
	mkdir -p "$P3_W"/repo/scripts "$P3_W"/repo/packaging/teralab \
		"$P3_W"/root/sub "$P3_W"/data "$P3_W"/backups "$P3_W"/evidence \
		"$P3_W"/etc-ateralab "$P3_W"/home/.local/go/bin "$P3_W"/home/.local/node/bin \
		"$P3_W"/data/labs/lab-1 "$P3_W"/proc "$P3_W"/tmp "$P3_W"/bin
	chmod 0755 "$P3_W" "$P3_W/repo" "$P3_W/root" "$P3_W/root/sub" \
		"$P3_W/data" "$P3_W/backups" "$P3_W/evidence" "$P3_W/etc-ateralab"

	printf '%s\n' "$P3_VERSION" >"$P3_W/repo/TERALAB_VERSION"
	printf 'installed-old\n' >"$P3_W/root/marker"
	printf 'old-site-config\n' >"$P3_W/root/sub/site.conf"
	printf 'setup-token-fixture\n' >"$P3_W/etc-ateralab/setup.token"
	printf 'lab-runtime-fixture\n' >"$P3_W/data/labs.marker"
	printf 'keep-me\n' >"$P3_W/data/precious.txt"
	printf 'lab-1-state\n' >"$P3_W/data/labs/lab-1/state.txt"
	if command -v sqlite3 >/dev/null 2>&1; then
		sqlite3 "$P3_W/data/database.sdb" 'create table fixture(x integer);'
	else
		rm -f "$P3_W/data/database.sdb"
	fi

	cat >"$P3_W/repo/scripts/test-all.sh" <<EOF
#!/usr/bin/env bash
set -u
printf 'tests\n' >>"$P3_W/order"
if [ -f "$P3_W/pause.tests" ]; then
	: >"$P3_W/ready.tests"
	sleep 30
fi
if [ -f "$P3_W/tests.fail" ]; then
	exit 1
fi
exit 0
EOF
	cat >"$P3_W/repo/packaging/teralab/build-deb.sh" <<EOF
#!/usr/bin/env bash
set -u
n=0
[ -f "$P3_W/buildcount" ] && n="\$(cat "$P3_W/buildcount")"
n=\$((n + 1))
printf '%s' "\$n" >"$P3_W/buildcount"
printf 'build\n' >>"$P3_W/order"
if [ -f "$P3_W/pause.build" ]; then
	: >"$P3_W/ready.build"
	sleep 30
fi
out=""
while [ "\$#" -gt 0 ]; do
	case "\$1" in
		--output) out="\$2"; shift 2 ;;
		*) shift ;;
	esac
done
mkdir -p "\$out"
printf 'synthetic artifact %s\n' "\$n" >"\$out/teralab_${P3_DEB_VERSION}_amd64.deb"
if [ -f "$P3_W/build.fail" ]; then
	exit 1
fi
exit 0
EOF
	if [ "$perms" = "perms-symlink" ]; then
		ln -s /bin/true "$P3_W/repo/scripts/check-install-perms.sh"
	else
		cat >"$P3_W/repo/scripts/check-install-perms.sh" <<EOF
#!/usr/bin/env bash
set -u
printf 'install-perms\n' >>"$P3_W/order"
if [ -f "$P3_W/perms.fail" ]; then
	exit 1
fi
exit 0
EOF
		chmod 0755 "$P3_W/repo/scripts/check-install-perms.sh"
	fi
	cat >"$P3_W/repo/scripts/deploy-local.sh" <<'EOF'
#!/usr/bin/env bash
# Placeholder: the printed rollback command only needs a plausible path.
exit 0
EOF
	mkdir -p "$P3_W/repo/scripts/lib"
	cp -f -- "$CI_REPO/scripts/lib/live_evidence.py" \
		"$P3_W/repo/scripts/lib/live_evidence.py"
	chmod 0755 "$P3_W/repo/scripts" "$P3_W/repo/scripts/lib"
	chmod 0644 "$P3_W/repo/scripts/lib/live_evidence.py"
	chmod 0755 "$P3_W/repo/scripts/test-all.sh" \
		"$P3_W/repo/packaging/teralab/build-deb.sh" \
		"$P3_W/repo/scripts/deploy-local.sh"

	git -C "$P3_W/repo" init -q -b "$P3_BRANCH"
	git -C "$P3_W/repo" config user.email "p3@example.invalid"
	git -C "$P3_W/repo" config user.name "TeraLab phase 3"
	git -C "$P3_W/repo" add -A
	git -C "$P3_W/repo" commit -qm "phase 3 fixture"
	P3_HEAD="$(git -C "$P3_W/repo" rev-parse HEAD)"

	local shim
	for shim in "$(p3_shims)"/*; do
		cp -f -- "$shim" "$P3_W/home/.local/go/bin/${shim##*/}"
		cp -f -- "$shim" "$P3_W/bin/${shim##*/}"
	done
	chmod 0755 "$P3_W/home/.local/go/bin/"* "$P3_W/bin/"*
	cat >"$P3_W/home/.local/go/bin/python3" <<'EOF'
#!/usr/bin/env bash
printf 'python3\t%s\n' "$*" >>"${TERALAB_TEST_ORDER:-/dev/null}"
case "${1:-}:${2:-}" in
	*/live_evidence.py:write-stamp|*/live_evidence.py:write-failure)
		exec /usr/bin/python3 "$P3_FIXTURE_CLOCK_SCRIPT" "$TERALAB_TEST_NOW" "$@"
		;;
esac
exec /usr/bin/python3 "$@"
EOF
	chmod 0755 "$P3_W/home/.local/go/bin/python3"

	: >"$P3_W/order"
	: >"$P3_W/calls"

	P3_ENV=(
		"HOME=$P3_W/home"
		"TMPDIR=$P3_W/tmp"
		"TERALAB_TEST_MODE=1"
		"TERALAB_PROC_ROOT=$P3_W/proc"
		"TERALAB_SYSTEMCTL=$P3_W/home/.local/go/bin/systemctl"
		"TERALAB_CURL=$P3_W/home/.local/go/bin/curl"
		"TERALAB_APT_GET=$P3_W/home/.local/go/bin/apt-get"
		"TERALAB_DPKG=$P3_W/home/.local/go/bin/dpkg-query"
		"TERALAB_DPKG_DEB=$P3_W/home/.local/go/bin/dpkg-deb"
		"TERALAB_DOCKER=$P3_W/home/.local/go/bin/docker"
		"TERALAB_DF=$P3_W/home/.local/go/bin/df"
		"TERALAB_DU=$P3_W/home/.local/go/bin/du"
		"TERALAB_RUNUSER=$P3_W/home/.local/go/bin/runuser"
		"TERALAB_TAR=$P3_W/home/.local/go/bin/tar"
		"TERALAB_LIVE_URL=http://127.0.0.1"
		"TERALAB_TEST_CALLS=$P3_W/calls"
		"TERALAB_TEST_ORDER=$P3_W/order"
		"TERALAB_TEST_DEB_VERSION=$P3_DEB_VERSION"
		"TERALAB_TEST_STAMP_COUNTER=$P3_W/stamp-id"
		"TERALAB_TEST_STAMP=$P3_W/evidence/live-deploy.json"
		"P3_FIXTURE_CLOCK_SCRIPT=$CI_FIXTURES/evidence_clock.py"
		"TERALAB_TEST_NOW=2026-11-29T00:00:00+00:00"
	)
	p3_args
}

# Replace the per-case fake-host environment (K=V arguments).
p3_extra() {
	P3_EXTRA=("$@")
}

# Rebuild P3_ARGS after the scenario changes HEAD.
p3_args() {
	P3_ARGS=(
		--source "$P3_W/repo"
		--root "$P3_W/root"
		--data "$P3_W/data"
		--stamp "$P3_W/evidence/live-deploy.json"
		--backup-dir "$P3_W/backups"
		--evidence-dir "$P3_W/evidence"
		--expected-commit "$P3_HEAD"
	)
}

# ---------------------------------------------------------------------------
# Running the helper
# ---------------------------------------------------------------------------
p3_ns() {
	local world="$1"
	shift
	unshare -rm bash "$P3_DIR/ns-helper.sh" "$world" "$@"
}

# p3_deploy [extra args...]
p3_deploy() {
	P3_RUNS=$((P3_RUNS + 1))
	P3_OUT="$P3_W/log.$P3_RUNS"
	P3_RC=0
	p3_ns "$P3_W" env "${P3_ENV[@]}" "${P3_EXTRA[@]}" \
		bash "$P3_DEPLOY" "${P3_ARGS[@]}" "$@" >"$P3_OUT" 2>&1 || P3_RC=$?
}

# Launch the helper in the background (own session) so a case can signal it.
p3_deploy_bg() {
	P3_RUNS=$((P3_RUNS + 1))
	P3_OUT="$P3_W/log.$P3_RUNS"
	P3_RC=0
	# A background job inherits SIGINT/SIGQUIT ignored; env --default-signal
	# restores the default action before the helper starts, so a SIGINT case
	# exercises what an operator's terminal would send.
	setsid env --default-signal=INT --default-signal=QUIT \
		"${P3_ENV[@]}" "${P3_EXTRA[@]}" \
		unshare -rm bash "$P3_DIR/ns-helper.sh" "$P3_W" \
		bash "$P3_DEPLOY" "${P3_ARGS[@]}" "$@" >"$P3_OUT" 2>&1 &
	P3_PID=$!
}

# Wait for a stage marker file. Returns 1 after ~10 s.
p3_wait_ready() {
	local file="$1" ticks=0
	while [ ! -e "$file" ]; do
		[ "$ticks" -ge 200 ] && return 1
		sleep 0.05
		ticks=$((ticks + 1))
	done
	return 0
}

# p3_signal SIGNAME: deliver to the whole session of the background deploy.
p3_signal() {
	local signal="$1" ticks=0
	kill -"$signal" -- "-$P3_PID" 2>/dev/null || true
	while kill -0 "$P3_PID" 2>/dev/null && [ "$ticks" -lt 100 ]; do
		sleep 0.05
		ticks=$((ticks + 1))
	done
	if kill -0 "$P3_PID" 2>/dev/null; then
		# The helper ignored the signal; kill it so the case fails fast.
		kill -KILL -- "-$P3_PID" 2>/dev/null || true
	fi
	P3_RC=0
	wait "$P3_PID" 2>/dev/null || P3_RC=$?
	return 0
}

# p3_deploy_timeout SECONDS: run under the harness timeout (returns 124).
p3_deploy_timeout() {
	local seconds="$1"
	P3_RUNS=$((P3_RUNS + 1))
	P3_OUT="$P3_W/log.$P3_RUNS"
	P3_RC=0
	ci_run_with_timeout "$seconds" env "${P3_ENV[@]}" "${P3_EXTRA[@]}" \
		unshare -rm bash "$P3_DIR/ns-helper.sh" "$P3_W" \
		bash "$P3_DEPLOY" "${P3_ARGS[@]}" >"$P3_OUT" 2>&1 || P3_RC=$?
}

# ---------------------------------------------------------------------------
# Inspection helpers
# ---------------------------------------------------------------------------
p3_order() {
	cat -- "$P3_W/order" 2>/dev/null || true
}

p3_has_order() {
	grep -Fq -- "$1" "$P3_W/order"
}

p3_order_line() {
	awk -v pattern="$1" '$0 ~ pattern { print NR; exit }' "$P3_W/order"
}

p3_calls() {
	cat -- "$P3_W/calls" 2>/dev/null || true
}

p3_has_call() {
	awk -F'\t' -v want="$1" '$1 == want { found = 1 } END { exit !found }' "$P3_W/calls"
}

p3_stamp() {
	printf '%s' "$P3_W/evidence/live-deploy.json"
}

p3_mirror() {
	printf '%s' "$P3_W/evidence/deploy-$P3_HEAD.json"
}

p3_record() {
	printf '%s' "$P3_W/evidence/deploy-$P3_HEAD-failed.json"
}

# Ownership and mode as the deploy helper sees them (inside the namespace).
p3_owner_uid() {
	p3_ns "$P3_W" stat -c '%u' -- "$1"
}

p3_mode() {
	p3_ns "$P3_W" stat -c '%a' -- "$1"
}

p3_dir_listing() {
	find "$1" -mindepth 1 -maxdepth 1 -printf '%f\n' 2>/dev/null | sort
}

# ---------------------------------------------------------------------------
# Common assertions
# ---------------------------------------------------------------------------
# The safety contract for a failed deploy: nonzero, no pass stamp, no mirror,
# a failure record for the commit with stage and pass:false, the stage named
# on stderr, and a printed code-rollback command.
p3_post_failure_safety() {
	local stage="${1:-verify}" rc=0
	[ "$P3_RC" -ne 0 ] || { printf '# rc was %s\n' "$P3_RC" >&2; rc=1; }
	[ ! -e "$(p3_stamp)" ] || { printf '# pass stamp exists\n' >&2; rc=1; }
	[ ! -e "$(p3_mirror)" ] || { printf '# evidence mirror exists\n' >&2; rc=1; }
	local record
	record="$(p3_record)"
	if [ ! -f "$record" ]; then
		printf '# no failure record: %s\n' "$record" >&2
		rc=1
	else
		[ "$(ci_json_get "$record" pass)" = "false" ] || { printf '# failure record pass\n' >&2; rc=1; }
		[ "$(ci_json_get "$record" stage)" = "$stage" ] || { printf '# stage is %s\n' "$(ci_json_get "$record" stage)" >&2; rc=1; }
		[ "$(ci_json_get "$record" commit)" = "$P3_HEAD" ] || { printf '# failure record commit\n' >&2; rc=1; }
	fi
	grep -Fq -- "FAILED during $stage" "$P3_OUT" || { printf '# stage not printed\n' >&2; rc=1; }
	grep -Fq -e "--rollback" "$P3_OUT" || { printf '# no rollback command printed\n' >&2; rc=1; }
	# A pass stamp must never have existed while a post-install check ran,
	# even one that was later removed.
	p3_no_premature_stamp || { printf '# stamp existed during a check\n' >&2; rc=1; }
	return "$rc"
}

p3_no_stamp() {
	[ ! -e "$(p3_stamp)" ] && [ ! -e "$(p3_mirror)" ]
}

p3_no_premature_stamp() {
	! grep -Fq 'PREMATURE' "$P3_W/order"
}

p3_no_temp_leftovers() {
	local dir="$1"
	! find "$dir" -maxdepth 1 \( -name '.live-deploy-*' -o -name '.deploy-failure-*' \) -print -quit 2>/dev/null | grep -q .
}

# p3_live_check_verify: run the real `live-check --verify` against this world.
# A passing evidence document is written for P3_HEAD first, so a missing pass
# stamp is the only reason the gate can refuse. The helper copies the product
# scripts into the fixture checkout (after the deploy), so the real script is
# exercised without touching the repository or the live host.
p3_live_check_verify() {
	local details="$P3_W/verify-details.json"
	mkdir -p "$P3_W/repo/scripts/lib"
	cp -f -- "$CI_REPO/scripts/live-check.sh" "$P3_W/repo/scripts/live-check.sh"
	cp -f -- "$CI_REPO/scripts/lib/live_evidence.py" "$P3_W/repo/scripts/lib/live_evidence.py"
	chmod 0755 "$P3_W/repo/scripts/live-check.sh"
	printf '{}\n' >"$details"
	python3 "$P3_W/repo/scripts/lib/live_evidence.py" write-evidence \
		--path "$P3_W/evidence/$P3_HEAD.json" \
		--commit "$P3_HEAD" --branch "$P3_BRANCH" --version "$P3_VERSION" \
		--url http://127.0.0.1 --started-at "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
		--duration-ms 5000 --overall pass --suite "smoke=pass=$details" \
		>/dev/null 2>&1 || true
	P3_VERIFY_RC=0
	P3_VERIFY_OUT="$P3_W/verify.out"
	# shellcheck disable=SC2034 # read by the case script that sources this file
	env -u TERALAB_TEST_MODE -u TERALAB_TEST_NOW -u TERALAB_SYSTEMCTL -u TERALAB_CURL -u TERALAB_NPM \
		HOME="$P3_W/home" bash "$P3_W/repo/scripts/live-check.sh" --verify "$P3_HEAD" \
		--evidence-dir "$P3_W/evidence" >"$P3_VERIFY_OUT" 2>&1 || P3_VERIFY_RC=$?
}
