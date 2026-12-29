#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Shared harness for the Phase 2 deploy-preflight cases (P2-*).
#
# Every case builds a disposable fake host under $CI_WORK/cases/<id>:
#   repo/  a real git repository created with plumbing commands (the TeraLab
#          checkout is never committed to or switched);
#   root/  fake installed tree;   data/  fake runtime state;
#   backups/ evidence/ proc/ bin/ and per-case fake commands.
#
# The deployed scripts are exercised either as a subprocess (dry-run and CLI
# refusals) or sourced with the documented TERALAB_* overrides (the real-run
# branches that need a fake root). Nothing outside the temp tree is touched:
# systemctl, apt-get, docker, tar, runuser, df, du, and getent are replaced by
# tests/ci/shims or tiny case-local fakes.
set -Eeuo pipefail
# The helper intentionally builds PATH inside subshells.
# shellcheck disable=SC2030,SC2031

P2_SHIMS=""
P2_CASE=""
P2_ID=""
P2_REPO=""
P2_ROOT=""
P2_DATA=""
P2_BACKUP=""
P2_EVIDENCE=""
P2_PROC=""
P2_BIN=""
P2_OUT=""
P2_CALLS=""
P2_FAILS=""
P2_RC=0
P2_HEAD=""
P2_COMMIT_SEQ=0
P2_SENTINEL=""

p2_global_init() {
	P2_SHIMS="$(ci_install_shims)"
}

# --- environment -----------------------------------------------------------
p2_export_defaults() {
	export TERALAB_TEST_MODE=1
	export TERALAB_PROC_ROOT="$P2_PROC"
	export TERALAB_TEST_CALLS="$P2_CALLS"
	export TERALAB_TEST_FAILURES="$P2_FAILS"
	export TERALAB_TEST_EXPECT="$P2_CASE/expect.log"
	: >"$TERALAB_TEST_EXPECT"
	export TERALAB_SYSTEMCTL="$P2_SHIMS/systemctl"
	export TERALAB_DOCKER="$P2_SHIMS/docker"
	export TERALAB_CURL="$P2_SHIMS/curl"
	export TERALAB_DF="$P2_SHIMS/df"
	export TERALAB_DU="$P2_SHIMS/du"
	export TERALAB_GETENT="$P2_SHIMS/getent"
	export TERALAB_APT_GET="$P2_SHIMS/apt-get"
	export TERALAB_DPKG="$P2_BIN/dpkg-query"
	export TERALAB_DPKG_DEB="$P2_BIN/dpkg-deb"
	export TERALAB_TAR="$P2_SHIMS/tar"
	export TERALAB_RUNUSER="$P2_BIN/runuser"
	export TERALAB_TEST_STDOUT_GETENT="teralab:x:1000:1000::/home/teralab:/bin/bash"
	export TERALAB_TEST_STDOUT_DF="Filesystem 1024-blocks Used Available Capacity Mounted on
/dev/fake 1000000 1000 500000 1% /tmp"
	export TERALAB_TEST_STDOUT_DU="0 $P2_DATA"
	export TERALAB_TEST_STDOUT_DOCKER=""
	export P2_REPO P2_DEB_VERSION="1.6.0-1" P2_FAKE_MODE="ok"
	export P2_TEST_EXIT=0 P2_MOVE_TO="" P2_PKG="teralab" P2_VER="1.6.0-1"
	export P2_DPKG_CORRUPT=0
	unset TERALAB_LIVE_URL
	unset P2_FB_ARCH P2_FB_DEPENDS P2_FB_PKG P2_FB_VER P2_NFPM_SEMVER
	unset TERALAB_TEST_EXIT_DF TERALAB_TEST_EXIT_DU TERALAB_TEST_EXIT_DOCKER \
		TERALAB_TEST_EXIT_GETENT TERALAB_TEST_EXIT_APT_GET TERALAB_TEST_STDERR_DF \
		TERALAB_TEST_STDERR_DU TERALAB_TEST_STDERR_DOCKER TERALAB_TEST_STDERR_GETENT
}

