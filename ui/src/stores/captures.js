// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { reactive } from 'vue'
import { api, captureSubprotocol, captureWsPath, wsUrl } from '../api'

// Packet records are informative, not authoritative: keep only a bounded,
// text-only projection. The raw pcapng bytes are collected separately for the
// browser export and are never parsed here.
export const CAPTURE_PACKET_LIMIT = 500
export const CAPTURE_BYTE_LIMIT = 32 * 1024 * 1024
const MAX_TREE_NODES = 120
const MAX_TREE_DEPTH = 4
const MAX_HEX_CHARS = 8192
const MAX_TEXT_CHARS = 512

export const captureState = reactive({
  tabs: [],
  active: null
})

let nextId = 1
let createSocket = (url, protocols) => new WebSocket(url, protocols)

// Tests inject a deterministic socket without changing the production path.
export function setCaptureSocketFactory(factory) {
  createSocket = typeof factory === 'function' ? factory : (url, protocols) => new WebSocket(url, protocols)
}

const EVENT_TYPES = new Set(['ready', 'packet', 'status', 'end', 'error'])
const CLEAN_END_REASONS = new Set(['user', 'packet_limit', 'byte_limit', 'time_limit'])

function safeText(value, max = MAX_TEXT_CHARS) {
  if (typeof value !== 'string' && typeof value !== 'number') return ''
  return String(value).replace(/[\u0000-\u001f\u007f]/g, ' ').slice(0, max)
}

function safeCount(value) {
  const number = Number(value)
  return Number.isFinite(number) && number >= 0 ? Math.floor(number) : 0
}

function normalizeTree(raw, budget) {
  const result = []
  if (!Array.isArray(raw)) return result
  // A depth-first walk that appends children after their parent keeps the
  // rendered order intact while still bounding the total node count.
  const walk = (entries, depth, target) => {
    if (depth > MAX_TREE_DEPTH || budget.count >= MAX_TREE_NODES) return
    for (const entry of entries) {
      if (!entry || typeof entry !== 'object' || budget.count >= MAX_TREE_NODES) return
      const field = safeText(entry.field, 128)
      const label = safeText(entry.label, 256)
      if (!field && !label) continue
      budget.count += 1
      const node = { field, label, children: [] }
      target.push(node)
      if (Array.isArray(entry.children)) walk(entry.children, depth + 1, node.children)
    }
  }
  walk(raw, 0, result)
  return result
}

function normalizeHex(raw) {
  if (typeof raw !== 'string') return ''
  // TShark hex is plain ASCII; strip everything else before it reaches the
  // renderer. Markup-like packet strings never become HTML.
  return raw.replace(/[^0-9a-fA-F]/g, '').toUpperCase().slice(0, MAX_HEX_CHARS)
}

function normalizePacket(data) {
  if (!data || typeof data !== 'object') return null
  const number = Number(data.number)
  if (!Number.isFinite(number) || number < 0) return null
  const summary = data.summary && typeof data.summary === 'object' ? data.summary : {}
  return {
    number: Math.floor(number),
    timestamp: safeText(data.timestamp, 64),
    length: safeCount(data.length),
    summary: {
      source: safeText(summary.source, 128),
      destination: safeText(summary.destination, 128),
      protocol: safeText(summary.protocol, 64),
      info: safeText(summary.info, MAX_TEXT_CHARS)
    },
    tree: normalizeTree(data.tree, { count: 0 }),
    hex: normalizeHex(data.hex)
  }
}

function packetBytes(packet) {
  return 200 + packet.summary.info.length + packet.hex.length + packet.tree.length * 80
}

const schedule = typeof requestAnimationFrame === 'function'
  ? (callback) => requestAnimationFrame(callback)
  : (callback) => setTimeout(callback, 16)

function flushPackets(tab) {
  if (!tab.pending.length) return
  // Count each packet exactly once as it enters the ring. Re-summing all
  // retained packets on every flush made the byte total grow across flushes
  // and evicted far more packets than the advertised bounds allow.
  for (const packet of tab.pending) {
    tab.packets.push(packet)
    tab.packetBytes += packetBytes(packet)
  }
  tab.pending.length = 0
  while (tab.packets.length > CAPTURE_PACKET_LIMIT || tab.packetBytes > CAPTURE_BYTE_LIMIT) {
    const removed = tab.packets.shift()
    tab.packetBytes -= packetBytes(removed)
  }
}

function queuePacket(tab, packet) {
  tab.totalPackets += 1
  tab.pending.push(packet)
  if (!tab.flushQueued) {
    tab.flushQueued = true
    schedule(() => {
      tab.flushQueued = false
      flushPackets(tab)
    })
  }
}

