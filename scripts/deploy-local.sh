#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Local deploy helper for the TeraLab host.
#
# Invocation (the developer's normal root access; nothing is installed):
#   sudo scripts/deploy-local.sh
#
# The stamp and evidence live in the work directory, not in /var/lib/teralab:
#   <evidence-dir>/live-deploy.json        current deploy stamp
#   <evidence-dir>/deploy-<commit>.json    per-commit copy
# The default evidence directory is /home/savanna/teralab-work/live-validation.
# It is user-owned and self-attested: verify proves that a deploy and a live
# suite were recorded for a commit, not that they cannot be forged. The merge
# gate is a process gate for the local developer, not a security boundary.
#
# The helper refuses to run with a dirty tracked tree, untracked build-relevant
# files, a commit that is not the expected candidate, a symlinked or unwritable
# evidence directory, a symlinked stamp, active lab engines or TeraLab
# containers, or insufficient backup space. It builds as the source owner,
# stops the services, backs up configuration and runtime data plus the
# installed code tree, reinstalls the freshly built package with
# --force-confold, runs the post-install checks (including
# scripts/check-install-perms.sh as root), and only then atomically writes the
# pass stamp.
#
# Path and commit overrides are test-only: a real root run refuses them. A
# rollback needs an archive argument, so it is a direct root invocation rather
# than a fixed no-argument command.
#
# It never restores a database automatically and never writes history. A failed
# deploy prints the exact code-rollback command; `--rollback <code-backup>`
# restores only /opt/teralab.
# This file is sourceable: strict mode, the umask, and the toolchain PATH
# are enabled by main() below so the test suite can source the pure
# functions without changing the caller's shell options.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
EVIDENCE_PY="$SCRIPT_DIR/lib/live_evidence.py"
EVIDENCE_PY_TRUSTED=0
EVIDENCE_PY_SNAPSHOT=""
EVIDENCE_PY_SHA256=""
HELPER_TMP=""
ROLLBACK_STAGE_DIR=""
ROLLBACK_PREV_DIR=""

DEFAULT_SOURCE="/home/savanna/teralab"
DEFAULT_ROOT="/opt/teralab"
DEFAULT_DATA="/var/lib/teralab"
DEFAULT_BACKUP_DIR="/var/backups"
DEFAULT_EVIDENCE_DIR="/home/savanna/teralab-work/live-validation"

SOURCE="$DEFAULT_SOURCE"
ROOT="$DEFAULT_ROOT"
DATA="$DEFAULT_DATA"
STAMP=""
BACKUP_DIR="$DEFAULT_BACKUP_DIR"
EVIDENCE_DIR="$DEFAULT_EVIDENCE_DIR"
EXPECTED_COMMIT=""
DRY_RUN=0
SKIP_TESTS=0
ROLLBACK=""
OVERRIDES=()
LIVE_URL="${TERALAB_LIVE_URL:-http://127.0.0.1}"
SERVICES=(teralab-agent apache2 php8.4-fpm)
ETC_DIR="/etc/teralab"

# Test-only command overrides, honoured only when TERALAB_TEST_MODE=1.
# Production defaults are the unchanged real commands. The host-touching
# guards still run in test mode; only the executable, the fake /proc root,
# and (in the Python module) the clock change.
if [ "${TERALAB_TEST_MODE:-0}" = "1" ]; then
	ETC_DIR="${TERALAB_ETC:-/etc/teralab}"
	PROC_ROOT="${TERALAB_PROC_ROOT:-/proc}"
	SYSTEMCTL="${TERALAB_SYSTEMCTL:-systemctl}"
	DOCKER="${TERALAB_DOCKER:-docker}"
	CURL="${TERALAB_CURL:-curl}"
	DF="${TERALAB_DF:-df}"
	DU="${TERALAB_DU:-du}"
	RUNUSER="${TERALAB_RUNUSER:-runuser}"
	APT_GET="${TERALAB_APT_GET:-apt-get}"
	DPKG_QUERY="${TERALAB_DPKG:-dpkg-query}"
	DPKG_DEB="${TERALAB_DPKG_DEB:-dpkg-deb}"
	TAR="${TERALAB_TAR:-tar}"
	GETENT="${TERALAB_GETENT:-getent}"
else
	ETC_DIR="/etc/teralab"
	PROC_ROOT="/proc"
	SYSTEMCTL="systemctl"
	DOCKER="docker"
	CURL="curl"
	DF="df"
	DU="du"
	RUNUSER="runuser"
	APT_GET=apt-get
	DPKG_QUERY=dpkg-query
	DPKG_DEB=dpkg-deb
	TAR="tar"
	GETENT="getent"
fi

FAIL_STAGE="startup"
SERVICES_STOPPED=0
DEPLOY_TMP=""
cleanup() {
	if [ -n "$DEPLOY_TMP" ]; then
		rm -rf -- "$DEPLOY_TMP"
	fi
	if [ -n "$HELPER_TMP" ]; then
		rm -rf -- "$HELPER_TMP"
	fi
	if [ -n "$ROLLBACK_STAGE_DIR" ]; then
		rm -rf -- "$ROLLBACK_STAGE_DIR"
	fi
}
CODE_TAR=""
DATA_TAR=""
ARTIFACT=""
ARTIFACT_SHA=""
COMMIT="unknown"
BRANCH="unknown"
VERSION="unknown"
SOURCE_OWNER="unknown"

usage() {
	cat <<EOF
Usage: scripts/deploy-local.sh [options]
       scripts/deploy-local.sh --rollback <code-backup>

Build, back up, install, and verify TeraLab on the local host.

Options:
  --dry-run                 Run the preflight only; no build, backup, or install.
                            Path/commit overrides are accepted only here.
  --source PATH             Source checkout        (default: $DEFAULT_SOURCE)
  --root PATH               Installed tree         (default: $DEFAULT_ROOT)
  --data PATH               Runtime state          (default: $DEFAULT_DATA)
  --stamp PATH              Deploy stamp (default: <evidence-dir>/live-deploy.json)
  --backup-dir PATH         Backup directory       (default: $DEFAULT_BACKUP_DIR)
  --evidence-dir PATH       Evidence/stamp directory (default: $DEFAULT_EVIDENCE_DIR)
  --expected-commit COMMIT  Require this HEAD      (default: current HEAD)
  --skip-tests              Skip scripts/test-all.sh (records tests.skipped)
  --rollback FILE           Restore /opt/teralab from a -code.tgz backup and
                            restart the services. The database is never touched.
                            Requires root, the default paths, and a regular
                            root-owned archive under /var/backups.
  -h, --help                Show this help

A real run uses fixed paths only and refuses every path and commit override;
they exist for --dry-run tests. --dry-run and --help do not require root. Build
and tests run as the owner of the source checkout so the tree stays owned and
the Go/Node toolchains under that home resolve. The stamp and evidence are
written to the work directory and are self-attested.
EOF
}

log() {
	printf 'deploy-local: %s\n' "$*"
}

now_ms() {
	if [ -n "${EPOCHREALTIME:-}" ]; then
		local value="${EPOCHREALTIME/,/.}"
		printf '%d\n' "$(( ${value%.*} * 1000 + 10#${value#*.} / 1000 ))"
	else
		printf '%s000\n' "$(date +%s)"
	fi
}

format_elapsed() {
	local elapsed_ms="${1:-0}"
	if [ "$elapsed_ms" -lt 0 ] 2>/dev/null; then
		elapsed_ms=0
	fi
	printf '%d.%03ds' "$((elapsed_ms / 1000))" "$((elapsed_ms % 1000))"
}

need_value() {
	if [ "$#" -lt 2 ] || [ -z "$2" ]; then
		printf 'deploy-local: %s requires a value\n\n' "$1" >&2
		usage >&2
		exit 2
	fi
}

# A test-mode real run may relocate every host-mutating path so the deploy
# lifecycle can be exercised with shims. It may never target the production
# tree. A production run (TERALAB_TEST_MODE unset) keeps the original,
# stricter refusal.
test_mode_relocated() {
	[ "${TERALAB_TEST_MODE:-0}" = "1" ] || return 1
	[ "$(realpath -m -- "$ROOT")" != "$DEFAULT_ROOT" ] || return 1
	[ "$(realpath -m -- "$DATA")" != "$DEFAULT_DATA" ] || return 1
	[ "$(realpath -m -- "$BACKUP_DIR")" != "$DEFAULT_BACKUP_DIR" ] || return 1
	[ "$(realpath -m -- "$EVIDENCE_DIR")" != "$DEFAULT_EVIDENCE_DIR" ] || return 1
	return 0
}

