// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Live capture half of the installed-host smoke suite.
//
// This module has no top-level execution. It is used by `ui/e2e/live.mjs`
// through `live-checks.mjs` against a real Apache/API/agent host, and by
// `tests/ci/live-mjs.test.mjs` against `tests/ci/mock-live-server.mjs`.
// Every dependency (transport, tools, clock, socket) is injectable so no unit
// test needs Wireshark, root, a GUI, or a live lab.
//
// Evidence returned here contains only booleans, counts, format names and
// short safe reason codes. It never carries capability tokens, launch codes,
// PKCE material, BPF strings, packet fields or pcapng bytes.

import { execFile } from 'node:child_process'
import { createHash, randomBytes } from 'node:crypto'
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises'
import os from 'node:os'
import path from 'node:path'
import { promisify } from 'node:util'
import WebSocket from 'ws'

const runProcess = promisify(execFile)

/** Network budgets for capture checks (milliseconds). */
export const CAPTURE_TIMEOUTS = Object.freeze({
  create: 15000,
  stream: 45000,
  wsHandshake: 15000,
  wsEnd: 30000,
  exchange: 15000,
  // Three sequential console phases (configure node 1, configure node 2,
  // ping on node 2); each gets its own bounded deadline so a slow prompt
  // cannot hang the live run, while a real echo reply normally takes seconds.
  traffic: 45000,
  tool: 30000
})

/** Stable terminal reasons from the versioned WebSocket event envelope. */
export const CAPTURE_END_REASONS = Object.freeze([
  'user', 'packet_limit', 'byte_limit', 'time_limit', 'node_stopped',
  'disconnect', 'backpressure', 'agent_shutdown', 'error'
])

/** The pcapng section header byte order magic (both byte orders). */
export const PCAPNG_MAGICS = Object.freeze(['0a0d0d0a', '0d0a0a0d'])

/** Default executable lookup, overridable for a host with tools off PATH. */
export function defaultTools(env = process.env) {
  return {
    dumpcap: env.TERALAB_DUMPCAP || '/usr/bin/dumpcap',
    tshark: env.TERALAB_TSHARK || '/usr/bin/tshark',
    capinfos: env.TERALAB_CAPINFOS || '/usr/bin/capinfos'
  }
}

/** Addresses assigned through the two VPCS consoles before generating ICMP. */
export const ICMP_ADDRESSES = Object.freeze({
  target: '10.10.10.1',
  source: '10.10.10.2'
})

/**
 * A disposable two-VPCS lab on one bridge. Node 1 is the capture target and
 * node 2 generates known ICMP traffic; each has one canonical interface. Both
 * nodes are explicitly addressed before the ping so a reply is guaranteed by
 * the lab itself, not by any DHCP or guest-image behaviour.
 */
export function captureLabBody(name) {
  return {
    name,
    nodes: [
      { id: '1', name: 'CAP1', type: 'vpcs', cpu: 1, ram: 128, interfaces: [{ id: 0, network_id: '0' }] },
      { id: '2', name: 'CAP2', type: 'vpcs', cpu: 1, ram: 128, interfaces: [{ id: 0, network_id: '0' }] }
    ],
    networks: [{ id: '0', name: 'CapNet', type: 'bridge' }]
  }
}

/** S256 challenge for a high-entropy local verifier (RFC 7636). */
export function s256Challenge(verifier) {
  return createHash('sha256').update(String(verifier), 'ascii').digest('base64url')
}

/** A fresh test-only PKCE proof. The verifier is never sent to the browser. */
export function desktopProof(random = randomBytes) {
  const verifier = random(32).toString('base64url')
  return {
    verifier,
    challenge: s256Challenge(verifier),
    launchId: `launch-${random(8).toString('hex')}`
  }
}

/**
 * Validate the pinned capture-creation response shape. Only safe fields are
 * returned; unknown extra fields are ignored but capabilities are remembered
 * by the caller through `client.rememberSecret`.
 */
