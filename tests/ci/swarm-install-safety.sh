#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Regression tests for CRIT-02 and HIGH-15: installer state validation and
# private Dynamips build directories.
#
# No root, network, Docker, or host writes are required. Every path lives in a
# disposable temporary tree. Mutating commands are shims that log and fail
# before touching the host, and the Dynamips build uses fake download, CMake
# and package tools.
set -Eeuo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
INSTALL="$REPO/packaging/teralab/install.sh"
APPLY="$REPO/packaging/teralab/apply-state.sh"
BUILD="$REPO/packaging/dynamips/build.sh"

WORK="$(mktemp -d "${TMPDIR:-/tmp}/teralab-install-safety.XXXXXX")"
SIG_PID=""
cleanup() {
	if [ -n "${SIG_PID:-}" ]; then
		kill -KILL -- "-$SIG_PID" 2>/dev/null || true
		kill -KILL "$SIG_PID" 2>/dev/null || true
	fi
	rm -rf -- "$WORK"
}
trap cleanup EXIT

PASS=0
FAIL=0
pass() {
	PASS=$((PASS + 1))
	printf 'ok: %s\n' "$*"
}
fail() {
	FAIL=$((FAIL + 1))
	printf 'FAIL: %s\n' "$*" >&2
}
note() {
	printf '# %s\n' "$*"
}

ORIGINAL_PATH="$PATH"
MUT_LOG="$WORK/mutations.log"
: >"$MUT_LOG"
MUT_BIN="$WORK/mut-bin"
ROOT_BIN="$WORK/root-bin"
BUILD_GUARD_BIN="$WORK/build-guard-bin"
BUILD_RUN_BIN="$WORK/build-run-bin"
CASE_OUT="$WORK/case.out"
CASE_RC=0

make_mut_shim() {
	local dir="$1" name="$2"
	mkdir -p "$dir"
	cat >"$dir/$name" <<'SH'
#!/usr/bin/env bash
printf '%s %s\n' "${0##*/}" "$*" >>"${MUT_LOG:?}"
exit 97
SH
	chmod 0755 "$dir/$name"
}

for cmd in install rsync chown chmod cp mv mkdir rm mktemp useradd groupadd \
	usermod gpasswd setfacl ln a2enmod a2enconf systemctl composer go npm; do
	make_mut_shim "$MUT_BIN" "$cmd"
	make_mut_shim "$ROOT_BIN" "$cmd"
done

cat >"$ROOT_BIN/id" <<'SH'
#!/usr/bin/env bash
if [ "$#" -eq 1 ] && [ "$1" = "-u" ]; then
	printf '0\n'
	exit 0
fi
exec /usr/bin/id "$@"
SH
chmod 0755 "$ROOT_BIN/id"

cat >"$ROOT_BIN/php" <<'SH'
#!/usr/bin/env bash
if [ "${1:-}" = "-m" ]; then
	printf 'sqlite3\n'
fi
exit 0
SH
chmod 0755 "$ROOT_BIN/php"

for cmd in qemu-system-x86_64 qemu-img dumpcap tshark; do
	cat >"$ROOT_BIN/$cmd" <<'SH'
#!/usr/bin/env bash
exit 0
SH
	chmod 0755 "$ROOT_BIN/$cmd"
done

SAFE_PATH="$MUT_BIN:$ORIGINAL_PATH"
ROOT_PATH="$ROOT_BIN:$ORIGINAL_PATH"

mkdir -p "$WORK/outside" "$WORK/src/api/vendor" \
	"$WORK/custom-root" "$WORK/custom-data" \
	"$WORK/target-dir" \
	"$WORK/overlap-root/repo/api/vendor" \
	"$WORK/custom-data/src-fixture/api/vendor"
printf 'sentinel-outside\n' >"$WORK/outside/sentinel"
printf 'sentinel-root\n' >"$WORK/custom-root/sentinel"
printf 'sentinel-data\n' >"$WORK/custom-data/sentinel"
printf 'sentinel-target\n' >"$WORK/target-dir/sentinel"
printf '<?php\nreturn [];\n' >"$WORK/src/api/vendor/autoload.php"
printf '{"name":"fixture"}\n' >"$WORK/src/api/composer.json"
printf '<?php\nreturn [];\n' >"$WORK/overlap-root/repo/api/vendor/autoload.php"
printf '<?php\nreturn [];\n' >"$WORK/custom-data/src-fixture/api/vendor/autoload.php"
printf 'not-a-directory\n' >"$WORK/root-file"
printf 'not-a-directory\n' >"$WORK/data-file"
ln -s "$WORK/target-dir" "$WORK/root-link"
ln -s "$WORK/target-dir" "$WORK/dir-link"
ln -s "$WORK/target-dir" "$WORK/data-link"
ln -s "$WORK/target-dir" "$WORK/build-link"
ln -s "$WORK/target-dir" "$WORK/build-dir-link"

run_case() {
	local path="$1"
	shift
	: >"$MUT_LOG"
	CASE_RC=0
	set +e
	env -u TERALAB_DYNAMIPS_WORK -u TERALAB_DYNAMIPS_OUT \
		PATH="$path" MUT_LOG="$MUT_LOG" \
		bash "$@" >"$CASE_OUT" 2>&1
	CASE_RC=$?
	set -e
}

assert_refusal_result() {
	local label="$1" pattern="$2" ok=1 detail=""
	if [ "$CASE_RC" -eq 0 ]; then
		ok=0
		detail+="expected nonzero exit; "
	fi
	if ! grep -Fq -- "$pattern" "$CASE_OUT"; then
		ok=0
		detail+="missing '$pattern'; "
	fi
	if [ -s "$MUT_LOG" ]; then
		ok=0
		detail+="mutation calls: $(tr '\n' ';' <"$MUT_LOG"); "
	fi
	if [ "$ok" -eq 1 ]; then
		pass "$label"
	else
		fail "$label (rc=$CASE_RC; $detail) output: $(tr '\n' '|' <"$CASE_OUT")"
	fi
}

expect_refusal() {
	local label="$1" pattern="$2" path="$3"
	shift 3
	run_case "$path" "$@"
	assert_refusal_result "$label" "$pattern"
}

file_content() {
	cat -- "$1" 2>/dev/null || true
}

assert_file() {
	local label="$1" file="$2" expected="$3" actual
	actual="$(file_content "$file")"
	if [ "$actual" = "$expected" ]; then
		pass "$label"
	else
		fail "$label (expected '$expected', got '$actual')"
	fi
}

assert_not_exists() {
	local label="$1" path="$2"
	if [ ! -e "$path" ] && [ ! -L "$path" ]; then
		pass "$label"
	else
		fail "$label (unexpected path: $path)"
	fi
}

assert_run_as_root() {
	local label="$1"
	if [ "$CASE_RC" -ne 0 ] && grep -Fq 'run as root' "$CASE_OUT" \
		&& ! grep -Eq 'refus|must be|must not|not found' "$CASE_OUT" \
		&& [ ! -s "$MUT_LOG" ]; then
		pass "$label"
	else
		fail "$label (rc=$CASE_RC) output: $(tr '\n' '|' <"$CASE_OUT")"
	fi
}

