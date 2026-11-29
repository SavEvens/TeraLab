#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 8 runner: disposable Debian 13 VM integration.
#
# The 30 cases need a VM, root inside that VM, and several minutes per run, so
# they are opt-in. Without TERALAB_VM_TESTS=1 this runner prints one SKIP per
# inventory row and exits 2: asking for the phase means you want it executed,
# and the phase runner applies its minimum to executed (non-skipped) cases.
#
# With TERALAB_VM_TESTS=1 it hands over to tests/vm/run-scenarios.sh, which
# prints the same number of TAP lines and is responsible for the VM lifecycle.
# The VM artifacts stay outside the repository.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
INVENTORY="$HERE/inventory.tsv"
SCENARIOS="$ROOT/tests/vm/run-scenarios.sh"

usage() {
	cat <<EOF
Usage: tests/ci/phase8/run.sh

Environment:
  TERALAB_VM_TESTS=1        run the Debian 13 VM scenarios
  TERALAB_VM_DIR            VM state directory (default
                            \$HOME/teralab-work/vm-stability)
  TERALAB_VM_BASE_IMAGE     Debian 13 genericcloud qcow2 to overlay
  TERALAB_DEB               candidate .deb (default dist/teralab_*_amd64.deb)
  TERALAB_VM_SSH_PORT       hostfwd SSH port (default 2224)
  TERALAB_VM_WEB_PORT       hostfwd HTTP port (default 8082)
  TERALAB_VM_NO_RESET=1     keep the guest install (debug reruns)
  TERALAB_VM_STOP_ON_EXIT=1 stop the VM after the run

Without TERALAB_VM_TESTS=1 every case is reported as SKIP.
EOF
}

if [ "${1:-}" = "-h" ] || [ "${1:-}" = "--help" ]; then
	usage
	exit 0
fi

[ -f "$INVENTORY" ] || {
	printf 'phase8: inventory not found: %s\n' "$INVENTORY" >&2
	exit 2
}

if [ "${TERALAB_VM_TESTS:-0}" != "1" ]; then
	n=0
	while IFS=$'\t' read -r id phase _group title _rest; do
		case "$id" in
			''|'#'*) continue ;;
		esac
		[ "$id" = "ID" ] && continue
		[ "$phase" = "8" ] || continue
		n=$((n + 1))
		printf 'ok %d - %s %s # SKIP VM not enabled\n' "$n" "$id" "$title"
	done <"$INVENTORY"
	printf '# phase8: %d cases skipped (set TERALAB_VM_TESTS=1 to run them)\n' "$n"
	printf 'phase8: the VM is not enabled; this phase cannot pass\n' >&2
	exit 2
fi

[ -x "$SCENARIOS" ] || {
	printf 'phase8: VM scenario runner is missing or not executable: %s\n' "$SCENARIOS" >&2
	exit 2
}

exec "$SCENARIOS"
