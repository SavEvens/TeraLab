#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase runner for the v1.6 stability test program.
#
# Usage:
#   tests/ci/run-all.sh --fast              # every implemented fast layer
#   tests/ci/run-all.sh --phase 0           # one phase
#   tests/ci/run-all.sh --phase 0-2,4       # ranges and lists
#   tests/ci/run-all.sh --vm                # VM layers (3, 8)
#   tests/ci/run-all.sh --live              # live-harness layers (4, 5)
#   tests/ci/run-all.sh --inventory         # case counts per phase/group
#
# A phase lives in tests/ci/phase<N>/ and provides:
#   run.sh      executable TAP runner (required; its presence implements it)
#   minimum     the planned minimum case count (required when selected)
#   inventory.tsv
#               the phase's case inventory (also read by --inventory)
#
# Every runner prints TAP. The runner counts the cases per phase, prints the
# per-phase totals, and fails when a phase runs fewer cases than its declared
# minimum (a phase that silently runs zero cases is a failure). A requested
# phase without a runner, or without a declared minimum, exits 2 instead of
# passing silently.
#
# No root, network, Docker, or host writes.
set -Eeuo pipefail

# Keep Python bytecode out of the checkout.
export PYTHONDONTWRITEBYTECODE=1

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

SCRIPT_START_MS="$(now_ms)"

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INVENTORY="$HERE/inventory.tsv"

ACTION="run"
MODE="fast"
PHASE_LIST=""
WORK=""
JOBS=""

usage() {
	cat <<EOF
Usage: tests/ci/run-all.sh [--fast|--vm|--live] [--phase LIST] [--jobs N] [--inventory]

Options:
  --fast          Run the implemented fast-layer phases (default).
  --vm            Run the VM-layer phases (3, 8).
  --live          Run the live-harness phases (4, 5).
  --phase LIST    Run the listed phases, e.g. 0, 0-2,4,6-7.
  --jobs N        Run up to N phases concurrently (default: min(cpus, 8)).
  --inventory     Print implemented vs planned case counts and exit.
  -h, --help      Show this help.

A phase with no runner exits 2. A phase that runs fewer cases than the
minimum declared in its minimum file fails the run.
EOF
}

while [ "$#" -gt 0 ]; do
	case "$1" in
		--fast)
			MODE="fast"
			shift
			;;
		--vm)
			MODE="vm"
			shift
			;;
		--live)
			MODE="live"
			shift
			;;
		--phase)
			if [ "$#" -lt 2 ] || [ -z "$2" ]; then
				printf 'run-all: --phase requires a value\n' >&2
				exit 2
			fi
			PHASE_LIST="$2"
			shift 2
			;;
		--jobs)
			if [ "$#" -lt 2 ] || [ -z "$2" ]; then
				printf 'run-all: --jobs requires a positive integer\n' >&2
				exit 2
			fi
			JOBS="$2"
			shift 2
			;;
		--inventory)
			ACTION="inventory"
			shift
			;;
		-h|--help)
			usage
			exit 0
			;;
		*)
			printf 'run-all: unknown option: %s\n\n' "$1" >&2
			usage >&2
			exit 2
			;;
	esac
done

if [ -n "$JOBS" ]; then
	case "$JOBS" in
		''|*[!0-9]*)
			printf 'run-all: --jobs requires a positive integer\n' >&2
			exit 2
			;;
	esac
	[ "$JOBS" -ge 1 ] || {
		printf 'run-all: --jobs requires a positive integer\n' >&2
		exit 2
	}
fi

# Planned totals from the v1.6 stability program, reported by --inventory.
planned_total() {
	case "$1" in
		0) printf '30' ;;
		1) printf '100' ;;
		2) printf '120' ;;
		3) printf '100' ;;
		4) printf '100' ;;
		5) printf '100' ;;
		6) printf '80' ;;
		7) printf '60' ;;
		8) printf '30' ;;
		*) return 1 ;;
	esac
}

phase_dir() {
	printf '%s/phase%s' "$HERE" "$1"
}

phase_implemented() {
	[ -f "$(phase_dir "$1")/run.sh" ]
}

# The minimum file carries an SPDX header, so read the last non-comment line.
phase_minimum() {
	local file
	file="$(phase_dir "$1")/minimum"
	[ -f "$file" ] || return 1
	grep -vE '^[[:space:]]*(#|$)' "$file" | tail -n 1
}

