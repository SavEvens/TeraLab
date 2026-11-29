#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# P2-HELP-001..020: source-helper provenance and integrity. There is no
# installed deploy helper any more: the reviewed checkout is the only helper.
set -Eeuo pipefail

run_help() {
	# P2-HELP-001: the package payload does not install a deploy helper.
	p2_case_begin P2-HELP-001
	if ! grep -Rqs 'libexec/teralab/deploy-local' "$CI_REPO/packaging"; then
		ok "P2-HELP-001 package payload has no installed deploy helper"
	else
		fail "P2-HELP-001 package payload has no installed deploy helper"
	fi

	# P2-HELP-002: no script or user doc points at the old installed helper.
	p2_case_begin P2-HELP-002
	if ! grep -Rqs 'libexec/teralab/deploy-local' "$CI_REPO/scripts" "$CI_REPO/docs"; then
		ok "P2-HELP-002 no reference to the old installed helper path"
	else
		fail "P2-HELP-002 no reference to the old installed helper path"
	fi

	# P2-HELP-003: packaging never ships deploy-local.sh.
	p2_case_begin P2-HELP-003
	if ! grep -Rqs 'deploy-local' "$CI_REPO/packaging"; then
		ok "P2-HELP-003 packaging does not ship deploy-local.sh"
	else
		fail "P2-HELP-003 packaging does not ship deploy-local.sh"
	fi

	# P2-HELP-004: the helper cannot rewrite history.
	p2_case_begin P2-HELP-004
	if ! grep -Eq '(^|[^[:alnum:]_])git[[:space:]]+(commit|tag|push)([^[:alnum:]_]|$)' \
		"$CI_REPO/scripts/deploy-local.sh"; then
		ok "P2-HELP-004 helper contains no history-writing command"
	else
		fail "P2-HELP-004 helper contains no history-writing command"
	fi

	# P2-HELP-005: the data backup is never restored automatically.
	p2_case_begin P2-HELP-005
	if ! grep -Eq 'DATA_TAR.*(tar -x|--extract)|tar -x[^\n]*DATA_TAR|--rollback[^\n]*DATA_TAR' \
		"$CI_REPO/scripts/deploy-local.sh"; then
		ok "P2-HELP-005 helper never restores the data backup"
	else
		fail "P2-HELP-005 helper never restores the data backup"
	fi

	# P2-HELP-006: a non-root real run is refused before any preflight write.
	p2_case_begin P2-HELP-006
	p2_clean_repo
	p2_run_cli --source "$P2_REPO" --root "$P2_ROOT" --data "$P2_DATA" \
		--backup-dir "$P2_BACKUP" --evidence-dir "$P2_EVIDENCE"
	p2_assert_refused P2-HELP-006 "non-root real run is refused" "a real deploy requires root"

	# P2-HELP-007: a dirty helper is a dirty tracked tree.
	p2_case_begin P2-HELP-007
	p2_clean_repo
	printf '# local edit\n' >>"$P2_REPO/scripts/deploy-local.sh"
	p2_deploy_dry
	p2_assert_refused P2-HELP-007 "dirty source helper is refused" "tracked tree is dirty"

	# P2-HELP-008: an untracked helper outside the build trees is allowed.
	p2_case_begin P2-HELP-008
	p2_clean_repo
	printf '#!/bin/sh\nexit 0\n' >"$P2_REPO/scripts/helper-copy.sh"
	p2_deploy_dry
	p2_assert_allowed P2-HELP-008 "untracked helper copy is ignored" "DRY RUN preflight OK"

	# P2-HELP-009: the install-perms helper refuses a writable installed tree.
	p2_case_begin P2-HELP-009
	mkdir -p "$P2_CASE/perms-root"
	printf 'x\n' >"$P2_CASE/perms-root/file"
	chmod 0666 "$P2_CASE/perms-root/file"
	rc=0
	set +e
	bash "$CI_REPO/scripts/check-install-perms.sh" --root "$P2_CASE/perms-root" \
		--data "$P2_CASE/perms-data" --etc "$P2_CASE/perms-etc" \
		--helper "$P2_CASE/perms-helper" >"$P2_OUT" 2>&1
	rc=$?
	set -e
	chmod 0644 "$P2_CASE/perms-root/file"
	if [ "$rc" -ne 0 ] && grep -Fq 'group/world writable' "$P2_OUT"; then
		ok "P2-HELP-009 install-perms helper refuses a writable tree"
	else
		fail "P2-HELP-009 install-perms helper refuses a writable tree"
	fi

	# P2-HELP-010: direct execution needs the executable bit; bash ignores it.
	p2_case_begin P2-HELP-010
	cp -- "$CI_REPO/scripts/deploy-local.sh" "$P2_CASE/deploy-local.sh"
	chmod 0644 "$P2_CASE/deploy-local.sh"
	rc=0
	set +e
	"$P2_CASE/deploy-local.sh" --help >"$P2_OUT" 2>&1
	rc=$?
	set -e
	rc_bash=0
	set +e
	bash "$P2_CASE/deploy-local.sh" --help >"$P2_CASE/out2.log" 2>&1
	rc_bash=$?
	set -e
	if [ "$rc" -ne 0 ] && [ "$rc_bash" -eq 0 ] &&
		grep -Fq 'Usage: scripts/deploy-local.sh' "$P2_CASE/out2.log"; then
		ok "P2-HELP-010 non-executable helper needs an explicit interpreter"
	else
		fail "P2-HELP-010 non-executable helper needs an explicit interpreter"
	fi

	# P2-HELP-011: a missing evidence module refuses the stamp.
	p2_case_begin P2-HELP-011
	rc=0
	set +e
	(
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		# shellcheck disable=SC2034 # consumed by write_stamp below.
		EVIDENCE_PY="$P2_CASE/missing_evidence.py"
		# shellcheck disable=SC2034 # consumed by write_stamp below.
		EVIDENCE_DIR="$P2_EVIDENCE"
		STAMP="$P2_EVIDENCE/live-deploy.json"
		DRY_RUN=1
		COMMIT=0000000000000000000000000000000000000000
		BRANCH=main
		VERSION=1.6.0
		export EVIDENCE_PY EVIDENCE_DIR STAMP DRY_RUN COMMIT BRANCH VERSION
		write_stamp
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	if [ "$rc" -ne 0 ] && grep -Fq 'shared evidence module is missing' "$P2_OUT"; then
		ok "P2-HELP-011 missing evidence module refuses the stamp"
	else
		fail "P2-HELP-011 missing evidence module refuses the stamp"
	fi

	# P2-HELP-012: post_install_perms refuses a symlinked install-perms helper.
	p2_case_begin P2-HELP-012
	mkdir -p "$P2_CASE/src/scripts"
	ln -sfn /bin/true "$P2_CASE/src/scripts/check-install-perms.sh"
	rc=0
	set +e
	(
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		SOURCE="$P2_CASE/src"
		ROOT="$P2_ROOT"
		DATA="$P2_DATA"
		export SOURCE ROOT DATA
		post_install_perms
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	if [ "$rc" -ne 0 ] && grep -Fq 'missing or a symlink' "$P2_OUT"; then
		ok "P2-HELP-012 post_install_perms refuses a symlinked helper"
	else
		fail "P2-HELP-012 post_install_perms refuses a symlinked helper"
	fi

	# P2-HELP-013: post_install_perms refuses a missing install-perms helper.
	p2_case_begin P2-HELP-013
	mkdir -p "$P2_CASE/src/scripts"
	rc=0
	set +e
	(
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		SOURCE="$P2_CASE/src"
		ROOT="$P2_ROOT"
		DATA="$P2_DATA"
		export SOURCE ROOT DATA
		post_install_perms
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	if [ "$rc" -ne 0 ] && grep -Fq 'missing or a symlink' "$P2_OUT"; then
		ok "P2-HELP-013 post_install_perms refuses a missing helper"
	else
		fail "P2-HELP-013 post_install_perms refuses a missing helper"
	fi

	# P2-HELP-014: post_install_perms passes --root/--data to the helper.
	p2_case_begin P2-HELP-014
	mkdir -p "$P2_CASE/src/scripts"
	cat >"$P2_CASE/src/scripts/check-install-perms.sh" <<HELPER
#!/usr/bin/env bash
printf '%s\n' "\$@" >"$P2_CASE/perms.args"
exit 0
HELPER
	chmod 0755 "$P2_CASE/src/scripts/check-install-perms.sh"
	rc=0
	set +e
	(
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		SOURCE="$P2_CASE/src"
		ROOT="$P2_ROOT"
		DATA="$P2_DATA"
		export SOURCE ROOT DATA
		post_install_perms
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	expected="$(printf -- '--root\n%s\n--data\n%s\n' "$P2_ROOT" "$P2_DATA")"
	if [ "$rc" -eq 0 ] && [ "$(cat "$P2_CASE/perms.args")" = "$expected" ]; then
		ok "P2-HELP-014 post_install_perms passes --root/--data"
	else
		fail "P2-HELP-014 post_install_perms passes --root/--data"
	fi

	# P2-HELP-015: the artifact hash helper matches sha256sum.
	p2_case_begin P2-HELP-015
	printf 'artifact-bytes\n' >"$P2_CASE/artifact.bin"
	expected="$(sha256sum -- "$P2_CASE/artifact.bin" | awk '{print $1}')"
	actual="$(
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		sha256_of "$P2_CASE/artifact.bin"
	)"
	if [ -n "$expected" ] && [ "$actual" = "$expected" ]; then
		ok "P2-HELP-015 sha256_of matches sha256sum"
	else
		fail "P2-HELP-015 sha256_of matches sha256sum"
	fi

	# P2-HELP-016: the artifact hash helper fails for a missing file.
	p2_case_begin P2-HELP-016
	rc=0
	set +e
	(
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		sha256_of "$P2_CASE/no-such-artifact.bin"
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	if [ "$rc" -ne 0 ]; then
		ok "P2-HELP-016 sha256_of fails for a missing file"
	else
		fail "P2-HELP-016 sha256_of fails for a missing file"
	fi

	# P2-HELP-017: the default stamp lives under the evidence directory.
	p2_case_begin P2-HELP-017
	p2_clean_repo
	p2_deploy_dry
	p2_assert_allowed P2-HELP-017 "default stamp path is evidence/live-deploy.json" \
		"stamp:           $P2_EVIDENCE/live-deploy.json"

	# P2-HELP-018: a source helper that would run as root is refused when it
	# is group/world writable. Restoring the mode keeps the clean path.
	p2_case_begin P2-HELP-018
	p2_clean_repo
	chmod 0777 "$P2_REPO/scripts/deploy-local.sh"
	p2_deploy_dry
	rc=0
	[ "$P2_RC" -ne 0 ] || rc=1
	grep -Fq "source helper is group or world writable" "$P2_OUT" || rc=1
	p2_no_side_effects || rc=1
	chmod 0755 "$P2_REPO/scripts/deploy-local.sh"
	p2_deploy_dry
	[ "$P2_RC" -eq 0 ] || rc=1
	grep -Fq "DRY RUN preflight OK" "$P2_OUT" || rc=1
	if [ "$rc" -eq 0 ]; then
		ok "P2-HELP-018 a writable source helper is refused and a clean one runs"
	else
		fail "P2-HELP-018 a writable source helper is refused and a clean one runs"
	fi

	# P2-HELP-019: the helper documents that nothing is installed.
	p2_case_begin P2-HELP-019
	rc=0
	set +e
	bash "$CI_REPO/scripts/deploy-local.sh" --help >"$P2_OUT" 2>&1
	rc=$?
	set -e
	if [ "$rc" -eq 0 ] && grep -Fq 'nothing is installed' "$CI_REPO/scripts/deploy-local.sh"; then
		ok "P2-HELP-019 helper documents that nothing is installed"
	else
		fail "P2-HELP-019 helper documents that nothing is installed"
	fi

	# P2-HELP-020: the helper works from an unrelated current directory.
	p2_case_begin P2-HELP-020
	p2_clean_repo
	p2_run_cli_from "$P2_CASE" --dry-run --source "$P2_REPO" --root "$P2_ROOT" \
		--data "$P2_DATA" --backup-dir "$P2_BACKUP" --evidence-dir "$P2_EVIDENCE"
	p2_assert_allowed P2-HELP-020 "helper is independent of the current directory" \
		"DRY RUN preflight OK"
	# P2-HELP-021: a SQLite side file that vanishes between the existence test
	# and stat() (the -wal/-shm files are removed when the last connection
	# closes) is transient, not a permission failure.
	p2_case_begin P2-HELP-021
	printf 'x' >"$P2_DATA/database.sdb"
	printf 'x' >"$P2_DATA/database.sdb-shm"
	chmod 0640 "$P2_DATA/database.sdb" "$P2_DATA/database.sdb-shm"
	mkdir -p "$P2_CASE/shim"
	cat >"$P2_CASE/shim/stat" <<'SHIM'
#!/bin/sh
for arg in "$@"; do
	case "$arg" in
		*database.sdb-shm)
			rm -f -- "$arg"
			exit 1
			;;
	esac
done
exec /usr/bin/stat "$@"
SHIM
	chmod 0755 "$P2_CASE/shim/stat"
	rc=0
	set +e
	# shellcheck disable=SC2031 # the shim PATH is only for this command
	env PATH="$P2_CASE/shim:$PATH" bash "$CI_REPO/scripts/check-install-perms.sh" \
		--root "$P2_CASE/absent-root" --data "$P2_DATA" \
		--etc "$P2_CASE/absent-etc" --helper "$P2_CASE/absent-helper" \
		>"$P2_OUT" 2>&1
	rc=$?
	set -e
	if grep -Fq "cannot stat" "$P2_OUT" &&
		grep -Fq "database.sdb-shm" "$P2_OUT"; then
		fail "P2-HELP-021 a vanished database side file is not a permission failure"
	elif [ "$rc" -eq 0 ] || ! grep -Fq "database.sdb is owned by" "$P2_OUT"; then
		fail "P2-HELP-021 a vanished database side file is not a permission failure"
	else
		ok "P2-HELP-021 a vanished database side file is not a permission failure"
	fi

	# P2-HELP-022: test mode refuses a real mutating command before it can
	# reach the host, and accepts a fully shimmed command set.
	p2_case_begin P2-HELP-022
	mkdir -p "$P2_CASE/evidence"
	rc=0
	case_ok=1
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # variables are local to this check
		export TERALAB_TEST_MODE=1 TERALAB_APT_GET=apt-get
		# shellcheck disable=SC2030,SC2031
		export TERALAB_DPKG=/bin/true TERALAB_SYSTEMCTL=/bin/true
		# shellcheck disable=SC2030,SC2031
		export TERALAB_TAR=/bin/true TERALAB_RUNUSER=/bin/true
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		DRY_RUN=0
		EVIDENCE_DIR="$P2_CASE/evidence"
		COMMIT="deadbeefdeadbeefdeadbeefdeadbeefdeadbeef"
		STAMP="$EVIDENCE_DIR/live-deploy.json"
		check_test_mode_commands
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	[ "$rc" -eq 1 ] || case_ok=0
	grep -Fq "TERALAB_TEST_MODE=1 refuses the real apt-get" "$P2_OUT" || case_ok=0
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # variables are local to this check
		export TERALAB_TEST_MODE=1 TERALAB_APT_GET=/bin/true TERALAB_DPKG=/bin/true
		# shellcheck disable=SC2030,SC2031
		export TERALAB_SYSTEMCTL=/bin/true TERALAB_TAR=/bin/true TERALAB_RUNUSER=/bin/true
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		DRY_RUN=0
		check_test_mode_commands
	) >"$P2_OUT.shimmed" 2>&1
	shimmed_rc=$?
	set -e
	[ "$shimmed_rc" -eq 0 ] || case_ok=0
	if [ "$case_ok" -eq 1 ]; then
		ok "P2-HELP-022 test mode refuses a real mutating command and accepts shims"
	else
		fail "P2-HELP-022 test mode refuses a real mutating command and accepts shims"
	fi

	# P2-HELP-023: a sourced test run cannot write a failure record or remove
	# the live pass stamp in the production evidence directory.
	p2_case_begin P2-HELP-023
	case_ok=1
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # variables are local to this check
		export TERALAB_TEST_MODE=1
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		EVIDENCE_DIR="$DEFAULT_EVIDENCE_DIR"
		if test_mode_may_write_evidence; then
			exit 0
		fi
		EVIDENCE_DIR="$P2_CASE/evidence"
		test_mode_may_write_evidence || exit 0
		exit 1
	) >"$P2_OUT" 2>&1
	rc=$?
	set -e
	[ "$rc" -eq 1 ] || case_ok=0
	set +e
	(
		# shellcheck disable=SC2030,SC2031 # variables are local to this check
		export TERALAB_TEST_MODE=0
		# shellcheck disable=SC1091
		source "$CI_REPO/scripts/deploy-local.sh"
		EVIDENCE_DIR="$DEFAULT_EVIDENCE_DIR"
		test_mode_may_write_evidence || exit 3
	) >/dev/null 2>&1
	production_rc=$?
	set -e
	[ "$production_rc" -eq 0 ] || case_ok=0
	if [ "$case_ok" -eq 1 ]; then
		ok "P2-HELP-023 test mode never writes evidence in the production directory"
	else
		fail "P2-HELP-023 test mode never writes evidence in the production directory"
	fi

}
