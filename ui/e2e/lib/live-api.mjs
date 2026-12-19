// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// HTTP and WebSocket half of the live smoke suite.
//
// Everything in this module is exported and free of top-level execution so
// `node:test` can exercise it against a mock `/api/v2` + console server
// without Chromium, a live host, or a real lab engine. The behaviour (paths,
// payloads, assertions, messages, redaction) is the same as the original
// monolithic `ui/e2e/live.mjs`.

import WebSocket from 'ws'
import { missingSecurityHeaders, nodeIsUp, redact } from '../live-utils.mjs'

/** Default network budgets for the live host. */
export const DEFAULT_TIMEOUTS = Object.freeze({
  request: 15000,
  ui: 15000,
  labStart: 90000,
  labPoll: 1000,
  consoleHandshake: 15000,
  console: 20000
})

/**
 * Create the stateful HTTP client used by every API check.
 *
 * The client owns exactly three pieces of mutable state: the login session,
 * the console capability token, and the open console socket. Secrets derived
 * from them are redacted by `safe()` before anything is logged or written to
 * evidence.
 *
 * @param {{
 *   base: string,
 *   adminUser?: string,
 *   password: string,
 *   expectVersion: string,
 *   timeouts?: Partial<typeof DEFAULT_TIMEOUTS>,
 *   fetchImpl?: typeof fetch
 * }} options
 */
export function createLiveClient({
  base,
  adminUser = 'admin',
  password,
  expectVersion,
  timeouts = {},
  fetchImpl = globalThis.fetch
}) {
  if (typeof password !== 'string' || password === '') {
    throw new Error('live client requires an admin password')
  }
  if (typeof expectVersion !== 'string' || expectVersion === '') {
    throw new Error('live client requires an expected version')
  }
  if (!/^https?:\/\//i.test(base)) {
    throw new Error(`TERALAB_LIVE_URL must be http(s): ${base}`)
  }
  if (typeof fetchImpl !== 'function') throw new Error('live client requires fetch')

  const limits = { ...DEFAULT_TIMEOUTS, ...timeouts }
  const client = {
    base: base.replace(/\/+$/, ''),
    adminUser,
    password,
    expectVersion,
    limits,
    fetch: fetchImpl,
    session: null,
    consoleToken: '',
    socket: null,
    captureSecrets: [],

    /** Remember a short-lived capture token/code so safe() can redact it. */
    rememberSecret(value) {
      if (typeof value === 'string' && value !== '' && !client.captureSecrets.includes(value)) {
        client.captureSecrets.push(value)
      }
    },

    /** Every live secret that must never reach stdout or the evidence file. */
    secrets() {
      return [client.password, client.consoleToken, client.session?.csrf, client.session?.cookie,
        ...client.captureSecrets].filter(
        (value) => typeof value === 'string' && value !== ''
      )
    },

    /** Redact live secrets from arbitrary text. */
    safe(text) {
      return redact(text, client.secrets())
    },

    async api(method, apiPath, body, { timeout = limits.request } = {}) {
      const headers = { Accept: 'application/json' }
      if (client.session) {
        headers.Cookie = client.session.cookie
        headers['X-CSRF-Token'] = client.session.csrf
      }
      let payload = body
      if (body !== undefined) {
        headers['Content-Type'] = 'application/json'
        payload = JSON.stringify(body)
      }
      const response = await client.fetch(`${client.base}/api/v2${apiPath}`, {
        method,
        headers,
        body: payload,
        signal: AbortSignal.timeout(timeout)
      })
      const text = await response.text()
      let data = null
      try { data = text ? JSON.parse(text) : null } catch {}
      return { response, status: response.status, text, data }
    },

    async call(method, apiPath, body) {
      const result = await client.api(method, apiPath, body)
      if (!result.response.ok) {
        throw new Error(`${method} ${apiPath}: ${result.status} ${client.safe(result.text.slice(0, 300))}`)
      }
      return result.data
    },

    closeSocket() {
      try { client.socket?.close() } catch {}
      client.socket = null
    }
  }
  return client
}

/**
 * Optional live MCP check. Requires an already logged-in admin session and an
 * enabled `/mcp` endpoint. Creates a temporary read-only token, verifies
 * discover/list/read/call and read-only scope enforcement, revokes the token
 * and checks revocation. The token is remembered as a secret for redaction.
 */
