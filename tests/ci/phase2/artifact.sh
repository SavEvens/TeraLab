#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# P2-ART-001..020: build and artifact validation before any service stop.
set -Eeuo pipefail

run_artifact() {
	# P2-ART-001: a build that produces no artifact is refused.
	p2_case_begin P2-ART-001
	p2_clean_repo
	export P2_FAKE_MODE=none
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-001 "missing artifact is refused" \
		"expected artifact not found" 1

	# P2-ART-002: an artifact with the wrong Version field is refused.
	p2_case_begin P2-ART-002
	p2_clean_repo
	export P2_VER=9.9.9-1
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-002 "artifact version mismatch is refused" \
		"artifact version does not match TERALAB_VERSION" 1

	# P2-ART-003: an artifact with the wrong Package field is refused.
	p2_case_begin P2-ART-003
	p2_clean_repo
	export P2_PKG=not-teralab
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-003 "artifact package mismatch is refused" \
		"artifact package name is not teralab" 1

	# P2-ART-004: a corrupt deb fails the package-field check.
	p2_case_begin P2-ART-004
	p2_clean_repo
	export P2_DPKG_CORRUPT=1
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-004 "corrupt deb is refused" \
		"artifact package name is not teralab" 1

	# P2-ART-005: an artifact older than the build is refused.
	p2_case_begin P2-ART-005
	p2_clean_repo
	export P2_FAKE_MODE=old
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-005 "stale artifact is refused" \
		"artifact is older than this build" 1

	# P2-ART-006: HEAD moving during the build is refused.
	p2_case_begin P2-ART-006
	p2_clean_repo
	moved="$(p2_repo_commit "$P2_REPO" second other)"
	printf 'ref: refs/heads/main\n' >"$P2_REPO/.git/HEAD"
	export P2_FAKE_MODE=move-head P2_MOVE_TO="$moved"
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-006 "HEAD moved during the build is refused" \
		"HEAD moved during the build" 1

	# P2-ART-007: a tracked change during the build is refused.
	p2_case_begin P2-ART-007
	p2_clean_repo
	export P2_FAKE_MODE=dirty
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-007 "tracked change during the build is refused" \
		"tracked tree changed during the build" 1

	# P2-ART-008: a new untracked build file during the build is refused.
	p2_case_begin P2-ART-008
	p2_clean_repo
	export P2_FAKE_MODE=untracked
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-008 "untracked build file during the build is refused" \
		"untracked build-relevant files" 1

	# P2-ART-009: a missing build helper is refused.
	p2_case_begin P2-ART-009
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "TERALAB_VERSION" '1.6.0
'
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_write_fake_tests "$P2_REPO"
	p2_repo_write "$P2_REPO" "scripts/deploy-local.sh" '#!/usr/bin/env bash
exit 0
' 100755
	p2_repo_write_live_evidence "$P2_REPO"
	p2_repo_commit "$P2_REPO" init main >/dev/null
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-009 "missing build helper is refused" \
		"build script is missing or not executable" 1

	# P2-ART-010: a non-executable build helper is refused.
	p2_case_begin P2-ART-010
	p2_repo_init "$P2_REPO"
	p2_repo_write "$P2_REPO" "TERALAB_VERSION" '1.6.0
'
	p2_repo_write "$P2_REPO" "api/a.txt" 'api
'
	p2_write_fake_tests "$P2_REPO"
	p2_repo_write "$P2_REPO" "scripts/deploy-local.sh" '#!/usr/bin/env bash
exit 0
' 100755
	p2_repo_write "$P2_REPO" "packaging/teralab/build-deb.sh" '#!/usr/bin/env bash
exit 0
' 100644
	p2_repo_write_live_evidence "$P2_REPO"
	p2_repo_commit "$P2_REPO" init main >/dev/null
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-010 "non-executable build helper is refused" \
		"build script is missing or not executable" 1

	# P2-ART-011: a failed package build is refused.
	p2_case_begin P2-ART-011
	p2_clean_repo
	export P2_FAKE_MODE=fail
	p2_deploy_real --skip-tests
	p2_assert_refused P2-ART-011 "package build failure is refused" \
		"the package build failed" 1

	# P2-ART-012: a failed test gate stops the deploy before the build.
	p2_case_begin P2-ART-012
	p2_clean_repo
	export P2_TEST_EXIT=1
	p2_deploy_real
	p2_assert_refused P2-ART-012 "test gate failure stops the deploy" \
		"the local test gate failed" 1

	# P2-ART-013: build-deb refuses a missing composer.
	p2_case_begin P2-ART-013
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_bin "$P2_CASE/buildbin" php
	p2_run_build_deb_isolated "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-013 "missing composer is refused" \
		"missing build tool: composer"

	# P2-ART-014: build-deb refuses a missing npm.
	p2_case_begin P2-ART-014
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_bin "$P2_CASE/buildbin" php composer go node
	p2_run_build_deb_isolated "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-014 "missing npm is refused" \
		"missing build tool: npm"

	# P2-ART-015: build-deb refuses a missing Go toolchain with its hint.
	p2_case_begin P2-ART-015
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_bin "$P2_CASE/buildbin" php composer
	p2_run_build_deb_isolated "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-015 "missing Go is refused" \
		"missing build tool: go (install Go and put it on PATH)"

	# P2-ART-016: build-deb refuses a missing PHP runtime.
	p2_case_begin P2-ART-016
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_bin "$P2_CASE/buildbin"
	p2_run_build_deb_isolated "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-016 "missing PHP is refused" \
		"missing build tool: php"

	# P2-ART-017: build-deb refuses a missing curl before the nfpm download.
	p2_case_begin P2-ART-017
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_bin "$P2_CASE/buildbin" php composer go node npm rsync dpkg-deb sha256sum
	p2_run_build_deb_isolated "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-017 "missing curl is refused" \
		"missing build tool: curl (required to download the pinned nfpm release)"

	# P2-ART-018: build-deb refuses an artifact for the wrong architecture.
	p2_case_begin P2-ART-018
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_full_bin "$P2_CASE/buildbin"
	export P2_FB_ARCH=arm64
	p2_run_build_deb "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-018 "wrong artifact architecture is refused" \
		"Architecture field is not amd64"

	# P2-ART-019: build-deb refuses an artifact with an incomplete Depends list.
	p2_case_begin P2-ART-019
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_full_bin "$P2_CASE/buildbin"
	export P2_FB_DEPENDS="acl, apache2, php8.4-fpm, php8.4-cli, php8.4-sqlite3, php8.4-mbstring, php8.4-xml, qemu-system-x86, qemu-utils"
	p2_run_build_deb "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	p2_assert_build_refused P2-ART-019 "incomplete dependency list is refused" \
		"Depends is missing logrotate"

	# P2-ART-020: an unresolvable source owner is refused.
	p2_case_begin P2-ART-020
	p2_clean_repo
	export TERALAB_TEST_STDOUT_GETENT=""
	p2_deploy_dry
	p2_assert_refused P2-ART-020 "unresolvable source owner is refused" \
		"cannot resolve the home directory"

	# P2-ART-021: final 1.6.0 maps to Debian 1.6.0-1 artifact and control.
	p2_case_begin P2-ART-021
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_full_bin "$P2_CASE/buildbin"
	unset P2_FB_VER
	export P2_NFPM_SEMVER=1
	p2_run_build_deb "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out" --version 1.6.0
	p2_assert_build_ok P2-ART-021 "final 1.6.0 produces Debian 1.6.0-1" \
		"$P2_CASE/out/teralab_1.6.0-1_amd64.deb" "1.6.0-1"

	# P2-ART-022: prerelease 1.6.0-rc3 keeps Debian 1.6.0~rc3-1 mapping.
	p2_case_begin P2-ART-022
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_full_bin "$P2_CASE/buildbin"
	unset P2_FB_VER
	export P2_NFPM_SEMVER=1
	p2_run_build_deb "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out" --version 1.6.0-rc3
	p2_assert_build_ok P2-ART-022 "prerelease 1.6.0-rc3 keeps Debian 1.6.0~rc3-1" \
		"$P2_CASE/out/teralab_1.6.0~rc3-1_amd64.deb" "1.6.0~rc3-1"

	# P2-ART-023: package staging keeps the production phpstan/phpdoc-parser
	# runtime dependency and its autoload target while still excluding the dev
	# phpstan/phpstan tool and phpstan config.
	p2_case_begin P2-ART-023
	p2_build_deb_repo "$P2_CASE/buildrepo"
	printf 'parameters: {}\n' >"$P2_CASE/buildrepo/api/phpstan.neon"
	p2_build_deb_payload_bin "$P2_CASE/buildbin"
	unset P2_FB_VER
	export P2_NFPM_SEMVER=1
	p2_run_build_deb "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	payload="$P2_CASE/buildrepo/dist/stage/opt/teralab/api"
	artifact="$P2_CASE/out/teralab_1.6.0-1_amd64.deb"
	detail=""
	if [ "$P2_RC" -ne 0 ]; then
		detail+="build failed (exit $P2_RC); "
	fi
	if [ ! -f "$artifact" ]; then
		detail+="missing artifact; "
	fi
	if [ ! -f "$payload/vendor/phpstan/phpdoc-parser/src/Parser/TypeParser.php" ]; then
		detail+="production phpstan/phpdoc-parser was stripped; "
	fi
	if [ ! -f "$payload/vendor/autoload.php" ]; then
		detail+="autoload.php is missing; "
	fi
	if [ -e "$payload/vendor/phpstan/phpstan" ]; then
		detail+="dev phpstan/phpstan was packaged; "
	fi
	if [ -e "$payload/phpstan.neon" ]; then
		detail+="dev phpstan.neon was packaged; "
	fi
	if [ -z "$detail" ]; then
		ok "P2-ART-023 production runtime dependency survives package staging"
	else
		printf '# %s\n' "$detail" >&2
		sed 's/^/#   /' "$P2_OUT" >&2
		fail "P2-ART-023 production runtime dependency survives package staging"
	fi

	# P2-ART-024: ignored and untracked local extras (dependency vendor trees,
	# caches, env files and extra source files) never enter build staging or
	# the package payload; tracked lockfiles remain the exact source inputs.
	p2_case_begin P2-ART-024
	p2_build_deb_repo "$P2_CASE/buildrepo"
	p2_build_deb_payload_bin "$P2_CASE/buildbin"
	mkdir -p "$P2_CASE/buildrepo/api/vendor" \
		"$P2_CASE/buildrepo/api/.phpstan-cache" \
		"$P2_CASE/buildrepo/ui/.cache" \
		"$P2_CASE/buildrepo/helper" \
		"$P2_CASE/buildrepo/agent"
	printf '<?php\n' >"$P2_CASE/buildrepo/api/vendor/local-evil.php"
	printf 'cache\n' >"$P2_CASE/buildrepo/api/.phpstan-cache/local-cache.php"
	printf '<?php\n' >"$P2_CASE/buildrepo/api/untracked-extra.php"
	printf 'local\n' >"$P2_CASE/buildrepo/html/local-evil.local.php"
	printf 'local\n' >"$P2_CASE/buildrepo/docs/local-evil.local.md"
	printf 'local\n' >"$P2_CASE/buildrepo/helper/local-evil.local.go"
	printf 'local\n' >"$P2_CASE/buildrepo/agent/local-evil.local.go"
	printf 'local\n' >"$P2_CASE/buildrepo/ui/.cache/local.js"
	printf 'SECRET=1\n' >"$P2_CASE/buildrepo/ui/.env.production"
	cat >"$P2_CASE/buildbin/npm" <<'NPM'
#!/usr/bin/env bash
set -u
[ -f package-lock.json ] && : >"${P2_NPM_LOCK_MARKER:?}"
if [ -e .env.production ] || [ -e .cache/local.js ]; then
	: >"${P2_NPM_LEAK_MARKER:?}"
fi
if [ "${1:-}" = "run" ]; then
	mkdir -p dist
	: > dist/index.html
fi
exit 0
NPM
	chmod 0755 "$P2_CASE/buildbin/npm"
	export P2_NPM_LOCK_MARKER="$P2_CASE/npm-lock-seen"
	export P2_NPM_LEAK_MARKER="$P2_CASE/npm-leak-seen"
	unset P2_FB_VER
	export P2_NFPM_SEMVER=1
	p2_run_build_deb "$P2_CASE/buildbin" "$P2_CASE/buildrepo" "$P2_CASE/out"
	payload="$P2_CASE/buildrepo/dist/stage/opt/teralab"
	staged="$P2_CASE/buildrepo/dist/stage-src"
	artifact="$P2_CASE/out/teralab_1.6.0-1_amd64.deb"
	detail=""
	if [ "$P2_RC" -ne 0 ]; then
		detail+="build failed (exit $P2_RC); "
	fi
	if [ ! -f "$artifact" ]; then
		detail+="missing artifact; "
	fi
	for extra in \
		"$staged/api/composer.lock" \
		"$staged/agent/go.mod" \
		"$staged/agent/go.sum" \
		"$P2_NPM_LOCK_MARKER"; do
		[ -f "$extra" ] || detail+="missing tracked lockfile input $extra; "
	done
	[ -f "$P2_NPM_LOCK_MARKER" ] || detail+="lockfile was not visible to npm ci; "
	if [ -e "$P2_NPM_LEAK_MARKER" ]; then
		detail+="ignored ui env/cache reached npm build; "
	fi
	for extra in \
		"$staged/api/vendor/local-evil.php" \
		"$staged/api/.phpstan-cache/local-cache.php" \
		"$staged/api/untracked-extra.php" \
		"$staged/html/local-evil.local.php" \
		"$staged/docs/local-evil.local.md" \
		"$staged/helper/local-evil.local.go" \
		"$staged/agent/local-evil.local.go" \
		"$payload/api/vendor/local-evil.php" \
		"$payload/api/.phpstan-cache/local-cache.php" \
		"$payload/api/untracked-extra.php" \
		"$payload/api/phpstan.neon" \
		"$payload/api/vendor/phpstan/phpstan" \
		"$payload/html/local-evil.local.php" \
		"$payload/docs/local-evil.local.md" \
		"$payload/helper/local-evil.local.go" \
		"$payload/agent/local-evil.local.go"; do
		if [ -e "$extra" ]; then
			detail+="local extra entered build: $extra; "
		fi
	done
	if [ ! -f "$payload/api/vendor/phpstan/phpdoc-parser/src/Parser/TypeParser.php" ]; then
		detail+="production runtime dependency is missing; "
	fi
	if [ -z "$detail" ]; then
		ok "P2-ART-024 ignored local extras never enter package staging or payload"
	else
		printf '# %s\n' "$detail" >&2
		sed 's/^/#   /' "$P2_OUT" >&2
		fail "P2-ART-024 ignored local extras never enter package staging or payload"
	fi
}