expand_phases() {
	local spec="$1" item start end phase
	local -a result=()
	local IFS=','
	for item in $spec; do
		if [[ "$item" =~ ^([0-9]+)-([0-9]+)$ ]]; then
			start="${BASH_REMATCH[1]}"
			end="${BASH_REMATCH[2]}"
			if [ "$start" -gt "$end" ]; then
				printf 'run-all: bad phase range: %s\n' "$item" >&2
				return 2
			fi
			for ((phase = start; phase <= end; phase++)); do
				result+=("$phase")
			done
		elif [[ "$item" =~ ^[0-9]+$ ]]; then
			result+=("$item")
		else
			printf 'run-all: bad phase: %s\n' "$item" >&2
			return 2
		fi
	done
	printf '%s\n' "${result[@]}" | sort -n | uniq
}

selected_phases() {
	if [ -n "$PHASE_LIST" ]; then
		expand_phases "$PHASE_LIST"
		return
	fi
	case "$MODE" in
		fast)
			# The plan's fast layer: phases 0, 1, 2, 4, 6, 7. Run the ones
			# that are implemented now and report the rest as skipped; an
			# explicit --phase request stays strict.
			local phase
			for phase in 0 1 2 4 6 7; do
				if phase_implemented "$phase" && phase_minimum "$phase" >/dev/null; then
					printf '%s\n' "$phase"
				fi
			done
			;;
		vm) printf '3\n8\n' ;;
		live) printf '4\n5\n' ;;
	esac
}

show_inventory() {
	local -a files=()
	local file
	[ -f "$INVENTORY" ] && files+=("$INVENTORY")
	for file in "$HERE"/phase*/inventory.tsv; do
		[ -f "$file" ] && files+=("$file")
	done
	if [ "${#files[@]}" -eq 0 ]; then
		printf 'run-all: no inventory files found\n' >&2
		return 2
	fi
	python3 - "${files[@]}" <<'PY'
import sys
from collections import Counter

rows = {}
for path in sys.argv[1:]:
    with open(path, encoding="utf-8") as handle:
        for line in handle:
            if not line.strip() or line.startswith("#"):
                continue
            fields = line.rstrip("\n").split("\t")
            if fields[0] == "ID" or len(fields) < 3:
                continue
            rows[fields[0]] = (fields[1], fields[2])

counts = Counter((phase, group) for phase, group in rows.values())
print(f"{'phase':>5}  {'group':<8} {'implemented':>11}")
for (phase, group), count in sorted(counts.items(), key=lambda item: (int(item[0][0]), item[0][1])):
    print(f"{phase:>5}  {group:<8} {count:>11}")
print()
print(f"{'phase':>5}  {'implemented':>11}  {'planned':>7}  status")
planned = {0: 30, 1: 100, 2: 120, 3: 100, 4: 100, 5: 100, 6: 80, 7: 60, 8: 30}
per_phase = Counter()
for phase, _group in rows.values():
    per_phase[int(phase)] += 1
for phase in sorted(planned):
    actual = per_phase.get(phase, 0)
    status = "implemented" if actual else "not implemented"
    print(f"{phase:>5}  {actual:>11}  {planned[phase]:>7}  {status}")
print(f"\n{len(rows)} unique cases")
PY
}

run_phase_job() {
	local phase="$1" dir="$2" log rc=0 started elapsed
	log="$WORK/phase-$phase.log"
	: >"$log"
	started="$(now_ms)"
	set +e
	bash "$dir/run.sh" >"$log" 2>&1
	rc=$?
	set -e
	elapsed=$(( $(now_ms) - started ))
	printf '%s\n' "$rc" >"$WORK/phase-$phase.rc"
	printf '%s\n' "$elapsed" >"$WORK/phase-$phase.ms"
	return 0
}

print_phase() {
	local phase="$1" log rc=1 total failed skipped minimum executed elapsed
	log="$WORK/phase-$phase.log"
	if [ -f "$WORK/phase-$phase.rc" ]; then
		rc="$(cat "$WORK/phase-$phase.rc" 2>/dev/null || printf '1')"
	fi
	case "$rc" in
		''|*[!0-9]*) rc=1 ;;
	esac
	elapsed=0
	if [ -f "$WORK/phase-$phase.ms" ]; then
		elapsed="$(cat "$WORK/phase-$phase.ms" 2>/dev/null || printf '0')"
	fi
	case "$elapsed" in
		''|*[!0-9]*) elapsed=0 ;;
	esac
	printf '\n# phase %s\n' "$phase"
	if [ -f "$log" ]; then
		cat "$log"
	fi
	total="$(grep -cE '^(ok|not ok)( [0-9]+)? - ' "$log" || true)"
	failed="$(grep -cE '^not ok( [0-9]+)? - ' "$log" || true)"
	skipped="$(grep -cE '^(ok)( [0-9]+)? - .* # SKIP ' "$log" || true)"
	total="${total:-0}"
	failed="${failed:-0}"
	skipped="${skipped:-0}"
	executed=$((total - skipped))
	printf '# phase %s: %s cases, %s failed, %s skipped' "$phase" "$total" "$failed" "$skipped"
	if minimum="$(phase_minimum "$phase")"; then
		printf ' (minimum %s executed)' "$minimum"
		if [ "$executed" -lt "$minimum" ]; then
			printf ' UNDER MINIMUM