export async function checkMcp(client, { timeout = client.limits.request } = {}) {
  if (!client.session) throw new Error('MCP live check requires a logged-in admin session')
  const name = `mcp-live-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`
  const created = await client.call('POST', '/system/tokens', { name, scopes: ['read'] })
  const token = created?.data?.token
  const tokenId = created?.data?.id
  if (typeof token !== 'string' || token === '' || typeof tokenId !== 'string' || tokenId === '') {
    throw new Error('MCP live check could not create a temporary read token')
  }
  client.rememberSecret(token)
  let revoked = false

  const mcp = async (method, params = {}, mcpName = null) => {
    const body = {
      jsonrpc: '2.0',
      id: 1,
      method,
      params: {
        ...params,
        _meta: {
          'io.modelcontextprotocol/protocolVersion': '2026-07-28',
          'io.modelcontextprotocol/clientCapabilities': {}
        }
      }
    }
    const headers = {
      'Content-Type': 'application/json',
      Accept: 'application/json, text/event-stream',
      Authorization: `Bearer ${token}`,
      'MCP-Protocol-Version': '2026-07-28',
      'Mcp-Method': method
    }
    if (mcpName !== null) headers['Mcp-Name'] = mcpName
    const response = await client.fetch(`${client.base}/mcp`, {
      method: 'POST',
      headers,
      body: JSON.stringify(body),
      signal: AbortSignal.timeout(timeout)
    })
    const text = await response.text()
    let data = null
    try { data = text ? JSON.parse(text) : null } catch {}
    return { response, status: response.status, text, data }
  }

  try {
    const discover = await mcp('server/discover')
    if (discover.status !== 200) throw new Error(`MCP discover returned ${discover.status}`)
    if (!/application\/json/i.test(discover.response.headers.get('content-type') || '')) {
      throw new Error('MCP discover did not return application/json')
    }
    const versions = discover.data?.result?.supportedVersions
    if (!Array.isArray(versions) || !versions.includes('2026-07-28')) {
      throw new Error('MCP discover did not advertise 2026-07-28')
    }

    const listed = await mcp('tools/list')
    if (listed.status !== 200) throw new Error(`MCP tools/list returned ${listed.status}`)
    const tools = Array.isArray(listed.data?.result?.tools) ? listed.data.result.tools : []
    const toolNames = tools.map((tool) => tool?.name)
    if (!toolNames.includes('list_labs')) throw new Error('MCP tools/list is missing list_labs')
    if (toolNames.includes('start_lab')) throw new Error('MCP read-only token sees a write tool')

    const resources = await mcp('resources/list')
    if (resources.status !== 200) throw new Error(`MCP resources/list returned ${resources.status}`)
    const resourceUris = (resources.data?.result?.resources || []).map((resource) => resource?.uri)
    if (!resourceUris.includes('teralab://server/info')) throw new Error('MCP resources/list is missing server info')

    const info = await mcp('resources/read', { uri: 'teralab://server/info' }, 'teralab://server/info')
    if (info.status !== 200) throw new Error(`MCP resources/read returned ${info.status}`)
    const infoText = info.data?.result?.contents?.[0]?.text
    if (typeof infoText !== 'string') throw new Error('MCP server info resource has no text')
    const infoData = JSON.parse(infoText)
    if (infoData?.mcpProtocolVersion !== '2026-07-28') throw new Error('MCP server info reports the wrong protocol version')

    const call = await mcp('tools/call', { name: 'list_labs', arguments: {} }, 'list_labs')
    if (call.status !== 200) throw new Error(`MCP tools/call returned ${call.status}`)
    const structured = call.data?.result?.structuredContent
    if (structured?.ok !== true || !Array.isArray(structured?.data)) {
      throw new Error('MCP list_labs did not return the success envelope')
    }

    const denied = await mcp('tools/call', { name: 'start_lab', arguments: { lab_id: 'sample' } }, 'start_lab')
    const deniedOk = denied.data?.result?.structuredContent?.ok === true
    const deniedStructured = denied.data?.error !== undefined || denied.data?.result?.isError === true
    if (deniedOk || !deniedStructured) {
      throw new Error('MCP read-only token was allowed to call a write tool')
    }

    await client.call('DELETE', `/system/tokens/${tokenId}`)
    revoked = true
    const after = await mcp('tools/list')
    if (after.status !== 401) throw new Error(`revoked MCP token returned ${after.status}, expected 401`)

    return {
      protocolVersion: '2026-07-28',
      tools: toolNames.length,
      resources: resourceUris.length,
      revoked: true
    }
  } finally {
    if (!revoked) {
      try { await client.call('DELETE', `/system/tokens/${tokenId}`) } catch {}
    }
  }
}

/**
 * Parse the session cookie out of a login response.
 *
 * @param {Response} response
 * @returns {{ cookie: string, secure: boolean }}
 */
