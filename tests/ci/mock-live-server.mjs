// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Mock `/api/v2` + console WebSocket server for the live-harness tests.
//
// It reproduces the response shapes the live smoke depends on (health,
// version, UI document, setup, login, auth/me, templates, images, labs,
// lifecycle, console) and can be switched into a failure mode per endpoint.
// It is a test tool only: it binds 127.0.0.1 on an ephemeral port, uses
// synthetic tokens, and records every request for assertions.
//
// Control:
//   * `startMockLiveServer({ modes })` - per-instance modes (tests).
//   * `TERALAB_MOCK_LIVE_MODES='{"health":"500"}'` - startup modes (CLI).
//   * `?mock=health:500,start:timeout` on any request - that request only.
//
// The WebSocket half implements the small RFC 6455 subset the `ws` client
// needs (handshake, subprotocol echo, text frames, close) so the mock has no
// runtime dependency and can run from `tests/ci` without `npm install`.

import { createHash } from 'node:crypto'
import { createServer } from 'node:http'
import { pathToFileURL } from 'node:url'

const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'

/** Per-server defaults; every branch has a distinct observable mode. */
export const DEFAULT_MODES = Object.freeze({
  health: 'ok', // ok | version-mismatch | non-json | 500 | timeout | bad-time | skew
  version: 'ok', // ok | mismatch | wrong-product | 500
  ui: 'ok', // ok | 500 | non-html | missing-headers | no-app
  setup: 'closed', // closed | notfound | accepted | 401 | 409 | 422
  login: 'ok', // ok | 401 | 429 | missing-csrf | secure-cookie | no-cookie | echo | dual-legacy-first | dual-current-first | legacy-only
  me: 'ok', // ok | 401 | wrong-user | no-csrf | non-admin
  templates: 'ok', // ok | missing-ids | not-array | too-few | 500
  images: 'ok', // ok | not-array | 500
  labs: 'ok', // ok | not-array | 500
  create: 'ok', // ok | invalid | no-id | duplicate | 500
  start: 'immediate', // immediate | timeout | error
  nodePollsBeforeReady: 0,
  labRead: 'ok', // ok | missing-network
  stop: 'ok', // ok | error
  delete: 'ok', // ok | error
  purge: 'ok', // ok | error | noop
  trash: 'ok', // ok | not-array
  console: 'ok', // ok | no-token | 403 | expired | 500 | capacity
  consoleCapacity: 100, // simulated agent MaxPendingPerNode (tokens are not consumed)
  ws: 'ok', // ok | fail | no-banner | chunked | wrong-protocol | close
  pingReply: 'reply', // reply | timeout (mock VPCS console ping response)
  capture: 'ok', // ok | 500 | 403 | bad-shape | no-token
  desktop: 'ok', // ok | 500 | no-code | bad-proof
  exchange: 'ok', // ok | 500 | bad-proof | replay
  exchangeIndex: 'omit', // omit | match | wrong (the real exchange omits it)
  stream: 'ok', // ok | bad-magic | 500 | no-token
  streamHold: 'auto', // auto | until-stop (keep the body open until DELETE)
  wsCapture: 'ok', // ok | wrong-protocol | no-events | bad-event | no-token
  wsCaptureClose: 'never', // never | after-end | before-end | after-error
  capturePackets: 3, // number of synthetic packet events before the end event
  captureEndReason: 'packet_limit', // end reason emitted by the mock WS
  mcp: 'ok', // ok | fail

  csrf: 'enforce', // enforce | ignore
  auth: 'enforce', // enforce | open
  delays: {}
})

const TEMPLATE_IDS = [
  'vpcs',
  'frr-ospf',
  'frr-bgp',
  ...Array.from({ length: 45 }, (_, index) => `mock-template-${index + 1}`)
]

const SECURITY_HEADERS = {
  'Content-Security-Policy': "default-src 'self'",
  'X-Frame-Options': 'DENY',
  'X-Content-Type-Options': 'nosniff',
  'Referrer-Policy': 'no-referrer'
}

const UI_HTML = '<!doctype html><html><head><title>TeraLab</title></head>'
  + '<body><div id="app"></div><script type="module" src="/ui/assets/app.js"></script></body></html>'

/** Parse the TERALAB_MOCK_LIVE_MODES environment value. */
export function parseMockModes(raw) {
  if (raw === undefined || raw === null || raw === '') return {}
  const value = typeof raw === 'string' ? JSON.parse(raw) : raw
  if (!value || typeof value !== 'object' || Array.isArray(value)) {
    throw new Error('TERALAB_MOCK_LIVE_MODES must be a JSON object')
  }
  return value
}

/** Parse the per-request `?mock=key:value,key:value` override. */
export function parseQueryModes(searchParams) {
  const raw = searchParams.get('mock')
  if (!raw) return {}
  const modes = {}
  for (const part of raw.split(',')) {
    const separator = part.indexOf(':')
    if (separator <= 0) continue
    const key = part.slice(0, separator).trim()
    const value = part.slice(separator + 1).trim()
    modes[key] = (key === 'nodePollsBeforeReady' || key === 'capturePackets') ? Number(value) : value
  }
  return modes
}

function cookieValue(request, name) {
  const header = String(request.headers.cookie || '')
  for (const piece of header.split(';')) {
    const trimmed = piece.trim()
    if (trimmed.startsWith(`${name}=`)) return trimmed.slice(name.length + 1)
  }
  return ''
}