# ---------------------------------------------------------------------------
# CRIT-02: install.sh and apply-state.sh path validation before mutation
# ---------------------------------------------------------------------------
expect_refusal "install refuses dangerous root /" \
	"refusing dangerous --root path" "$ROOT_PATH" \
	"$INSTALL" --root / --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses dangerous root /opt" \
	"refusing dangerous --root path" "$ROOT_PATH" \
	"$INSTALL" --root /opt --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses relative root" \
	"--root must be an absolute path" "$ROOT_PATH" \
	"$INSTALL" --root relative/root --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses normalized root" \
	'with empty, "." or ".." components' "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/x/../root" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses double-slash root" \
	'with empty, "." or ".." components' "$ROOT_PATH" \
	"$INSTALL" --root "$WORK//root" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses trailing-slash root" \
	'with empty, "." or ".." components' "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root/" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses symlinked root" \
	"traverses a symlink" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/root-link" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses root through symlinked ancestor" \
	"traverses a symlink" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/dir-link/root" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses root that is a file" \
	"not a directory" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/root-file" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses relative data" \
	"--data must be an absolute path" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data relative/data --source "$WORK/src"
expect_refusal "install refuses dangerous data" \
	"refusing dangerous --data path" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data / --source "$WORK/src"
expect_refusal "install refuses data under root" \
	"--data must not equal or live under --root" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data "$WORK/custom-root/data" --source "$WORK/src"
expect_refusal "install refuses root under data" \
	"--root must not equal or live under --data" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-data/root" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses root under source" \
	"--root must not equal or live under --source" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/src/opt/teralab" --data "$WORK/custom-data" --source "$WORK/src"
expect_refusal "install refuses source under root" \
	"--source must not equal or live under --root" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/overlap-root" --data "$WORK/custom-data" \
	--source "$WORK/overlap-root/repo"
expect_refusal "install refuses data under source" \
	"--data must not equal or live under --source" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data "$WORK/src/data" --source "$WORK/src"
expect_refusal "install refuses source under data" \
	"--source must not equal or live under --data" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data "$WORK/custom-data" \
	--source "$WORK/custom-data/src-fixture"
expect_refusal "install refuses relative source" \
	"--source must be an absolute path" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data "$WORK/custom-data" --source relative/src
expect_refusal "install refuses dangerous source" \
	"refusing dangerous --source path" "$ROOT_PATH" \
	"$INSTALL" --root "$WORK/custom-root" --data "$WORK/custom-data" --source /
assert_file "install refusals preserve external sentinel" \
	"$WORK/outside/sentinel" "sentinel-outside"
assert_file "install refusals preserve linked target sentinel" \
	"$WORK/target-dir/sentinel" "sentinel-target"
assert_file "install refusals preserve root sentinel" \
	"$WORK/custom-root/sentinel" "sentinel-root"

expect_refusal "apply-state refuses dangerous root /" \
	"refusing dangerous --root path" "$ROOT_PATH" \
	"$APPLY" --package --root / --data "$WORK/custom-data"
expect_refusal "apply-state refuses dangerous root /opt" \
	"refusing dangerous --root path" "$ROOT_PATH" \
	"$APPLY" --package --root /opt --data "$WORK/custom-data"
expect_refusal "apply-state refuses dangerous root /var" \
	"refusing dangerous --root path" "$ROOT_PATH" \
	"$APPLY" --package --root /var --data "$WORK/custom-data"
expect_refusal "apply-state refuses relative root" \
	"--root must be an absolute path" "$ROOT_PATH" \
	"$APPLY" --package --root relative/root --data "$WORK/custom-data"
expect_refusal "apply-state refuses normalized root" \
	'with empty, "." or ".." components' "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/x/../root" --data "$WORK/custom-data"
expect_refusal "apply-state refuses trailing-slash root" \
	'with empty, "." or ".." components' "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root/" --data "$WORK/custom-data"
expect_refusal "apply-state refuses symlinked root" \
	"traverses a symlink" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/root-link" --data "$WORK/custom-data"
expect_refusal "apply-state refuses root through symlinked ancestor" \
	"traverses a symlink" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/dir-link/root" --data "$WORK/custom-data"
expect_refusal "apply-state refuses root that is a file" \
	"not a directory" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/root-file" --data "$WORK/custom-data"
expect_refusal "apply-state refuses dangerous data /" \
	"refusing dangerous --data path" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data /
expect_refusal "apply-state refuses relative data" \
	"--data must be an absolute path" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data relative/data
expect_refusal "apply-state refuses normalized data" \
	'with empty, "." or ".." components' "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data "$WORK/x/../data"
expect_refusal "apply-state refuses symlinked data" \
	"traverses a symlink" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data "$WORK/data-link"
expect_refusal "apply-state refuses data through symlinked ancestor" \
	"traverses a symlink" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data "$WORK/dir-link/data"
expect_refusal "apply-state refuses data that is a file" \
	"not a directory" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data "$WORK/data-file"
expect_refusal "apply-state refuses data under root" \
	"--data must not equal or live under --root" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data "$WORK/custom-root/data"
expect_refusal "apply-state refuses root under data" \
	"--root must not equal or live under --data" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-data/root" --data "$WORK/custom-data"
expect_refusal "apply-state refuses equal root and data" \
	"--data must not equal or live under --root" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/custom-root" --data "$WORK/custom-root"
expect_refusal "apply-state package mode refuses dangerous root" \
	"refusing dangerous --root path" "$ROOT_PATH" \
	"$APPLY" --package --root /opt --data "$WORK/custom-data"
expect_refusal "apply-state package mode refuses linked root" \
	"traverses a symlink" "$ROOT_PATH" \
	"$APPLY" --package --root "$WORK/root-link" --data "$WORK/custom-data"
assert_file "apply-state refusals preserve external sentinel" \
	"$WORK/outside/sentinel" "sentinel-outside"
assert_file "apply-state refusals preserve data sentinel" \
	"$WORK/custom-data/sentinel" "sentinel-data"
assert_file "apply-state refusals preserve linked target sentinel" \
	"$WORK/target-dir/sentinel" "sentinel-target"

# Supported layouts still validate and reach the root check without touching
# the install, data or source trees.
run_case "$SAFE_PATH" "$INSTALL"
assert_run_as_root "install defaults validate before root check"
assert_file "install default run preserves sentinel" \
	"$WORK/outside/sentinel" "sentinel-outside"
assert_not_exists "install default run creates no directory" "$WORK/new-root"

run_case "$SAFE_PATH" "$INSTALL" \
	--root "$WORK/custom-root" --data "$WORK/custom-data" --source "$WORK/src"
assert_run_as_root "install valid custom paths validate before root check"
assert_file "install valid custom run preserves root sentinel" \
	"$WORK/custom-root/sentinel" "sentinel-root"
assert_file "install valid custom run preserves data sentinel" \
	"$WORK/custom-data/sentinel" "sentinel-data"

run_case "$SAFE_PATH" "$INSTALL" \
	--root "$WORK/new-root" --data "$WORK/new-data" --source "$WORK/src"
assert_run_as_root "install new leaf paths validate before root check"
assert_not_exists "install new leaf run creates no root" "$WORK/new-root"
assert_not_exists "install new leaf run creates no data" "$WORK/new-data"

run_case "$SAFE_PATH" "$APPLY"
assert_run_as_root "apply-state defaults validate before root check"
run_case "$SAFE_PATH" "$APPLY" --package
assert_run_as_root "apply-state package defaults validate before root check"
run_case "$SAFE_PATH" "$APPLY" \
	--root "$WORK/custom-root" --data "$WORK/custom-data"