export function sessionCookie(response) {
  const cookies = response.headers.getSetCookie?.() || []
  const raw = cookies.find((value) => value.startsWith('teralab_session=')) || cookies[0] || ''
  const match = /^([^=]+)=([^;]*)/.exec(raw)
  return {
    cookie: match ? `${match[1]}=${match[2]}` : '',
    secure: /;\s*Secure(?:;|$)/i.test(raw)
  }
}

/** Seconds between the health timestamp and the local clock. Throws when bad. */
export function healthSkew(health, nowMs = Date.now()) {
  const time = Number(health?.time)
  if (!Number.isFinite(time)) throw new Error('health time is not a unix timestamp')
  const skew = Math.abs(nowMs / 1000 - time)
  if (skew > 300) throw new Error(`health time is ${Math.round(skew)}s away from local time`)
  return Math.round(skew)
}

/** GET /health — status, expected version, and a locally sane timestamp. */
export async function checkHealth(client, { now = Date.now } = {}) {
  const health = await client.call('GET', '/health')
  if (health?.status !== 'ok') throw new Error(`health status is ${health?.status}`)
  if (health.version !== client.expectVersion) {
    throw new Error(`health version ${health.version} != expected ${client.expectVersion}`)
  }
  const skewSeconds = healthSkew(health, now())
  return { version: health.version, skewSeconds }
}

/** GET /version — product identity and version. */
export async function checkVersion(client) {
  const version = await client.call('GET', '/version')
  if (version.version !== client.expectVersion) {
    throw new Error(`version ${version.version} != expected ${client.expectVersion}`)
  }
  if (version.product !== 'TeraLab') throw new Error(`unexpected product ${version.product}`)
  return { version: version.version, product: version.product }
}

/** GET /ui/ — SPA document plus the Apache security headers. */
export async function checkUi(client) {
  const ui = await client.fetch(`${client.base}/ui/`, {
    signal: AbortSignal.timeout(client.limits.ui)
  })
  const uiBody = await ui.text()
  const contentType = ui.headers.get('content-type') || ''
  if (ui.status !== 200) throw new Error(`/ui/ returned ${ui.status}`)
  if (!/text\/html/i.test(contentType)) throw new Error(`/ui/ content-type is ${contentType}`)
  if (!/<div id="app">/.test(uiBody) || !/TeraLab/.test(uiBody)) {
    throw new Error('/ui/ does not look like the TeraLab SPA')
  }
  const missingHeaders = missingSecurityHeaders(ui.headers)
  if (missingHeaders.length) throw new Error(`missing security headers: ${missingHeaders.join(', ')}`)
  return { status: ui.status, headers: missingHeaders.length === 0 }
}

/** POST /setup without a token must be refused on an installed host. */
export async function checkSetupClosed(client) {
  const setup = await client.api('POST', '/setup', {})
  if (setup.status === 200) throw new Error('POST /setup without a token was accepted')
  if (![403, 404, 409, 422].includes(setup.status)) {
    throw new Error(`unexpected setup status ${setup.status}`)
  }
  return { status: setup.status }
}

/** POST /auth/login and store the session cookie and CSRF token. */
export async function checkLogin(client) {
  const login = await client.api('POST', '/auth/login', {
    username: client.adminUser,
    password: client.password
  })
  if (login.status !== 200) {
    throw new Error(`login failed: ${login.status} ${client.safe(login.text.slice(0, 200))}`)
  }
  const cookie = sessionCookie(login.response)
  if (!cookie.cookie) throw new Error('login response did not set a session cookie')
  const csrf = login.data?.csrf_token
  if (typeof csrf !== 'string' || csrf === '') throw new Error('login response is missing csrf_token')
  if (client.base.startsWith('http:') && cookie.secure) {
    throw new Error('session cookie is Secure over plain HTTP')
  }
  client.session = { cookie: cookie.cookie, csrf, cookieSecure: cookie.secure }
  return { user: login.data?.user?.username || null, cookieSecure: cookie.secure }
}

/** GET /auth/me — admin identity and the rotated CSRF token. */
export async function checkAuthMe(client) {
  const me = await client.call('GET', '/auth/me')
  if (me?.user?.username !== client.adminUser) {
    throw new Error(`/auth/me returned ${me?.user?.username || 'no user'}`)
  }
  // /auth/me rotates the CSRF token; every later mutation must use the new one.
  if (typeof me.csrf_token !== 'string' || me.csrf_token === '') {
    throw new Error('/auth/me did not rotate csrf_token')
  }
  if (me.user.role !== 'admin') {
    throw new Error(`live smoke requires an admin account (got role ${me.user.role || 'unknown'})`)
  }
  client.session.csrf = me.csrf_token
  return { user: me.user.username, role: me.user.role || null }
}