# --- case workspace --------------------------------------------------------
p2_case_begin() {
	P2_ID="$1"
	P2_CASE="$CI_WORK/cases/$P2_ID"
	rm -rf -- "$P2_CASE"
	mkdir -p "$P2_CASE"/repo "$P2_CASE"/root "$P2_CASE"/data \
		"$P2_CASE"/backups "$P2_CASE"/evidence "$P2_CASE"/proc "$P2_CASE"/bin \
		"$P2_CASE"/out
	P2_REPO="$P2_CASE/repo"
	P2_ROOT="$P2_CASE/root"
	P2_DATA="$P2_CASE/data"
	P2_BACKUP="$P2_CASE/backups"
	P2_EVIDENCE="$P2_CASE/evidence"
	P2_PROC="$P2_CASE/proc"
	P2_BIN="$P2_CASE/bin"
	P2_OUT="$P2_CASE/out.log"
	P2_CALLS="$P2_CASE/calls.log"
	P2_FAILS="$P2_CASE/failures.log"
	P2_SENTINEL="$P2_CASE/sentinel"
	P2_COMMIT_SEQ=0
	P2_HEAD=""
	P2_RC=0
	printf 'sentinel-%s\n' "$P2_ID" >"$P2_SENTINEL"
	printf 'data-%s\n' "$P2_ID" >"$P2_DATA/sentinel"
	printf 'root-%s\n' "$P2_ID" >"$P2_ROOT/sentinel"
	: >"$P2_CALLS"
	: >"$P2_FAILS"
	p2_install_fake_tools
	p2_export_defaults
}

# --- fake git repository (plumbing only) -----------------------------------
p2_repo_init() {
	local dir="$1"
	git init -q -b main "$dir"
	git -C "$dir" config user.email t@example.invalid
	git -C "$dir" config user.name T
	git -C "$dir" config commit.gpgsign false
}

p2_repo_write() {
	local dir="$1" rel="$2" content="$3" mode="${4:-100644}" blob
	mkdir -p "$dir/$(dirname "$rel")"
	printf '%s' "$content" >"$dir/$rel"
	[ "$mode" = "100755" ] && chmod 0755 "$dir/$rel"
	blob="$(git -C "$dir" hash-object -w -- "$rel")"
	git -C "$dir" update-index --add --cacheinfo "$mode,$blob,$rel"
}

p2_repo_write_live_evidence() {
	local dir="$1" content
	mkdir -p "$dir/scripts/lib"
	chmod 0755 "$dir/scripts" "$dir/scripts/lib" 2>/dev/null || true
	content="$(cat "$CI_REPO/scripts/lib/live_evidence.py")"
	p2_repo_write "$dir" "scripts/lib/live_evidence.py" "$content" 100644
	chmod 0644 "$dir/scripts/lib/live_evidence.py"
}

p2_repo_commit() {
	local dir="$1" msg="${2:-commit}" branch="${3:-main}" parent="" tree commit cdate
	if git -C "$dir" rev-parse --verify -q HEAD >/dev/null 2>&1; then
		parent="$(git -C "$dir" rev-parse HEAD)"
	fi
	tree="$(git -C "$dir" write-tree)"
	P2_COMMIT_SEQ=$((P2_COMMIT_SEQ + 1))
	cdate=$((1700000000 + P2_COMMIT_SEQ))
	commit="$(
		{
			printf 'tree %s\n' "$tree"
			[ -z "$parent" ] || printf 'parent %s\n' "$parent"
			printf 'author T <t@example.invalid> %s +0000\n' "$cdate"
			printf 'committer T <t@example.invalid> %s +0000\n\n%s\n' "$cdate" "$msg"
		} | git -C "$dir" hash-object -t commit -w --stdin
	)"
	git -C "$dir" update-ref "refs/heads/$branch" "$commit"
	printf 'ref: refs/heads/%s\n' "$branch" >"$dir/.git/HEAD"
	printf '%s\n' "$commit"
}

p2_attached_head() {
	local dir="$1" commit="$2"
	printf '%s\n' "$commit" >"$dir/.git/HEAD"
}