assert_run_as_root "apply-state valid custom paths validate before root check"
run_case "$SAFE_PATH" "$APPLY" --package \
	--root "$WORK/custom-root" --data "$WORK/custom-data"
assert_run_as_root "apply-state package valid custom paths validate before root check"
assert_file "apply-state valid runs preserve root sentinel" \
	"$WORK/custom-root/sentinel" "sentinel-root"
assert_file "apply-state valid runs preserve data sentinel" \
	"$WORK/custom-data/sentinel" "sentinel-data"

# ---------------------------------------------------------------------------
# HIGH-15: Dynamips build directory boundaries
# ---------------------------------------------------------------------------
BUILD_GUARD_PATH="$BUILD_GUARD_BIN:$ORIGINAL_PATH"
for cmd in rm mkdir mktemp install cp mv chmod chown ln tar curl cmake make gcc \
	dpkg-deb sha256sum find; do
	make_mut_shim "$BUILD_GUARD_BIN" "$cmd"
done

expect_refusal "dynamips build refuses dangerous work /" \
	"refusing dangerous --work path" "$BUILD_GUARD_PATH" \
	"$BUILD" --work / --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses broad work /tmp" \
	"refusing dangerous --work path" "$BUILD_GUARD_PATH" \
	"$BUILD" --work /tmp --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses relative work" \
	"--work must be an absolute path" "$BUILD_GUARD_PATH" \
	"$BUILD" --work relative/work --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses normalized work" \
	'with empty, "." or ".." components' "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/x/../work" --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses double-slash work" \
	'with empty, "." or ".." components' "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK//work" --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses trailing-slash work" \
	'with empty, "." or ".." components' "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/work-parent/" --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses linked work" \
	"traverses a symlink" "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/build-link" --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses work through symlinked ancestor" \
	"traverses a symlink" "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/build-dir-link/work" --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses work under a file" \
	"not a directory" "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/root-file/work" --out "$WORK/out-invalid"
expect_refusal "dynamips build refuses dangerous output" \
	"refusing dangerous --out path" "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/build-parent" --out /
expect_refusal "dynamips build refuses output inside work" \
	"--out must not equal or live under --work" "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/build-parent" --out "$WORK/build-parent/dist"
expect_refusal "dynamips build refuses work inside output" \
	"--work must not equal or live under --out" "$BUILD_GUARD_PATH" \
	"$BUILD" --work "$WORK/out-invalid/work" --out "$WORK/out-invalid"

# The environment form is validated like the option.
: >"$MUT_LOG"
CASE_RC=0
set +e
env TERALAB_DYNAMIPS_WORK="$WORK/build-link" \
	PATH="$BUILD_GUARD_PATH" MUT_LOG="$MUT_LOG" \
	bash "$BUILD" --out "$WORK/out-invalid" >"$CASE_OUT" 2>&1
CASE_RC=$?
set -e
assert_refusal_result "dynamips build refuses linked TERALAB_DYNAMIPS_WORK" \
	"traverses a symlink"
assert_file "dynamips build refusals preserve work target sentinel" \
	"$WORK/target-dir/sentinel" "sentinel-target"
assert_file "dynamips build refusals preserve external sentinel" \
	"$WORK/outside/sentinel" "sentinel-outside"

