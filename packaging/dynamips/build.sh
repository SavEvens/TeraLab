#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Build the separate teralab-dynamips package from pinned upstream source.
#
# Dynamips is GPLv2 software. It is built and packaged as a separate work and
# is not linked into the AGPLv3 TeraLab code. The source tarball is downloaded
# at build time; upstream source is never committed to this repository.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd -P)"
PATH_GUARD="$ROOT/packaging/teralab/path-guard.sh"

VERSION="0.2.23"
URL="https://github.com/GNS3/dynamips/archive/refs/tags/v${VERSION}.tar.gz"
SHA256="503bbb52c03f91900ea8dbe8bd0b804b76e2e28d0b7242624e0d3c52dda441a1"
PACKAGE="teralab-dynamips"

WORK_PARENT="${TERALAB_DYNAMIPS_WORK:-}"
OUT="${TERALAB_DYNAMIPS_OUT:-$PWD/dist}"
JOBS="${JOBS:-$(nproc)}"
TMP_BASE="${TMPDIR:-/tmp}"

if [ ! -f "$PATH_GUARD" ]; then
	printf 'missing shared path validator: %s\n' "$PATH_GUARD" >&2
	exit 1
fi
# shellcheck disable=SC1090 # path-guard.sh resolves from this checkout.
. "$PATH_GUARD"

usage() {
	cat <<EOF
Usage: packaging/dynamips/build.sh [options]

Options:
  --work PATH   Parent directory for a fresh private build directory
                (default: a new mktemp directory under \$TMPDIR or /tmp)
  --out PATH    Output directory for the .deb (default: ./dist)
  --jobs N      Parallel build jobs (default: nproc)
  -h, --help    Show this help

Build dependencies: cmake, make, gcc, libelf-dev, libpcap-dev.
EOF
}

need_value() {
	if [ "$#" -lt 2 ] || [ -z "$2" ]; then
		printf '%s needs a value\n' "$1" >&2
		usage >&2
		exit 2
	fi
}

while [ "$#" -gt 0 ]; do
	case "$1" in
		--work) need_value "$@"; WORK_PARENT="$2"; shift 2 ;;
		--out) need_value "$@"; OUT="$2"; shift 2 ;;
		--jobs) need_value "$@"; JOBS="$2"; shift 2 ;;
		-h|--help) usage; exit 0 ;;
		*) usage >&2; exit 2 ;;
	esac
done

# Validate every caller-controlled path before any mutation. The work path is
# a validated parent (or a fresh private child below it); output stays
# separate, never nested inside the work tree.
if [ -n "$WORK_PARENT" ]; then
	path_guard_validate_destination "--work" "$WORK_PARENT" || exit $?