# The fake build helper. It writes exactly the artifact deploy-local expects,
# and can simulate a failing, stale, moved, dirty, or untracked build.
p2_write_fake_build() {
	local dir="$1"
	# shellcheck disable=SC2016 # the generated script must keep ${...} literal.
	p2_repo_write "$dir" "packaging/teralab/build-deb.sh" '#!/usr/bin/env bash
set -u
out=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		--output) out="$2"; shift 2 ;;
		*) shift ;;
	esac
done
mkdir -p "$out"
deb="$out/teralab_${P2_DEB_VERSION}_amd64.deb"
case "${P2_FAKE_MODE:-ok}" in
	fail) exit 3 ;;
	none) exit 0 ;;
	old) : >"$deb"; touch -t 200001010000 "$deb" ;;
	move-head) git -C "$P2_REPO" update-ref refs/heads/main "$P2_MOVE_TO"; : >"$deb" ;;
	dirty) printf "local change\n" >>"$P2_REPO/api/a.txt"; : >"$deb" ;;
	untracked) : >"$P2_REPO/api/new-file.txt"; : >"$deb" ;;
	*) : >"$deb" ;;
esac
exit 0
' 100755
}

p2_write_fake_tests() {
	local dir="$1"
	# shellcheck disable=SC2016 # the generated script must keep ${...} literal.
	p2_repo_write "$dir" "scripts/test-all.sh" '#!/usr/bin/env bash
exit "${P2_TEST_EXIT:-0}"
' 100755
}

p2_clean_repo() {
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "TERALAB_VERSION" '1.6.0
'
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_write_fake_tests "$P2_REPO"
	p2_write_fake_build "$P2_REPO"
	p2_repo_write "$P2_REPO" "scripts/deploy-local.sh" '#!/usr/bin/env bash
exit 0
' 100755
	p2_repo_write_live_evidence "$P2_REPO"
	# shellcheck disable=SC2034 # read by the case modules.
	P2_HEAD="$(p2_repo_commit "$P2_REPO" init main)"
}

# --- fake commands ---------------------------------------------------------
p2_install_fake_tools() {
	cat >"$P2_BIN/runuser" <<'RUNUSER'
#!/usr/bin/env bash
set -u
if [ -n "${TERALAB_TEST_CALLS:-}" ]; then
	printf 'runuser\t%s\n' "$*" >>"$TERALAB_TEST_CALLS"
fi
while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done
[ "$#" -gt 0 ] && shift
exec "$@"
RUNUSER
	cat >"$P2_BIN/dpkg-deb" <<'DPKG'
#!/usr/bin/env bash
set -u
if [ "${1:-}" = "-f" ]; then
	if [ "${P2_DPKG_CORRUPT:-0}" = "1" ]; then
		exit 1
	fi
	case "${3:-}" in
		Package) printf '%s\n' "${P2_PKG:-teralab}" ;;
		Version) printf '%s\n' "${P2_VER:-1.6.0-1}" ;;
	esac
	exit 0
fi
exit 0
DPKG
	cat >"$P2_BIN/dpkg-query" <<'DPKGQ'
#!/usr/bin/env bash
printf '%s\n' "${P2_INSTALLED_VERSION:-1.6.0-1}"
DPKGQ
	chmod 0755 "$P2_BIN/runuser" "$P2_BIN/dpkg-deb" "$P2_BIN/dpkg-query"
}

# --- running the helper ----------------------------------------------------
p2_snapshot() {
	find "$P2_DATA" "$P2_ROOT" "$P2_BACKUP" "$P2_EVIDENCE" -mindepth 1 -print 2>/dev/null |
		sort >"$P2_CASE/before.list" || true
}

p2_run_cli() {
	local rc=0
	p2_snapshot
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # PATH is local to this subshell.
		export PATH="$P2_SHIMS:$PATH"
		bash "$CI_REPO/scripts/deploy-local.sh" "$@"
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	P2_RC=$rc
}

# Source the helper and run main() with a fake root identity. Used only for the
# real-run branches that validate_options would otherwise refuse as non-root.
p2_run_sourced() {
	local rc=0
	p2_snapshot
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # PATH is local to this subshell.
		export PATH="$P2_SHIMS:$PATH"
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		# shellcheck disable=SC2317 # called by the sourced main().
		id() {
			case "$*" in
				"-u") printf '0\n' ;;
				"-g") printf '0\n' ;;
				*) command id "$@" ;;
			esac
		}
		main "$@"
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	P2_RC=$rc
}