/** Template catalogue must be non-trivial and include the VPCS/FRR templates. */
export async function checkTemplates(client) {
  const templates = (await client.call('GET', '/templates')).data
  if (!Array.isArray(templates)) throw new Error('template list is not an array')
  if (templates.length <= 40) throw new Error(`only ${templates.length} templates, expected > 40`)
  const templateIds = new Set(templates.map((template) => String(template.id)))
  for (const required of ['vpcs', 'frr-ospf', 'frr-bgp']) {
    if (!templateIds.has(required)) throw new Error(`template ${required} is missing`)
  }
  return { count: templates.length }
}

/** Image and lab catalogues must both be arrays. */
export async function checkCatalogues(client) {
  const images = (await client.call('GET', '/images')).data
  const labs = (await client.call('GET', '/labs')).data
  if (!Array.isArray(images)) throw new Error('image list is not an array')
  if (!Array.isArray(labs)) throw new Error('lab list is not an array')
  return { images: images.length, labs: labs.length }
}

/** The exact disposable VPCS lab used by the live smoke. */
export function liveLabBody(name, nodeId = '1') {
  return {
    name,
    nodes: [{
      id: nodeId,
      name: 'PC1',
      type: 'vpcs',
      cpu: 1,
      ram: 128,
      interfaces: [{ id: 0, network_id: '0' }]
    }],
    networks: [{ id: '0', name: 'Net-1' }]
  }
}

/**
 * POST /labs for the disposable lab. Returns its id; a payload without an id
 * is a hard failure so the caller never guesses an identifier.
 */
export async function createLiveLab(client, name) {
  const lab = (await client.call('POST', '/labs', liveLabBody(name))).data
  const labId = String(lab?.id || '')
  if (!labId) throw new Error('lab create response has no id')
  return labId
}

/**
 * Re-read the disposable lab and prove the declared one-attachment network
 * (id `0`) and the node interface reference to it survived the create
 * round-trip. Standalone networks are retained by the API; a missing network
 * or a detached interface is a hard failure.
 */
export async function checkStandaloneNetwork(client, labId) {
  const lab = (await client.call('GET', `/labs/${labId}`)).data || {}
  const networks = Array.isArray(lab.network_list) ? lab.network_list : []
  const network = networks.find((entry) => String(entry?.id) === '0')
  if (!network) {
    throw new Error('the declared one-attachment network 0 is missing from the lab')
  }
  const nodes = Array.isArray(lab.node_list) ? lab.node_list : []
  const attached = nodes.reduce((count, node) => {
    const interfaces = Array.isArray(node?.interfaces) ? node.interfaces : []
    return count + interfaces.filter((iface) => String(iface?.network_id) === '0').length
  }, 0)
  if (attached === 0) {
    throw new Error('the node interface reference to network 0 was detached')
  }
  return { id: String(network.id), name: String(network.name || ''), interfaces: attached }
}

/** POST /labs/:id/start. */
export async function startLab(client, labId) {
  await client.call('POST', `/labs/${labId}/start`)
}

/**
 * Poll GET /labs/:id/nodes until node 1 is running/ready or the budget ends.
 * Returns the last observed state, matching the original live smoke output.
 */
export async function waitForNodeUp(client, labId, {
  nodeId = '1',
  timeoutMs = client.limits.labStart,
  pollMs = client.limits.labPoll,
  sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
  now = Date.now
} = {}) {
  const deadline = now() + timeoutMs
  let state = null
  while (now() < deadline) {
    const nodes = (await client.call('GET', `/labs/${labId}/nodes`)).data
    const node = (nodes?.nodes || []).find((entry) => String(entry.node_id) === String(nodeId))
    state = node ? `${node.state}${node.ready ? '/ready' : ''}` : null
    if (nodeIsUp(nodes, nodeId)) break
    await sleep(pollMs)
  }
  if (!nodeIsUp((await client.call('GET', `/labs/${labId}/nodes`)).data, nodeId)) {
    const seconds = Number((timeoutMs / 1000).toFixed(1))
    throw new Error(`node did not become running/ready within ${seconds}s (last ${state || 'unknown'})`)
  }
  return state
}

/** Start the lab and wait for node readiness. */
export async function checkLabStart(client, labId, options = {}) {
  await startLab(client, labId)
  const state = await waitForNodeUp(client, labId, options)
  return { state }
}

/**
 * Open the console WebSocket and wait for the VPCS banner.
 *
 * The capability token is presented as the `teralab.console.<token>`
 * subprotocol, never as a query parameter. The socket is always closed, and
 * the token is stored on the client so it is redacted from later output.
 */