absolute_path() {
	case "$1" in
		/*) ;;
		*) printf 'deploy-local: %s must be an absolute path: %s\n' "$2" "$1" >&2; exit 2 ;;
	esac
}

parse_args() {
while [ "$#" -gt 0 ]; do
	case "$1" in
		--dry-run)
			DRY_RUN=1
			shift
			;;
		--source)
			need_value "$@"
			SOURCE="$2"
			OVERRIDES+=("--source")
			shift 2
			;;
		--root)
			need_value "$@"
			ROOT="$2"
			OVERRIDES+=("--root")
			shift 2
			;;
		--data)
			need_value "$@"
			DATA="$2"
			OVERRIDES+=("--data")
			shift 2
			;;
		--stamp)
			need_value "$@"
			STAMP="$2"
			OVERRIDES+=("--stamp")
			shift 2
			;;
		--backup-dir)
			need_value "$@"
			BACKUP_DIR="$2"
			OVERRIDES+=("--backup-dir")
			shift 2
			;;
		--evidence-dir)
			need_value "$@"
			EVIDENCE_DIR="$2"
			OVERRIDES+=("--evidence-dir")
			shift 2
			;;
		--expected-commit)
			need_value "$@"
			EXPECTED_COMMIT="$2"
			OVERRIDES+=("--expected-commit")
			shift 2
			;;
		--skip-tests)
			SKIP_TESTS=1
			shift
			;;
		--rollback)
			need_value "$@"
			ROLLBACK="$2"
			shift 2
			;;
		-h|--help)
			usage
			exit 0
			;;
		*)
			printf 'deploy-local: unknown option: %s\n\n' "$1" >&2
			usage >&2
			exit 2
			;;
	esac
done
}

# ---------------------------------------------------------------------------
# Option validation
# ---------------------------------------------------------------------------
validate_options() {
if [ -n "$ROLLBACK" ] && [ "$DRY_RUN" -eq 1 ]; then
	printf 'deploy-local: --rollback cannot be combined with --dry-run\n' >&2
	exit 2
fi

EUID_NOW="$(id -u)"

if [ "$EUID_NOW" -eq 0 ] && [ "$DRY_RUN" -ne 1 ] && [ "${#OVERRIDES[@]}" -gt 0 ]; then
	if ! test_mode_relocated; then
		if [ -n "$ROLLBACK" ]; then
			printf 'deploy-local: rollback accepts only the default paths and no overrides; refused: %s\n' "${OVERRIDES[*]}" >&2
		else
			printf 'deploy-local: a real run uses fixed paths only; refused override(s): %s\n' "${OVERRIDES[*]}" >&2
			printf 'deploy-local: path and commit overrides are for --dry-run tests only\n' >&2
		fi
		exit 2
	fi
fi

# Test mode must also refuse a real run that keeps a production path.
if [ "$EUID_NOW" -eq 0 ] && [ "$DRY_RUN" -ne 1 ] && [ "${TERALAB_TEST_MODE:-0}" = "1" ]; then
	if ! test_mode_relocated; then
		printf 'deploy-local: TERALAB_TEST_MODE never deploys to the production paths; use --dry-run or relocate --root/--data/--backup-dir/--evidence-dir\n' >&2
		exit 2
	fi
fi

LIVE_URL="${LIVE_URL%/}"

absolute_path "$SOURCE" "--source"
absolute_path "$ROOT" "--root"
absolute_path "$DATA" "--data"
absolute_path "$BACKUP_DIR" "--backup-dir"
absolute_path "$EVIDENCE_DIR" "--evidence-dir"
if [ -n "$STAMP" ]; then
	absolute_path "$STAMP" "--stamp"
fi

# Refuse symlinked inputs before realpath resolves them away.
if [ -L "$EVIDENCE_DIR" ]; then
	printf 'deploy-local: --evidence-dir must not be a symlink: %s\n' "$EVIDENCE_DIR" >&2
	exit 2
fi
if [ -L "$STAMP" ] || { [ -e "$STAMP" ] && [ ! -f "$STAMP" ]; }; then
	printf 'deploy-local: --stamp must be a regular file and not a symlink: %s\n' "$STAMP" >&2
	exit 2
fi
if [ -n "$STAMP" ] && [ -L "$(dirname "$STAMP")" ]; then
	printf 'deploy-local: --stamp directory must not be a symlink: %s\n' "$STAMP" >&2
	exit 2
fi

SOURCE="$(realpath -m -- "$SOURCE")"
ROOT="$(realpath -m -- "$ROOT")"
DATA="$(realpath -m -- "$DATA")"
BACKUP_DIR="$(realpath -m -- "$BACKUP_DIR")"
EVIDENCE_DIR="$(realpath -m -- "$EVIDENCE_DIR")"

if [ -z "$STAMP" ]; then
	STAMP="$EVIDENCE_DIR/live-deploy.json"
fi
STAMP="$(realpath -m -- "$STAMP")"

case "$ROOT" in
	/|/usr|/usr/|/etc|/etc/|/var|/var/|/home|/home/|/opt|/opt/)
		printf 'deploy-local: refusing dangerous --root path: %s\n' "$ROOT" >&2
		exit 2
		;;
esac
case "$DATA" in
	"$ROOT"|"$ROOT"/*)
		printf 'deploy-local: --data must not be under --root\n' >&2
		exit 2
		;;
esac
case "$EVIDENCE_DIR" in
	"$ROOT"|"$ROOT"/*|"$SOURCE"|"$SOURCE"/*)
		printf 'deploy-local: --evidence-dir must be outside the source and install trees\n' >&2
		exit 2
		;;
esac
case "$STAMP" in
	"$ROOT"|"$ROOT"/*)
		printf 'deploy-local: --stamp must not be under --root\n' >&2
		exit 2
		;;
esac
case "$BACKUP_DIR" in
	/|"$SOURCE"|"$SOURCE"/*|"$ROOT"|"$ROOT"/*)
		printf 'deploy-local: refusing --backup-dir: %s\n' "$BACKUP_DIR" >&2
		exit 2
		;;
esac
case "$LIVE_URL" in
	http://*|https://*) ;;
	*) printf 'deploy-local: TERALAB_LIVE_URL must start with http(s)://\n' >&2; exit 2 ;;
esac

if [ -n "$EXPECTED_COMMIT" ]; then
	case "$EXPECTED_COMMIT" in
		*[!0-9a-f]*) printf 'deploy-local: invalid --expected-commit: %s\n' "$EXPECTED_COMMIT" >&2; exit 2 ;;
	esac
	[ "${#EXPECTED_COMMIT}" -eq 40 ] \
		|| { printf 'deploy-local: --expected-commit must be 40 hex characters\n' >&2; exit 2; }
fi

}

# ---------------------------------------------------------------------------
# Rollback
# ---------------------------------------------------------------------------
rollback_validate_archive_links() {
	local archive="$1" root="$2" root_rel="$3"
	if ! command -v python3 >/dev/null 2>&1; then
		printf 'deploy-local: python3 is required to validate a rollback archive\n' >&2
		return 1
	fi
	python3 - "$archive" "$root" "$root_rel" <<'PY'
import posixpath
import sys
import tarfile

archive, root, root_rel = sys.argv[1:4]
root = root.rstrip("/")
root_rel = root_rel.strip("/")
if not root_rel:
    raise SystemExit("deploy-local: invalid rollback root")
try:
    with tarfile.open(archive, "r:*") as tar:
        members = tar.getmembers()
except (OSError, tarfile.TarError) as exc:
    print(f"deploy-local: cannot inspect rollback archive: {exc}", file=sys.stderr)
    raise SystemExit(1)
if not members:
    print("deploy-local: rollback archive is empty", file=sys.stderr)
    raise SystemExit(1)


def normalize(name):
    if name.startswith("/"):
        raise SystemExit(f"deploy-local: refusing absolute rollback entry: {name}")
    parts = []
    for part in name.split("/"):
        if part in ("", "."):
            continue
        if part == "..":
            raise SystemExit(f"deploy-local: refusing rollback entry with ..: {name}")
        parts.append(part)
    if not parts:
        raise SystemExit(f"deploy-local: refusing empty rollback entry: {name!r}")
    return "/".join(parts)


def inside(path):
    return path == root_rel or path.startswith(root_rel + "/")


for member in members:
    name = normalize(member.name)
    if not inside(name):
        raise SystemExit(f"deploy-local: refusing rollback entry outside {root}: {name}")
    if not (member.isdir() or member.isreg() or member.issym() or member.islnk()):
        raise SystemExit(f"deploy-local: refusing unsupported rollback entry type: {name}")
    if member.issym():
        target = member.linkname
        if target.startswith("/"):
            if not (target == root or target.startswith(root + "/")):
                raise SystemExit(
                    f"deploy-local: refusing rollback symlink outside {root}: {name} -> {target}"
                )
        else:
            resolved = posixpath.normpath(
                posixpath.join(posixpath.dirname(name), target)
            )
            if not inside(resolved):
                raise SystemExit(
                    f"deploy-local: refusing rollback symlink outside {root}: {name} -> {target}"
                )
    elif member.islnk():
        target = normalize(member.linkname)
        if not inside(target):
            raise SystemExit(
                f"deploy-local: refusing rollback hard link outside {root}: {name} -> {member.linkname}"
            )
PY
}

rollback_check_staged_tree() {
	local staged_root="$1" link target rel_link resolved
	if [ ! -d "$staged_root" ] || [ -L "$staged_root" ]; then
		printf 'deploy-local: rollback archive does not contain the expected tree: %s\n' "$ROOT" >&2
		return 1
	fi
	if [ -z "$(find "$staged_root" -mindepth 1 -print -quit 2>/dev/null)" ]; then
		printf 'deploy-local: rollback archive tree is empty: %s\n' "$ROOT" >&2
		return 1
	fi
	while IFS= read -r -d '' link; do
		target="$(readlink -- "$link")" || return 1
		rel_link="${link#"$staged_root"/}"
		if [[ "$target" == /* ]]; then
			case "$target" in
				"$ROOT"|"$ROOT"/*) ;;
				*)
					printf 'deploy-local: refusing rollback symlink outside %s: %s -> %s\n' \
						"$ROOT" "$rel_link" "$target" >&2
					return 1
					;;
			esac
		else
			resolved="$(realpath -m -- "$ROOT/$(dirname -- "$rel_link")/$target" 2>/dev/null)" \
				|| { printf 'deploy-local: cannot resolve rollback symlink: %s\n' "$rel_link" >&2; return 1; }
			case "$resolved" in
				"$ROOT"|"$ROOT"/*) ;;
				*)
					printf 'deploy-local: refusing rollback symlink outside %s: %s -> %s\n' \
						"$ROOT" "$rel_link" "$target" >&2
					return 1
					;;
			esac
		fi
	done < <(find "$staged_root" -type l -print0 2>/dev/null)
	return 0
}

rollback_services() {
	"$SYSTEMCTL" start php8.4-fpm || return 1
	"$SYSTEMCTL" start apache2 || return 1
	"$SYSTEMCTL" restart teralab-agent || return 1
	return 0
}

rollback_health() {
	local version_file="$ROOT/TERALAB_VERSION" rollback_version=""
	post_services || return 1
	if [ -f "$version_file" ] && [ ! -L "$version_file" ] && [ -r "$version_file" ]; then
		rollback_version="$(tr -d '[:space:]' <"$version_file" 2>/dev/null || true)"
		if [ -n "$rollback_version" ]; then
			VERSION="$rollback_version"
			post_health || return 1
		fi
	fi
	return 0
}

do_rollback() {
if [ -n "$ROLLBACK" ]; then
	local rollback_real rollback_mode root_rel entries entry
	local root_parent stage staged_root prev old_tree failed_parent link
	if [ "$(id -u)" -ne 0 ]; then
		printf 'deploy-local: rollback requires root\n' >&2
		exit 1
	fi
	[ "$ROOT" = "$DEFAULT_ROOT" ] \
		|| { printf 'deploy-local: rollback requires the default --root\n' >&2; exit 1; }
	[ "$BACKUP_DIR" = "$DEFAULT_BACKUP_DIR" ] \
		|| { printf 'deploy-local: rollback requires the default --backup-dir\n' >&2; exit 1; }
	[ ! -L "$ROLLBACK" ] \
		|| { printf 'deploy-local: rollback archive must not be a symlink: %s\n' "$ROLLBACK" >&2; exit 1; }
	if [ ! -f "$ROLLBACK" ] || [ ! -r "$ROLLBACK" ]; then
		printf 'deploy-local: rollback archive is not a readable regular file: %s\n' "$ROLLBACK" >&2
		exit 1
	fi
	rollback_real="$(realpath -m -- "$ROLLBACK")"
	case "$rollback_real" in
		"$DEFAULT_BACKUP_DIR"/*) ;;
		*) printf 'deploy-local: rollback archive must be under %s: %s\n' "$DEFAULT_BACKUP_DIR" "$rollback_real" >&2; exit 1 ;;
	esac
	[ "$(stat -c %u -- "$rollback_real")" = 0 ] \
		|| { printf 'deploy-local: rollback archive must be owned by root\n' >&2; exit 1; }
	rollback_mode="$(stat -c %a -- "$rollback_real")"
	if (( 8#$rollback_mode & 0022 )); then
		printf 'deploy-local: rollback archive must not be group or world writable\n' >&2
		exit 1
	fi
	ROLLBACK="$rollback_real"
	root_rel="${ROOT#/}"
	entries="$("$TAR" -tzf "$ROLLBACK")" \
		|| { printf 'deploy-local: rollback archive is not a valid tarball: %s\n' "$ROLLBACK" >&2; exit 1; }
	[ -n "$entries" ] || { printf 'deploy-local: rollback archive is empty\n' >&2; exit 1; }
	while IFS= read -r entry; do
		entry="${entry#./}"
		case "$entry" in
			"$root_rel"|"$root_rel"/*) ;;
			*) printf 'deploy-local: refusing rollback entry outside %s: %s\n' "$ROOT" "$entry" >&2; exit 1 ;;
		esac
		case "/$entry/" in
			*/../*) printf 'deploy-local: refusing rollback entry with ..: %s\n' "$entry" >&2; exit 1 ;;
		esac
	done <<<"$entries"
	rollback_validate_archive_links "$ROLLBACK" "$ROOT" "$root_rel" \
		|| { printf 'deploy-local: rollback archive failed validation: %s\n' "$ROLLBACK" >&2; exit 1; }
	if [ ! -d "$ROOT" ] || [ -L "$ROOT" ]; then
		printf 'deploy-local: installed tree is missing or a symlink: %s\n' "$ROOT" >&2
		exit 1
	fi
	root_parent="$(dirname -- "$ROOT")"
	if [ ! -d "$root_parent" ] || [ ! -w "$root_parent" ]; then
		printf 'deploy-local: rollback staging parent is not a writable directory: %s\n' "$root_parent" >&2
		exit 1
	fi
	ROLLBACK_STAGE_DIR="$(mktemp -d "$root_parent/.teralab-rollback.XXXXXX")" \
		|| { printf 'deploy-local: cannot create a rollback staging directory\n' >&2; exit 1; }
	stage="$ROLLBACK_STAGE_DIR"
	chmod 0700 "$stage" \
		|| { rm -rf -- "$stage"; ROLLBACK_STAGE_DIR=""; printf 'deploy-local: cannot protect the rollback staging directory\n' >&2; exit 1; }
	printf 'deploy-local: restoring %s from %s\n' "$ROOT" "$ROLLBACK"
	if ! "$TAR" -xzf "$ROLLBACK" -C "$stage"; then
		rm -rf -- "$stage"
		ROLLBACK_STAGE_DIR=""
		printf 'deploy-local: cannot extract the rollback archive into the staging tree\n' >&2
		exit 1
	fi
	staged_root="$stage/$root_rel"
	if ! rollback_check_staged_tree "$staged_root"; then
		rm -rf -- "$stage"
		ROLLBACK_STAGE_DIR=""
		exit 1
	fi
	ROLLBACK_PREV_DIR="$(mktemp -d "$root_parent/.teralab-rollback-old.XXXXXX")" \
		|| { rm -rf -- "$stage"; ROLLBACK_STAGE_DIR=""; printf 'deploy-local: cannot create a rollback recovery directory\n' >&2; exit 1; }
	prev="$ROLLBACK_PREV_DIR"
	chmod 0700 "$prev" \
		|| { rm -rf -- "$stage" "$prev"; ROLLBACK_STAGE_DIR=""; ROLLBACK_PREV_DIR=""; printf 'deploy-local: cannot protect the rollback recovery directory\n' >&2; exit 1; }
	old_tree="$prev/tree"
	if ! mv -- "$ROOT" "$old_tree"; then
		rm -rf -- "$stage" "$prev"
		ROLLBACK_STAGE_DIR=""
		ROLLBACK_PREV_DIR=""
		printf 'deploy-local: rollback swap failed; the installed tree was not replaced\n' >&2
		exit 1
	fi
	if ! mv -- "$staged_root" "$ROOT"; then
		if ! mv -- "$old_tree" "$ROOT"; then
			printf 'deploy-local: rollback swap failed and the previous tree could not be restored: %s\n' "$old_tree" >&2
			exit 1
		fi
		rm -rf -- "$stage" "$prev"
		ROLLBACK_STAGE_DIR=""
		ROLLBACK_PREV_DIR=""
		printf 'deploy-local: rollback swap failed; the installed tree was not replaced\n' >&2
		exit 1
	fi
	rm -rf -- "$stage"
	ROLLBACK_STAGE_DIR=""
	if ! rollback_services || ! rollback_health; then
		failed_parent="$(mktemp -d "$root_parent/.teralab-rollback-failed.XXXXXX" 2>/dev/null || true)"
		if [ -n "$failed_parent" ] && chmod 0700 "$failed_parent" 2>/dev/null &&
			mv -- "$ROOT" "$failed_parent/tree" 2>/dev/null &&
			mv -- "$old_tree" "$ROOT" 2>/dev/null; then
			rm -rf -- "$failed_parent" "$prev"
			ROLLBACK_PREV_DIR=""
			rollback_services >/dev/null 2>&1 || true
			printf 'deploy-local: rollback health check failed; restored the previous code tree\n' >&2
		else
			printf 'deploy-local: rollback health check failed; previous tree retained at %s\n' "$old_tree" >&2
		fi
		exit 1
	fi
	rm -rf -- "$prev"
	ROLLBACK_PREV_DIR=""
	printf 'deploy-local: rollback complete; the database and labs were not touched\n'
	exit 0
fi
}

# A failed real deploy must never leave an earlier pass stamp behind: the
# stamp is what `live-check --verify` trusts, so remove it and this commit's
# mirror before recording the failure.
remove_pass_stamp() {
	local mirror
	if [ -n "$STAMP" ] && { [ -e "$STAMP" ] || [ -L "$STAMP" ]; }; then
		rm -f -- "$STAMP" \
			|| printf 'deploy-local: could not remove the pass stamp: %s\n' "$STAMP" >&2
	fi
	if [ -n "$COMMIT" ] && [ "$COMMIT" != "unknown" ]; then
		case "$COMMIT" in
			*[!0-9a-f]*) ;;
			*)
				mirror="$EVIDENCE_DIR/deploy-$COMMIT.json"
				if [ -e "$mirror" ] || [ -L "$mirror" ]; then
					rm -f -- "$mirror" \
						|| printf 'deploy-local: could not remove the evidence mirror: %s\n' "$mirror" >&2
				fi
				;;
		esac
	fi
}

# A sourced test run can reach die() before it relocates the evidence
# directory. Test mode must never write a failure record or remove the live
# pass stamp in the production evidence directory.
test_mode_may_write_evidence() {
	if [ "${TERALAB_TEST_MODE:-0}" = "1" ] && [ "$EVIDENCE_DIR" = "$DEFAULT_EVIDENCE_DIR" ]; then
		return 1
	fi
	return 0
}

record_failure() {
	local message="$1"
	set +e
	trap - ERR INT TERM
	printf 'deploy-local: FAILED during %s: %s\n' "$FAIL_STAGE" "$message" >&2
	if [ "$SERVICES_STOPPED" -eq 1 ]; then
		printf 'deploy-local: restarting services after the failed install\n' >&2
		"$SYSTEMCTL" start php8.4-fpm 2>/dev/null
		"$SYSTEMCTL" start apache2 2>/dev/null
		"$SYSTEMCTL" restart teralab-agent 2>/dev/null
	fi
	if [ "$DRY_RUN" -ne 1 ] && test_mode_may_write_evidence; then
		remove_pass_stamp
	fi
	if ! test_mode_may_write_evidence; then
		printf 'deploy-local: test mode: no failure record outside a relocated evidence directory\n' >&2
	fi
	if [ "$DRY_RUN" -ne 1 ] && test_mode_may_write_evidence; then
		if [ "$EVIDENCE_PY_TRUSTED" -ne 1 ] || [ -z "$EVIDENCE_PY_SNAPSHOT" ] ||
			[ ! -f "$EVIDENCE_PY_SNAPSHOT" ] || [ ! -r "$EVIDENCE_PY_SNAPSHOT" ]; then
			printf 'deploy-local: untrusted evidence helper; no failure record was written\n' >&2
		elif [ "$EVIDENCE_DIR" != "/" ] && command -v python3 >/dev/null 2>&1; then
			FAILED_JSON="$EVIDENCE_DIR/deploy-$COMMIT-failed.json"
			FAILED_ROLLBACK=""
			if [ -n "$CODE_TAR" ]; then
				FAILED_ROLLBACK="sudo $SOURCE/scripts/deploy-local.sh --rollback $CODE_TAR"
			fi
			FAILURE_UID="$(id -u)"
			FAILURE_GID="$(id -g)"
			if [ "$SOURCE_OWNER" != "unknown" ]; then
				FAILURE_UID="$(id -u "$SOURCE_OWNER" 2>/dev/null || printf '%s' "$FAILURE_UID")"
				FAILURE_GID="$(id -g "$SOURCE_OWNER" 2>/dev/null || printf '%s' "$FAILURE_GID")"
			fi
			python3 "$EVIDENCE_PY_SNAPSHOT" write-failure \
				--path="$FAILED_JSON" \
				--stage="$FAIL_STAGE" \
				--error="$message" \
				--commit="$COMMIT" \
				--backup="$DATA_TAR" \
				--code-backup="$CODE_TAR" \
				--rollback="$FAILED_ROLLBACK" \
				--owner-uid="$FAILURE_UID" \
				--owner-gid="$FAILURE_GID" 2>/dev/null
			if [ -f "$FAILED_JSON" ]; then
				printf 'deploy-local: failure record: %s\n' "$FAILED_JSON" >&2
			fi
		fi
	fi
	if [ -n "$CODE_TAR" ]; then
		printf 'deploy-local: roll back the code with:\n  sudo %s/scripts/deploy-local.sh --rollback %s\n' \
			"$SOURCE" "$CODE_TAR" >&2
	fi
	printf 'deploy-local: the database and labs were not restored\n' >&2
}

die() {
	printf 'deploy-local: %s\n' "$*" >&2
	record_failure "$*"
	exit 1
}

# Test mode relocates the paths so the lifecycle can be exercised without
# touching a real install. It must not run the real mutating commands: a
# non-dry-run under TERALAB_TEST_MODE=1 has to override every command that
# could change the host, or it is refused before any service is stopped.
check_test_mode_commands() {
	if [ "${TERALAB_TEST_MODE:-0}" != "1" ] || [ "$DRY_RUN" -eq 1 ]; then
		return 0
	fi
	local pair var rest cmd default
	for pair in \
		"TERALAB_APT_GET:$APT_GET:apt-get" \
		"TERALAB_DPKG:$DPKG_QUERY:dpkg-query" \
		"TERALAB_SYSTEMCTL:$SYSTEMCTL:systemctl" \
		"TERALAB_TAR:$TAR:tar" \
		"TERALAB_RUNUSER:$RUNUSER:runuser"; do
		var="${pair%%:*}"
		rest="${pair#*:}"
		cmd="${rest%%:*}"
		default="${rest##*:}"
		if [ "$cmd" = "$default" ]; then
			die "TERALAB_TEST_MODE=1 refuses the real $default; set $var to a shim or use --dry-run"
		fi
	done
	return 0
}

# SIGINT/SIGTERM run the same failure cleanup as a normal error: restart the
# services if they were stopped, keep no pass stamp, write the failure record
# and print the rollback command, then exit 128+signal.
interrupted() {
	local sig="$1" code="$2"
	trap - INT TERM ERR
	record_failure "interrupted by SIG$sig"
	exit "$code"
}

safe_git() {
	git -c "safe.directory=$SOURCE" -C "$SOURCE" "$@"
}

# Explicitly generated or local build artifacts that cannot add packaged code
# on their own. packaging/teralab/build-deb.sh stages only git-tracked inputs,
# so these ignored paths (dependency vendors, caches, UI/dev build outputs and
# agent binaries) never enter the package; the payload filters also exclude
# api dev caches and api/var.
build_artifact_allowed() {
	case "$1" in
		node_modules/*|*/node_modules/*) return 0 ;;
		dist/*|*/dist/*) return 0 ;;
		agent/teralab-agent|agent/bin/*|agent/.gocache/*|agent/coverage.out) return 0 ;;
		api/vendor/*|api/.phpstan-cache/*|api/.phpunit.cache/*|api/var/*) return 0 ;;
		*) return 1 ;;
	esac
}

check_untracked_build_files() {
	local path listing offending=()
	local -a build_inputs=(
		packaging api ui agent html docs helper
		LICENSES NOTICE LICENSE PROVENANCE.md
	)
	listing="$(safe_git ls-files --others --exclude-standard -- "${build_inputs[@]}")" \
		|| die "cannot inspect untracked build-relevant files"
	while IFS= read -r path; do
		[ -n "$path" ] || continue
		build_artifact_allowed "$path" || offending+=("$path")
	done <<<"$listing"
	listing="$(safe_git ls-files --others --ignored --exclude-standard -- "${build_inputs[@]}")" \
		|| die "cannot inspect ignored build-relevant files"
	while IFS= read -r path; do
		[ -n "$path" ] || continue
		build_artifact_allowed "$path" || offending+=("$path")
	done <<<"$listing"
	if [ "${#offending[@]}" -gt 0 ]; then
		for path in "${offending[@]}"; do
			printf '  %s\n' "$path" >&2
		done
		die "untracked build-relevant files under packaging/, api/, ui/, agent/, html/, docs/, or helper/; commit or remove them before deploying"
	fi
}

sha256_of() {
	sha256sum -- "$1" | awk '{print $1}'
}

# shellcheck disable=SC2016 # $1/$@ are positional parameters of the inner bash, not this script.
run_as_owner() {
	"$RUNUSER" -u "$SOURCE_OWNER" -- \
		env HOME="$SOURCE_HOME" USER="$SOURCE_OWNER" LOGNAME="$SOURCE_OWNER" \
		PATH="$OWNER_PATH" TMPDIR="${TMPDIR:-/tmp}" \
		bash -c 'umask 022; cd "$1" || exit 1; shift; exec "$@"' bash "$SOURCE" "$@"
}

check_dir_writable() {
	local dir="$1" label="$2"
	local probe="$dir"
	while [ ! -e "$probe" ]; do
		local parent
		parent="$(dirname "$probe")"
		[ "$parent" != "$probe" ] || break
		probe="$parent"
	done
	if [ ! -d "$probe" ] || [ ! -w "$probe" ]; then
		if [ "$DRY_RUN" -eq 1 ] && [ "$(id -u)" -ne 0 ]; then
			local probe_uid
			probe_uid="$(stat -c %u -- "$probe" 2>/dev/null || printf '0')"
			if [ "$probe_uid" != "$(id -u)" ]; then
				log "note: $label needs root to write ($probe); the real run verifies it"
				return 0
			fi
		fi
		die "$label is not writable: $dir"
	fi
}

scan_lab_engines() {
	[ -d "$DATA" ] || return 0
	local data_real proc comm cwd hits=""
	data_real="$(realpath -m -- "$DATA")"
	for proc in "$PROC_ROOT"/[0-9]*; do
		[ -r "$proc/comm" ] || continue
		comm="$(cat "$proc/comm" 2>/dev/null)" || continue
		case "$comm" in
			qemu*|dynamips|iouyap|vpcs|i86bi*) ;;
			*) continue ;;
		esac
		cwd="$(readlink "$proc/cwd" 2>/dev/null)" || continue
		# /proc/<pid>/cwd can point through a symlink chain; compare the
		# resolved path so an engine is never missed behind a link.
		cwd="$(realpath -m -- "$cwd" 2>/dev/null)" || continue
		case "$cwd" in
			"$data_real"|"$data_real"/*)
				hits+="$comm(${proc##*/}) "
				;;
		esac
	done
	[ -z "$hits" ] || die "lab engines are running under $DATA: $hits; ask the owner to stop them"
}