export function parseCaptureInfo(info, index = 0) {
  if (!info || typeof info !== 'object') throw new Error('capture response is not an object')
  if (typeof info.id !== 'string' || !/^[0-9a-f]{32}$/.test(info.id)) {
    throw new Error('capture id is not 32 lowercase hex characters')
  }
  if (typeof info.token !== 'string' || info.token.length < 32) {
    throw new Error('capture response is missing the capability token')
  }
  if (info.expires_in !== 60) throw new Error(`unexpected capture expiry ${info.expires_in}`)
  if (info.format !== 'pcapng') throw new Error(`unexpected capture format ${info.format}`)
  if (info.interface_index !== index) {
    throw new Error(`capture interface index ${info.interface_index} != ${index}`)
  }
  if (info.stream_method !== 'POST' || info.stream_path !== '/capture/stream'
    || info.stream_header !== 'X-TeraLab-Capture-Token') {
    throw new Error('capture stream contract is incomplete')
  }
  if (typeof info.ws_path !== 'string' || info.ws_path !== '/ws/capture') {
    throw new Error('capture WebSocket path is missing')
  }
  if (info.subprotocol !== `teralab.capture.${info.token}`) {
    throw new Error('capture subprotocol does not bind the capability')
  }
  const limits = info.limits
  if (!limits || typeof limits.max_packets !== 'number' || typeof limits.max_bytes !== 'number'
    || typeof limits.max_seconds !== 'number' || typeof limits.snaplen !== 'number') {
    throw new Error('capture limits are missing')
  }
  return {
    id: info.id,
    token: info.token,
    expiresIn: info.expires_in,
    format: info.format,
    interfaceIndex: info.interface_index,
    streamPath: info.stream_path,
    streamHeader: info.stream_header,
    wsPath: info.ws_path,
    subprotocol: info.subprotocol,
    limits
  }
}

/**
 * Validate the helper-facing exchange result. It carries the one-shot raw
 * capability and stream parameters, but intentionally omits the browser-facing
 * ws fields and the interface index (the launch already pinned the interface).
 * A missing index therefore defaults to the expected one; a present but
 * different number is still rejected by parseCaptureInfo.
 */
export function parseExchangedInfo(info, index = 0) {
  const parsed = parseCaptureInfo({
    ...info,
    interface_index: typeof info?.interface_index === 'number' ? info.interface_index : index,
    ws_path: typeof info?.ws_path === 'string' ? info.ws_path : '/ws/capture',
    subprotocol: typeof info?.subprotocol === 'string'
      ? info.subprotocol : `teralab.capture.${info?.token}`
  }, index)
  return parsed
}

/** Normalize and validate the desktop creation response: no raw/WS capability. */
export function parseDesktopInfo(info) {
  if (!info || typeof info !== 'object') throw new Error('desktop capture response is not an object')
  if (typeof info.id !== 'string' || !/^[0-9a-f]{32}$/.test(info.id)) {
    throw new Error('desktop capture id is invalid')
  }
  if (typeof info.launch_id !== 'string' || info.launch_id === '') {
    throw new Error('desktop response is missing launch_id')
  }
  if (typeof info.launch_code !== 'string' || info.launch_code.length < 32) {
    throw new Error('desktop response is missing launch_code')
  }
  if (info.exchange_path !== '/api/v2/capture/desktop/exchange') {
    throw new Error('desktop exchange path is not the pinned public route')
  }
  for (const forbidden of ['token', 'ws_path', 'subprotocol', 'stream_path', 'stream_header']) {
    if (Object.hasOwn(info, forbidden)) {
      throw new Error(`desktop response must not expose ${forbidden}`)
    }
  }
  if (!info.limits || typeof info.limits.max_seconds !== 'number') {
    throw new Error('desktop response is missing effective limits')
  }
  return {
    id: info.id,
    launchId: info.launch_id,
    launchCode: info.launch_code,
    exchangePath: info.exchange_path,
    expiresIn: info.expires_in === 60,
    limits: info.limits
  }
}

/** True when a byte buffer starts with a pcapng section header magic. */
export function hasPcapngMagic(bytes) {
  const buffer = Buffer.isBuffer(bytes) ? bytes : Buffer.from(bytes || [])
  if (buffer.length < 4) return false
  return PCAPNG_MAGICS.includes(buffer.subarray(0, 4).toString('hex'))
}

/** Validate the bounded versioned text-event envelope. */
export function validateEvent(event) {
  if (!event || typeof event !== 'object' || Array.isArray(event)) {
    throw new Error('capture event is not an object')
  }
  if (event.v !== 1) throw new Error(`unexpected capture event version ${event.v}`)
  if (!['ready', 'packet', 'status', 'end', 'error'].includes(event.type)) {
    throw new Error(`unexpected capture event type ${event.type}`)
  }
  if (typeof event.id !== 'string' || !Number.isInteger(event.seq) || event.seq < 0) {
    throw new Error('capture event has no id/sequence')
  }
  if (!event.data || typeof event.data !== 'object') {
    throw new Error('capture event has no data object')
  }
  if (event.type === 'end' && !CAPTURE_END_REASONS.includes(event.data.reason)) {
    throw new Error(`unexpected end reason ${event.data.reason}`)
  }
  return event
}