function appendBinary(tab, data) {
  let bytes = null
  if (data instanceof ArrayBuffer) bytes = new Uint8Array(data)
  else if (ArrayBuffer.isView(data)) bytes = new Uint8Array(data.buffer, data.byteOffset, data.byteLength)
  if (!bytes) return
  const maximum = safeCount(tab.limits?.max_bytes) || 16777216
  const take = Math.min(Math.max(0, maximum - tab.exportBytes), bytes.length)
  if (take > 0) {
    // Copy out of the frame buffer: browsers may detach it after onmessage.
    tab.exportParts.push(bytes.slice(0, take).slice())
    tab.exportBytes += take
  }
  if (take < bytes.length) {
    tab.exportTruncated = true
    tab.partial = true
    tab.error = 'Export reached the negotiated byte limit. This capture is partial.'
  }
}

function applyEvent(tab, event) {
  if (!event || typeof event !== 'object' || event.v !== 1 || !EVENT_TYPES.has(event.type)) {
    tab.rejectedEvents += 1
    return
  }
  const data = event.data && typeof event.data === 'object' ? event.data : {}
  if (event.type === 'ready') {
    tab.format = safeText(data.format, 32) || 'pcapng'
    tab.interfaceIndex = safeCount(data.interface_index ?? tab.interfaceIndex)
    if (data.limits && typeof data.limits === 'object') {
      tab.limits = {
        max_packets: safeCount(data.limits.max_packets) || tab.limits.max_packets,
        max_bytes: safeCount(data.limits.max_bytes) || tab.limits.max_bytes,
        max_seconds: safeCount(data.limits.max_seconds) || tab.limits.max_seconds,
        snaplen: safeCount(data.limits.snaplen)
      }
    }
    tab.state = 'live'
    return
  }
  if (event.type === 'packet') {
    const packet = normalizePacket(data)
    if (!packet) {
      tab.rejectedPackets += 1
      return
    }
    queuePacket(tab, packet)
    return
  }
  if (event.type === 'status') {
    tab.captured = safeCount(data.captured)
    tab.displayed = safeCount(data.displayed)
    tab.dropped = safeCount(data.dropped)
    tab.bytes = safeCount(data.bytes)
    tab.state = tab.ended ? tab.state : (safeText(data.state, 32) || 'live')
    return
  }
  if (event.type === 'end') {
    tab.ended = true
    tab.endReason = safeText(data.reason, 32) || 'disconnect'
    tab.complete = data.complete === true
    tab.partial = !tab.complete || !CLEAN_END_REASONS.has(tab.endReason) || tab.exportTruncated
    tab.state = tab.partial ? 'partial' : 'stopped'
    return
  }
  if (event.type === 'error') {
    tab.ended = true
    tab.error = safeText(data.message, MAX_TEXT_CHARS) || safeText(data.code, 64) || 'Capture error'
    tab.errorCode = safeText(data.code, 64)
    tab.partial = true
    tab.state = 'error'
  }
}

function handleMessage(tab, event) {
  if (tab.ended || tab.socket === null) return
  const payload = event?.data
  if (typeof payload === 'string') {
    try {
      applyEvent(tab, JSON.parse(payload))
    } catch {
      tab.rejectedEvents += 1
    }
    return
  }
  appendBinary(tab, payload)
}

function handleClose(tab) {
  if (tab.socket === null) return
  tab.socket = null
  // A capability is consumed by exactly one connection. It is discarded even
  // on an unexpected close; no delayed or automatic reconnect replays it.
  tab.token = ''
  if (!tab.ended) {
    tab.ended = true
    tab.endReason = 'disconnect'
    tab.complete = false
    tab.partial = true
    tab.state = 'partial'
    tab.error = 'Capture disconnected before a clean end event. Start a new capture to continue.'
  }
}

function newTab({ labId, nodeId, labName, nodeName, index, label, data }) {
  return {
    id: nextId++,
    labId,
    nodeId,
    labName: safeText(labName, 64),
    nodeName: safeText(nodeName, 64),
    index,
    label: safeText(label, 64),
    name: `${safeText(nodeName, 64) || nodeId} · ${safeText(label, 64) || index}`,
    captureId: safeText(data.id, 64),
    token: typeof data.token === 'string' ? data.token : '',
    wsPath: captureWsPath(data.ws_path),
    subprotocol: captureSubprotocol(data.token),
    format: safeText(data.format, 32) || 'pcapng',
    limits: {
      max_packets: safeCount(data.limits?.max_packets) || 100000,
      max_bytes: safeCount(data.limits?.max_bytes) || 16777216,
      max_seconds: safeCount(data.limits?.max_seconds) || 300,
      snaplen: safeCount(data.limits?.snaplen)
    },
    packets: [],
    pending: [],
    packetBytes: 0,
    totalPackets: 0,
    captured: 0,
    displayed: 0,
    dropped: 0,
    bytes: 0,
    rejectedPackets: 0,
    rejectedEvents: 0,
    state: 'connecting',
    ended: false,
    complete: false,
    partial: false,
    endReason: '',
    error: '',
    errorCode: '',
    selected: null,
    socket: null,
    flushQueued: false,
    exportParts: [],
    exportBytes: 0,
    exportTruncated: false
  }
}