# --- side-effect sentinel --------------------------------------------------
p2_no_side_effects() {
	local allow_build="${1:-0}"
	[ "$(cat "$P2_SENTINEL")" = "sentinel-$P2_ID" ] || return 1
	[ "$(cat "$P2_DATA/sentinel")" = "data-$P2_ID" ] || return 1
	[ "$(cat "$P2_ROOT/sentinel")" = "root-$P2_ID" ] || return 1
	[ -z "$(find "$P2_BACKUP" -mindepth 1 -print -quit)" ] || return 1
	find "$P2_DATA" "$P2_ROOT" "$P2_BACKUP" "$P2_EVIDENCE" -mindepth 1 -print 2>/dev/null |
		sort | grep -vE '/deploy-[0-9a-f]+-failed\.json$' >"$P2_CASE/after.list" || true
	cmp -s "$P2_CASE/before.list" "$P2_CASE/after.list" || return 1
	[ ! -e "$P2_EVIDENCE/live-deploy.json" ] || return 1
	! grep -Eq '^systemctl	(stop|start|restart|enable)' "$P2_CALLS" || return 1
	! grep -Eq '^apt-get	' "$P2_CALLS" || return 1
	! grep -Eq '^tar	' "$P2_CALLS" || return 1
	! grep -Eq '^docker	(run|pull|rm|prune|exec)' "$P2_CALLS" || return 1
	if [ "$allow_build" -eq 0 ]; then
		! grep -Eq '^runuser	' "$P2_CALLS" || return 1
	fi
	return 0
}

p2_assert_refused() {
	local id="$1" title="$2" needle="$3" allow_build="${4:-0}"
	local ok=1 detail=""
	[ "$P2_RC" -ne 0 ] || { ok=0; detail+="expected nonzero exit, got $P2_RC; "; }
	grep -Fq -- "$needle" "$P2_OUT" || { ok=0; detail+="missing '$needle'; "; }
	p2_no_side_effects "$allow_build" || { ok=0; detail+="side effect or build call; "; }
	if [ "$ok" -eq 1 ]; then
		ok "$id $title"
	else
		printf '# %s\n' "$detail" >&2
		sed 's/^/#   /' "$P2_OUT" >&2
		fail "$id $title"
	fi
}

p2_assert_allowed() {
	local id="$1" title="$2" needle="${3:-}"
	local ok=1 detail=""
	[ "$P2_RC" -eq 0 ] || { ok=0; detail+="expected exit 0, got $P2_RC; "; }
	if [ -n "$needle" ]; then
		grep -Fq -- "$needle" "$P2_OUT" || { ok=0; detail+="missing '$needle'; "; }
	fi
	p2_no_side_effects 0 || { ok=0; detail+="side effect; "; }
	if [ "$ok" -eq 1 ]; then
		ok "$id $title"
	else
		printf '# %s\n' "$detail" >&2
		sed 's/^/#   /' "$P2_OUT" >&2
		fail "$id $title"
	fi
}

# --- fake host fixtures ----------------------------------------------------
p2_make_engine() {
	local pid="$1" comm="$2" cwd_target="$3"
	mkdir -p "$P2_PROC/$pid"
	printf '%s\n' "$comm" >"$P2_PROC/$pid/comm"
	ln -sfn "$cwd_target" "$P2_PROC/$pid/cwd"
}

p2_make_lab_dir() {
	mkdir -p "$P2_DATA/run/$1"
	printf '%s\n' "$P2_DATA/run/$1"
}

# --- build-deb fixtures ----------------------------------------------------
# p2_build_deb_bin DIR TOOL... creates a PATH containing symlinks for the
# shell utilities build-deb.sh needs before require_tool, plus an executable
# stub for each named tool.
p2_build_deb_bin() {
	local dir="$1"
	shift
	mkdir -p "$dir"
	ln -sfn /usr/bin/dirname "$dir/dirname"
	ln -sfn /usr/bin/tr "$dir/tr"
	ln -sfn /usr/bin/mkdir "$dir/mkdir"
	ln -sfn /usr/bin/realpath "$dir/realpath"
	local tool
	for tool in "$@"; do
		case "$tool" in
			composer)
				cat >"$dir/$tool" <<'COMPOSER'
