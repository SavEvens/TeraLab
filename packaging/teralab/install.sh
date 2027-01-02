#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Install TeraLab v1.7-dev on a Debian 13 host.
#
# The installer never overwrites configuration, the database, labs, or images.
# It is safe to re-run and is the supported upgrade path from v1.1.
#
# This script owns the source copy and the build steps only. Every host state
# mutation lives in apply-state.sh, which the Debian package's postinst calls
# as well, so source installs and the package cannot drift apart.
set -Eeuo pipefail

ROOT="/opt/teralab"
DATA="/var/lib/teralab"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd -P)"
SOURCE="$(cd "$SCRIPT_DIR/../.." && pwd -P)"
AGENT_BINARY=""
INSTALL_SYSTEMD=1
INSTALL_KSM=0

# Canonical path validation shared with apply-state.sh, including the Debian
# package postinst entry point. It must load before Composer, directory
# creation, rsync, ownership or mode changes.
if [ ! -f "$SCRIPT_DIR/path-guard.sh" ]; then
	printf 'missing shared path validator: %s\n' "$SCRIPT_DIR/path-guard.sh" >&2
	exit 1
fi
# shellcheck disable=SC1091 # path-guard.sh resolves next to this script.
. "$SCRIPT_DIR/path-guard.sh"

need_value() {
	if [ "$#" -lt 2 ] || [ -z "$2" ]; then
		printf '%s needs a value\n' "$1" >&2
		usage >&2
		exit 2
	fi
}

usage() {
	cat <<EOF
Usage: packaging/teralab/install.sh [options]

Options:
  --root PATH            Install root (default: $ROOT)
  --data PATH            Runtime state (default: $DATA)
  --source PATH          Source tree (default: $SOURCE)
  --agent-binary PATH    Prebuilt teralab-agent (default: build with go)
  --no-systemd           Do not install or reload the systemd unit
  --ksm                  Enable Kernel Samepage Merging for labs and containers
  -h, --help             Show this help

Dependencies: rsync, composer (when api/vendor is absent), Go (when no agent
binary is supplied), Node/npm (to build the Vue UI when ui/dist is absent).
apply-state.sh checks php >= 8.4 with sqlite3, php8.4-fpm with setfacl (the acl
package), qemu-system-x86_64 and qemu-img.
EOF
}

while [ "$#" -gt 0 ]; do
	case "$1" in
		--root) need_value "$@"; ROOT="$2"; shift 2 ;;
		--data) need_value "$@"; DATA="$2"; shift 2 ;;
		--source) need_value "$@"; SOURCE="$2"; shift 2 ;;
		--agent-binary) need_value "$@"; AGENT_BINARY="$2"; shift 2 ;;
		--no-systemd) INSTALL_SYSTEMD=0; shift ;;
		--ksm) INSTALL_KSM=1; shift ;;
		-h|--help) usage; exit 0 ;;
		*) usage >&2; exit 2 ;;
	esac
done

path_guard_validate_destination "--root" "$ROOT" || exit $?
path_guard_validate_destination "--data" "$DATA" || exit $?
path_guard_validate_source "--source" "$SOURCE" || exit $?
path_guard_paths_disjoint "--root" "$ROOT" "--data" "$DATA" || exit $?
path_guard_paths_disjoint "--root" "$ROOT" "--source" "$SOURCE" || exit $?
path_guard_paths_disjoint "--data" "$DATA" "--source" "$SOURCE" || exit $?

UI_TEMPS=()
UI_OLD_BACKUP=""
UI_OLD_DEST=""