/**
 * Validate the collected analyzer events. Returns counts only; no packet
 * field, timestamp or protocol name is copied into evidence.
 */
export function summarizeEvents(events, expectedEnd = null) {
  const parsed = events.map(validateEvent)
  const ready = parsed.filter((event) => event.type === 'ready')
  const packets = parsed.filter((event) => event.type === 'packet')
  const statuses = parsed.filter((event) => event.type === 'status')
  const ends = parsed.filter((event) => event.type === 'end')
  const errors = parsed.filter((event) => event.type === 'error')
  if (ready.length !== 1) throw new Error(`expected one ready event, got ${ready.length}`)
  if (packets.length === 0) throw new Error('no live packet events arrived')
  if (errors.length) throw new Error(`capture reported an error event (${errors.length})`)
  if (ends.length !== 1) throw new Error(`expected one end event, got ${ends.length}`)
  if (expectedEnd && ends[0].data.reason !== expectedEnd) {
    throw new Error(`end reason ${ends[0].data.reason} != ${expectedEnd}`)
  }
  return {
    packets: packets.length,
    statuses: statuses.length,
    endReason: ends[0].data.reason,
    complete: ends[0].data.complete === true
  }
}

/** POST /api/v2/labs/.../captures with the session+CSRF contract. */
export async function createCapture(client, labId, node = '1', index = 0, options = {}) {
  const result = await client.api('POST',
    `/labs/${labId}/nodes/${node}/interfaces/${index}/captures`, options)
  if (result.status !== 201) {
    throw new Error(`capture create returned ${result.status} ${client.safe(result.text.slice(0, 200))}`)
  }
  const data = result.data?.data || result.data
  const info = parseCaptureInfo(data, index)
  client.rememberSecret(info.token)
  return info
}

/** POST /api/v2/... desktop creation; returns no raw/WS capability. */
export async function createDesktopCapture(client, labId, proof, options = {}) {
  const body = {
    delivery: 'desktop',
    launch_id: proof.launchId,
    code_challenge: proof.challenge,
    code_challenge_method: 'S256',
    ...options
  }
  const result = await client.api('POST',
    `/labs/${labId}/nodes/1/interfaces/0/captures`, body)
  if (result.status !== 201) {
    throw new Error(`desktop capture create returned ${result.status} ${client.safe(result.text.slice(0, 200))}`)
  }
  const data = result.data?.data || result.data
  const info = parseDesktopInfo(data)
  info.launchId = proof.launchId
  info.codeVerifier = proof.verifier
  client.rememberSecret(info.launchCode)
  return info
}

/**
 * The narrow public code+PKCE exchange. It deliberately uses `client.fetch`
 * without the session cookie or CSRF header: the short-lived proof is the only
 * authorization artifact, exactly as the helper performs it.
 */
export async function exchangeDesktopCode(client, info, { fetchImpl, statusOnly = false } = {}) {
  const response = await (fetchImpl || client.fetch)(`${client.base}${info.exchangePath}`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({
      launch_id: info.launchId,
      launch_code: info.launchCode,
      code_verifier: info.codeVerifier
    })
  })
  if (statusOnly) return response.status
  const text = await response.text()
  if (!response.ok) {
    throw new Error(`desktop exchange returned ${response.status} ${client.safe(text.slice(0, 200))}`)
  }
  let data = null
  try { data = text ? JSON.parse(text) : null } catch {}
  const body = data?.data || data
  if (!body || typeof body.token !== 'string' || body.token.length < 32) {
    throw new Error('desktop exchange did not return a raw capability')
  }
  client.rememberSecret(body.token)
  return parseExchangedInfo(body, 0)
}