#!/usr/bin/env bash
mkdir -p vendor
: > vendor/autoload.php
exit 0
COMPOSER
				;;
			npm)
				cat >"$dir/$tool" <<'NPM'
#!/usr/bin/env bash
if [ "${1:-}" = "run" ]; then
	mkdir -p dist
	: > dist/index.html
fi
exit 0
NPM
				;;
			go)
				cat >"$dir/$tool" <<'GO'
#!/usr/bin/env bash
out=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-o) out="$2"; shift 2 ;;
		*) shift ;;
	esac
done
mkdir -p "$(dirname "$out")"
printf '#!/bin/sh\n' >"$out"
chmod 0755 "$out"
exit 0
GO
				;;
			*)
				printf '#!/usr/bin/env bash\nexit 0\n' >"$dir/$tool"
				;;
		esac
		chmod 0755 "$dir/$tool"
	done
}

# p2_build_deb_repo DIR creates the minimal tree the real build-deb.sh stages.
p2_build_deb_repo() {
	local repo="$1" f
	rm -rf -- "$repo"
	mkdir -p "$repo/packaging/teralab" "$repo/api" "$repo/ui" "$repo/agent/systemd" \
		"$repo/html" "$repo/docs" "$repo/LICENSES" "$repo/dist/.tools"
	printf '1.6.0\n' >"$repo/TERALAB_VERSION"
	printf '{"name":"api"}\n' >"$repo/api/composer.json"
	printf '{"packages":[]}\n' >"$repo/api/composer.lock"
	printf 'parameters: {}\n' >"$repo/api/phpstan.neon"
	printf '{"name":"ui"}\n' >"$repo/ui/package.json"
	printf '{"lockfileVersion":3}\n' >"$repo/ui/package-lock.json"
	printf 'module example.invalid/agent\n' >"$repo/agent/go.mod"
	printf '' >"$repo/agent/go.sum"
	printf '<html></html>\n' >"$repo/html/index.html"
	printf '# release notes\n' >"$repo/docs/RELEASE-NOTES.md"
	printf 'BSD-3\n' >"$repo/LICENSES/BSD-3-Clause.txt"
	printf 'notice\n' >"$repo/NOTICE"
	printf 'licence\n' >"$repo/LICENSE"
	printf 'provenance\n' >"$repo/PROVENANCE.md"
	printf '%s\n' \
		'dist/' \
		'api/vendor/' \
		'api/.phpstan-cache/' \
		'ui/.cache/' \
		'ui/.env*' \
		'html/*.local.php' \
		'docs/*.local.md' \
		'helper/*.local.go' \
		'agent/*.local.go' >"$repo/.gitignore"
	for f in apply-state.sh path-guard.sh prune-tree.sh teralab-firewall fpm-socket-acl; do
		printf '#!/bin/sh\nexit 0\n' >"$repo/packaging/teralab/$f"
	done
	printf '<?php\n' >"$repo/packaging/teralab/import-legacy.php"
	printf 'pool\n' >"$repo/packaging/teralab/php-fpm-pool.conf"
	printf 'unit\n' >"$repo/packaging/teralab/teralab-firewall.service"
	printf 'copyright\n' >"$repo/packaging/teralab/copyright"
	printf 'logrotate\n' >"$repo/packaging/teralab/logrotate"
	printf 'tarball\n' >"$repo/dist/.tools/nfpm_2.49.0_Linux_x86_64.tar.gz"
	cp -- "$CI_REPO/packaging/teralab/build-deb.sh" "$repo/packaging/teralab/build-deb.sh"
	cp -- "$CI_REPO/packaging/teralab/nfpm.yaml" "$repo/packaging/teralab/nfpm.yaml"
	cp -- "$CI_REPO/packaging/teralab/teralab.apache.conf" "$repo/packaging/teralab/teralab.apache.conf"
	cp -- "$CI_REPO/agent/systemd/teralab-agent.service" "$repo/agent/systemd/teralab-agent.service"
	git -C "$repo" init -q -b main
	git -C "$repo" config user.email "p2@example.invalid"
	git -C "$repo" config user.name "TeraLab phase 2"
	git -C "$repo" config commit.gpgsign false
	git -C "$repo" add -A
	git -C "$repo" commit -qm "build-deb fixture"
}