# The success cases exercise the real build flow through fake tools. They need
# the host header files build.sh verifies; skip them only when absent.
if [ -f /usr/include/libelf.h ] && [ -f /usr/include/pcap.h ] \
	&& command -v setsid >/dev/null 2>&1; then
	mkdir -p "$BUILD_RUN_BIN" "$WORK/tmp" "$WORK/build-run"
	export SAFE_ROOT="$WORK"
	export BUILD_RUN_LOG="$WORK/build-run.log"
	export BUILD_WORK_LOG="$WORK/build-work.log"
	BUILD_TMP="$WORK/tmp"

	make_build_wrapper() {
		local name="$1" real="$2"
		cat >"$BUILD_RUN_BIN/$name" <<EOF
#!/usr/bin/env bash
printf '%s %s\\n' "$name" "\$*" >> "\${BUILD_RUN_LOG:?}"
for arg in "\$@"; do
	case "\$arg" in
		-*|--|"") continue ;;
		"\${SAFE_ROOT:?}"/*) ;;
		*) printf 'refuse $name outside SAFE_ROOT: %s\\n' "\$arg" >&2; exit 97 ;;
	esac
done
exec "$real" "\$@"
EOF
		chmod 0755 "$BUILD_RUN_BIN/$name"
	}

	# mktemp takes a template, so its single non-option argument is checked.
	cat >"$BUILD_RUN_BIN/mktemp" <<EOF
#!/usr/bin/env bash
printf 'mktemp %s\\n' "\$*" >> "\${BUILD_RUN_LOG:?}"
template="\${!#}"
case "\$template" in
	"\${SAFE_ROOT:?}"/*) ;;
	*) printf 'refuse mktemp outside SAFE_ROOT: %s\\n' "\$template" >&2; exit 97 ;;
esac
exec "$(command -v mktemp)" "\$@"
EOF
	chmod 0755 "$BUILD_RUN_BIN/mktemp"

	make_build_wrapper rm "$(command -v rm)"
	make_build_wrapper mkdir "$(command -v mkdir)"
	# install's last argument is its destination.
	cat >"$BUILD_RUN_BIN/install" <<EOF
#!/usr/bin/env bash
printf 'install %s\\n' "\$*" >> "\${BUILD_RUN_LOG:?}"
dest="\${!#}"
case "\$dest" in
	"\${SAFE_ROOT:?}"/*) ;;
	*) printf 'refuse install outside SAFE_ROOT: %s\\n' "\$dest" >&2; exit 97 ;;
esac
exec "$(command -v install)" "\$@"
EOF
	chmod 0755 "$BUILD_RUN_BIN/install"

	cat >"$BUILD_RUN_BIN/curl" <<'SH'
#!/usr/bin/env bash
set -u
out=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-o) out="${2-}"; shift 2 ;;
		*) shift ;;
	esac
done
[ -n "$out" ] || exit 1
printf 'fake tarball\n' >"$out"
SH
	chmod 0755 "$BUILD_RUN_BIN/curl"

	cat >"$BUILD_RUN_BIN/sha256sum" <<'SH'
#!/usr/bin/env bash
cat >/dev/null 2>&1 || true
exit 0
SH
	chmod 0755 "$BUILD_RUN_BIN/sha256sum"

	cat >"$BUILD_RUN_BIN/tar" <<'SH'
#!/usr/bin/env bash
set -u
dir=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-C) dir="${2-}"; shift 2 ;;
		*) shift ;;
	esac
done
[ -n "$dir" ] || exit 1
src="$dir/dynamips-0.2.23"
/usr/bin/mkdir -p "$src/build/stable" "$src/build/aux"
printf '#!/bin/sh\nexit 0\n' >"$src/build/stable/dynamips"
/usr/bin/chmod 0755 "$src/build/stable/dynamips"
printf '#!/bin/sh\nexit 0\n' >"$src/build/aux/nvram_export"
/usr/bin/chmod 0755 "$src/build/aux/nvram_export"
SH
	chmod 0755 "$BUILD_RUN_BIN/tar"

	cat >"$BUILD_RUN_BIN/cmake" <<'SH'
#!/usr/bin/env bash
set -u
src=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-S) src="${2-}"; shift 2 ;;
		*) shift ;;
	esac
done
if [ -n "$src" ]; then
	printf '%s\n' "$src" >>"${BUILD_WORK_LOG:?}"
	if [ -n "${FAKE_CMAKE_STARTED:-}" ]; then
		printf 'started\n' >"$FAKE_CMAKE_STARTED"
	fi
fi
sleep_value="${FAKE_CMAKE_SLEEP:-0}"
if [ "$sleep_value" != "0" ]; then
	sleep "$sleep_value"
fi
if [ "${FAKE_CMAKE_FAIL:-0}" = "1" ]; then
	exit 1
fi
exit 0
SH
	chmod 0755 "$BUILD_RUN_BIN/cmake"

	for cmd in make gcc; do
		cat >"$BUILD_RUN_BIN/$cmd" <<'SH'
#!/usr/bin/env bash
exit 0
SH
		chmod 0755 "$BUILD_RUN_BIN/$cmd"
	done

	cat >"$BUILD_RUN_BIN/dpkg-deb" <<'SH'
#!/usr/bin/env bash
set -u
deb=""
for arg in "$@"; do
	case "$arg" in
		*.deb) deb="$arg" ;;
	esac
done
[ -n "$deb" ] || exit 1
/usr/bin/mkdir -p "${deb%/*}"
printf 'fake deb\n' >"$deb"
SH
	chmod 0755 "$BUILD_RUN_BIN/dpkg-deb"

	BUILD_RUN_PATH="$BUILD_RUN_BIN:$ORIGINAL_PATH"
	FAKE_CMAKE_FAIL=0
	FAKE_CMAKE_SLEEP=0
	FAKE_CMAKE_STARTED=""

	build_run() {
		local status=0
		: >"$MUT_LOG"
		: >"$BUILD_WORK_LOG"
		: >"$BUILD_RUN_LOG"
		set +e
		env -u TERALAB_DYNAMIPS_WORK -u TERALAB_DYNAMIPS_OUT \
			PATH="$BUILD_RUN_PATH" SAFE_ROOT="$WORK" \
			BUILD_RUN_LOG="$BUILD_RUN_LOG" \
			BUILD_WORK_LOG="$BUILD_WORK_LOG" \
			TMPDIR="$BUILD_TMP" \
			FAKE_CMAKE_FAIL="${FAKE_CMAKE_FAIL:-0}" \
			FAKE_CMAKE_SLEEP="${FAKE_CMAKE_SLEEP:-0}" \
			FAKE_CMAKE_STARTED="${FAKE_CMAKE_STARTED:-}" \
			"$@" >"$CASE_OUT" 2>&1
		status=$?
		set -e
		return "$status"
	}

	build_deb_path() {
		printf '%s/teralab-dynamips_0.2.23-1_amd64.deb' "$1"
	}

	assert_no_build_leftover() {
		local label="$1" dir="$2" remaining
		remaining="$(find "$dir" -mindepth 1 -maxdepth 1 \
			\( -name '.teralab-dynamips-build.*' -o -name 'teralab-dynamips-build.*' \) \
			-print -quit 2>/dev/null || true)"
		if [ -z "$remaining" ]; then
			pass "$label"
		else
			fail "$label (leftover: $remaining)"
		fi
	}

	# Existing work contents are preserved and the build uses a fresh child.
	existing_work="$WORK/existing-work"
	mkdir -p "$existing_work/keepdir"
	printf 'existing-sentinel\n' >"$existing_work/sentinel.txt"
	printf 'keep\n' >"$existing_work/keepdir/keep.txt"
	FAKE_CMAKE_FAIL=0
	FAKE_CMAKE_SLEEP=0
	FAKE_CMAKE_STARTED=""
	out_existing="$WORK/out-existing"
	if build_run bash "$BUILD" --work "$existing_work" --out "$out_existing"; then
		build_rc=0
	else
		build_rc=$?
	fi
	if [ "$build_rc" -eq 0 ] \
		&& [ -f "$(build_deb_path "$out_existing")" ] \
		&& [ "$(file_content "$existing_work/sentinel.txt")" = "existing-sentinel" ] \
		&& [ "$(file_content "$existing_work/keepdir/keep.txt")" = "keep" ] \
		&& grep -Fq "$existing_work/.teralab-dynamips-build." "$BUILD_WORK_LOG"; then
		pass "dynamips build preserves existing work contents in a private child"
	else
		fail "dynamips build preserves existing work contents (rc=$build_rc) output: $(tr '\n' '|' <"$CASE_OUT")"
	fi
	assert_no_build_leftover "dynamips build removes its private child" "$existing_work"
	assert_file "dynamips build preserves work-parent sentinel" \
		"$existing_work/sentinel.txt" "existing-sentinel"

	# Default build directory is unique and removed after use.
	out_default1="$WORK/out-default1"
	out_default2="$WORK/out-default2"
	if build_run bash "$BUILD" --out "$out_default1"; then
		default_rc1=0
	else
		default_rc1=$?
	fi
	cp -- "$BUILD_WORK_LOG" "$WORK/default-work1.log" 2>/dev/null || true
	if build_run bash "$BUILD" --out "$out_default2"; then
		default_rc2=0
	else
		default_rc2=$?
	fi
	cp -- "$BUILD_WORK_LOG" "$WORK/default-work2.log" 2>/dev/null || true
	default_w1="$(cat "$WORK/default-work1.log" 2>/dev/null || true)"
	default_w2="$(cat "$WORK/default-work2.log" 2>/dev/null || true)"
	if [ "$default_rc1" -eq 0 ] && [ "$default_rc2" -eq 0 ] \
		&& [ -f "$(build_deb_path "$out_default1")" ] \
		&& [ -f "$(build_deb_path "$out_default2")" ] \
		&& [ -n "$default_w1" ] && [ -n "$default_w2" ] \
		&& [ "$default_w1" != "$default_w2" ] \
		&& case "$default_w1" in "$BUILD_TMP/teralab-dynamips-build."*) true ;; *) false ;; esac \
		&& case "$default_w2" in "$BUILD_TMP/teralab-dynamips-build."*) true ;; *) false ;; esac; then
		pass "dynamips build default work directory is private and unique"
	else
		fail "dynamips build default work directory is private and unique (rc1=$default_rc1 rc2=$default_rc2 work1='$default_w1' work2='$default_w2')"
	fi
	assert_no_build_leftover "dynamips build removes its default work directory" "$BUILD_TMP"

	# Parallel builds sharing an explicit parent use distinct children.
	parallel_work="$WORK/parallel-work"
	mkdir -p "$parallel_work"
	printf 'parallel-sentinel\n' >"$parallel_work/sentinel.txt"
	parallel_log="$WORK/parallel-work.log"
	parallel_run_log="$WORK/parallel-run.log"
	: >"$parallel_log"
	: >"$parallel_run_log"
	out_parallel1="$WORK/out-parallel1"
	out_parallel2="$WORK/out-parallel2"
	env -u TERALAB_DYNAMIPS_WORK -u TERALAB_DYNAMIPS_OUT \
		PATH="$BUILD_RUN_PATH" SAFE_ROOT="$WORK" \
		BUILD_RUN_LOG="$parallel_run_log" BUILD_WORK_LOG="$parallel_log" \
		TMPDIR="$BUILD_TMP" FAKE_CMAKE_FAIL=0 FAKE_CMAKE_SLEEP=0.3 \
		FAKE_CMAKE_STARTED="" \
		bash "$BUILD" --work "$parallel_work" --out "$out_parallel1" \
		>"$WORK/parallel1.out" 2>&1 &
	parallel_pid1=$!
	env -u TERALAB_DYNAMIPS_WORK -u TERALAB_DYNAMIPS_OUT \
		PATH="$BUILD_RUN_PATH" SAFE_ROOT="$WORK" \
		BUILD_RUN_LOG="$parallel_run_log" BUILD_WORK_LOG="$parallel_log" \
		TMPDIR="$BUILD_TMP" FAKE_CMAKE_FAIL=0 FAKE_CMAKE_SLEEP=0.3 \
		FAKE_CMAKE_STARTED="" \
		bash "$BUILD" --work "$parallel_work" --out "$out_parallel2" \
		>"$WORK/parallel2.out" 2>&1 &
	parallel_pid2=$!
	set +e
	wait "$parallel_pid1"
	parallel_rc1=$?
	wait "$parallel_pid2"
	parallel_rc2=$?
	set -e
	if [ "$parallel_rc1" -eq 0 ] && [ "$parallel_rc2" -eq 0 ] \
		&& [ -f "$(build_deb_path "$out_parallel1")" ] \
		&& [ -f "$(build_deb_path "$out_parallel2")" ] \
		&& [ "$(sort -u "$parallel_log" | grep -c .)" -eq 2 ] \
		&& grep -Fq "$parallel_work/.teralab-dynamips-build." "$parallel_log"; then
		pass "dynamips parallel builds use distinct private children"
	else
		fail "dynamips parallel builds use distinct private children (rc1=$parallel_rc1 rc2=$parallel_rc2 log='$(tr '\n' '|' <"$parallel_log")')"
	fi
	assert_no_build_leftover "dynamips parallel builds clean their children" "$parallel_work"
	assert_file "dynamips parallel builds preserve parent sentinel" \
		"$parallel_work/sentinel.txt" "parallel-sentinel"

	# A failed build removes only its private child.
	fail_work="$WORK/fail-work"
	mkdir -p "$fail_work"
	printf 'fail-sentinel\n' >"$fail_work/sentinel.txt"
	FAKE_CMAKE_FAIL=1
	FAKE_CMAKE_SLEEP=0
	FAKE_CMAKE_STARTED=""
	out_fail="$WORK/out-fail"
	if build_run bash "$BUILD" --work "$fail_work" --out "$out_fail"; then
		fail_rc=0
	else
		fail_rc=$?
	fi
	FAKE_CMAKE_FAIL=0
	if [ "$fail_rc" -ne 0 ] && [ ! -f "$(build_deb_path "$out_fail")" ] \
		&& [ "$(file_content "$fail_work/sentinel.txt")" = "fail-sentinel" ]; then
		pass "dynamips failed build reports failure and preserves parent"
	else
		fail "dynamips failed build cleanup (rc=$fail_rc) output: $(tr '\n' '|' <"$CASE_OUT")"
	fi
	assert_no_build_leftover "dynamips failed build removes private child" "$fail_work"

	# An interrupted build runs its cleanup trap on the private child.
	signal_work="$WORK/signal-work"
	mkdir -p "$signal_work"
	printf 'signal-sentinel\n' >"$signal_work/sentinel.txt"
	signal_marker="$WORK/signal-started"
	signal_out="$WORK/signal.out"
	signal_work_log="$WORK/signal-work.log"
	setsid env -u TERALAB_DYNAMIPS_WORK -u TERALAB_DYNAMIPS_OUT \
		PATH="$BUILD_RUN_PATH" SAFE_ROOT="$WORK" \
		BUILD_RUN_LOG="$WORK/signal-run.log" BUILD_WORK_LOG="$signal_work_log" \
		TMPDIR="$BUILD_TMP" FAKE_CMAKE_FAIL=0 FAKE_CMAKE_SLEEP=30 \
		FAKE_CMAKE_STARTED="$signal_marker" \
		bash "$BUILD" --work "$signal_work" --out "$WORK/out-signal" \
		>"$signal_out" 2>&1 &
	SIG_PID=$!
	for _ in $(seq 1 100); do
		[ -f "$signal_marker" ] && break
		sleep 0.05
	done
	if [ -f "$signal_marker" ]; then
		kill -TERM -- "-$SIG_PID" 2>/dev/null || true
	fi
	for _ in $(seq 1 40); do
		if ! kill -0 -- "-$SIG_PID" 2>/dev/null; then
			break
		fi
		sleep 0.05
	done
	if kill -0 -- "-$SIG_PID" 2>/dev/null; then
		kill -KILL -- "-$SIG_PID" 2>/dev/null || true
	fi
	set +e
	wait "$SIG_PID" 2>/dev/null
	set -e
	SIG_PID=""
	assert_no_build_leftover "dynamips interrupted build removes private child" "$signal_work"
	assert_file "dynamips interrupted build preserves parent sentinel" \
		"$signal_work/sentinel.txt" "signal-sentinel"
	if grep -Fq "$signal_work/.teralab-dynamips-build." "$signal_work_log" 2>/dev/null; then
		pass "dynamips interrupted build created a private child"
	else
		fail "dynamips interrupted build did not reach the private child stage"
	fi
else
	note "skipping Dynamips build success cases: libelf/pcap headers or setsid unavailable"
fi

# ---------------------------------------------------------------------------
# D5 MED-23: check-install-perms verifies /etc/teralab and templates
# ---------------------------------------------------------------------------
D5="$WORK/d5"
mkdir -p "$D5/perms-shims" "$D5/perms-etc"

cat >"$D5/perms-shims/id" <<'SH'
#!/bin/bash
case "${1:-} ${2:-}" in
	"-u teralab-api") printf '996\n' ;;
	"-g teralab-api") printf '987\n' ;;
	"-G teralab-api") printf '987 986\n' ;;
	"-nG teralab-api") printf 'teralab teralab-images\n' ;;
	"-u www-data") printf '33\n' ;;
	"-g www-data") printf '33\n' ;;
	"-G www-data") printf '33\n' ;;
	"-nG www-data") printf 'www-data\n' ;;
	"-u teralab-vm") printf '997\n' ;;
	"-g teralab-vm") printf '997\n' ;;
	"-G teralab-vm") printf '997 986\n' ;;
	"-nG teralab-vm") printf 'teralab-vm teralab-images\n' ;;
	*) printf '0\n' ;;
esac
SH
chmod 0755 "$D5/perms-shims/id"

cat >"$D5/perms-shims/getent" <<'SH'
#!/bin/bash
case "${1:-} ${2:-}" in
	"group 987") printf 'teralab:x:987:\n' ;;
	"group 986") printf 'teralab-images:x:986:\n' ;;
	"group 33") printf 'www-data:x:33:\n' ;;
	"passwd 996") printf 'teralab-api:x:996:987::/nonexistent:/usr/sbin/nologin\n' ;;
	*) exit 2 ;;
esac
SH
chmod 0755 "$D5/perms-shims/getent"

cat >"$D5/perms-shims/stat" <<'SH'
#!/bin/bash
map="${D5_STAT_MAP:?}"
format=""
path=""
while [ "$#" -gt 0 ]; do
	case "$1" in
		-c) format="${2-}"; shift 2 ;;
		--) shift; path="${1-}"; shift || true ;;
		-*) shift ;;
		*) path="$1"; shift ;;
	esac
done
line="$(awk -F '\t' -v p="$path" '$1 == p { print; exit }' "$map")"
if [ -z "$line" ]; then
	exec /usr/bin/stat -c "$format" -- "$path"
fi
IFS=$'\t' read -r _ mode owner group uid gid perm <<<"$line"
case "$format" in
	'%a') printf '%s\n' "$mode" ;;
	'%U') printf '%s\n' "$owner" ;;
	'%G') printf '%s\n' "$group" ;;
	'%u') printf '%s\n' "$uid" ;;
	'%g') printf '%s\n' "$gid" ;;
	'%A %U:%G') printf '%s %s:%s\n' "$perm" "$owner" "$group" ;;
	*) exec /usr/bin/stat -c "$format" -- "$path" ;;
esac
SH
chmod 0755 "$D5/perms-shims/stat"

d5_perms_case() {
	local etc_mode="$1" templates_mode="$2" templates_present="${3:-1}"
	local templates_owner="${4:-teralab-api}" templates_uid="${5:-996}"
	local etc="$D5/perms-etc"
	rm -rf -- "$etc"
	mkdir -p "$etc"
	chmod "$etc_mode" "$etc"
	{
		printf '%s\t%s\troot\tteralab\t0\t987\tdrwxr-x---\n' "$etc" "$etc_mode"
		if [ "$templates_present" = 1 ]; then
			mkdir -p "$etc/templates"
			chmod "$templates_mode" "$etc/templates"
			printf '%s\t%s\t%s\tteralab\t%s\t987\tdrwxr-x---\n' \
				"$etc/templates" "$templates_mode" "$templates_owner" "$templates_uid"
		fi
	} >"$D5/stat-map"
}

D5_PERMS_RC=0
D5_PERMS_OUT=""
d5_run_perms() {
	D5_PERMS_RC=0
	set +e
	D5_PERMS_OUT="$(env D5_STAT_MAP="$D5/stat-map" \
		PATH="$D5/perms-shims:$ORIGINAL_PATH" \
		bash "$REPO/scripts/check-install-perms.sh" \
		--root "$D5/absent-root" --data "$D5/absent-data" \
		--etc "$D5/perms-etc" --helper "$D5/absent-helper" 2>&1)"
	D5_PERMS_RC=$?
	set -e
}

d5_assert_perms_ok() {
	local label="$1"
	if [ "$D5_PERMS_RC" -eq 0 ] && grep -Fq 'install perms OK' <<<"$D5_PERMS_OUT"; then
		pass "$label"
	else
		fail "$label (rc=$D5_PERMS_RC) output: $(tr '\n' '|' <<<"$D5_PERMS_OUT")"
	fi
}

d5_assert_perms_fail() {
	local label="$1" pattern="$2"
	if [ "$D5_PERMS_RC" -ne 0 ] && grep -Fq -- "$pattern" <<<"$D5_PERMS_OUT"; then
		pass "$label"
	else
		fail "$label (rc=$D5_PERMS_RC, expected '$pattern') output: $(tr '\n' '|' <<<"$D5_PERMS_OUT")"
	fi
}

d5_perms_case 750 750 1
d5_run_perms
d5_assert_perms_ok "MED-23 valid etc and templates matrix passes"

d5_perms_case 700 750 1
d5_run_perms
d5_assert_perms_fail "MED-23 etc mode 0700 is refused" "$D5/perms-etc"

d5_perms_case 750 700 1
d5_run_perms
d5_assert_perms_fail "MED-23 templates mode 0700 is refused" "$D5/perms-etc/templates"

d5_perms_case 750 750 0
d5_run_perms
d5_assert_perms_fail "MED-23 missing templates directory is refused" "templates"

d5_perms_case 750 750 1 root 0
d5_run_perms
d5_assert_perms_fail "MED-23 templates owned by root is refused" "templates"

if command -v setfacl >/dev/null 2>&1; then
	d5_perms_case 750 750 1
	setfacl -m u:996:--- "$D5/perms-etc" 2>/dev/null || true
	if getfacl -cpn -- "$D5/perms-etc" 2>/dev/null | grep -q '^user:996:---'; then
		d5_run_perms
		d5_assert_perms_fail "MED-23 blocked effective API traversal is refused" \
			"not traversable"
	else
		note "MED-23 ACL traversal fixture unavailable; mode cases cover traversal"
	fi
	setfacl -b "$D5/perms-etc" 2>/dev/null || true
fi

# ---------------------------------------------------------------------------
# D5 MED-24: validated UI publish, prebuilt source and stale-destination reuse
# ---------------------------------------------------------------------------
D5_RUN_ROOT="$D5/runs"
D5_INSTALL_BIN="$D5/install-bin"
D5_NPM_BIN="$D5/npm-bin"
mkdir -p "$D5_RUN_ROOT" "$D5_INSTALL_BIN" "$D5_NPM_BIN"

for tool in bash sh cat dirname basename find grep sed sleep flock realpath pwd rmdir; do
	real_tool="$(command -v "$tool" 2>/dev/null || true)"
	if [ -n "$real_tool" ]; then
		ln -sf "$real_tool" "$D5_INSTALL_BIN/$tool"
	fi
done

for stub in setfacl dumpcap tshark; do
	cat >"$D5_INSTALL_BIN/$stub" <<'SH'
#!/bin/bash
exit 0
SH
	chmod 0755 "$D5_INSTALL_BIN/$stub"
done

cat >"$D5_INSTALL_BIN/systemctl" <<'SH'
#!/bin/bash
exit 1
SH
chmod 0755 "$D5_INSTALL_BIN/systemctl"

cat >"$D5_INSTALL_BIN/id" <<'SH'
#!/bin/bash
if [ "$#" -eq 1 ] && [ "$1" = "-u" ]; then
	printf '0\n'
	exit 0
fi
exec /usr/bin/id "$@"
SH
chmod 0755 "$D5_INSTALL_BIN/id"

d5_make_path_wrapper() {
	local name="$1" real="$2" behavior="${3:-exec}"
	cat >"$D5_INSTALL_BIN/$name" <<EOF
#!/bin/bash
printf '%s %s\\n' "$name" "\$*" >>"\${D5_INSTALL_LOG:-/dev/null}"
for arg in "\$@"; do
	case "\$arg" in
		"$D5_RUN_ROOT"/*) ;;
		/*)
			printf 'unsafe $name path outside D5 run root: %s\\n' "\$arg" >&2
			exit 97
			;;
	esac
done
EOF
	if [ "$behavior" = noop ]; then
		printf 'exit 0\n' >>"$D5_INSTALL_BIN/$name"
	elif [ "$behavior" = cp_fail ]; then
		cat >>"$D5_INSTALL_BIN/$name" <<EOF
if [ "\${D5_FAIL_CP:-0}" = "1" ]; then
	printf 'copy failed fixture\\n' >&2
	exit 71
fi
exec "$real" "\$@"
EOF
	else
		printf 'exec "%s" "$@"\n' "$real" >>"$D5_INSTALL_BIN/$name"
	fi
	chmod 0755 "$D5_INSTALL_BIN/$name"
}

d5_make_path_wrapper install "$(command -v install)"
d5_make_path_wrapper rsync "$(command -v rsync)"
d5_make_path_wrapper cp "$(command -v cp)" cp_fail
d5_make_path_wrapper mv "$(command -v mv)"
d5_make_path_wrapper rm "$(command -v rm)"
d5_make_path_wrapper mktemp "$(command -v mktemp)"
d5_make_path_wrapper chmod "$(command -v chmod)"
d5_make_path_wrapper mkdir "$(command -v mkdir)"
d5_make_path_wrapper chown "$(command -v chown)" noop

cat >"$D5_NPM_BIN/npm" <<'SH'
#!/bin/bash
printf 'npm %s\n' "$*" >>"${D5_NPM_LOG:-/dev/null}"
if [ "${FAKE_NPM_FAIL:-0}" = "1" ]; then
	exit 3
fi
case "${1:-}" in
	ci) exit 0 ;;
	run)
		if [ "${2:-}" = "build" ]; then
			tag="${D5_NPM_TAG:-built}"
			/usr/bin/mkdir -p dist/assets
			if [ "${FAKE_NPM_MISSING_ASSET:-0}" = "1" ]; then
				printf '<!DOCTYPE html><script type="module" src="/ui/assets/%s.js"></script>\n' \
					"$tag" >dist/index.html
			else
				printf '<!DOCTYPE html><script type="module" src="/ui/assets/%s.js"></script>\n' \
					"$tag" >dist/index.html
				printf '%s\n' "$tag" >"dist/assets/$tag.js"
			fi
			exit 0
		fi
		;;
esac
exit 0
SH
chmod 0755 "$D5_NPM_BIN/npm"

D5_CASE_SEQ=0
D5_CASE=""
D5_ROOT=""
D5_DATA=""
D5_SRC=""
D5_INSTALL_RC=0

d5_new_case() {
	D5_CASE_SEQ=$((D5_CASE_SEQ + 1))
	D5_CASE="$D5_RUN_ROOT/case$D5_CASE_SEQ"
	mkdir -p "$D5_CASE/src/api/vendor" "$D5_CASE/src/ui" \
		"$D5_CASE/src/html" "$D5_CASE/src/packaging/teralab" \
		"$D5_CASE/root" "$D5_CASE/data"
	D5_ROOT="$D5_CASE/root"
	D5_DATA="$D5_CASE/data"
	D5_SRC="$D5_CASE/src"
	printf '<?php\nreturn [];\n' >"$D5_SRC/api/vendor/autoload.php"
	printf '{"name":"ui-fixture"}\n' >"$D5_SRC/ui/package.json"
	printf '<html></html>\n' >"$D5_SRC/html/index.html"
	cat >"$D5_SRC/packaging/teralab/apply-state.sh" <<'SH'
#!/bin/bash
printf 'apply-state %s\n' "$*" >>"${D5_APPLY_LOG:-/dev/null}"
exit 0
SH
	chmod 0755 "$D5_SRC/packaging/teralab/apply-state.sh"
	printf '#!/bin/sh\nexit 0\n' >"$D5_CASE/agent"
	chmod 0755 "$D5_CASE/agent"
}

d5_add_prebuilt_ui() {
	local tag="$1" asset_present="${2:-1}"
	rm -rf -- "$D5_SRC/ui/dist"
	mkdir -p "$D5_SRC/ui/dist/assets"
	printf '<!DOCTYPE html><script type="module" src="/ui/assets/%s.js"></script>\n' \
		"$tag" >"$D5_SRC/ui/dist/index.html"
	if [ "$asset_present" = 1 ]; then
		printf '%s\n' "$tag" >"$D5_SRC/ui/dist/assets/$tag.js"
	fi
}

D5_INSTALL_OUT=""
d5_run_install() {
	local npm_mode="$1"
	shift
	local path="$D5_INSTALL_BIN"
	if [ "$npm_mode" = fake-npm ]; then
		path="$D5_NPM_BIN:$D5_INSTALL_BIN"
	fi
	: >"$D5_CASE/install.log"
	: >"$D5_CASE/apply.log"
	: >"$D5_CASE/npm.log"
	D5_INSTALL_RC=0
	set +e
	env PATH="$path" D5_RUN_ROOT="$D5_RUN_ROOT" \
		D5_INSTALL_LOG="$D5_CASE/install.log" \
		D5_APPLY_LOG="$D5_CASE/apply.log" \
		D5_NPM_LOG="$D5_CASE/npm.log" \
		D5_NPM_TAG="${D5_NPM_TAG:-built}" \
		FAKE_NPM_FAIL="${FAKE_NPM_FAIL:-0}" \
		FAKE_NPM_MISSING_ASSET="${FAKE_NPM_MISSING_ASSET:-0}" \
		D5_FAIL_CP="${D5_FAIL_CP:-0}" \
		bash "$INSTALL" --root "$D5_ROOT" --data "$D5_DATA" \
		--source "$D5_SRC" --agent-binary "$D5_CASE/agent" \
		--no-systemd "$@" >"$D5_CASE/out.log" 2>&1
	D5_INSTALL_RC=$?
	set -e
	D5_INSTALL_OUT="$(cat -- "$D5_CASE/out.log")"
}

d5_assert_ui_ok() {
	local label="$1" expected_tag="$2"
	local index="$D5_ROOT/html/ui/index.html" asset="$D5_ROOT/html/ui/assets/$expected_tag.js"
	if [ "$D5_INSTALL_RC" -eq 0 ] \
		&& [ -f "$index" ] \
		&& grep -Fq "/ui/assets/$expected_tag.js" "$index" \
		&& [ "$(file_content "$asset")" = "$expected_tag" ]; then
		pass "$label"
	else
		fail "$label (rc=$D5_INSTALL_RC) output: $(tr '\n' '|' <<<"$D5_INSTALL_OUT")"
	fi
}

d5_assert_install_fail() {
	local label="$1" pattern="$2"
	if [ "$D5_INSTALL_RC" -ne 0 ] && grep -Fq -- "$pattern" <<<"$D5_INSTALL_OUT"; then
		pass "$label"
	else
		fail "$label (rc=$D5_INSTALL_RC, expected '$pattern') output: $(tr '\n' '|' <<<"$D5_INSTALL_OUT")"
	fi
}

d5_assert_no_ui_temp() {
	local label="$1" leftover
	leftover="$(find "$D5_ROOT/html" -mindepth 1 -maxdepth 1 \
		\( -name '.ui-stage.*' -o -name '.ui-old.*' \) -print -quit 2>/dev/null || true)"
	if [ -z "$leftover" ]; then
		pass "$label"
	else
		fail "$label (leftover: $leftover)"
	fi
}

# Fresh prebuilt source installs without npm.
d5_new_case
d5_add_prebuilt_ui prebuilt
d5_run_install no-npm
d5_assert_ui_ok "MED-24 fresh prebuilt source install publishes UI without npm" prebuilt
assert_file "MED-24 fresh prebuilt install calls apply-state" \
	"$D5_CASE/apply.log" "apply-state --root $D5_ROOT --data $D5_DATA --no-systemd"

# Upgrade must ignore stale destination ui/dist and publish the current source.
d5_new_case
d5_add_prebuilt_ui current
mkdir -p "$D5_ROOT/ui/dist/assets" "$D5_ROOT/html/ui/assets"
printf 'OLD-DEST\n' >"$D5_ROOT/ui/dist/index.html"
printf 'OLD-DEST-ASSET\n' >"$D5_ROOT/ui/dist/assets/old.js"
printf 'OLD-PUBLISHED\n' >"$D5_ROOT/html/ui/index.html"
printf 'OLD-PUB\n' >"$D5_ROOT/html/ui/assets/old.js"
d5_run_install no-npm
d5_assert_ui_ok "MED-24 upgrade ignores stale destination ui/dist" current
if [ ! -e "$D5_ROOT/html/ui/assets/old.js" ] \
	&& ! grep -Fq 'OLD-' "$D5_ROOT/html/ui/index.html"; then
	pass "MED-24 upgrade replaces stale published assets"
else
	fail "MED-24 upgrade replaces stale published assets"
fi

# Upgrade with stale destination and a fresh build (fake npm) builds new UI.
d5_new_case
mkdir -p "$D5_ROOT/ui/dist"
printf 'OLD-STALE\n' >"$D5_ROOT/ui/dist/index.html"
D5_NPM_TAG=builtnew
d5_run_install fake-npm
D5_NPM_TAG=built
d5_assert_ui_ok "MED-24 upgrade with stale destination builds fresh UI" builtnew
if grep -Fq 'npm run build' "$D5_CASE/npm.log"; then
	pass "MED-24 stale destination does not skip npm build"
else
	fail "MED-24 stale destination does not skip npm build"
fi

# Invalid prebuilt bundle (missing referenced asset) fails and preserves old UI.
d5_new_case
d5_add_prebuilt_ui bad 0
mkdir -p "$D5_ROOT/html/ui/assets"
printf 'KEEP-OLD\n' >"$D5_ROOT/html/ui/index.html"
printf 'KEEP-OLD-ASSET\n' >"$D5_ROOT/html/ui/assets/keep.js"
d5_run_install no-npm
d5_assert_install_fail "MED-24 missing prebuilt asset fails clearly" \
	"missing referenced asset"
assert_file "MED-24 invalid prebuilt preserves existing UI" \
	"$D5_ROOT/html/ui/index.html" "KEEP-OLD"
assert_file "MED-24 invalid prebuilt preserves existing UI asset" \
	"$D5_ROOT/html/ui/assets/keep.js" "KEEP-OLD-ASSET"
d5_assert_no_ui_temp "MED-24 invalid prebuilt leaves no staging temp"

# No prebuilt bundle and no npm fails clearly instead of installing no UI.
d5_new_case
mkdir -p "$D5_ROOT/html/ui"
printf 'KEEP-NO-NPM\n' >"$D5_ROOT/html/ui/index.html"
d5_run_install no-npm
d5_assert_install_fail "MED-24 no prebuilt and no npm fails clearly" "prebuilt"
if grep -Fq 'npm' <<<"$D5_INSTALL_OUT"; then
	pass "MED-24 no prebuilt and no npm names npm in failure"
else
	fail "MED-24 no prebuilt and no npm names npm in failure"
fi
assert_file "MED-24 missing UI assets preserves existing UI" \
	"$D5_ROOT/html/ui/index.html" "KEEP-NO-NPM"
d5_assert_no_ui_temp "MED-24 missing assets leaves no staging temp"

# Symlinked bundle asset is invalid and does not replace the live UI.
d5_new_case
d5_add_prebuilt_ui linked
ln -s /etc/passwd "$D5_SRC/ui/dist/assets/link.js"
mkdir -p "$D5_ROOT/html/ui"
printf 'KEEP-LINK\n' >"$D5_ROOT/html/ui/index.html"
d5_run_install no-npm
d5_assert_install_fail "MED-24 symlinked bundle asset is refused" "symlink"
assert_file "MED-24 invalid symlink bundle preserves existing UI" \
	"$D5_ROOT/html/ui/index.html" "KEEP-LINK"
d5_assert_no_ui_temp "MED-24 invalid symlink bundle leaves no staging temp"

# A failed copy does not publish a partial UI and cleans its staging tree.
d5_new_case
d5_add_prebuilt_ui copyfail
mkdir -p "$D5_ROOT/html/ui"
printf 'KEEP-COPY\n' >"$D5_ROOT/html/ui/index.html"
D5_FAIL_CP=1
d5_run_install no-npm
D5_FAIL_CP=0
d5_assert_install_fail "MED-24 failed UI copy fails" "copy failed fixture"
assert_file "MED-24 failed copy preserves existing UI" \
	"$D5_ROOT/html/ui/index.html" "KEEP-COPY"
d5_assert_no_ui_temp "MED-24 failed copy cleans staging temp"

# Two concurrent installers sharing a destination serialize and publish a
# complete validated UI without leaving shared temporary directories.
d5_new_case
d5_add_prebuilt_ui concurrent
: >"$D5_CASE/install.log"
: >"$D5_CASE/apply.log"
env PATH="$D5_INSTALL_BIN" D5_RUN_ROOT="$D5_RUN_ROOT" \
	D5_INSTALL_LOG="$D5_CASE/install.log" \
	D5_APPLY_LOG="$D5_CASE/apply.log" \
	bash "$INSTALL" --root "$D5_ROOT" --data "$D5_DATA" \
	--source "$D5_SRC" --agent-binary "$D5_CASE/agent" \
	--no-systemd >"$D5_CASE/concurrent1.log" 2>&1 &
d5_pid1=$!
env PATH="$D5_INSTALL_BIN" D5_RUN_ROOT="$D5_RUN_ROOT" \
	D5_INSTALL_LOG="$D5_CASE/install.log" \
	D5_APPLY_LOG="$D5_CASE/apply.log" \
	bash "$INSTALL" --root "$D5_ROOT" --data "$D5_DATA" \
	--source "$D5_SRC" --agent-binary "$D5_CASE/agent" \
	--no-systemd >"$D5_CASE/concurrent2.log" 2>&1 &
d5_pid2=$!
set +e
wait "$d5_pid1"
d5_conc_rc1=$?
wait "$d5_pid2"
d5_conc_rc2=$?
set -e
if [ "$d5_conc_rc1" -eq 0 ] && [ "$d5_conc_rc2" -eq 0 ] \
	&& [ -f "$D5_ROOT/html/ui/index.html" ] \
	&& grep -Fq '/ui/assets/concurrent.js' "$D5_ROOT/html/ui/index.html" \
	&& [ "$(file_content "$D5_ROOT/html/ui/assets/concurrent.js")" = "concurrent" ]; then
	pass "MED-24 concurrent installers publish a complete valid UI"
else
	fail "MED-24 concurrent installers publish a complete valid UI (rc1=$d5_conc_rc1 rc2=$d5_conc_rc2) out1: $(tr '\n' '|' <"$D5_CASE/concurrent1.log") out2: $(tr '\n' '|' <"$D5_CASE/concurrent2.log")"
fi
d5_assert_no_ui_temp "MED-24 concurrent installers leave no staging temp"

printf 'swarm-install-safety: %d passed, %d failed\n' "$PASS" "$FAIL"
if [ "$FAIL" -ne 0 ]; then
	printf 'swarm-install-safety: FAIL\n' >&2
	exit 1
fi
printf 'swarm-install-safety: PASS\n'