/** POST the raw stream to a temporary pcapng file and validate its headers. */
export async function streamPcapng(client, info, destination, {
  fetchImpl, timeoutMs = CAPTURE_TIMEOUTS.stream, onOpen
} = {}) {
  const response = await (fetchImpl || client.fetch)(`${client.base}${info.streamPath}`, {
    method: info.streamMethod || 'POST',
    headers: { [info.streamHeader]: info.token, Accept: 'application/x-pcapng' },
    signal: AbortSignal.timeout(timeoutMs)
  })
  if (!response.ok) {
    throw new Error(`capture stream returned ${response.status}`)
  }
  const contentType = response.headers.get('content-type') || ''
  if (!/application\/x-pcapng/i.test(contentType)) {
    throw new Error(`unexpected capture content-type ${contentType}`)
  }
  const cacheControl = response.headers.get('cache-control') || ''
  if (!/no-store/i.test(cacheControl)) throw new Error('capture stream is cacheable')
  if (response.headers.get('content-length') !== null) {
    throw new Error('capture stream declares a Content-Length')
  }
  // The 200 headers mean the authorized capture has started. Generate traffic
  // or issue a stop here, before reading to EOF; reading first would wait for
  // a capture that has no packets in flight.
  if (typeof onOpen === 'function') await onOpen()
  // Consume incrementally: reading the stream (rather than response.buffer())
  // proves the proxy forwards bytes before the upstream closes the body.
  const chunks = []
  let bytes = 0
  for await (const part of response.body) {
    const buffer = Buffer.from(part)
    if (buffer.length === 0) continue
    chunks.push(buffer)
    bytes += buffer.length
  }
  if (bytes === 0) throw new Error('capture stream was empty')
  const body = Buffer.concat(chunks)
  if (!hasPcapngMagic(body)) throw new Error('capture stream is not pcapng')
  await writeFile(destination, body, { mode: 0o600 })
  return { bytes, chunks: chunks.length, format: 'pcapng', noStore: true, uncompressed: true }
}

/**
 * Pin the documented curl/helper flow: POST /capture/stream with exactly one
 * X-TeraLab-Capture-Token header and no Origin at all. The raw endpoint applies
 * the Origin allowlist only when an Origin is present, unlike the WebSocket.
 * Returns the normal stream result plus a boolean for safe evidence.
 */
export async function streamWithoutOrigin(client, info, destination, options = {}) {
  const requests = []
  const recordingFetch = async (url, init = {}) => {
    requests.push({
      url: String(url),
      method: String(init.method || 'GET').toUpperCase(),
      headers: { ...(init.headers || {}) }
    })
    return (options.fetchImpl || client.fetch)(url, init)
  }
  const stream = await streamPcapng(client, info, destination, {
    ...options,
    fetchImpl: recordingFetch
  })
  if (requests.length !== 1) throw new Error('raw stream did not issue exactly one request')
  const request = requests[0]
  if (!request.url.endsWith(info.streamPath)) throw new Error('raw stream used an unexpected path')
  if (request.method !== 'POST') throw new Error('raw stream must be POST')
  const names = Object.keys(request.headers)
  if (names.some((name) => name.toLowerCase() === 'origin')) {
    throw new Error('raw stream request included an Origin header')
  }
  const tokenNames = names.filter((name) => name.toLowerCase() === info.streamHeader.toLowerCase())
  if (tokenNames.length !== 1) {
    throw new Error('raw stream must carry exactly one capability header')
  }
  if (request.headers[tokenNames[0]] !== info.token) {
    throw new Error('raw stream token header does not match the capability')
  }
  return { ...stream, noOriginAccepted: true }
}

/**
 * Validate a saved pcapng with capinfos and tshark -n -r. Tool functions can be
 * injected; the default implementation execs the binaries with no shell.
 */
export async function validatePcapng(file, {
  capinfos,
  tshark,
  timeoutMs = CAPTURE_TIMEOUTS.tool,
  requireIcmp = false
} = {}) {
  const bytes = await readFile(file)
  if (!hasPcapngMagic(bytes)) throw new Error('saved capture is not pcapng')
  let capinfosResult
  let tsharkResult
  if (typeof capinfos === 'function') {
    capinfosResult = await capinfos(file)
  } else {
    const { stdout } = await runProcess(capinfos || defaultTools().capinfos, [file], { timeout: timeoutMs })
    const match = /(?:Number of packets:|Packets:)\s*(\d+)/i.exec(stdout)
    capinfosResult = { packets: match ? Number(match[1]) : 0, ok: Boolean(match) }
  }
  if (!capinfosResult || capinfosResult.ok === false || !(capinfosResult.packets > 0)) {
    throw new Error('capinfos did not report any packets')
  }
  if (typeof tshark === 'function') {
    tsharkResult = await tshark(file)
  } else {
    const { stdout } = await runProcess(tshark || defaultTools().tshark,
      ['-n', '-r', file], { timeout: timeoutMs })
    tsharkResult = { lines: stdout.split('\n').filter((line) => line.trim() !== '').length, icmp: /ICMP/i.test(stdout) }
  }
  if (!tsharkResult || !(tsharkResult.lines > 0)) {
    throw new Error('tshark -n -r did not dissect any frames')
  }
  if (requireIcmp && tsharkResult.icmp !== true) {
    throw new Error('tshark did not find the expected ICMP traffic')
  }
  return { packets: capinfosResult.packets, dissected: tsharkResult.lines, icmp: tsharkResult.icmp === true }
}