# p2_build_deb_full_bin DIR adds the fakes that let build-deb.sh run to its
# artifact checks without a real compiler, package manager, or network.
p2_build_deb_full_bin() {
	local dir="$1"
	p2_build_deb_bin "$dir" php composer go node npm rsync dpkg-deb sha256sum curl tar gzip
	cat >"$dir/rsync" <<'RSYNC'
#!/usr/bin/env bash
set -u
excludes=()
while [ "$#" -gt 0 ]; do
	case "$1" in
		--exclude) excludes+=("$2"); shift 2 ;;
		--delete|-a|-r) shift ;;
		--) shift; break ;;
		-*) shift ;;
		*) break ;;
	esac
done
src="${1%/}"
dst="$2"
mkdir -p "$dst"
shopt -s nullglob dotglob
for path in "$src"/*; do
	name="${path##*/}"
	skip=0
	for pattern in "${excludes[@]}"; do
		case "$name" in $pattern) skip=1 ;; esac
	done
	[ "$skip" -eq 1 ] && continue
	cp -a -- "$path" "$dst/"
done
RSYNC
	cat >"$dir/dpkg-deb" <<'DPKG'
#!/usr/bin/env bash
set -u
if [ "${1:-}" = "-f" ]; then
	case "${3:-}" in
		Package) printf '%s\n' "${P2_FB_PKG:-teralab}" ;;
		Version)
			if [ -n "${P2_FB_VER:-}" ]; then
				printf '%s\n' "$P2_FB_VER"
			else
				awk '/^Version: / { print $2; exit }' "${2:-}" 2>/dev/null || true
			fi
			;;
		Architecture) printf '%s\n' "${P2_FB_ARCH:-amd64}" ;;
		Depends) printf '%s\n' "${P2_FB_DEPENDS:-acl, apache2, php8.4-fpm, php8.4-cli, php8.4-sqlite3, php8.4-mbstring, php8.4-xml, qemu-system-x86, qemu-utils, logrotate, tshark, wireshark-common}" ;;
		Recommends) printf '%s\n' "vpcs" ;;
		Suggests) printf '%s\n' "teralab-dynamips" ;;
	esac
	exit 0
fi
if [ "${1:-}" = "-c" ]; then
	cat <<'LIST'
./opt/teralab/bin/teralab-agent
./opt/teralab/html/ui/index.html
./opt/teralab/api/vendor/autoload.php
./opt/teralab/LICENSE
./opt/teralab/NOTICE
./opt/teralab/PROVENANCE.md
./opt/teralab/TERALAB_VERSION
./opt/teralab/LICENSES/BSD-3-Clause.txt
./opt/teralab/LICENSES/GPL-2.0.txt
./opt/teralab/packaging/teralab/apply-state.sh
./opt/teralab/packaging/teralab/path-guard.sh
./opt/teralab/packaging/teralab/prune-tree.sh
./opt/teralab/packaging/teralab/teralab.apache.conf
./opt/teralab/packaging/teralab/teralab-agent.service
./opt/teralab/packaging/teralab/teralab-firewall.service
./opt/teralab/packaging/teralab/php-fpm-pool.conf
./opt/teralab/packaging/teralab/fpm-socket-acl
./etc/systemd/system/teralab-agent.service
./etc/systemd/system/teralab-firewall.service
./etc/apache2/conf-available/teralab.conf
./etc/php/8.4/apache2/conf.d/99-teralab-uploads.ini
./etc/php/8.4/fpm/conf.d/99-teralab-uploads.ini
./etc/php/8.4/fpm/pool.d/teralab.conf
./etc/php/8.4/cli/conf.d/99-teralab-uploads.ini
./usr/local/libexec/teralab/teralab-firewall
./usr/local/libexec/teralab/fpm-socket-acl
./etc/logrotate.d/teralab
./usr/share/doc/teralab/copyright
./usr/share/doc/teralab/changelog.gz
LIST
	exit 0