scan_containers() {
	command -v "$DOCKER" >/dev/null 2>&1 || {
		log "docker is not available; skipping the container guard"
		return 0
	}
	local listing hits
	# Tab-separated fields keep an unlabelled container's "<no value>" out of
	# the name column, so only a real teralab label is refused.
	if ! listing="$("$DOCKER" ps --format '{{.ID}}\t{{.Names}}\t{{.Label "teralab.lab"}}\t{{.Label "teralab.node"}}' 2>/dev/null)"; then
		log "docker ps is not permitted; skipping the container guard"
		return 0
	fi
	hits="$(printf '%s\n' "$listing" | awk -F'\t' 'NF >= 4 {
		lab = $3
		node = $4
		if ((lab != "" && lab != "<no value>") || (node != "" && node != "<no value>")) print $1, $2
	}')"
	[ -z "$hits" ] || die "TeraLab-labelled containers are running: $hits; ask the owner to stop them"
}

check_evidence_helper_path() {
	local helper="$EVIDENCE_PY" dir owner mode canonical
	if [ -z "$helper" ] || { [ ! -e "$helper" ] && [ ! -L "$helper" ]; }; then
		printf 'deploy-local: shared evidence helper is missing: %s\n' "$helper" >&2
		return 1
	fi
	[ ! -L "$helper" ] \
		|| { printf 'deploy-local: shared evidence helper must not be a symlink: %s\n' "$helper" >&2; return 1; }
	[ -f "$helper" ] \
		|| { printf 'deploy-local: shared evidence helper is not a regular file: %s\n' "$helper" >&2; return 1; }
	dir="$(dirname -- "$helper")"
	[ ! -L "$dir" ] \
		|| { printf 'deploy-local: shared evidence helper directory must not be a symlink: %s\n' "$dir" >&2; return 1; }
	[ -d "$dir" ] \
		|| { printf 'deploy-local: shared evidence helper directory is missing: %s\n' "$dir" >&2; return 1; }
	canonical="$(realpath -e -- "$helper" 2>/dev/null)" \
		|| { printf 'deploy-local: cannot resolve shared evidence helper: %s\n' "$helper" >&2; return 1; }
	[ "$canonical" = "$helper" ] \
		|| { printf 'deploy-local: shared evidence helper path is not canonical: %s\n' "$helper" >&2; return 1; }
	canonical="$(realpath -e -- "$dir" 2>/dev/null)" \
		|| { printf 'deploy-local: cannot resolve shared evidence helper directory: %s\n' "$dir" >&2; return 1; }
	[ "$canonical" = "$dir" ] \
		|| { printf 'deploy-local: shared evidence helper directory is not canonical: %s\n' "$dir" >&2; return 1; }
	owner="$(stat -c '%U' -- "$helper" 2>/dev/null)" \
		|| { printf 'deploy-local: cannot determine the owner of the shared evidence helper: %s\n' "$helper" >&2; return 1; }
	[ "$owner" = "$SOURCE_OWNER" ] \
		|| { printf 'deploy-local: shared evidence helper is not owned by %s: %s\n' "$SOURCE_OWNER" "$helper" >&2; return 1; }
	owner="$(stat -c '%U' -- "$dir" 2>/dev/null)" \
		|| { printf 'deploy-local: cannot determine the owner of the shared evidence helper directory: %s\n' "$dir" >&2; return 1; }
	[ "$owner" = "$SOURCE_OWNER" ] \
		|| { printf 'deploy-local: shared evidence helper directory is not owned by %s: %s\n' "$SOURCE_OWNER" "$dir" >&2; return 1; }
	mode="$(stat -c '%a' -- "$helper" 2>/dev/null)" \
		|| { printf 'deploy-local: cannot determine the mode of the shared evidence helper: %s\n' "$helper" >&2; return 1; }
	if (( 8#$mode & 0022 )); then
		printf 'deploy-local: shared evidence helper is group or world writable: %s\n' "$helper" >&2
		return 1
	fi
	mode="$(stat -c '%a' -- "$dir" 2>/dev/null)" \
		|| { printf 'deploy-local: cannot determine the mode of the shared evidence helper directory: %s\n' "$dir" >&2; return 1; }
	if (( 8#$mode & 0022 )); then
		printf 'deploy-local: shared evidence helper directory is group or world writable: %s\n' "$dir" >&2
		return 1
	fi
	return 0
}

validate_evidence_helper() {
	local helper="$EVIDENCE_PY" snapshot snapshot_hash source_hash rel head_hash
	check_evidence_helper_path || die "shared evidence helper is not trusted: $helper"
	HELPER_TMP="$(mktemp -d "${TMPDIR:-/tmp}/teralab-evidence.XXXXXX")" \
		|| die "cannot create a private directory for the shared evidence helper"
	chmod 0700 "$HELPER_TMP" \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "cannot protect the shared evidence helper directory"; }
	snapshot="$HELPER_TMP/live_evidence.py"
	cat -- "$helper" >"$snapshot" \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "cannot copy the shared evidence helper: $helper"; }
	chmod 0600 "$snapshot" \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "cannot protect the shared evidence helper copy"; }
	snapshot_hash="$(sha256_of "$snapshot")" \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "cannot hash the shared evidence helper: $helper"; }
	source_hash="$(sha256_of "$helper" 2>/dev/null)" \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "cannot read the shared evidence helper: $helper"; }
	[ "$snapshot_hash" = "$source_hash" ] \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "shared evidence helper changed while copying: $helper"; }
	check_evidence_helper_path \
		|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "shared evidence helper is not trusted: $helper"; }
	case "$helper" in
		"$SOURCE"/*)
			if [ -n "$EXPECTED_COMMIT" ]; then
				rel="${helper#"$SOURCE"/}"
				safe_git ls-files --error-unmatch -- "$rel" >/dev/null 2>&1 \
					|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "shared evidence helper is not tracked by git: $rel"; }
				head_hash="$(safe_git show "$EXPECTED_COMMIT:$rel" 2>/dev/null | sha256sum | awk '{print $1}')" \
					|| { rm -rf -- "$HELPER_TMP"; HELPER_TMP=""; die "cannot read shared evidence helper from commit $EXPECTED_COMMIT: $rel"; }
				if [ "$head_hash" != "$snapshot_hash" ]; then
					rm -rf -- "$HELPER_TMP"
					HELPER_TMP=""
					die "shared evidence helper does not match commit $EXPECTED_COMMIT: $rel"
				fi
			fi
			;;
	esac
	EVIDENCE_PY_SNAPSHOT="$snapshot"
	EVIDENCE_PY_SHA256="$snapshot_hash"
	EVIDENCE_PY_TRUSTED=1
}

verify_evidence_helper_unchanged() {
	local helper="$EVIDENCE_PY" current_hash rel head_hash
	if [ "$EVIDENCE_PY_TRUSTED" -ne 1 ] || [ -z "$EVIDENCE_PY_SNAPSHOT" ] ||
		[ ! -f "$EVIDENCE_PY_SNAPSHOT" ]; then
		die "shared evidence helper was not validated: $helper"
	fi
	check_evidence_helper_path || die "shared evidence helper is no longer trusted: $helper"
	current_hash="$(sha256_of "$helper" 2>/dev/null)" \
		|| die "cannot read the shared evidence helper: $helper"
	[ "$current_hash" = "$EVIDENCE_PY_SHA256" ] \
		|| die "shared evidence helper changed during the build: $helper"
	case "$helper" in
		"$SOURCE"/*)
			if [ -n "$EXPECTED_COMMIT" ]; then
				rel="${helper#"$SOURCE"/}"
				head_hash="$(safe_git show "$EXPECTED_COMMIT:$rel" 2>/dev/null | sha256sum | awk '{print $1}')" \
					|| die "cannot read shared evidence helper from commit $EXPECTED_COMMIT: $rel"
				[ "$head_hash" = "$EVIDENCE_PY_SHA256" ] \
					|| die "shared evidence helper changed during the build: $helper"
			fi
			;;
	esac
	return 0
}

# Refuse a source helper that would run as root when it is not a trusted,
# regular, source-owned file. A missing optional helper is skipped: it cannot
# execute. The shared evidence helper is mandatory for a real deployment and
# is snapshotted so later writes use only the validated content.
check_source_helpers() {
	local helper path owner file_mode
	if [ "$DRY_RUN" -ne 1 ] || [ -e "$EVIDENCE_PY" ] || [ -L "$EVIDENCE_PY" ]; then
		validate_evidence_helper
	fi
	for helper in deploy-local.sh live-check.sh live-diagnostics.sh check-install-perms.sh; do
		path="$SOURCE/scripts/$helper"
		[ -e "$path" ] || [ -L "$path" ] || continue
		[ ! -L "$path" ] || die "source helper must not be a symlink: $path"
		[ -f "$path" ] || die "source helper is not a regular file: $path"
		owner="$(stat -c '%U' -- "$path" 2>/dev/null)" \
			|| die "cannot determine the owner of the source helper: $path"
		[ "$owner" = "$SOURCE_OWNER" ] \
			|| die "source helper is not owned by $SOURCE_OWNER: $path"
		file_mode="$(stat -c '%a' -- "$path" 2>/dev/null)" \
			|| die "cannot determine the mode of the source helper: $path"
		if (( 8#$file_mode & 0022 )); then
			die "source helper is group or world writable: $path"
		fi
	done
}

check_free_space() {
	local df_target="$BACKUP_DIR" used=0 available="" path_kb="" df_out=""
	[ -d "$df_target" ] || df_target="$(dirname "$BACKUP_DIR")"
	[ -d "$df_target" ] || df_target="/tmp"
	if ! df_out="$("$DF" -Pk "$df_target" 2>/dev/null)"; then
		die "cannot determine free space for $BACKUP_DIR"
	fi
	available="$(printf '%s\n' "$df_out" | awk 'NR == 2 {print $4}')"
	case "$available" in
		''|*[!0-9]*) die "cannot determine free space for $BACKUP_DIR" ;;
	esac
	for path in "$ROOT" "$DATA"; do
		if [ -e "$path" ]; then
			path_kb="$("$DU" -sk -- "$path" 2>/dev/null | awk '{print $1}')" || path_kb=0
			[ -n "$path_kb" ] || path_kb=0
			used=$((used + path_kb))
		fi
	done
	local required=$((used + 262144))
	[ "$available" -ge "$required" ] \
		|| die "not enough free space on $df_target: ${available} KiB available, ${required} KiB required"
}

post_services() {
	local unit
	for unit in "${SERVICES[@]}"; do
		"$SYSTEMCTL" is-active --quiet "$unit" || {
			log "service is not active: $unit"
			return 1
		}
	done
	return 0
}

post_health() {
	local json status version
	json="$("$CURL" -fsS --retry 5 --retry-delay 2 --retry-connrefused --max-time 15 "$LIVE_URL/api/v2/health" 2>/dev/null)" || {
		log "health endpoint is unreachable: $LIVE_URL/api/v2/health"
		return 1
	}
	read -r status version <<<"$(
		printf '%s' "$json" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("status",""), d.get("version",""))'
	)" || return 1
	if [ "$status" != "ok" ]; then
		log "health status is '$status', expected ok"
		return 1
	fi
	if [ "$version" != "$VERSION" ]; then
		log "health version '$version' does not match TERALAB_VERSION '$VERSION'"
		return 1
	fi
	return 0
}

post_ui() {
	local code
	code="$("$CURL" -sS --retry 5 --retry-delay 2 --retry-connrefused -o /dev/null -w '%{http_code}' --max-time 15 "$LIVE_URL/ui/" 2>/dev/null)" || return 1
	[ "$code" = "200" ] || { log "UI returned $code, expected 200"; return 1; }
	return 0
}

post_setup_closed() {
	local code
	code="$("$CURL" -sS --retry 3 --retry-delay 2 --retry-connrefused -o /dev/null -w '%{http_code}' --max-time 15 \
		-X POST -H 'Content-Type: application/json' -d '{}' \
		"$LIVE_URL/api/v2/setup" 2>/dev/null)" || return 1
	case "$code" in
		403|404|409|422) return 0 ;;
		2??) log "setup endpoint answered $code; first-run setup is still open"; return 1 ;;
		'') log "setup endpoint returned no status"; return 1 ;;
		*) log "setup endpoint answered $code; expected 403, 404, 409, or 422"; return 1 ;;
	esac
}

post_headers() {
	local headers
	headers="$("$CURL" -sS --retry 5 --retry-delay 2 --retry-connrefused -D - -o /dev/null --max-time 15 "$LIVE_URL/ui/" 2>/dev/null)" || return 1
	grep -qi '^content-security-policy:' <<<"$headers" \
		|| { log "Content-Security-Policy header is missing"; return 1; }
	grep -qi '^x-content-type-options:[[:space:]]*nosniff' <<<"$headers" \
		|| { log "X-Content-Type-Options: nosniff is missing"; return 1; }
	grep -qi '^x-frame-options:' <<<"$headers" \
		|| { log "X-Frame-Options header is missing"; return 1; }
	return 0
}

post_install_perms() {
	local perms="$SOURCE/scripts/check-install-perms.sh"
	if [ -L "$perms" ] || [ ! -f "$perms" ]; then
		log "check-install-perms.sh is missing or a symlink in the source: $perms"
		return 1
	fi
	bash "$perms" --root "$ROOT" --data "$DATA"
}

post_root_owner() {
	local bad
	bad="$(find "$ROOT" \( ! -user root -o -perm /022 \) -print -quit 2>/dev/null)" || {
		log "cannot inspect $ROOT ownership"
		return 1
	}
	if [ -n "$bad" ]; then
		log "installed path is not root-owned and non-writable: $bad"
		return 1
	fi
	return 0
}

write_stamp() {
	local stamp_dir
	stamp_dir="$(dirname "$STAMP")"
	if [ -L "$stamp_dir" ] || [ ! -d "$stamp_dir" ]; then
		die "stamp directory is missing or a symlink: $stamp_dir"
	fi
	if [ "$(realpath -m -- "$stamp_dir")" != "$stamp_dir" ]; then
		die "stamp directory is not a real path: $stamp_dir"
	fi
	if [ -L "$STAMP" ] || { [ -e "$STAMP" ] && [ ! -f "$STAMP" ]; }; then
		die "refusing to write through a symlinked or non-regular stamp: $STAMP"
	fi
	if [ -L "$EVIDENCE_DIR" ] || [ ! -d "$EVIDENCE_DIR" ]; then
		die "evidence directory is missing or a symlink: $EVIDENCE_DIR"
	fi

	[ -f "$EVIDENCE_PY" ] || die "shared evidence module is missing: $EVIDENCE_PY"
	if [ "$EVIDENCE_PY_TRUSTED" -ne 1 ] || [ -z "$EVIDENCE_PY_SNAPSHOT" ] ||
		[ ! -f "$EVIDENCE_PY_SNAPSHOT" ]; then
		die "shared evidence module was not validated: $EVIDENCE_PY"
	fi
	verify_evidence_helper_unchanged
	python3 "$EVIDENCE_PY_SNAPSHOT" write-stamp \
		--stamp="$STAMP" \
		--mirror="$EVIDENCE_DIR/deploy-$COMMIT.json" \
		--commit="$COMMIT" \
		--branch="$BRANCH" \
		--version="$VERSION" \
		--installed-version="$INSTALLED_VERSION" \
		--artifact="$ARTIFACT" \
		--artifact-sha256="$ARTIFACT_SHA" \
		--backup="$DATA_TAR" \
		--code-backup="$CODE_TAR" \
		--tests-ran="$TESTS_RAN" \
		--tests-skipped="$TESTS_SKIPPED" \
		--check="services=$CHECK_SERVICES" \
		--check="health=$CHECK_HEALTH" \
		--check="ui=$CHECK_UI" \
		--check="setupClosed=$CHECK_SETUP" \
		--check="securityHeaders=$CHECK_HEADERS" \
		--check="installPerms=$CHECK_PERMS" \
		--owner-uid="$DEPLOY_OWNER_UID" \
		--owner-gid="$DEPLOY_OWNER_GID"
}

do_deploy() {
rc=0
trap 'rc=$?; trap - ERR; record_failure "unexpected failure (status $rc)"; exit "$rc"' ERR
trap 'interrupted INT 130' INT
trap 'interrupted TERM 143' TERM
DEPLOY_START_MS="$(now_ms)"

# ---------------------------------------------------------------------------
# Preflight
# ---------------------------------------------------------------------------
FAIL_STAGE="preflight"

[ -d "$SOURCE" ] || die "source tree does not exist: $SOURCE"
safe_git rev-parse --git-dir >/dev/null 2>&1 || die "source is not a git checkout: $SOURCE"

if ! HEAD_COMMIT="$(safe_git rev-parse --verify HEAD 2>/dev/null)"; then
	die "cannot determine the current commit: $SOURCE has no HEAD commit"
fi
[ -n "$HEAD_COMMIT" ] || die "cannot determine the current commit: $SOURCE has no HEAD commit"
COMMIT="$HEAD_COMMIT"
if [ -n "$EXPECTED_COMMIT" ] && [ "$EXPECTED_COMMIT" != "$HEAD_COMMIT" ]; then
	die "expected commit $EXPECTED_COMMIT but HEAD is $HEAD_COMMIT"
fi
[ -n "$EXPECTED_COMMIT" ] || EXPECTED_COMMIT="$HEAD_COMMIT"

BRANCH="$(safe_git rev-parse --abbrev-ref HEAD)"
[ "$BRANCH" != "HEAD" ] || die "detached HEAD; check out the candidate branch"

DIRTY="$(safe_git status --porcelain --untracked-files=no)"
[ -z "$DIRTY" ] || die "tracked tree is dirty; commit or stash the changes before deploying"
check_untracked_build_files

VERSION_FILE="$SOURCE/TERALAB_VERSION"
[ -f "$VERSION_FILE" ] || die "TERALAB_VERSION is missing from $SOURCE"
VERSION="$(tr -d '[:space:]' <"$VERSION_FILE")"
[ -n "$VERSION" ] || die "TERALAB_VERSION is empty"
safe_git ls-files --error-unmatch TERALAB_VERSION >/dev/null 2>&1 \
	|| die "TERALAB_VERSION is not tracked by git"

SOURCE_OWNER="$(stat -c '%U' "$SOURCE")"
SOURCE_GROUP="$(stat -c '%G' "$SOURCE")"
SOURCE_HOME="$("$GETENT" passwd "$SOURCE_OWNER" | cut -d: -f6)"
[ -n "$SOURCE_HOME" ] || die "cannot resolve the home directory of $SOURCE_OWNER"
OWNER_PATH="$SOURCE_HOME/.local/go/bin:$SOURCE_HOME/.local/node/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

EVIDENCE_PY="$SOURCE/scripts/lib/live_evidence.py"
check_source_helpers

check_dir_writable "$BACKUP_DIR" "backup directory"
check_dir_writable "$EVIDENCE_DIR" "evidence directory"
check_free_space
scan_lab_engines
scan_containers

if [ "$DRY_RUN" -eq 1 ]; then
	printf '\ndeploy-local: DRY RUN preflight OK\n'
	printf '  source:          %s (%s, %s)\n' "$SOURCE" "$BRANCH" "$COMMIT"
	printf '  expected commit: %s\n' "$EXPECTED_COMMIT"
	printf '  version:         %s\n' "$VERSION"
	printf '  root/data:       %s / %s\n' "$ROOT" "$DATA"
	printf '  stamp:           %s\n' "$STAMP"
	printf '  backup dir:      %s\n' "$BACKUP_DIR"
	printf '  evidence dir:    %s\n' "$EVIDENCE_DIR"
	printf '  build owner:     %s\n' "$SOURCE_OWNER"
	if [ "$SKIP_TESTS" -eq 1 ]; then
		printf '  tests:           SKIPPED (not valid for a merge)\n'
	else
		printf '  tests:           %s/scripts/test-all.sh as %s\n' "$SOURCE" "$SOURCE_OWNER"
	fi
	printf '  would build:     %s/packaging/teralab/build-deb.sh --output %s/dist\n' "$SOURCE" "$SOURCE"
	printf '  would back up:   %s and %s plus %s\n' "$BACKUP_DIR" "$DATA" "$ETC_DIR"
	printf '  would install:   apt-get install --reinstall -o Dpkg::Options::=--force-confold <artifact>\n'
	printf '  would stamp:     %s\n' "$STAMP"
	printf '\nNo changes were made.\n'
	exit 0
fi

# ---------------------------------------------------------------------------
# Build as the source owner
# ---------------------------------------------------------------------------
FAIL_STAGE="build"

[ -d "$ROOT" ] || die "installed tree does not exist: $ROOT"
[ -d "$DATA" ] || die "runtime data directory does not exist: $DATA"

command -v "$RUNUSER" >/dev/null 2>&1 || die "runuser is required (util-linux)"
command -v python3 >/dev/null 2>&1 || die "python3 is required"
[ -x "$SOURCE/packaging/teralab/build-deb.sh" ] \
	|| die "build script is missing or not executable: $SOURCE/packaging/teralab/build-deb.sh"

# The evidence directory is user-owned (or created by this root run and then
# handed to the source owner). It must stay a real directory: the stamp writer
# refuses to write through a symlink.
[ ! -L "$EVIDENCE_DIR" ] || die "evidence directory must not be a symlink: $EVIDENCE_DIR"
[ -d "$EVIDENCE_DIR" ] || mkdir -p "$EVIDENCE_DIR"
[ ! -L "$EVIDENCE_DIR" ] || die "evidence directory became a symlink: $EVIDENCE_DIR"
chown "$SOURCE_OWNER:$SOURCE_GROUP" "$EVIDENCE_DIR" 2>/dev/null \
	|| die "cannot hand the evidence directory to $SOURCE_OWNER"
chmod 0750 "$EVIDENCE_DIR"
[ "$(stat -c %U -- "$EVIDENCE_DIR")" = "$SOURCE_OWNER" ] \
	|| die "evidence directory is not owned by $SOURCE_OWNER: $EVIDENCE_DIR"

TESTS_RAN=0
TESTS_SKIPPED=1
if [ "$SKIP_TESTS" -eq 1 ]; then
	log "skipping scripts/test-all.sh as requested; this deploy cannot gate a merge"
else
	log "running scripts/test-all.sh as $SOURCE_OWNER"
	GATE_START_MS="$(now_ms)"
	if ! run_as_owner bash "$SOURCE/scripts/test-all.sh"; then
		log "test gate elapsed: $(format_elapsed "$(( $(now_ms) - GATE_START_MS ))")"
		die "the local test gate failed; no host changes were made"
	fi
	log "test gate elapsed: $(format_elapsed "$(( $(now_ms) - GATE_START_MS ))")"
	TESTS_RAN=1
	TESTS_SKIPPED=0
fi

log "building the Debian package as $SOURCE_OWNER"
BUILD_START="$(date +%s)"
BUILD_START_MS="$(now_ms)"
if ! run_as_owner "$SOURCE/packaging/teralab/build-deb.sh" --output "$SOURCE/dist"; then
	log "package build elapsed: $(format_elapsed "$(( $(now_ms) - BUILD_START_MS ))")"
	die "the package build failed"
fi
log "package build elapsed: $(format_elapsed "$(( $(now_ms) - BUILD_START_MS ))")"

DEB_VERSION="${VERSION#v}"
case "$DEB_VERSION" in
	*-*) DEB_VERSION="${DEB_VERSION%%-*}~${DEB_VERSION#*-}-1" ;;
	*) DEB_VERSION="${DEB_VERSION}-1" ;;
esac
ARTIFACT="$SOURCE/dist/teralab_${DEB_VERSION}_amd64.deb"
[ -f "$ARTIFACT" ] || die "expected artifact not found: $ARTIFACT"
artifact_mtime="$(stat -c %Y "$ARTIFACT")"
[ "$artifact_mtime" -ge "$((BUILD_START - 5))" ] \
	|| die "artifact is older than this build: $ARTIFACT"
[ "$("$DPKG_DEB" -f "$ARTIFACT" Package)" = "teralab" ] || die "artifact package name is not teralab"
[ "$("$DPKG_DEB" -f "$ARTIFACT" Version)" = "$DEB_VERSION" ] \
	|| die "artifact version does not match TERALAB_VERSION ($DEB_VERSION)"
ARTIFACT_SHA="$(sha256_of "$ARTIFACT")"

verify_evidence_helper_unchanged

CURRENT_HEAD="$(safe_git rev-parse HEAD)"
[ "$CURRENT_HEAD" = "$EXPECTED_COMMIT" ] \
	|| die "HEAD moved during the build ($CURRENT_HEAD); refused to install"
DIRTY="$(safe_git status --porcelain --untracked-files=no)"
[ -z "$DIRTY" ] || die "tracked tree changed during the build; refused to install"
check_untracked_build_files

# ---------------------------------------------------------------------------
# Pre-stop re-scan and stop
# ---------------------------------------------------------------------------
FAIL_STAGE="pre-stop"
check_test_mode_commands
scan_lab_engines
scan_containers

FAIL_STAGE="stop"
log "stopping ${SERVICES[*]}"
SERVICES_STOPPED=1
"$SYSTEMCTL" stop teralab-agent apache2 php8.4-fpm

# ---------------------------------------------------------------------------
# Backup (services are stopped so the database snapshot is write-free)
# ---------------------------------------------------------------------------
FAIL_STAGE="backup"
[ -d "$ETC_DIR" ] || die "configuration directory is missing: $ETC_DIR"
STAMP_ID="$(date +%Y%m%d%H%M%S)"
BRANCH_SAFE="$(printf '%s' "$BRANCH" | tr '/ ' '--' | tr -cd 'A-Za-z0-9._-')"
[ -n "$BRANCH_SAFE" ] || BRANCH_SAFE="branch"
DATA_TAR="$BACKUP_DIR/teralab-$STAMP_ID-pre-$BRANCH_SAFE.tgz"
CODE_TAR="$BACKUP_DIR/teralab-$STAMP_ID-pre-$BRANCH_SAFE-code.tgz"
ROOT_REL="${ROOT#/}"

mkdir -p "$BACKUP_DIR"

# With the services stopped the tar is already a write-free snapshot. When
# sqlite3 is available, additionally prove the database is intact before
# installing over it.
if command -v sqlite3 >/dev/null 2>&1 && [ -f "$DATA/database.sdb" ]; then
	DEPLOY_TMP="$(mktemp -d "${TMPDIR:-/tmp}/teralab-deploy.XXXXXX")" \
		|| die "cannot create a temporary directory for the database check"
	if ! sqlite3 "$DATA/database.sdb" ".backup '$DEPLOY_TMP/database.sdb'" >/dev/null 2>&1; then
		die "sqlite3 could not take a consistent database copy"
	fi
	integrity="$(sqlite3 "$DEPLOY_TMP/database.sdb" 'PRAGMA integrity_check;' 2>/dev/null)" \
		|| die "sqlite3 integrity check could not run"
	integrity="$(printf '%s' "$integrity" | tr -d '\r')"
	[ "$integrity" = "ok" ] || die "database integrity check failed: $integrity"
	rm -f -- "$DEPLOY_TMP/database.sdb"
	log "database integrity check: ok"
else
	log "sqlite3 is unavailable; relying on the stopped-service database snapshot"
fi

log "backing up configuration and runtime data to $DATA_TAR"
backup_list="$(mktemp "${TMPDIR:-/tmp}/teralab-backup.XXXXXX")" \
	|| die "cannot create the backup file list"
printf '%s\n' "$ETC_DIR" > "$backup_list"
# Include the persistent per-lab project working-copy store ($DATA/projects).
# Transient staged uploads ($DATA/project-uploads) are TTL-scoped transfer
# state and are intentionally excluded from the deploy backup.
for entry in database.sdb database.sdb-wal database.sdb-shm labs projects logs backups; do
	if [ -e "$DATA/$entry" ]; then
		printf '%s\n' "$DATA/$entry" >> "$backup_list"
	fi
done
# One archive pass: GNU tar cannot append to a compressed archive, so list
# every path up front. Absolute names are stored without the leading slash.
"$TAR" -czf "$DATA_TAR" -C / -T "$backup_list" 2>/dev/null \
	|| { rm -f -- "$backup_list"; die "cannot back up $DATA"; }
rm -f -- "$backup_list"
[ -s "$DATA_TAR" ] || die "the data backup is empty"

log "backing up the installed code to $CODE_TAR"
"$TAR" -czf "$CODE_TAR" -C / "$ROOT_REL" || die "cannot back up $ROOT"
[ -s "$CODE_TAR" ] || die "the code backup is empty"
chmod 0600 "$DATA_TAR" "$CODE_TAR"

"$TAR" -tzf "$DATA_TAR" >/dev/null 2>&1 || die "the data backup is not a valid tarball"
"$TAR" -tzf "$CODE_TAR" "$ROOT_REL" >/dev/null 2>&1 || die "the code backup does not contain $ROOT"
log "both backups verified"

# ---------------------------------------------------------------------------
# Install
# ---------------------------------------------------------------------------
FAIL_STAGE="install"
log "installing $ARTIFACT"
DEBIAN_FRONTEND=noninteractive "$APT_GET" install -y --reinstall \
	-o Dpkg::Options::=--force-confold "$ARTIFACT" \
	|| die "apt-get install --reinstall failed; use the printed rollback command"

FAIL_STAGE="version"
# shellcheck disable=SC2016 # dpkg-query formats ${Version} itself.
INSTALLED_VERSION="$("$DPKG_QUERY" -W -f='${Version}' teralab 2>/dev/null)" \
	|| die "cannot read the installed dpkg version"
[ "$INSTALLED_VERSION" = "$DEB_VERSION" ] \
	|| die "installed dpkg version '$INSTALLED_VERSION' does not match '$DEB_VERSION'"

"$SYSTEMCTL" enable php8.4-fpm apache2 teralab-agent
"$SYSTEMCTL" start php8.4-fpm
"$SYSTEMCTL" start apache2
"$SYSTEMCTL" restart teralab-agent
SERVICES_STOPPED=0

# ---------------------------------------------------------------------------
# Post-install checks
# ---------------------------------------------------------------------------
# Each failure names the check that failed, so the failure record is useful
# without reading the captured output.
FAIL_STAGE="services"
post_services || die "post-install service check failed"
FAIL_STAGE="health"
post_health || die "post-install health check failed"
FAIL_STAGE="ui"
post_ui || die "post-install UI check failed"
FAIL_STAGE="setup"
post_setup_closed || die "post-install setup-closed check failed"
FAIL_STAGE="headers"
post_headers || die "post-install security-header check failed"
FAIL_STAGE="installPerms"
post_install_perms || die "post-install permission check failed"
FAIL_STAGE="rootOwner"
post_root_owner || die "post-install ownership check failed"
CHECK_SERVICES=1
CHECK_HEALTH=1
CHECK_UI=1
CHECK_SETUP=1
CHECK_HEADERS=1
CHECK_PERMS=1

FAIL_STAGE="stamp"
DEPLOY_OWNER_UID="$(id -u "$SOURCE_OWNER")"
DEPLOY_OWNER_GID="$(id -g "$SOURCE_OWNER")"
export DEPLOY_OWNER_UID DEPLOY_OWNER_GID
write_stamp \
	|| die "cannot write the deploy stamp"

MIRROR="$EVIDENCE_DIR/deploy-$COMMIT.json"
log "deploy elapsed: $(format_elapsed "$(( $(now_ms) - DEPLOY_START_MS ))")"
log "deploy stamp: $STAMP"
log "evidence mirror: $MIRROR"
printf '\ndeploy-local: PASS\n'
printf '  commit:    %s (%s)\n' "$COMMIT" "$BRANCH"
printf '  version:   %s\n' "$VERSION"
printf '  artifact:  %s\n' "$ARTIFACT"
printf '  sha256:    %s\n' "$ARTIFACT_SHA"
printf '  backup:    %s\n' "$DATA_TAR"
printf '  code:      %s\n' "$CODE_TAR"
printf '  tests:     %s\n' "$([ "$TESTS_SKIPPED" -eq 1 ] && echo skipped || echo ran)"
printf '\nNext: ./scripts/live-check.sh --verify %s\n' "$COMMIT"
}

main() {
	PATH="$HOME/.local/go/bin:$HOME/.local/node/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"
	export PATH
	umask 077
	trap cleanup EXIT
	parse_args "$@"
	validate_options
	if [ -n "$ROLLBACK" ]; then
		do_rollback
	fi
	if [ "$DRY_RUN" -ne 1 ] && [ "$(id -u)" -ne 0 ]; then
		printf 'deploy-local: a real deploy requires root; use --dry-run for preflight\n' >&2
		exit 1
	fi
	do_deploy
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
	set -Eeuo pipefail
	main "$@"
fi