function readBody(request) {
  return new Promise((resolve) => {
    let data = ''
    request.on('data', (chunk) => { data += chunk })
    request.on('end', () => resolve(data))
    request.on('error', () => resolve(''))
  })
}

function wsAccept(key) {
  return createHash('sha1').update(key + WS_GUID).digest('base64')
}

function wsDataFrame(payload, opcode = 0x1) {
  const bytes = Buffer.isBuffer(payload) ? payload : Buffer.from(String(payload), 'utf8')
  const flag = 0x80 | opcode
  if (bytes.length < 126) {
    return Buffer.concat([Buffer.from([flag, bytes.length]), bytes])
  }
  if (bytes.length < 65536) {
    const header = Buffer.alloc(4)
    header[0] = flag
    header[1] = 126
    header.writeUInt16BE(bytes.length, 2)
    return Buffer.concat([header, bytes])
  }
  const header = Buffer.alloc(10)
  header[0] = flag
  header[1] = 127
  header.writeBigUInt64BE(BigInt(bytes.length), 2)
  return Buffer.concat([header, bytes])
}

function wsFrame(text) {
  return wsDataFrame(text, 0x1)
}

/** Decode the small masked text frames a `ws` client sends to the mock console. */
function decodeWsText(chunk) {
  if (!Buffer.isBuffer(chunk) || chunk.length < 2) return ''
  const opcode = chunk[0] & 0x0f
  if (opcode !== 0x1) return ''
  let length = chunk[1] & 0x7f
  let offset = 2
  if (length === 126) {
    if (chunk.length < 4) return ''
    length = chunk.readUInt16BE(2)
    offset = 4
  } else if (length === 127) {
    if (chunk.length < 10) return ''
    length = Number(chunk.readBigUInt64BE(2))
    offset = 10
  }
  if ((chunk[1] & 0x80) === 0 || chunk.length < offset + 4 + length) return ''
  const mask = chunk.subarray(offset, offset + 4)
  const payload = Buffer.from(chunk.subarray(offset + 4, offset + 4 + length))
  for (let index = 0; index < payload.length; index += 1) {
    payload[index] ^= mask[index % 4]
  }
  return payload.toString('utf8')
}

/** A small synthetic pcapng section header plus one fake enhanced packet block. */
function syntheticPcapng() {
  const section = Buffer.from('0a0d0d0a1c0000004d3c2b1a01000000ffffffffffffffff0800000055534800000000', 'hex')
  const block = Buffer.from('06000000240000000000000000000000000000000400000004000000deadbeef24000000', 'hex')
  return Buffer.concat([section, block])
}

function syntheticCaptureId(next) {
  return String(next).padStart(8, '0').padEnd(32, 'a')
}

function captureLimits(body) {
  return {
    max_packets: Number(body?.max_packets) || 100000,
    max_bytes: Number(body?.max_bytes) || 16777216,
    max_seconds: Number(body?.max_seconds) || 300,
    snaplen: Number(body?.snaplen) || 0
  }
}

/** The mock emits at most `capturePackets` events, so a smaller limit ends it. */
function captureEndReasonFor(limits) {
  const max = Number(limits?.max_packets) || 100000
  return max <= 3 ? 'packet_limit' : 'user'
}

function desktopChallenge(verifier) {
  return createHash('sha256').update(String(verifier), 'ascii').digest('base64url')
}

/**
 * Start a mock live server.
 *
 * @param {{
 *   host?: string,
 *   port?: number,
 *   version?: string,
 *   modes?: Record<string, unknown>,
 *   env?: Record<string, string | undefined>
 * }} options
 */
