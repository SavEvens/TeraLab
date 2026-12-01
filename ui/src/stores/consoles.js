// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { reactive } from 'vue'
import { api, consoleWsPath } from '../api'

export const consoleState = reactive({
  tabs: [],
  active: null
})

let nextId = 1

// Opening and refreshing are coalesced per tab. The agent allows only five
// pending capabilities per node, so a repeated click must join the request that
// is already in flight instead of allocating another token.
const pendingOpens = new Map()
const pendingRefreshes = new Map()

function tabKey(labId, nodeId) {
  return `${labId}\u0000${nodeId}`
}

function findTab(labId, nodeId) {
  return consoleState.tabs.find((tab) => tab.nodeId === nodeId && tab.labId === labId)
}

// Apply one complete capability response. Every field the connection needs is
// replaced together, so a refreshed VNC password can never be paired with a
// stale telnet path (or the reverse). The capability itself is only ever held
// in memory and sent as a WebSocket subprotocol; it never enters a URL or log.
function applyCapability(tab, data) {
  tab.kind = data.kind
  tab.token = typeof data.token === 'string' ? data.token : ''
  tab.wsPath = consoleWsPath(data.ws_path)
  tab.password = data.password || ''
  tab.generation += 1
}

export async function openConsole(labId, node, name) {
  // Check before the API call: activating an existing tab must never allocate
  // and discard a pending capability.
  const existing = findTab(labId, node.id)
  if (existing) {
    consoleState.active = existing.id
    return existing
  }

  const key = tabKey(labId, node.id)
  if (pendingOpens.has(key)) {
    const pending = await pendingOpens.get(key)
    if (pending) consoleState.active = pending.id
    return pending
  }

  const request = (async () => {
    const payload = await api.labNodeConsole(labId, node.id)
    // A concurrent open can finish between the check above and this response;
    // never add a second tab or throw away a fresh capability.
    const raced = findTab(labId, node.id)
    if (raced) {
      consoleState.active = raced.id
      return raced
    }
    const tab = {
      id: nextId++,
      labId,
      nodeId: node.id,
      name: name || node.name || node.id,
      kind: '',
      token: '',
      wsPath: '',
      password: '',
      generation: 0,
      refreshing: false,
      refreshError: ''
    }
    applyCapability(tab, payload.data)
    consoleState.tabs.push(tab)
    consoleState.active = tab.id
    return tab
  })()

  pendingOpens.set(key, request)
  try {
    return await request
  } finally {
    pendingOpens.delete(key)
  }
}

// Replace the tab's capability for an explicit Reconnect. The generation
// increments only on success, so the connection pane reconnects exactly once
// with the new credentials. While one request is in flight every caller shares
// it.
export function refreshConsole(id) {
  const tab = consoleState.tabs.find((candidate) => candidate.id === id)
  if (!tab) return Promise.reject(new Error('Console tab is closed'))
  if (pendingRefreshes.has(id)) return pendingRefreshes.get(id)

  tab.refreshing = true
  tab.refreshError = ''

  const request = api.labNodeConsole(tab.labId, tab.nodeId)
    .then((payload) => {
      // The tab may have been closed while the request was in flight. Drop the
      // capability rather than resurrecting a tab the user deliberately closed.
      if (!consoleState.tabs.includes(tab)) return tab
      applyCapability(tab, payload.data)
      tab.refreshing = false
      tab.refreshError = ''
      return tab
    })
    .catch((error) => {
      if (consoleState.tabs.includes(tab)) {
        tab.refreshing = false
        tab.refreshError = error?.message || 'Console capability request failed'
      }
      throw error
    })
    .finally(() => {
      pendingRefreshes.delete(id)
    })

  pendingRefreshes.set(id, request)
  return request
}

export function closeConsole(id) {
  const index = consoleState.tabs.findIndex((tab) => tab.id === id)
  if (index >= 0) consoleState.tabs.splice(index, 1)
  if (consoleState.active === id) {
    consoleState.active = consoleState.tabs[0]?.id ?? null
  }
}

export function activateConsole(id) {
  consoleState.active = id
}