cleanup_ui_temps() {
	local path
	if [ -n "${UI_OLD_BACKUP:-}" ] && [ -n "${UI_OLD_DEST:-}" ]; then
		if [ ! -e "$UI_OLD_DEST" ] && [ ! -L "$UI_OLD_DEST" ]; then
			mv -- "$UI_OLD_BACKUP" "$UI_OLD_DEST" 2>/dev/null || true
		else
			rm -rf -- "$UI_OLD_BACKUP" 2>/dev/null || true
		fi
	fi
	for path in "${UI_TEMPS[@]}"; do
		[ -n "$path" ] || continue
		rm -rf -- "$path" 2>/dev/null || true
	done
}
trap cleanup_ui_temps EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# ui_bundle_invalid_reason BUNDLE prints why a UI build/source bundle cannot be
# published and returns 0; it returns 1 for a valid bundle. It rejects
# symlinks/special files, a missing or empty index.html, unsafe local /ui/
# references and references whose files are missing.
ui_bundle_invalid_reason() {
	local bundle="$1" index ref line problem="" rel special q_double='"' q_single="'"
	if [ -L "$bundle" ]; then
		printf 'bundle path is a symlink'
		return 0
	fi
	if [ ! -d "$bundle" ]; then
		printf 'bundle directory is missing'
		return 0
	fi
	index="$bundle/index.html"
	if [ -L "$index" ] || [ ! -f "$index" ] || [ ! -s "$index" ]; then
		printf 'index.html is missing or empty'
		return 0
	fi
	if ! special="$(find "$bundle" ! -type f ! -type d -print -quit 2>/dev/null)"; then
		printf 'cannot inspect bundle contents'
		return 0
	fi
	if [ -n "$special" ]; then
		printf 'bundle contains a symlink or special file'
		return 0
	fi
	while IFS= read -r line; do
		ref="${line#*=}"
		ref="${ref#"$q_double"}"
		ref="${ref#"$q_single"}"
		ref="${ref%"$q_double"}"
		ref="${ref%"$q_single"}"
		case "$ref" in
			/ui/*)
				rel="${ref#/ui/}"
				rel="${rel%%[?#]*}"
				case "$rel" in
					''|/*|..|../*|*/..|*/../*)
						problem="invalid asset reference: $ref"
						break
						;;
				esac
				if [ -L "$bundle/$rel" ] || [ ! -f "$bundle/$rel" ]; then
					problem="missing referenced asset: $ref"
					break
				fi
				;;
		esac
	done < <(grep -oE "(src|href)=[\"']/ui/[^\"']*[\"']" "$index" 2>/dev/null || true)
	if [ -n "$problem" ]; then
		printf '%s' "$problem"
		return 0
	fi
	return 1
}

publish_ui_bundle() {
	local source_bundle="$1" html_dir="$ROOT/html" dest="$ROOT/html/ui"
	local stage old reason
	if [ -L "$html_dir" ]; then
		printf 'refusing symlinked UI destination directory: %s\n' "$html_dir" >&2
		return 1
	fi
	if reason="$(ui_bundle_invalid_reason "$source_bundle")"; then
		printf 'cannot publish invalid UI bundle %s: %s\n' "$source_bundle" "$reason" >&2
		return 1
	fi
	install -d -m 0755 "$html_dir"
	stage="$(mktemp -d "$html_dir/.ui-stage.XXXXXX")"
	UI_TEMPS+=("$stage")
	if ! cp -a -- "$source_bundle/." "$stage/"; then
		printf 'failed to copy UI bundle from %s\n' "$source_bundle" >&2
		return 1
	fi
	chmod 0755 "$stage"
	if reason="$(ui_bundle_invalid_reason "$stage")"; then
		printf 'cannot publish staged UI copy from %s: %s\n' "$source_bundle" "$reason" >&2
		return 1
	fi

	if [ -e "$dest" ] || [ -L "$dest" ]; then
		old="$(mktemp -d "$html_dir/.ui-old.XXXXXX")"
		rmdir -- "$old"
		mv -- "$dest" "$old"
		UI_OLD_BACKUP="$old"
		UI_OLD_DEST="$dest"
	fi
	if ! mv -- "$stage" "$dest"; then
		if [ -n "${UI_OLD_BACKUP:-}" ] && [ ! -e "$dest" ]; then
			mv -- "$UI_OLD_BACKUP" "$dest" || true
		fi
		UI_OLD_BACKUP=""
		UI_OLD_DEST=""
		printf 'failed to publish UI bundle to %s\n' "$dest" >&2
		return 1
	fi
	UI_OLD_BACKUP=""
	UI_OLD_DEST=""
	if [ -n "${old:-}" ] && [ -e "$old" ]; then
		rm -rf -- "$old"
	fi
	return 0
}

if [ "$(id -u)" -ne 0 ]; then
	printf 'run as root\n' >&2
	exit 1
fi

command -v rsync >/dev/null || { echo "rsync is required" >&2; exit 1; }
command -v setfacl >/dev/null || { echo "setfacl is required (install the acl package)" >&2; exit 1; }
# Live capture: dumpcap captures raw frames and tshark dissects for the browser
# analyzer. Install them from the distribution before running this installer;
# neither the helper nor the Wireshark GUI belongs on the server.
for capture_program in dumpcap tshark; do
	command -v "$capture_program" >/dev/null \
		|| { echo "$capture_program is required for live capture (install tshark wireshark-common)" >&2; exit 1; }
done

if [ ! -d "$SOURCE/api" ]; then
	printf 'source tree not found: %s\n' "$SOURCE" >&2
	exit 1
fi
if [ ! -f "$SOURCE/api/vendor/autoload.php" ]; then
	command -v composer >/dev/null || { echo "composer is required to install API dependencies" >&2; exit 1; }
	( cd "$SOURCE/api" && composer install --no-dev --no-interaction --prefer-dist )
fi

install -d -m 0755 "$ROOT"

# Serialize concurrent installs against the same root while rsync and the UI
# publication replace files. flock on the directory itself leaves no lock file.
if command -v flock >/dev/null 2>&1; then
	exec {INSTALL_LOCK_FD}<"$ROOT"
	flock --exclusive "$INSTALL_LOCK_FD"
elif [ -x /usr/bin/flock ]; then
	exec {INSTALL_LOCK_FD}<"$ROOT"
	/usr/bin/flock --exclusive "$INSTALL_LOCK_FD"
fi

rsync -a --delete \
	--exclude '.git' \
	--exclude 'AGENTS.md' \
	--exclude 'agent/teralab-agent' \
	--exclude 'agent/bin' \
	--exclude 'dist' \
	--exclude 'node_modules' \
	--exclude 'ui/node_modules' \
	--exclude 'ui/dist' \
	--exclude 'html/ui' \
	"$SOURCE/" "$ROOT/"

install -d -m 0755 "$ROOT/bin"

# Never reuse a destination UI build left by an older source install. Publish
# either a validated current source bundle or a fresh build, and fail clearly
# when neither is available.
rm -rf -- "$ROOT/ui/dist"
ui_candidate=""
ui_source_problem=""
if [ -e "$SOURCE/ui/dist" ] || [ -L "$SOURCE/ui/dist" ]; then
	if ! ui_source_problem="$(ui_bundle_invalid_reason "$SOURCE/ui/dist")"; then
		ui_candidate="$SOURCE/ui/dist"
	fi
fi
if [ -z "$ui_candidate" ]; then
	if [ ! -f "$ROOT/ui/package.json" ]; then
		detail="${ui_source_problem:-no UI source bundle and no ui/package.json}"
		printf 'cannot install the Vue UI: %s; provide a prebuilt ui/dist or the ui source\n' \
			"$detail" >&2
		exit 1
	fi
	if ! command -v npm >/dev/null 2>&1; then
		if [ -n "$ui_source_problem" ]; then
			printf 'cannot install the Vue UI: %s at %s and npm is not available; provide a valid prebuilt ui/dist or install Node/npm\n' \
				"$ui_source_problem" "$SOURCE/ui/dist" >&2
		else
			printf 'cannot install the Vue UI: no prebuilt %s and npm is not available; provide a prebuilt ui/dist or install Node/npm\n' \
				"$SOURCE/ui/dist" >&2
		fi
		exit 1
	fi
	if ! ( cd "$ROOT/ui" && npm ci --no-audit --no-fund && npm run build ); then
		printf 'failed to build the Vue UI in %s; provide a valid prebuilt ui/dist or fix the npm build\n' \
			"$ROOT/ui" >&2
		exit 1
	fi
	ui_candidate="$ROOT/ui/dist"
fi
if ! publish_ui_bundle "$ui_candidate"; then
	exit 1
fi
if [ -n "$AGENT_BINARY" ]; then
	install -m 0755 "$AGENT_BINARY" "$ROOT/bin/teralab-agent"
else
	command -v go >/dev/null || { echo "go is required to build teralab-agent (or use --agent-binary)" >&2; exit 1; }
	( cd "$ROOT/agent" && go build -o "$ROOT/bin/teralab-agent" ./cmd/teralab-agent )
fi

# The installed tree is product code, never build-user state. It must not be
# writable by the API identity, the engine identities or www-data: a
# privileged process (the agent) executes and loads files from here.
chown -R root:root "$ROOT"
chmod -R go-w "$ROOT"
chmod 0755 "$ROOT/bin/teralab-agent"

apply_args=(--root "$ROOT" --data "$DATA")
if [ "$INSTALL_SYSTEMD" -eq 0 ]; then
	apply_args+=(--no-systemd)
fi
if [ "$INSTALL_KSM" -eq 1 ]; then
	apply_args+=(--ksm)
fi

# The setup token is generated by apply-state.sh. Remember whether it already
# existed so the secret value is printed only on the run that creates it; a
# re-run or an upgrade points the operator at the root-owned token file instead.
SETUP_TOKEN_FILE="/etc/teralab/setup.token"
setup_token_existed=0
if [ -f "$SETUP_TOKEN_FILE" ]; then
	setup_token_existed=1
fi

"$ROOT/packaging/teralab/apply-state.sh" "${apply_args[@]}"

printf 'TeraLab installed at %s\n' "$ROOT"
printf 'Runtime data: %s\n' "$DATA"
printf 'Lab bridge firewall rule: %s\n' "$(systemctl is-active teralab-firewall.service 2>/dev/null || echo manual)"
if [ "$setup_token_existed" -eq 0 ] && [ -f "$SETUP_TOKEN_FILE" ]; then
	printf '\nTeraLab first-run setup token (shown once): %s\n' "$(cat -- "$SETUP_TOKEN_FILE")"
	printf 'The token is also stored at %s (0640 root:teralab); it is not printed again.\n' "$SETUP_TOKEN_FILE"
else
	printf 'TeraLab setup token: %s (already present; not printed again)\n' "$SETUP_TOKEN_FILE"
fi
printf 'First-run setup: open /ui/ or POST /api/v2/setup (only while no administrator exists).\n'
printf 'Send the token in the request header: X-TeraLab-Setup-Token: <token>\n'
printf 'Next: complete first-run setup (one time), then log in.\n'
