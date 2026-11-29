#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Build tests/ci/inventory.tsv from the phase inventory fragments. The phase
# fragments are the source of truth; this file is the published aggregate.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OUT="${TERALAB_INVENTORY_OUT:-$HERE/inventory.tsv}"
{
	printf '# SPDX-License-Identifier: AGPL-3.0-or-later\n'
	printf '# Copyright (C) 2026 TeraLab contributors\n'
	printf 'ID\tphase\tgroup\ttitle\tlayer\truntime\trequirement\tmutation\towner\n'
	{
		for fragment in "$HERE"/phase*/inventory.tsv; do
			[ -f "$fragment" ] || continue
			grep -vE '^(ID|#|$)' "$fragment" || true
		done
	} | awk -F'\t' 'NF >= 9 && !seen[$1]++' | sort -t $'\t' -k2,2n -k1,1
} > "$OUT.tmp"
mv "$OUT.tmp" "$OUT"