/**
 * Open the browser capture WebSocket, accumulate exact binary pcapng frames
 * and versioned text events, and wait for the terminal end event.
 */
export async function collectBrowserCapture(client, info, {
  WebSocketImpl = WebSocket,
  timeoutMs = CAPTURE_TIMEOUTS.wsEnd,
  handshakeTimeout = CAPTURE_TIMEOUTS.wsHandshake,
  expectedEnd = null,
  onOpen,
  onEvent
} = {}) {
  const url = new URL(info.wsPath, client.base)
  url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:'
  url.search = ''
  const socket = new WebSocketImpl(url, [info.subprotocol], {
    origin: client.base,
    handshakeTimeout
  })
  const frames = []
  const events = []
  try {
    await new Promise((resolve, reject) => {
      // Serialise caller work (traffic generation, an event-driven stop) so
      // the result is not returned before it has actually completed. The
      // terminal end/error event settles the promise; a following socket
      // close (1016 in the deployed agent) must not overwrite that outcome.
      let pending = Promise.resolve()
      let settled = false
      const queue = (work) => {
        pending = pending.then(work).catch((error) => {
          finish(error)
          throw error
        })
      }
      const finish = (error) => {
        if (settled) return
        settled = true
        clearTimeout(timer)
        if (error) reject(error)
        else pending.then(resolve, reject)
      }
      const timer = setTimeout(
        () => finish(new Error('capture WebSocket timed out')),
        timeoutMs
      )
      socket.on('open', () => {
        if (typeof onOpen === 'function') queue(() => onOpen())
      })
      socket.on('message', (data, isBinary) => {
        if (isBinary === true) {
          frames.push(Buffer.from(data))
          return
        }
        let event
        try { event = JSON.parse(data.toString()) } catch { return finish(new Error('capture event is not JSON')) }
        try {
          const validated = validateEvent(event)
          events.push(validated)
          if (typeof onEvent === 'function') queue(() => onEvent(validated))
          if (validated.type === 'end' || validated.type === 'error') finish()
        } catch (error) { finish(error) }
      })
      socket.on('error', (error) => finish(error))
      socket.on('close', () => finish(new Error('capture WebSocket closed before the end event')))
    })
  } finally {
    try { socket.close() } catch {}
  }
  const binary = Buffer.concat(frames)
  if (!hasPcapngMagic(binary)) throw new Error('WebSocket binary frames are not pcapng')
  const summary = summarizeEvents(events, expectedEnd)
  return {
    bytes: binary.length,
    binaryFrames: frames.length,
    format: 'pcapng',
    ...summary
  }
}

/** True once a command has been echoed and the VPCS prompt returned. */
function hasPromptAfter(text, command) {
  const at = text.lastIndexOf(command)
  return at >= 0 && />/.test(text.slice(at + command.length))
}

/**
 * True only for an actual echo reply, never for a "Request timeout" line.
 * VPCS 0.5b2 prints `10.10.10.1 icmp_seq=1 ttl=64 time=1.234 ms`; older
 * builds print `N bytes from ...` / `Reply from ...`. Both are accepted, but
 * the address must be on the same line as the reply evidence.
 */
export function hasEchoReply(text, address) {
  const escaped = address.replace(/\./g, '\\.')
  const reply = new RegExp(
    `(?:${escaped}\\s+icmp_seq=\\d+\\s+ttl=\\d+`
    + `|\\d+\\s+bytes\\s+from\\s+${escaped}`
    + `|reply\\s+from\\s+${escaped}`
    + `|icmp\\s+echo\\s+reply[^\\n]*${escaped})`,
    'i'
  )
  return text.split(/\r?\n/).some((line) =>
    !/request\s+timeout|timeout\s+for\s+icmp_seq/i.test(line) && reply.test(line))
}

/** Open a short-lived VPCS console through the normal capability contract. */
async function openVpcsConsole(client, labId, node, WebSocketImpl, timeoutMs) {
  const info = (await client.call('POST', `/labs/${labId}/nodes/${node}/console`)).data
  const token = typeof info?.token === 'string' ? info.token : ''
  if (!token) throw new Error(`VPCS console for node ${node} has no capability token`)
  client.rememberSecret(token)
  const url = new URL(info.ws_path || '/ws/console', client.base)
  url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:'
  url.search = ''
  return new WebSocketImpl(url, [`teralab.console.${token}`], {
    origin: client.base,
    handshakeTimeout: timeoutMs
  })
}