export async function openConsole(client, labId, nodeId = '1', {
  handshakeTimeout = client.limits.consoleHandshake,
  timeout = client.limits.console
} = {}) {
  const info = (await client.call('POST', `/labs/${labId}/nodes/${nodeId}/console`)).data
  const token = typeof info?.token === 'string' ? info.token : ''
  if (!token) throw new Error('console response is missing the capability token')
  client.consoleToken = token
  const wsUrl = new URL(info.ws_path || '/ws/console', client.base)
  wsUrl.protocol = wsUrl.protocol === 'https:' ? 'wss:' : 'ws:'
  wsUrl.search = ''
  const subprotocol = `teralab.console.${token}`

  let consoleText = ''
  client.socket = new WebSocket(wsUrl, [subprotocol], { origin: client.base, handshakeTimeout })
  try {
    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error('console timeout waiting for VPCS')), timeout)
      client.socket.on('message', (data) => {
        consoleText += data.toString()
        if (consoleText.includes('VPCS')) { clearTimeout(timer); resolve() }
      })
      client.socket.on('error', (error) => { clearTimeout(timer); reject(error) })
      client.socket.on('close', () => {
        if (!consoleText.includes('VPCS')) {
          clearTimeout(timer)
          reject(new Error('console closed before printing VPCS'))
        }
      })
    })
  } finally {
    client.closeSocket()
  }
  return { banner: 'VPCS', subprotocol: true }
}

/** POST /labs/:id/stop. */
export async function stopLab(client, labId) {
  await client.call('POST', `/labs/${labId}/stop`)
}

/**
 * DELETE the lab, purge it from the trash, and prove nothing with the run's
 * prefix remains in either list.
 */
export async function deleteLab(client, labId, labPrefix) {
  await client.call('DELETE', `/labs/${labId}`)
  const purged = await client.api('DELETE', `/labs/trash/${labId}`)
  if (!purged.response.ok && purged.status !== 404) {
    throw new Error(`trash purge failed: ${purged.status} ${client.safe(purged.text.slice(0, 200))}`)
  }
  const labs = (await client.call('GET', '/labs')).data
  const trash = (await client.call('GET', '/labs/trash')).data
  const leftovers = [...(labs || []), ...(trash || [])].filter((entry) =>
    String(entry?.name || '').startsWith(labPrefix)
  )
  if (leftovers.length) throw new Error(`${leftovers.length} disposable lab(s) still present`)
  return { gone: true }
}

/**
 * Best-effort destructive cleanup for the disposable lab.
 *
 * A 404 from stop/purge is success: the lab is already gone. Every error is
 * recorded on `cleanup` so the evidence explains a failed cleanup instead of
 * silently passing. This is deliberately not throwing.
 */
export async function cleanupLab(client, labId, labPrefix, cleanup) {
  client.closeSocket()
  if (!labId || cleanup.gone === true) return
  cleanup.attempted = true

  try {
    const stopped = await client.api('POST', `/labs/${labId}/stop`)
    cleanup.stopped = stopped.response.ok || [404, 409].includes(stopped.status)
    if (!cleanup.stopped) cleanup.stopError = client.safe(`status ${stopped.status}`)
  } catch (error) {
    cleanup.stopError = client.safe(error.message)
  }

  try {
    const deleted = await client.api('DELETE', `/labs/${labId}`)
    cleanup.deleted = deleted.response.ok || deleted.status === 404
    if (!cleanup.deleted) cleanup.deleteError = client.safe(`status ${deleted.status}`)
  } catch (error) {
    cleanup.deleteError = client.safe(error.message)
  }

  // A lab delete moves the entry to the trash. Purge it so no disposable lab
  // (or its files) is left behind, but never mistake a 404 for a failure.
  try {
    const purged = await client.api('DELETE', `/labs/trash/${labId}`)
    cleanup.purged = purged.response.ok || purged.status === 404
    if (!cleanup.purged) cleanup.purgeError = client.safe(`status ${purged.status}`)
  } catch (error) {
    cleanup.purgeError = client.safe(error.message)
  }

  try {
    const labs = (await client.call('GET', '/labs')).data
    const trash = (await client.call('GET', '/labs/trash')).data
    const leftovers = [...(labs || []), ...(trash || [])].filter((lab) =>
      String(lab?.name || '').startsWith(labPrefix)
    )
    cleanup.leftovers = leftovers.length
    cleanup.gone = leftovers.length === 0
  } catch (error) {
    cleanup.listError = client.safe(error.message)
    cleanup.gone = false
  }
}