'
			if [ "$executed" -eq 0 ]; then
				printf '# phase %s executed no cases: a skipped phase cannot pass\n' "$phase"
			fi
			rc=1
		else
			printf '
'
		fi
	fi
	printf '# phase %s elapsed: %s\n' "$phase" "$(format_elapsed "$elapsed")"
	PHASE_TOTAL=$((PHASE_TOTAL + total))
	PHASE_FAILED=$((PHASE_FAILED + failed))
	[ "$rc" -eq 0 ] || PHASE_RC=1
}

if [ "$ACTION" = "inventory" ]; then
	show_inventory
	exit $?
fi

PHASES="$(selected_phases)"
if [ -z "$PHASES" ]; then
	printf 'run-all: no implemented phase selected\n' >&2
	exit 2
fi

if [ "$MODE" = "fast" ] && [ -z "$PHASE_LIST" ]; then
	for phase in 0 1 2 4 6 7; do
		if ! phase_implemented "$phase"; then
			printf '# phase %s not implemented yet; skipped\n' "$phase"
		elif ! phase_minimum "$phase" >/dev/null; then
			printf '# phase %s has no declared minimum yet; skipped\n' "$phase"
		fi
	done
fi

# Refuse unimplemented or undeclared phases before running anything: a silent
# pass would be worse than a clear refusal.
missing=()
while IFS= read -r phase; do
	[ -n "$phase" ] || continue
	if ! phase_implemented "$phase"; then
		missing+=("$phase (no run.sh)")
	elif ! phase_minimum "$phase" >/dev/null; then
		missing+=("$phase (no minimum)")
	fi
done <<<"$PHASES"
if [ "${#missing[@]}" -gt 0 ]; then
	printf 'run-all: phase(s) not ready: %s\n' "${missing[*]}" >&2
	printf 'run-all: a phase needs phase<N>/run.sh and phase<N>/minimum\n' >&2
	exit 2
fi

PATH="$HOME/.local/go/bin:$HOME/.local/node/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"
export PATH

if [ -z "$JOBS" ]; then
	JOBS="${TERALAB_TEST_JOBS:-}"
fi
if [ -z "$JOBS" ]; then
	if command -v nproc >/dev/null 2>&1; then
		JOBS="$(nproc)"
	else
		JOBS=4
	fi
	[ "$JOBS" -gt 5 ] && JOBS=5
fi
case "$JOBS" in
	''|*[!0-9]*) JOBS=1 ;;
esac
[ "$JOBS" -ge 1 ] || JOBS=1

base="${TERALAB_TEST_TMP:-${TMPDIR:-/tmp}}"
WORK="$(mktemp -d "$base/teralab-phase.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

PHASE_TOTAL=0
PHASE_FAILED=0
PHASE_RC=0
mapfile -t PHASE_ARRAY <<<"$PHASES"
PHASE_COUNT=0
for phase in "${PHASE_ARRAY[@]}"; do
	[ -n "$phase" ] && PHASE_COUNT=$((PHASE_COUNT + 1))
done
if [ "$PHASE_COUNT" -gt 1 ]; then
	# Phases already overlap, so keep each phase's own scripts serial. This
	# avoids a nested worker explosion while a phase's wall time is dominated
	# by its slowest group.
	INNER_JOBS=1
else
	INNER_JOBS="$JOBS"
fi
RUNNING_PHASES=0
for phase in "${PHASE_ARRAY[@]}"; do
	[ -n "$phase" ] || continue
	if [ "$RUNNING_PHASES" -ge "$JOBS" ]; then
		wait -n 2>/dev/null || true
		RUNNING_PHASES=$((RUNNING_PHASES - 1))
	fi
	(
		export TERALAB_TEST_JOBS="$INNER_JOBS"
		run_phase_job "$phase" "$(phase_dir "$phase")"
	) &
	RUNNING_PHASES=$((RUNNING_PHASES + 1))
done
wait || true
for phase in "${PHASE_ARRAY[@]}"; do
	[ -n "$phase" ] || continue
	print_phase "$phase"
done

printf '\n# summary: %s cases, %s failed across phase(s) %s\n' \
	"$PHASE_TOTAL" "$PHASE_FAILED" "$(printf '%s' "$PHASES" | tr '\n' ' ')"
printf '# total elapsed: %s\n' "$(format_elapsed "$(( $(now_ms) - SCRIPT_START_MS ))")"
if [ "$PHASE_RC" -ne 0 ] || [ "$PHASE_FAILED" -ne 0 ]; then
	printf 'run-all: FAILED\n' >&2
	exit 1
fi
printf 'run-all: PASS\n'