/** Wait for an event (prompt/reply) instead of sleeping a fixed interval. */
function waitForSocket(socket, timeoutMs, label, onMessage) {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error(`${label} timed out`)), timeoutMs)
    const finish = (error) => { clearTimeout(timer); if (error) reject(error); else resolve() }
    socket.on('message', (data) => {
      try { if (onMessage(data.toString())) finish() } catch (error) { finish(error) }
    })
    socket.on('error', (error) => finish(error))
    socket.on('close', () => finish(new Error(`${label} closed before it completed`)))
  })
}

/**
 * Address both VPCS nodes and generate a known ICMP request from node 2 to
 * node 1. Each step is event-driven and bounded; only an explicit echo reply
 * succeeds, so a "Request timeout for icmp_seq" line can never be mistaken
 * for traffic. The `sendPing` injection keeps mock tests deterministic.
 */
export async function generateIcmpTraffic(client, labId, {
  WebSocketImpl = WebSocket,
  timeoutMs = CAPTURE_TIMEOUTS.traffic,
  sendPing,
  repeat = 1
} = {}) {
  const pings = Math.min(5, Math.max(1, Math.trunc(Number(repeat) || 1)))
  if (typeof sendPing === 'function') {
    const result = await sendPing(client, labId)
    return { matched: result?.icmp !== false, via: result?.via || 'injected' }
  }

  const target = ICMP_ADDRESSES.target
  const source = ICMP_ADDRESSES.source

  // One session per node. Console capabilities are not consumed on use and
  // live for 60s, so opening a third session per burst can trip the agent's
  // per-node pending cap. Node 2 addresses itself AND pings in this session.
  const targetConsole = await openVpcsConsole(client, labId, '1', WebSocketImpl, timeoutMs)
  try {
    let text = ''
    let sent = false
    await waitForSocket(targetConsole, timeoutMs, 'VPCS console for node 1 configuration',
      (chunk) => {
        text += chunk
        if (!sent && /VPCS/i.test(text) && />/.test(text)) {
          sent = true
          targetConsole.send(`ip ${target}\r`)
        } else if (sent && hasPromptAfter(text, `ip ${target}`)) {
          return true
        }
        return false
      })
  } finally {
    try { targetConsole.close() } catch {}
  }

  const sourceConsole = await openVpcsConsole(client, labId, '2', WebSocketImpl, timeoutMs)
  try {
    let text = ''
    let addressed = false
    let pinged = false
    await waitForSocket(sourceConsole, timeoutMs, 'ICMP console (no echo reply)',
      (chunk) => {
        text += chunk
        if (!addressed && /VPCS/i.test(text) && />/.test(text)) {
          addressed = true
          sourceConsole.send(`ip ${source}\r`)
          return false
        }
        if (addressed && !pinged && hasPromptAfter(text, `ip ${source}`)) {
          pinged = true
          // One console session carries several requests; the extra ICMP
          // frames make a small packet limit terminate while traffic is live.
          sourceConsole.send(Array.from({ length: pings }, () => `ping ${target}\r`).join(''))
          return false
        }
        return pinged && hasEchoReply(text, target)
      })
  } finally {
    try { sourceConsole.close() } catch {}
  }
  return {
    matched: true,
    via: 'console',
    configuredNodes: 2,
    consoleSessions: 2,
    replies: 1,
    pings
  }
}

/** Explicit DELETE stop; an already-ended capture answers 404. */
export async function stopCapture(client, labId, captureId, node = '1', index = 0) {
  const result = await client.api('DELETE',
    `/labs/${labId}/nodes/${node}/interfaces/${index}/captures/${captureId}`)
  if (!result.response.ok && result.status !== 404) {
    throw new Error(`capture stop returned ${result.status}`)
  }
  return { accepted: result.response.ok, alreadyEnded: result.status === 404 }
}

/** Count owned capture processes without including command lines in evidence. */
export async function processSnapshot({ exec = runProcess, timeoutMs = 5000 } = {}) {
  const snapshot = {}
  for (const name of ['dumpcap', 'tshark']) {
    try {
      const { stdout } = await exec('pgrep', ['-x', name], { timeout: timeoutMs })
      snapshot[name] = stdout.split('\n').filter((line) => /^\d+$/.test(line.trim())).length
    } catch (error) {
      // pgrep exits 1 when there are no matches; any other error is unknown.
      snapshot[name] = error?.code === 1 ? 0 : null
    }
  }
  return snapshot
}

/**
 * Assert no dumpcap/TShark process survived a stop/wipe and that the temporary
 * capture directory is gone. Only counts are reported.
 */