export async function startMockLiveServer({
  host = '127.0.0.1',
  port = 0,
  version = '1.6.0-mock',
  modes = {},
  env = process.env
} = {}) {
  const effective = {
    ...DEFAULT_MODES,
    ...parseMockModes(env.TERALAB_MOCK_LIVE_MODES),
    ...modes
  }

  const state = {
    labs: new Map(),
    trash: new Map(),
    sessions: new Map(),
    consoleTokens: new Set(),
    consoleNode: '',
    consoleTokensByNode: new Map(),
    captureTokens: new Set(),
    captureEndReasons: new Map(),
    captureLimits: new Map(),
    captureIds: new Map(),
    activeStreams: new Map(),
    launches: new Map(),
    mcpTokens: new Map(),
    nextLab: 1,
    nextSession: 1,
    nextToken: 1,
    nextCapture: 1,
    nextMcpToken: 1
  }
  const requests = []
  const sockets = new Set()
  const timers = new Set()

  let baseUrl = ''

  function later(callback, ms) {
    const timer = setTimeout(() => {
      timers.delete(timer)
      callback()
    }, ms)
    timers.add(timer)
    return timer
  }

  async function delayFor(requestModes, key) {
    const delays = { ...effective.delays, ...(requestModes.delays || {}) }
    const ms = delays[key] ?? (requestModes[key] === 'timeout' ? 5000 : 0)
    if (ms > 0) await new Promise((resolve) => later(resolve, ms))
  }

  function send(res, entry, status, payload, headers = {}) {
    entry.status = status
    if (res.destroyed || res.writableEnded) return
    const isText = typeof payload === 'string'
    const body = payload === undefined ? '' : isText ? payload : JSON.stringify(payload)
    res.writeHead(status, {
      'Content-Type': isText ? 'text/plain; charset=utf-8' : 'application/json',
      ...headers
    })
    res.end(body)
  }

  function setSessionCookie(res, session, { mode = 'ok', secure = false } = {}) {
    const base = `Max-Age=3600`
    const current = `teralab_session=${session.id}; Path=/; HttpOnly; SameSite=Lax; ${base}`
    const currentHeader = secure ? `${current}; Secure` : current
    const legacy = `unetlab_session=${session.id}; Path=/api/; HttpOnly; SameSite=Lax; ${base}`
    if (mode === 'legacy-only') {
      res.setHeader('Set-Cookie', legacy)
      return
    }
    if (mode === 'dual-legacy-first') {
      res.setHeader('Set-Cookie', [legacy, currentHeader])
      return
    }
    if (mode === 'dual-current-first') {
      res.setHeader('Set-Cookie', [currentHeader, legacy])
      return
    }
    res.setHeader('Set-Cookie', currentHeader)
  }

  function sessionFor(request) {
    return state.sessions.get(cookieValue(request, 'teralab_session')) || null
  }

  function requireSession(request, res, entry, requestModes) {
    if (requestModes.auth === 'open') {
      entry.session = 'open'
      return { id: 'open', csrf: '', user: { id: 'u0', username: 'open', role: 'admin' } }
    }
    const session = sessionFor(request)
    if (!session) {
      send(res, entry, 401, { error: 'Authentication required.' })
      return null
    }
    entry.session = session.id
    return session
  }

  function requireCsrf(request, res, entry, requestModes, session) {
    if (requestModes.csrf === 'ignore') return true
    if (request.headers['x-csrf-token'] !== session.csrf) {
      send(res, entry, 403, { error: 'Invalid CSRF token.' })
      return false
    }
    return true
  }

  function nodeState(lab, requestModes) {
    const before = Number(requestModes.nodePollsBeforeReady ?? 0)
    if (!lab.running) return { state: 'stopped', ready: false }
    if (requestModes.start === 'timeout') return { state: 'starting', ready: false }
    if (lab.polls > before) return { state: 'running', ready: true }
    return { state: 'starting', ready: false }
  }

  const server = createServer(async (request, response) => {
    const url = new URL(request.url, baseUrl || 'http://127.0.0.1')
    const bodyText = await readBody(request)
    const requestModes = { ...effective, ...parseQueryModes(url.searchParams) }
    let body = null
    if (bodyText !== '') {
      try { body = JSON.parse(bodyText) } catch { body = bodyText }
    }
    const entry = {
      method: request.method,
      path: url.pathname,
      search: url.search,
      headers: request.headers,
      body,
      status: null,
      at: Date.now()
    }
    requests.push(entry)

    const method = request.method || 'GET'
    const pathname = url.pathname

    try {
      if (method === 'GET' && pathname === '/api/v2/health') {
        await delayFor(requestModes, 'health')
        const mode = requestModes.health
        if (mode === '500') return send(response, entry, 500, { error: 'Database unavailable.' })
        if (mode === 'non-json') return send(response, entry, 200, 'not json')
        const payload = {
          status: 'ok',
          version: mode === 'version-mismatch' ? '0.0.1-mock' : version,
          php: '8.4.0-mock',
          time: Math.floor(Date.now() / 1000)
        }
        if (mode === 'bad-time') payload.time = 'not-a-unix-timestamp'
        if (mode === 'skew') payload.time -= 3600
        return send(response, entry, 200, payload)
      }

      if (method === 'GET' && pathname === '/api/v2/version') {
        const mode = requestModes.version
        if (mode === '500') return send(response, entry, 500, { error: 'Version unavailable.' })
        return send(response, entry, 200, {
          product: mode === 'wrong-product' ? 'NotTeraLab' : 'TeraLab',
          version: mode === 'mismatch' ? '9.9.9-mock' : version,
          license: 'AGPL-3.0-or-later',
          source: 'https://example.invalid/teralab',
          warranty: 'NO WARRANTY',
          components: []
        })
      }

      if (method === 'GET' && (pathname === '/ui/' || pathname === '/ui/login')) {
        const mode = requestModes.ui
        if (mode === '500') return send(response, entry, 500, { error: 'UI unavailable.' })
        if (mode === 'non-html') return send(response, entry, 200, { html: UI_HTML })
        const headers = { ...SECURITY_HEADERS }
        if (mode === 'missing-headers') delete headers['X-Frame-Options']
        const html = mode === 'no-app' ? '<!doctype html><html><body>TeraLab</body></html>' : UI_HTML
        return send(response, entry, 200, html, {
          'Content-Type': 'text/html; charset=utf-8',
          ...headers
        })
      }

      if (method === 'POST' && pathname === '/api/v2/setup') {
        const mode = requestModes.setup
        if (mode === 'accepted' || mode === 'open') return send(response, entry, 200, { status: 'success' })
        if (mode === 'notfound') return send(response, entry, 404, { error: 'Not found.' })
        if (mode === '401') return send(response, entry, 401, { error: 'Authentication required.' })
        if (mode === '409') return send(response, entry, 409, { error: 'Setup has already been completed.' })
        if (mode === '422') return send(response, entry, 422, { error: 'setup_token is required.' })
        return send(response, entry, 403, { error: 'Setup has already been completed.' })
      }

      if (method === 'POST' && pathname === '/api/v2/auth/login') {
        const mode = requestModes.login
        const username = typeof body?.username === 'string' ? body.username : ''
        const password = typeof body?.password === 'string' ? body.password : ''
        if (mode === '401') return send(response, entry, 401, { error: 'Invalid credentials.' })
        if (mode === 'echo') {
          return send(response, entry, 401, {
            error: `Invalid credentials for ${username}/${password}`
          })
        }
        if (mode === '429') {
          return send(response, entry, 429, { error: 'Too many attempts.' }, { 'Retry-After': '30' })
        }
        if (username === '' || password === '') {
          return send(response, entry, 422, { error: 'username and password are required.' })
        }
        const session = {
          id: `mock-session-${state.nextSession++}`,
          csrf: `mock-csrf-${state.nextToken++}`,
          user: { id: 'u1', username, role: 'admin' }
        }
        state.sessions.set(session.id, session)
        const payload = { status: 'success', user: session.user, expires_in: 3600 }
        if (mode !== 'missing-csrf') payload.csrf_token = session.csrf
        if (mode !== 'no-cookie') {
          setSessionCookie(response, session, {
            mode,
            secure: mode === 'secure-cookie'
          })
        }
        return send(response, entry, 200, payload)
      }

      if (method === 'GET' && pathname === '/api/v2/auth/me') {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (requestModes.me === '401') {
          return send(response, entry, 401, { error: 'Authentication required.' })
        }
        const user = requestModes.me === 'wrong-user'
          ? { id: 'u2', username: 'not-admin', role: 'admin' }
          : requestModes.me === 'non-admin'
            ? { ...session.user, role: 'user' }
            : session.user
        session.csrf = `mock-csrf-${state.nextToken++}`
        const payload = { user }
        if (requestModes.me !== 'no-csrf') payload.csrf_token = session.csrf
        return send(response, entry, 200, payload)
      }

      if (method === 'POST' && pathname === '/api/v2/system/tokens') {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        const id = `mock-mcp-token-${state.nextMcpToken++}`
        const token = `tl_mock_${id}_synthetic`
        state.mcpTokens.set(id, token)
        return send(response, entry, 201, {
          status: 'success',
          data: { id, name: body?.name ?? 'mock', token, scopes: body?.scopes ?? ['read', 'write'] }
        })
      }

      let tokenParams = matchPath(pathname, '/api/v2/system/tokens/:id')
      if (method === 'DELETE' && tokenParams) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        state.mcpTokens.delete(tokenParams.id)
        return send(response, entry, 200, { status: 'success' })
      }

      if (method === 'POST' && pathname === '/mcp') {
        const authorization = String(request.headers.authorization || '')
        const match = /^Bearer\s+([^\s]+)$/i.exec(authorization)
        const token = match ? match[1] : ''
        let active = false
        for (const issued of state.mcpTokens.values()) {
          if (issued === token) active = true
        }
        if (!active) return send(response, entry, 401, { status: 'error', message: 'Invalid or expired API token.' })
        if (requestModes.mcp === 'fail') return send(response, entry, 500, { status: 'error', message: 'MCP unavailable.' })
        const rpcId = body?.id ?? 1
        const rpcMethod = body?.method
        if (rpcMethod === 'server/discover') {
          return send(response, entry, 200, {
            jsonrpc: '2.0',
            id: rpcId,
            result: { supportedVersions: ['2026-07-28'] }
          })
        }
        if (rpcMethod === 'tools/list') {
          return send(response, entry, 200, {
            jsonrpc: '2.0',
            id: rpcId,
            result: { tools: [{ name: 'list_labs' }] }
          })
        }
        if (rpcMethod === 'resources/list') {
          return send(response, entry, 200, {
            jsonrpc: '2.0',
            id: rpcId,
            result: { resources: [{ uri: 'teralab://server/info' }] }
          })
        }
        if (rpcMethod === 'resources/read') {
          return send(response, entry, 200, {
            jsonrpc: '2.0',
            id: rpcId,
            result: {
              contents: [{
                uri: body?.params?.uri,
                text: JSON.stringify({ mcpProtocolVersion: '2026-07-28' })
              }]
            }
          })
        }
        if (rpcMethod === 'tools/call') {
          const name = body?.params?.name
          if (name === 'list_labs') {
            return send(response, entry, 200, {
              jsonrpc: '2.0',
              id: rpcId,
              result: { structuredContent: { ok: true, data: [] } }
            })
          }
          return send(response, entry, 200, {
            jsonrpc: '2.0',
            id: rpcId,
            result: { isError: true, structuredContent: { ok: false } }
          })
        }
        return send(response, entry, 404, { jsonrpc: '2.0', id: rpcId, error: { code: -32601, message: 'Unknown method.' } })
      }

      if (method === 'GET' && pathname === '/api/v2/templates') {
        if (!requireSession(request, response, entry, requestModes)) return
        const mode = requestModes.templates
        if (mode === '500') return send(response, entry, 500, { error: 'Template store unavailable.' })
        if (mode === 'not-array') {
          return send(response, entry, 200, { data: { templates: TEMPLATE_IDS } })
        }
        let ids = TEMPLATE_IDS
        if (mode === 'missing-ids') ids = TEMPLATE_IDS.filter((id) => id !== 'frr-bgp')
        if (mode === 'too-few') ids = TEMPLATE_IDS.slice(0, 3)
        return send(response, entry, 200, { data: ids.map((id) => ({ id, name: id })) })
      }

      if (method === 'GET' && pathname === '/api/v2/images') {
        if (!requireSession(request, response, entry, requestModes)) return
        if (requestModes.images === '500') {
          return send(response, entry, 500, { error: 'Image store unavailable.' })
        }
        if (requestModes.images === 'not-array') {
          return send(response, entry, 200, { data: { images: [] } })
        }
        return send(response, entry, 200, {
          data: [{ id: 'mock-image-1', name: 'mock-image.qcow2', type: 'qcow2' }]
        })
      }

      if (method === 'GET' && pathname === '/api/v2/labs') {
        if (!requireSession(request, response, entry, requestModes)) return
        if (requestModes.labs === '500') {
          return send(response, entry, 500, { error: 'Lab store unavailable.' })
        }
        if (requestModes.labs === 'not-array') {
          return send(response, entry, 200, { data: { labs: [] } })
        }
        const labs = [...state.labs.values()].map((lab) => ({
          id: lab.id,
          name: lab.name,
          running: Boolean(lab.running)
        }))
        return send(response, entry, 200, { data: labs })
      }

      if (method === 'POST' && pathname === '/api/v2/labs') {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        const mode = requestModes.create
        if (mode === '500') return send(response, entry, 500, { error: 'Lab create failed.' })
        if (mode === 'invalid') return send(response, entry, 422, { error: 'name is required.' })
        if (mode === 'no-id') {
          return send(response, entry, 201, { status: 'success', data: { name: body?.name ?? null } })
        }
        const name = typeof body?.name === 'string' ? body.name : ''
        const duplicate = [...state.labs.values()].some((lab) => lab.name === name)
        if (mode === 'duplicate' || duplicate) {
          return send(response, entry, 409, { error: 'A lab with that name already exists.' })
        }
        const lab = {
          id: `lab-${state.nextLab++}`,
          name,
          nodes: Array.isArray(body?.nodes) ? body.nodes : [],
          networks: Array.isArray(body?.networks) ? body.networks : [],
          running: false,
          polls: 0
        }
        state.labs.set(lab.id, lab)
        return send(response, entry, 201, { status: 'success', data: lab })
      }

      let params = matchPath(pathname, '/api/v2/labs/:id/start')
      if (method === 'POST' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        const lab = state.labs.get(params.id)
        if (!lab) return send(response, entry, 404, { error: 'Lab not found.' })
        if (requestModes.start === 'error') {
          return send(response, entry, 500, { error: 'Lab start failed.' })
        }
        lab.running = true
        lab.polls = 0
        return send(response, entry, 202, {
          status: 'success',
          job_id: 'mock-job-start',
          data: { lab_id: lab.id }
        })
      }

      params = matchPath(pathname, '/api/v2/labs/:id/stop')
      if (method === 'POST' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        const lab = state.labs.get(params.id)
        if (!lab) return send(response, entry, 404, { error: 'Lab not found.' })
        if (requestModes.stop === 'error') {
          return send(response, entry, 500, { error: 'Lab stop failed.' })
        }
        lab.running = false
        return send(response, entry, 200, { status: 'success', job_id: 'mock-job-stop' })
      }

      params = matchPath(pathname, '/api/v2/labs/:id/nodes')
      if (method === 'GET' && params) {
        if (!requireSession(request, response, entry, requestModes)) return
        const lab = state.labs.get(params.id)
        if (!lab) return send(response, entry, 404, { error: 'Lab not found.' })
        lab.polls += 1
        const status = nodeState(lab, requestModes)
        return send(response, entry, 200, {
          data: {
            lab_id: lab.id,
            nodes: [{
              node_id: '1',
              agent_id: `${lab.id}-1`,
              name: 'PC1',
              type: 'vpcs',
              state: status.state,
              ready: status.ready,
              last_activity: null
            }]
          }
        })
      }

      params = matchPath(pathname, '/api/v2/labs/:id/nodes/:node/console')
      if (method === 'POST' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        if (!state.labs.get(params.id)) return send(response, entry, 404, { error: 'Lab not found.' })
        state.consoleNode = params.node
        entry.node = params.node
        const mode = requestModes.console
        if (mode === '500') return send(response, entry, 500, { error: 'Console open failed.' })
        if (mode === '403') return send(response, entry, 403, { error: 'Console access denied.' })
        const issued = state.consoleTokensByNode.get(params.node) || 0
        if (issued >= Number(requestModes.consoleCapacity || 100)) {
          return send(response, entry, 429,
            { code: 429, message: 'too many pending console tokens for this node' })
        }
        const token = `mock-console-token-${state.nextToken++}`
        if (mode !== 'no-token' && mode !== 'expired') {
          state.consoleTokens.add(token)
          state.consoleTokensByNode.set(params.node, issued + 1)
        }
        const payload = { kind: 'telnet', expires_in: 60, ws_path: '/ws/console' }
        if (mode !== 'no-token') payload.token = token
        return send(response, entry, 200, { data: payload })
      }

      // Live capture creation (browser/API or desktop delivery). The same
      // session+CSRF rule as consoles applies to both; the public exchange
      // below does not require either.
      params = matchPath(pathname, '/api/v2/labs/:id/nodes/:node/interfaces/:index/captures')
      if (method === 'POST' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        if (!state.labs.get(params.id)) return send(response, entry, 404, { error: 'Lab not found.' })
        if (requestModes.capture === '500') return send(response, entry, 500, { error: 'Capture open failed.' })
        if (requestModes.capture === '403') return send(response, entry, 403, { error: 'Capture denied.' })
        const index = Number(params.index)
        const id = syntheticCaptureId(state.nextCapture++)
        const limits = captureLimits(body)
        if (body?.delivery === 'desktop') {
          if (requestModes.desktop === '500') return send(response, entry, 500, { error: 'Launch failed.' })
          if (typeof body.launch_id !== 'string' || typeof body.code_challenge !== 'string'
            || body.code_challenge_method !== 'S256') {
            return send(response, entry, 422, { error: 'Invalid desktop launch.' })
          }
          const launchCode = `mock-launch-code-${state.nextToken++}-0123456789abcdef`
          state.launches.set(body.launch_id, {
            id,
            launchCode,
            challenge: body.code_challenge,
            used: false,
            index
          })
          const payload = requestModes.desktop === 'no-code'
            ? { id, launch_id: body.launch_id, exchange_path: '/api/v2/capture/desktop/exchange', limits }
            : {
                id,
                launch_id: body.launch_id,
                launch_code: launchCode,
                expires_in: 60,
                exchange_path: '/api/v2/capture/desktop/exchange',
                limits
              }
          return send(response, entry, 201, { status: 'success', data: payload })
        }
        const token = `mock-capture-token-${state.nextToken++}-0123456789abcdef`
        if (requestModes.capture !== 'no-token') {
          state.captureTokens.add(token)
          state.captureEndReasons.set(token, captureEndReasonFor(limits))
          state.captureLimits.set(token, limits)
          state.captureIds.set(token, id)
        }
        const payload = {
          id,
          token,
          expires_in: 60,
          format: 'pcapng',
          interface_index: index,
          stream_method: 'POST',
          stream_path: '/capture/stream',
          stream_header: 'X-TeraLab-Capture-Token',
          ws_path: '/ws/capture',
          subprotocol: `teralab.capture.${token}`,
          limits
        }
        if (requestModes.capture === 'bad-shape') delete payload.subprotocol
        return send(response, entry, 201, { status: 'success', data: payload })
      }

      params = matchPath(pathname, '/api/v2/labs/:id/nodes/:node/interfaces/:index/captures/:capture')
      if (method === 'DELETE' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        const held = state.activeStreams.get(params.capture)
        if (held) {
          state.activeStreams.delete(params.capture)
          if (!held.destroyed && !held.writableEnded) held.end()
        }
        return send(response, entry, 200, { status: 'success', stopped: true })
      }

      // Deliberately public: the short-lived launch code + S256 proof is the
      // only authorization artifact. No cookie/CSRF header is required.
      if (method === 'POST' && pathname === '/api/v2/capture/desktop/exchange') {
        if (requestModes.exchange === '500') return send(response, entry, 500, { error: 'Exchange failed.' })
        const launch = state.launches.get(body?.launch_id)
        const proofOk = Boolean(launch) && !launch.used
          && launch.launchCode === body?.launch_code
          && launch.challenge === desktopChallenge(body?.code_verifier)
        if (!proofOk || requestModes.exchange === 'bad-proof') {
          if (launch) launch.used = true
          return send(response, entry, 400, { error: 'Exchange proof rejected.' })
        }
        launch.used = true
        const token = `mock-exchange-token-${state.nextToken++}-0123456789abcdef`
        state.captureTokens.add(token)
        state.captureEndReasons.set(token, 'user')
        state.captureLimits.set(token, { max_packets: 100000 })
        state.captureIds.set(token, launch.id)
        return send(response, entry, 200, {
          status: 'success',
          data: {
            id: launch.id,
            token,
            expires_in: 60,
            format: 'pcapng',
            ...(requestModes.exchangeIndex === 'match' ? { interface_index: launch.index } : {}),
            ...(requestModes.exchangeIndex === 'wrong' ? { interface_index: launch.index + 1 } : {}),
            stream_method: 'POST',
            stream_path: '/capture/stream',
            stream_header: 'X-TeraLab-Capture-Token',
            limits: { max_packets: 100000, max_bytes: 16777216, max_seconds: 300, snaplen: 0 }
          }
        })
      }

      // Raw pcapng byte stream. A capability is accepted once by either this
      // route or the capture WebSocket, mirroring the real gateway.
      if (method === 'POST' && pathname === '/capture/stream') {
        const token = request.headers['x-teralab-capture-token']
        if (!token || !state.captureTokens.has(token) || requestModes.stream === 'no-token') {
          return send(response, entry, 401, { error: 'Capture token rejected.' })
        }
        state.captureTokens.delete(token)
        if (requestModes.stream === '500') return send(response, entry, 500, { error: 'Capture failed.' })
        entry.status = 200
        const bytes = requestModes.stream === 'bad-magic'
          ? Buffer.from('not-a-pcapng-stream', 'utf8')
          : syntheticPcapng()
        response.writeHead(200, {
          'Content-Type': 'application/x-pcapng',
          'Cache-Control': 'no-store',
          'X-Content-Type-Options': 'nosniff',
          'Transfer-Encoding': 'chunked'
        })
        // Two writes prove the client consumes the body incrementally. A held
        // stream stays open until the capture's DELETE arrives, mirroring a
        // real dumpcap that is still waiting for packets.
        response.write(bytes.subarray(0, 12))
        const heldId = state.captureIds.get(token) || ''
        if (requestModes.streamHold === 'until-stop' && heldId) {
          response.write(bytes.subarray(12))
          state.activeStreams.set(heldId, response)
        } else {
          later(() => {
            if (!response.destroyed && !response.writableEnded) response.end(bytes.subarray(12))
          }, 5)
        }
        return
      }

      params = matchPath(pathname, '/api/v2/labs/trash/:id')
      if (method === 'DELETE' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        if (requestModes.purge === 'error') {
          return send(response, entry, 500, { error: 'Trash purge failed.' })
        }
        if (!state.trash.has(params.id)) {
          return send(response, entry, 404, { error: 'Trash entry not found.' })
        }
        if (requestModes.purge !== 'noop') state.trash.delete(params.id)
        return send(response, entry, 200, { status: 'success' })
      }

      if (method === 'GET' && pathname === '/api/v2/labs/trash') {
        if (!requireSession(request, response, entry, requestModes)) return
        if (requestModes.trash === 'not-array') return send(response, entry, 200, { data: {} })
        return send(response, entry, 200, { data: [...state.trash.values()] })
      }

      params = matchPath(pathname, '/api/v2/labs/:id')
      if (method === 'GET' && params) {
        if (!requireSession(request, response, entry, requestModes)) return
        const lab = state.labs.get(params.id)
        if (!lab) return send(response, entry, 404, { error: 'Lab not found.' })
        // Re-read shape used by the standalone-network live check.
        const networkList = requestModes.labRead === 'missing-network' ? [] : lab.networks
        return send(response, entry, 200, {
          data: {
            id: lab.id,
            name: lab.name,
            revision: 1,
            running: Boolean(lab.running),
            node_list: lab.nodes,
            network_list: networkList
          }
        })
      }
      if (method === 'DELETE' && params) {
        const session = requireSession(request, response, entry, requestModes)
        if (!session) return
        if (!requireCsrf(request, response, entry, requestModes, session)) return
        const lab = state.labs.get(params.id)
        if (!lab) return send(response, entry, 404, { error: 'Lab not found.' })
        if (requestModes.delete === 'error') {
          return send(response, entry, 500, { error: 'Lab delete failed.' })
        }
        state.labs.delete(lab.id)
        state.trash.set(lab.id, { id: lab.id, name: lab.name, deleted_by: 'u1' })
        return send(response, entry, 200, { status: 'success' })
      }

      return send(response, entry, 404, { error: 'Not found.' })
    } catch (error) {
      return send(response, entry, 500, {
        error: 'Mock handler failed.',
        message: String(error?.message || error)
      })
    }
  })

  server.on('connection', (socket) => {
    sockets.add(socket)
    socket.on('close', () => sockets.delete(socket))
    socket.on('error', () => {})
  })

  server.on('upgrade', (request, socket) => {
    sockets.add(socket)
    socket.on('close', () => sockets.delete(socket))
    socket.on('error', () => {})

    const url = new URL(request.url, baseUrl || 'http://127.0.0.1')
    const requestModes = { ...effective, ...parseQueryModes(url.searchParams) }
    const entry = {
      method: 'GET',
      path: url.pathname,
      search: url.search,
      headers: request.headers,
      body: null,
      status: null,
      at: Date.now()
    }
    requests.push(entry)

    const reject = (status, reason) => {
      entry.status = status
      try {
        socket.write(`HTTP/1.1 ${status} ${reason}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`)
      } catch {}
      socket.destroy()
    }

    if (url.pathname !== '/ws/console' && url.pathname !== '/ws/capture') {
      return reject(404, 'Not Found')
    }
    if (url.pathname === '/ws/console' && requestModes.ws === 'fail') {
      return reject(403, 'Forbidden')
    }

    const key = request.headers['sec-websocket-key']
    if (!key) return reject(400, 'Bad Request')

    const protocols = String(request.headers['sec-websocket-protocol'] || '')
      .split(',')
      .map((value) => value.trim())
      .filter(Boolean)

    if (url.pathname === '/ws/capture') {
      if (requestModes.wsCapture === 'fail') return reject(403, 'Forbidden')
      const requestedCapture = protocols.find((value) => value.startsWith('teralab.capture.'))
      const captureToken = requestedCapture
        ? requestedCapture.slice('teralab.capture.'.length) : ''
      if (!requestedCapture || !state.captureTokens.has(captureToken)) {
        return reject(403, 'Forbidden')
      }
      state.captureTokens.delete(captureToken)
      const selectedCapture = requestModes.wsCapture === 'wrong-protocol'
        ? 'teralab.capture.other' : requestedCapture
      entry.status = 101
      socket.write(
        'HTTP/1.1 101 Switching Protocols\r\n'
        + 'Upgrade: websocket\r\n'
        + 'Connection: Upgrade\r\n'
        + `Sec-WebSocket-Accept: ${wsAccept(key)}\r\n`
        + `Sec-WebSocket-Protocol: ${selectedCapture}\r\n\r\n`
      )
      if (requestModes.wsCapture === 'no-events') {
        later(() => socket.destroy(), 5)
      } else {
        const id = syntheticCaptureId(state.nextCapture++)
        const limits = state.captureLimits.get(captureToken) || {}
        const configuredPackets = Math.max(1, Number(requestModes.capturePackets) || 1)
        const maxPackets = Math.max(1, Number(limits.max_packets) || configuredPackets)
        const packetCount = Math.min(maxPackets, configuredPackets)
        const events = [
          { v: 1, type: 'ready', id, seq: 0, data: { format: 'pcapng', interface_index: 0 } }
        ]
        for (let index = 0; index < packetCount; index += 1) {
          events.push({
            v: 1, type: 'packet', id, seq: index + 1,
            data: { number: index + 1, length: 4, summary: 'mock frame', tree: [], hex: '' }
          })
        }
        events.push({ v: 1, type: 'status', id, seq: packetCount + 1, data: { captured: packetCount } })
        events.push({
          v: 1, type: 'end', id, seq: packetCount + 2,
          data: {
            reason: state.captureEndReasons.get(captureToken)
              || requestModes.captureEndReason
              || captureEndReasonFor(limits),
            complete: true
          }
        })
        if (requestModes.wsCapture === 'bad-event') events[1] = { v: 2, type: 'packet' }
        const closeMode = requestModes.wsCaptureClose
        const emitted = closeMode === 'after-error'
          ? [
              events[0],
              events[1],
              { v: 1, type: 'error', id, seq: 2,
                data: { code: 'mock_error', message: 'mock dissector failure' } }
            ]
          : closeMode === 'before-end' ? events.slice(0, -1) : events
        later(() => {
          try {
            socket.write(wsDataFrame(syntheticPcapng(), 0x2))
            for (const event of emitted) socket.write(wsFrame(JSON.stringify(event)))
            if (closeMode !== 'never') later(() => socket.destroy(), 5)
          } catch {}
        }, 10)
      }
      socket.on('data', (chunk) => {
        if (!Buffer.isBuffer(chunk) || chunk.length === 0) return
        if ((chunk[0] & 0x0f) === 0x8) socket.destroy()
      })
      return
    }

    const requested = protocols.find((value) => value.startsWith('teralab.console.'))
    const token = requested ? requested.slice('teralab.console.'.length) : ''
    if (!requested || !state.consoleTokens.has(token)) return reject(403, 'Forbidden')

    const selected = requestModes.ws === 'wrong-protocol' ? 'teralab.console.other' : requested
    entry.status = 101
    socket.write(
      'HTTP/1.1 101 Switching Protocols\r\n'
      + 'Upgrade: websocket\r\n'
      + 'Connection: Upgrade\r\n'
      + `Sec-WebSocket-Accept: ${wsAccept(key)}\r\n`
      + `Sec-WebSocket-Protocol: ${selected}\r\n\r\n`
    )

    const closeSoon = () => {
      try { socket.write(wsFrame('')) } catch {}
      try { socket.destroy() } catch {}
    }

    const mode = requestModes.ws
    if (mode === 'no-banner') {
      later(() => { try { socket.write(wsFrame('booting mock console\r\n')) } catch {} }, 10)
      later(closeSoon, 40)
    } else if (mode === 'close') {
      later(closeSoon, 10)
    } else if (mode === 'chunked') {
      later(() => { try { socket.write(wsFrame('VP')) } catch {} }, 10)
      later(() => { try { socket.write(wsFrame('CS v0.8 mock\r\n')) } catch {} }, 25)
    } else {
      later(() => { try { socket.write(wsFrame('VPCS v0.8 mock\r\nVPCS> ')) } catch {} }, 10)
    }

    entry.node = state.consoleNode
    entry.commands = []
    // Minimal client frame handling: echo VPCS commands and emit either a
    // real-looking ICMP echo reply or a timeout line, never both.
    socket.on('data', (chunk) => {
      if (!Buffer.isBuffer(chunk) || chunk.length === 0) return
      if ((chunk[0] & 0x0f) === 0x8) return closeSoon()
      const command = decodeWsText(chunk).trim()
      if (command === '') return
      entry.commands.push(command)
      if (/^ip\s+/i.test(command)) {
        socket.write(wsFrame(`${command}\r\nVPCS> `))
      } else if (/^ping\s+/i.test(command)) {
        const response = requestModes.pingReply === 'timeout'
          ? 'Request timeout for icmp_seq 1'
          // VPCS 0.5b2 (the deployed build) reply shape, not the older
          // "N bytes from ..." wording.
          : '10.10.10.1 icmp_seq=1 ttl=64 time=1.234 ms'
        socket.write(wsFrame(`${command}\r\n${response}\r\nVPCS> `))
      }
    })
  })

  await new Promise((resolve, reject) => {
    server.once('error', reject)
    server.listen(port, host, () => {
      server.removeListener('error', reject)
      resolve()
    })
  })
  const address = server.address()
  const actualPort = typeof address === 'object' && address ? address.port : port
  baseUrl = `http://${host}:${actualPort}`

  return {
    url: baseUrl,
    host,
    port: actualPort,
    version,
    modes: effective,
    state,
    requests,
    setModes(next = {}) {
      Object.assign(effective, next)
    },
    setMode(key, value) {
      effective[key] = value
    },
    getLab(id) {
      return state.labs.get(id) || null
    },
    labs() {
      return [...state.labs.values()]
    },
    trash() {
      return [...state.trash.values()]
    },
    async close() {
      for (const timer of timers) clearTimeout(timer)
      timers.clear()
      for (const socket of sockets) {
        try { socket.destroy() } catch {}
      }
      sockets.clear()
      server.closeAllConnections?.()
      await new Promise((resolve) => server.close(() => resolve()))
    }
  }
}

function matchPath(pathname, pattern) {
  const names = []
  const source = pattern.replace(/:([A-Za-z0-9_]+)/g, (_, name) => {
    names.push(name)
    return '([^/]+)'
  })
  const match = new RegExp(`^${source}$`).exec(pathname)
  if (!match) return null
  const params = {}
  names.forEach((name, index) => {
    params[name] = decodeURIComponent(match[index + 1])
  })
  return params
}

// CLI mode for manual exploration: prints the URL and stays in the foreground.
const entryPath = process.argv[1] ? pathToFileURL(process.argv[1]).href : ''
if (entryPath && import.meta.url === entryPath) {
  const mock = await startMockLiveServer({
    port: Number(process.env.TERALAB_MOCK_LIVE_PORT || 0)
  })
  console.log(`MOCK_LIVE_URL ${mock.url}`)
  console.log(`MOCK_LIVE_PORT ${mock.port}`)
  const shutdown = () => { void mock.close().then(() => process.exit(0)) }
  process.on('SIGTERM', shutdown)
  process.on('SIGINT', shutdown)
}