fi
case "$OUT" in
	/*) ;;
	*) OUT="$PWD/$OUT" ;;
esac
path_guard_validate_destination "--out" "$OUT" || exit $?
if [ -n "$WORK_PARENT" ]; then
	path_guard_paths_disjoint "--work" "$WORK_PARENT" "--out" "$OUT" || exit $?
else
	path_guard_validate_temp_parent "TMPDIR" "$TMP_BASE" || exit $?
	if [ ! -d "$TMP_BASE" ]; then
		printf 'temporary directory not found: %s\n' "$TMP_BASE" >&2
		exit 1
	fi
fi

for tool in curl cmake make gcc dpkg-deb sha256sum; do
	if ! command -v "$tool" >/dev/null 2>&1; then
		printf 'missing build tool: %s\n' "$tool" >&2
		exit 1
	fi
done
for header in /usr/include/libelf.h /usr/include/pcap.h; do
	if [ ! -f "$header" ]; then
		printf 'missing build dependency providing %s (install libelf-dev libpcap-dev)\n' "$header" >&2
		exit 1
	fi
done

CREATED_DIRS=()
BUILD_DIR=""
cleanup() {
	local status=$? dir
	trap - EXIT INT TERM HUP
	if [ -n "${BUILD_DIR:-}" ] && [ -d "$BUILD_DIR" ] && [ ! -L "$BUILD_DIR" ]; then
		rm -rf -- "$BUILD_DIR" \
			|| printf 'warning: could not remove build directory %s\n' "$BUILD_DIR" >&2
	fi
	for dir in "${CREATED_DIRS[@]}"; do
		rmdir -- "$dir" 2>/dev/null || true
	done
	exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

if [ -n "$WORK_PARENT" ]; then
	if [ ! -e "$WORK_PARENT" ] && [ ! -L "$WORK_PARENT" ]; then
		probe="$WORK_PARENT"
		while [ ! -e "$probe" ] && [ ! -L "$probe" ]; do
			CREATED_DIRS+=("$probe")
			probe="${probe%/*}"
			[ -n "$probe" ] || probe="/"
		done
		mkdir -p -- "$WORK_PARENT"
	fi
	BUILD_DIR="$(mktemp -d "$WORK_PARENT/.teralab-dynamips-build.XXXXXX")"
else
	BUILD_DIR="$(mktemp -d "$TMP_BASE/teralab-dynamips-build.XXXXXX")"
fi

src="$BUILD_DIR/dynamips-${VERSION}"
mkdir -p "$BUILD_DIR" "$OUT"

tarball="$BUILD_DIR/dynamips-${VERSION}.tar.gz"
printf 'downloading %s\n' "$URL"
curl -fsSL -o "$tarball" "$URL"
printf '%s  %s\n' "$SHA256" "$tarball" | sha256sum -c -
tar -xzf "$tarball" -C "$BUILD_DIR"

cmake -S "$src" -B "$src/build" \
	-DCMAKE_BUILD_TYPE=Release \
	-DDYNAMIPS_CODE=stable \
	-DDYNAMIPS_ARCH=amd64 \
	-DDYNAMIPS_RENAME=stable
cmake --build "$src/build" --parallel "$JOBS"

binary="$src/build/stable/dynamips"
if [ ! -x "$binary" ]; then
	binary="$(find "$src/build" -type f -name dynamips -perm -u+x | head -n1)"
fi
if [ -z "${binary:-}" ] || [ ! -x "$binary" ]; then
	printf 'dynamips binary was not produced\n' >&2
	exit 1
fi

stage="$BUILD_DIR/stage"
mkdir -p \
	"$stage/DEBIAN" \
	"$stage/usr/bin" \
	"$stage/usr/share/doc/$PACKAGE"
install -m 0755 "$binary" "$stage/usr/bin/dynamips"
nvram_export="$(find "$src/build" -type f -name nvram_export -perm -u+x | head -n1)"
if [ -n "${nvram_export:-}" ]; then
	install -m 0755 "$nvram_export" "$stage/usr/bin/nvram_export"
fi

# GPLv2 notice and the exact source location for the corresponding source.
install -m 0644 "$ROOT/packaging/dynamips/copyright" "$stage/usr/share/doc/$PACKAGE/copyright"
install -m 0644 "$ROOT/LICENSES/GPL-2.0.txt" "$stage/usr/share/doc/$PACKAGE/GPL-2.0.txt"
printf 'source: %s\nsha256: %s\n' "$URL" "$SHA256" \
	> "$stage/usr/share/doc/$PACKAGE/SOURCE"

installed_size=$(du -sk "$stage" | awk '{print $1}')
cat > "$stage/DEBIAN/control" <<EOF
Package: $PACKAGE
Version: ${VERSION}-1
Section: net
Priority: optional
Architecture: amd64
Maintainer: TeraLab contributors <noreply@teralab.invalid>
Homepage: https://github.com/SavEvens/TeraLab
Installed-Size: $installed_size
Depends: libc6, libelf1t64, libpcap0.8t64, zlib1g
Conflicts: dynamips, unetlab-dynamips
Replaces: dynamips, unetlab-dynamips
Description: Dynamips engine for TeraLab (separate GPLv2 package)
 Dynamips is a Cisco router emulator. TeraLab runs it as a separate
 unprivileged process; this package contains only the upstream binary and
 its GPLv2 notices. Cisco IOS images are not included.
EOF

deb="$OUT/${PACKAGE}_${VERSION}-1_amd64.deb"
dpkg-deb --build --root-owner-group "$stage" "$deb" >/dev/null
printf 'built %s\n' "$deb"
printf 'verify with: dpkg-deb -c %s\n' "$deb"