export async function assertCleanup(before, after, tempDir, { exec, timeoutMs } = {}) {
  const finalSnapshot = after || await processSnapshot({ exec, timeoutMs })
  const leftovers = []
  for (const name of ['dumpcap', 'tshark']) {
    if (typeof before?.[name] !== 'number' || typeof finalSnapshot[name] !== 'number') {
      throw new Error(`could not count ${name} processes`)
    }
    if (finalSnapshot[name] > before[name]) leftovers.push(name)
  }
  if (leftovers.length) throw new Error(`capture processes survived cleanup: ${leftovers.join(', ')}`)
  let tempFiles = 0
  try {
    const entries = await readdirCount(tempDir)
    tempFiles = entries
  } catch (error) {
    if (error?.code !== 'ENOENT') throw error
  }
  if (tempFiles !== 0) throw new Error('temporary capture files survived cleanup')
  return { dumpcap: finalSnapshot.dumpcap, tshark: finalSnapshot.tshark, tempFiles }
}

async function readdirCount(directory) {
  const { readdir } = await import('node:fs/promises')
  const entries = await readdir(directory)
  return entries.length
}

/** Create a private temporary directory outside the repository. */
export function captureTempDir(root = os.tmpdir()) {
  return mkdtemp(path.join(root, 'teralab-live-capture-'))
}

/** Remove a capture temp directory; safe to call twice. */
export async function removeCaptureTempDir(directory) {
  if (directory) await rm(directory, { recursive: true, force: true })
}

/**
 * Run the five live capture scenarios against a running disposable lab. The
 * caller owns the lab lifecycle and must call `finishCaptureChecks` after the
 * lab is stopped and wiped, so process/temp-file cleanup is asserted at the
 * right point.
 */
