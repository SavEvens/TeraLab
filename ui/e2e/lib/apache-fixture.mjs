// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

const NODE_ORIGIN_X = 120
const NODE_ORIGIN_Y = 120
const NODE_STEP_X = 240

/** Disposable Apache E2E engine-node fixture with deterministic placement. */
export function apacheNode(id, name, type, extra = {}) {
  const numericId = Number(id)
  const slot = Number.isFinite(numericId) && numericId > 0 ? Math.trunc(numericId) - 1 : 0
  return {
    id: String(id),
    name,
    type,
    cpu: 1,
    ram: 512,
    left: NODE_ORIGIN_X + slot * NODE_STEP_X,
    top: NODE_ORIGIN_Y,
    interfaces: [{ id: 0, network_id: '0' }],
    ...extra
  }
}