fi
if [ "${1:-}" = "-e" ]; then
	ctrl="$3"
	mkdir -p "$ctrl"
	cat >"$ctrl/conffiles" <<'CF'
/etc/apache2/conf-available/teralab.conf
/etc/php/8.4/apache2/conf.d/99-teralab-uploads.ini
/etc/php/8.4/fpm/conf.d/99-teralab-uploads.ini
/etc/php/8.4/cli/conf.d/99-teralab-uploads.ini
/etc/php/8.4/fpm/pool.d/teralab.conf
/etc/systemd/system/teralab-agent.service
/etc/systemd/system/teralab-firewall.service
/etc/logrotate.d/teralab
/usr/share/doc/teralab/copyright
CF
	for s in postinst prerm postrm; do
		printf '#!/bin/sh\nexit 0\n' >"$ctrl/$s"
		chmod 0755 "$ctrl/$s"
	done
	exit 0
fi
exit 0
DPKG
	cat >"$dir/sha256sum" <<'SHA'
#!/usr/bin/env bash
cat >/dev/null 2>&1 || true
exit 0
SHA
	cat >"$dir/curl" <<'CURL'
#!/usr/bin/env bash
set -u
out=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-o) out="$2"; shift 2 ;;
		*) shift ;;
	esac
done
[ -n "$out" ] && printf 'tarball\n' >"$out"
exit 0
CURL
	cat >"$dir/tar" <<'TAR'
#!/usr/bin/env bash
set -u
dir=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-C) dir="$2"; shift 2 ;;
		*) shift ;;
	esac
done
[ -n "$dir" ] || exit 1
cat >"$dir/nfpm" <<'NFPM'
#!/usr/bin/env bash
set -u
config=""
out=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-f) config="$2"; shift 2 ;;
		-t) out="$2"; shift 2 ;;
		*) shift ;;
	esac
done
version="${TERALAB_DEB_VERSION:?}"
if [ "${P2_NFPM_SEMVER:-0}" = "1" ]; then
	schema="$(awk '$1 == "version_schema:" { print $2; exit }' "$config" 2>/dev/null || true)"
	# Pinned nfpm 2.49.0 uses semver by default for deb: a final "1.6.0-1" is
	# parsed as a prerelease and emitted as "1.6.0~1". version_schema: none
	# keeps the Debian version verbatim. A "~" version has no semver match
	# and is preserved in both modes.
	case "$version" in
		*~*) ;;
		*-*)
			if [ "$schema" != "none" ]; then
				version="${version%%-*}~${version#*-}"
			fi
			;;
	esac