export async function runLiveCaptureChecks(client, labId, {
  tempRoot,
  tools = defaultTools(),
  fetchImpl,
  WebSocketImpl,
  exec,
  sendPing,
  timeouts = CAPTURE_TIMEOUTS
} = {}) {
  const directory = await captureTempDir(tempRoot)
  const before = await processSnapshot({ exec })
  const detail = {
    raw: {},
    browser: {},
    desktop: {},
    traffic: {},
    cleanup: {}
  }
  try {
    // Traffic must overlap an active capture. Every scenario opens its stream
    // or socket first, then drives ICMP from the VPCS console. Raw streams use
    // dumpcap's packet autostop (an immediate DELETE can race the capture path
    // and yield a header-only pcapng); the browser user-stop case waits for a
    // packet/status event before issuing its explicit DELETE.
    const trafficDuring = (options = {}) => generateIcmpTraffic(client, labId, {
      WebSocketImpl, timeoutMs: timeouts.traffic, sendPing, ...options
    })
    const trafficSummary = (result) => ({
      matched: result?.matched === true,
      pings: result?.pings ?? 1,
      consoleSessions: result?.consoleSessions ?? 0,
      via: result?.via === 'console' ? 'console' : 'injected'
    })

    // 1. Raw HTTP stream: dumpcap's own packet autostop ends the stream. An
    // immediate DELETE races the capture path and can yield a header-only
    // pcapng, so no stop request is issued here.
    const raw = await createCapture(client, labId, '1', 0, {
      capture_filter: 'icmp',
      max_packets: 4,
      max_seconds: 15
    })
    const rawFile = path.join(directory, 'raw.pcapng')
    let rawTraffic = null
    const stream = await streamWithoutOrigin(client, raw, rawFile, {
      fetchImpl,
      timeoutMs: timeouts.stream,
      onOpen: async () => { rawTraffic = await trafficDuring({ repeat: 3 }) }
    })
    const validated = await validatePcapng(rawFile, {
      capinfos: tools.capinfos,
      tshark: tools.tshark,
      timeoutMs: timeouts.tool,
      requireIcmp: trafficSummary(rawTraffic).matched
    })
    detail.raw = {
      created: true,
      streamed: true,
      format: stream.format,
      bytes: stream.bytes,
      chunks: stream.chunks,
      packets: validated.packets,
      dissected: validated.dissected,
      trafficMatched: validated.icmp,
      noOriginAccepted: stream.noOriginAccepted,
      noStore: stream.noStore,
      uncompressed: stream.uncompressed,
      autostopped: true
    }
    detail.traffic.raw = trafficSummary(rawTraffic)

    // 2. Browser analyzer with an automatic packet limit: three pings (six
    // ICMP frames on the tap) exceed max_packets while the socket is open.
    const limited = await createCapture(client, labId, '1', 0, {
      max_packets: 3,
      max_seconds: 30
    })
    let limitTraffic = null
    const limitedResult = await collectBrowserCapture(client, limited, {
      WebSocketImpl,
      timeoutMs: timeouts.wsEnd,
      expectedEnd: 'packet_limit',
      onOpen: async () => { limitTraffic = await trafficDuring({ repeat: 3 }) }
    })
    detail.browser.limit = {
      packets: limitedResult.packets,
      statuses: limitedResult.statuses,
      bytes: limitedResult.bytes,
      binaryFrames: limitedResult.binaryFrames,
      endReason: limitedResult.endReason,
      complete: limitedResult.complete,
      format: limitedResult.format
    }
    detail.traffic.limit = trafficSummary(limitTraffic)

    // 3. Browser analyzer with traffic and an explicit user stop.
    const clean = await createCapture(client, labId, '1', 0, {
      max_packets: 1000,
      max_seconds: 60
    })
    let stopTraffic = null
    let cleanStop = null
    let capturedBeforeStop = 0
    const cleanResult = await collectBrowserCapture(client, clean, {
      WebSocketImpl,
      timeoutMs: timeouts.wsEnd,
      expectedEnd: 'user',
      onOpen: async () => { stopTraffic = await trafficDuring({ repeat: 3 }) },
      onEvent: async (event) => {
        if (cleanStop !== null) return
        const captured = Number(event.data?.captured ?? event.data?.count ?? 0)
        // A packet event proves frames were dissected; a status event proves
        // dumpcap counted them. Either is enough to stop deterministically.
        if (event.type === 'packet' || (event.type === 'status' && captured > 0)) {
          capturedBeforeStop = Math.max(capturedBeforeStop, event.type === 'packet' ? 1 : captured)
          cleanStop = await stopCapture(client, labId, clean.id)
        }
      }
    })
    detail.browser.stop = {
      packets: cleanResult.packets,
      bytes: cleanResult.bytes,
      endReason: cleanResult.endReason,
      complete: cleanResult.complete,
      format: cleanResult.format,
      stopped: cleanStop?.accepted === true,
      capturedBeforeStop
    }
    detail.traffic.stop = trafficSummary(stopTraffic)

    // 4. Desktop launch code + S256 exchange, then one-shot raw stream. Its
    // capture also ends by packet autostop, not by a racing DELETE.
    const proof = desktopProof()
    const desktop = await createDesktopCapture(client, labId, proof, {
      capture_filter: 'icmp', max_packets: 4, max_seconds: 15
    })
    const exchanged = await exchangeDesktopCode(client, desktop, { fetchImpl })
    const exchangeFile = path.join(directory, 'exchange.pcapng')
    let desktopTraffic = null
    const exchangeStream = await streamPcapng(client, exchanged, exchangeFile, {
      fetchImpl,
      timeoutMs: timeouts.stream,
      onOpen: async () => { desktopTraffic = await trafficDuring({ repeat: 3 }) }
    })
    const exchangeValidation = await validatePcapng(exchangeFile, {
      capinfos: tools.capinfos,
      tshark: tools.tshark,
      timeoutMs: timeouts.tool,
      requireIcmp: trafficSummary(desktopTraffic).matched
    })
    const replayStatus = await exchangeDesktopCode(client, desktop, { fetchImpl, statusOnly: true })
    const badProof = desktopProof()
    const badDesktop = await createDesktopCapture(client, labId, badProof, { max_packets: 10 })
    const badStatus = await exchangeDesktopCode(client, {
      ...badDesktop,
      codeVerifier: desktopProof().verifier,
      launchCode: badDesktop.launchCode
    }, { fetchImpl, statusOnly: true })
    detail.traffic.desktop = trafficSummary(desktopTraffic)
    detail.desktop = {
      created: true,
      noBrowserCapability: true,
      exchanged: true,
      streamed: true,
      bytes: exchangeStream.bytes,
      packets: exchangeValidation.packets,
      format: exchangeStream.format,
      autostopped: true,
      replayRejected: replayStatus >= 400,
      badProofRejected: badStatus >= 400
    }
    return { detail, directory, before }
  } catch (error) {
    await removeCaptureTempDir(directory).catch(() => {})
    throw error
  }
}

/** Assert capture processes and temp files are gone after stop/wipe. */
export async function finishCaptureChecks({ directory, before, exec, timeoutMs }) {
  await removeCaptureTempDir(directory)
  return assertCleanup(before, null, directory, { exec, timeoutMs })
}