// One API creation consumes one browser capability. Opening the same
// interface again deliberately creates a new session; there is no token replay
// and no automatic reconnect on a failed or interrupted socket.
export async function startCapture({ labId, nodeId, labName, nodeName, index, label, options = {} }) {
  const response = await api.createCapture(labId, nodeId, index, options)
  const data = response?.data || {}
  const subprotocol = captureSubprotocol(data.token)
  const captureId = String(data.id || '')
  const cleanupServerCapture = async () => {
    if (!captureId) return
    try { await api.deleteCapture(labId, nodeId, index, captureId) } catch {}
  }
  if (!data.ws_path || !subprotocol) {
    await cleanupServerCapture()
    throw new Error('The capture response did not include a browser capability')
  }
  const tab = newTab({ labId, nodeId, labName, nodeName, index, label, data })
  tab.subprotocol = subprotocol
  const previousActive = captureState.active
  let tracked = null
  let inserted = false
  try {
    const socket = createSocket(wsUrl(tab.wsPath), [subprotocol])
    captureState.tabs.push(tab)
    inserted = true
    // Every mutation after insertion must go through the reactive proxy: writing
    // to the raw object bypasses Vue and leaves the analyzer view frozen at
    // "connecting" while the store quietly accumulates packets.
    tracked = captureState.tabs[captureState.tabs.length - 1]
    captureState.active = tracked.id
    tracked.socket = socket
    socket.binaryType = 'arraybuffer'
    socket.onmessage = (event) => handleMessage(tracked, event)
    socket.onerror = () => {
      if (!tracked.ended && !tracked.error) {
        tracked.error = 'Capture connection failed. Start a new capture to retry.'
      }
    }
    socket.onclose = () => handleClose(tracked)
    return tracked
  } catch (exception) {
    if (inserted && tracked) {
      const position = captureState.tabs.indexOf(tracked)
      if (position >= 0) captureState.tabs.splice(position, 1)
      if (captureState.active === tracked.id) captureState.active = previousActive
    }
    await cleanupServerCapture()
    throw exception instanceof Error ? exception : new Error('Could not open the capture connection')
  }
}

export function clearCapture(id) {
  const tab = captureState.tabs.find((candidate) => candidate.id === id)
  if (!tab) return
  tab.packets = []
  tab.pending = []
  tab.packetBytes = 0
  tab.totalPackets = 0
  tab.captured = 0
  tab.displayed = 0
  tab.dropped = 0
  tab.bytes = 0
  tab.selected = null
}

export function stopCapture(id) {
  const tab = captureState.tabs.find((candidate) => candidate.id === id)
  if (!tab) return
  // Mark the user stop before closing: a synchronous onclose must not turn an
  // intentional stop into a partial/disconnected session.
  if (!tab.ended) {
    tab.ended = true
    tab.endReason = 'user'
    tab.complete = true
    tab.partial = tab.exportTruncated
    tab.state = tab.partial ? 'partial' : 'stopped'
    tab.error = ''
  }
  if (tab.socket) {
    try { tab.socket.close(1000, 'user stop') } catch {}
    tab.socket = null
  }
  tab.token = ''
}

export function removeCapture(id) {
  stopCapture(id)
  const index = captureState.tabs.findIndex((tab) => tab.id === id)
  if (index < 0) return
  const tab = captureState.tabs[index]
  tab.packets = []
  tab.pending = []
  tab.exportParts = []
  tab.exportBytes = 0
  tab.token = ''
  captureState.tabs.splice(index, 1)
  if (captureState.active === id) {
    captureState.active = captureState.tabs[0]?.id ?? null
  }
}

export function activateCapture(id) {
  captureState.active = id
}

export function closeAllCaptures() {
  for (const tab of [...captureState.tabs]) {
    stopCapture(tab.id)
    tab.packets = []
    tab.pending = []
    tab.exportParts = []
    tab.exportBytes = 0
    tab.token = ''
    tab.subprotocol = ''
    tab.wsPath = ''
  }
  captureState.tabs.splice(0, captureState.tabs.length)
  captureState.active = null
}

function slug(value) {
  return String(value || '')
    .replace(/[^A-Za-z0-9._-]+/g, '-')
    .replace(/\.{2,}/g, '-')
    .replace(/^[.-]+|[.-]+$/g, '')
    .slice(0, 64) || 'capture'
}

export function captureFilename(tab, now = new Date()) {
  const stamp = now.toISOString().replace(/[:.]/g, '-')
  return `${slug(tab.labName)}-${slug(tab.nodeName)}-${slug(tab.label)}-${stamp}.pcapng`
}

export function exportCapture(id) {
  const tab = captureState.tabs.find((candidate) => candidate.id === id)
  if (!tab) return null
  const blob = new Blob(tab.exportParts, { type: 'application/x-pcapng' })
  return {
    blob,
    filename: captureFilename(tab),
    partial: tab.partial || tab.exportTruncated || (!tab.ended && tab.exportBytes > 0)
  }
}