fi
mkdir -p "$out"
artifact="$out/teralab_${version}_amd64.deb"
printf 'Version: %s\n' "$version" >"$artifact"
NFPM
chmod 0755 "$dir/nfpm"
TAR
	local f
	for f in "$dir"/*; do
		[ -L "$f" ] || chmod 0755 "$f"
	done
}

# p2_build_deb_payload_bin DIR creates a build-deb PATH that uses the real
# rsync (so payload exclude patterns are exercised, not approximated) and a
# composer fake that installs a production runtime package under phpstan/ plus
# an excluded dev tool. The fake autoload classmap points only at the runtime
# package, matching composer --no-dev.
p2_build_deb_payload_bin() {
	local dir="$1"
	p2_build_deb_full_bin "$dir"
	# Use the real rsync so build-deb's exclude patterns are exercised as
	# written; the other tools remain deterministic fakes.
	rm -f "$dir/rsync"
	cat >"$dir/composer" <<'COMPOSER'
#!/usr/bin/env bash
set -Eeuo pipefail
mkdir -p vendor/phpstan/phpdoc-parser/src/Parser vendor/phpstan/phpstan
cat > vendor/autoload.php <<'PHP'
<?php
return new class {
    public function getClassMap(): array
    {
        return [
            'PHPStan\\PhpDocParser\\Parser\\TypeParser' => __DIR__ . '/phpstan/phpdoc-parser/src/Parser/TypeParser.php',
        ];
    }
};
PHP
cat > vendor/phpstan/phpdoc-parser/src/Parser/TypeParser.php <<'PHP'
<?php
namespace PHPStan\PhpDocParser\Parser;
final class TypeParser {}
PHP
: > vendor/phpstan/phpstan/phpstan.phar
exit 0
COMPOSER
	chmod 0755 "$dir/composer"
}

p2_run_build_deb() {
	local bin="$1" repo="$2" out="$3"
	shift 3
	local rc=0
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # PATH is local to this subshell.
		export PATH="$bin:/usr/bin:/bin"
		/bin/bash "$repo/packaging/teralab/build-deb.sh" --output "$out" "$@"
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	P2_RC=$rc
}

# PATH containing only the case bin: the require_tool cases must not see the
# real toolchain in /usr/bin.
p2_run_build_deb_isolated() {
	local bin="$1" repo="$2" out="$3"
	shift 3
	local rc=0
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # PATH is local to this subshell.
		export PATH="$bin"
		/bin/bash "$repo/packaging/teralab/build-deb.sh" --output "$out" "$@"
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	P2_RC=$rc
}

p2_assert_build_refused() {
	local id="$1" title="$2" needle="$3"
	local ok=1 detail=""
	[ "$P2_RC" -ne 0 ] || { ok=0; detail+="expected nonzero exit, got $P2_RC; "; }
	grep -Fq -- "$needle" "$P2_OUT" || { ok=0; detail+="missing '$needle'; "; }
	[ "$(cat "$P2_SENTINEL")" = "sentinel-$P2_ID" ] || { ok=0; detail+="sentinel changed; "; }
	if [ "$ok" -eq 1 ]; then
		ok "$id $title"
	else
		printf '# %s\n' "$detail" >&2
		sed 's/^/#   /' "$P2_OUT" >&2
		fail "$id $title"
	fi
}

p2_assert_build_ok() {
	local id="$1" title="$2" artifact="$3" version="$4"
	local pass=1 detail=""
	[ "$P2_RC" -eq 0 ] || { pass=0; detail+="expected exit 0, got $P2_RC; "; }
	[ -f "$artifact" ] || { pass=0; detail+="missing artifact $artifact; "; }
	if [ -f "$artifact" ] && ! grep -Fxq "Version: $version" "$artifact"; then
		pass=0; detail+="artifact control version is not $version; "
	fi
	if [ "$pass" -eq 1 ]; then
		ok "$id $title"
	else
		printf '# %s\n' "$detail" >&2
		sed 's/^/#   /' "$P2_OUT" >&2
		fail "$id $title"
	fi
}

# --- convenience wrappers --------------------------------------------------
p2_deploy_dry() {
	p2_run_cli --dry-run \
		--source "$P2_REPO" --root "$P2_ROOT" --data "$P2_DATA" \
		--backup-dir "$P2_BACKUP" --evidence-dir "$P2_EVIDENCE" "$@"
}

p2_deploy_real() {
	p2_run_sourced \
		--source "$P2_REPO" --root "$P2_ROOT" --data "$P2_DATA" \
		--backup-dir "$P2_BACKUP" --evidence-dir "$P2_EVIDENCE" "$@"
}

p2_repo_write_symlink() {
	local dir="$1" rel="$2" target="$3" blob
	mkdir -p "$dir/$(dirname "$rel")"
	ln -sfn "$target" "$dir/$rel"
	blob="$(printf '%s' "$target" | git -C "$dir" hash-object -w --stdin)"
	git -C "$dir" update-index --add --cacheinfo "120000,$blob,$rel"
}

p2_run_cli_from() {
	local dir="$1"
	shift
	local rc=0
	p2_snapshot
	set +e
	(
		cd "$dir" || exit 1
		# shellcheck disable=SC2030,SC2031 # PATH is local to this subshell.
		export PATH="$P2_SHIMS:$PATH"
		bash "$CI_REPO/scripts/deploy-local.sh" "$@"
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	P2_RC=$rc
}
