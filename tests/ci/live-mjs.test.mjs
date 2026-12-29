// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Phase 5 groundwork: node:test coverage for the live smoke harness against
// tests/ci/mock-live-server.mjs. API-only cases never launch Chromium.
//
// Run from the repository root:
//   node --test tests/ci/live-mjs.test.mjs
//
// Every server binds 127.0.0.1 on an ephemeral port and is closed in a test
// hook. The credentials and tokens are synthetic.

import assert from 'node:assert/strict'
import { mkdtemp, readFile, rm, stat } from 'node:fs/promises'
import os from 'node:os'
import path from 'node:path'
import { after, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import {
  checkAuthMe,
  checkCatalogues,
  checkHealth,
  checkLogin,
  checkMcp,
  checkSetupClosed,
  checkTemplates,
  checkUi,
  checkVersion,
  createLiveClient,
  createLiveLab,
  deleteLab,
  sessionCookie,
  waitForNodeUp
} from '../../ui/e2e/lib/live-api.mjs'
import {
  REPOSITORY_ROOT,
  assertOutDirOutsideRepo,
  createLiveRun,
  normalizeBaseUrl,
  writeEvidenceFile
} from '../../ui/e2e/lib/live-checks.mjs'
import { createPlaywrightSmoke } from '../../ui/e2e/lib/live-ui.mjs'
import {
  captureLabBody,
  collectBrowserCapture,
  createCapture,
  createDesktopCapture,
  desktopProof,
  exchangeDesktopCode,
  finishCaptureChecks,
  generateIcmpTraffic,
  ICMP_ADDRESSES,
  hasEchoReply,
  hasPcapngMagic,
  parseCaptureInfo,
  parseDesktopInfo,
  parseExchangedInfo,
  processSnapshot,
  runLiveCaptureChecks,
  s256Challenge,
  stopCapture,
  streamPcapng,
  streamWithoutOrigin,
  summarizeEvents,
  validateEvent,
  validatePcapng
} from '../../ui/e2e/lib/live-capture.mjs'
import {
  parseMockModes,
  startMockLiveServer
} from './mock-live-server.mjs'

const VERSION = '1.6.0-mock'
const PASSWORD = 'mock-password-SYNTHETIC-0001'
const ADMIN = 'admin'
// A real file that is not an executable browser, used to prove a bad
// chromePath fails the launch instead of silently continuing.
const NOT_CHROMIUM = fileURLToPath(import.meta.url)

const RUN_TIMEOUTS = {
  request: 2000,
  ui: 1000,
  labStart: 300,
  labPoll: 10,
  console: 800,
  consoleHandshake: 800
}

const servers = new Set()
after(async () => {
  for (const server of servers) await server.close()
  servers.clear()
})

async function mock(t, { modes = {}, version = VERSION, env } = {}) {
  const server = await startMockLiveServer({ modes, version, ...(env === undefined ? {} : { env }) })
  servers.add(server)
  t.after(async () => {
    servers.delete(server)
    await server.close()
  })
  return server
}

function clientFor(server, options = {}) {
  return createLiveClient({
    base: server.url,
    adminUser: ADMIN,
    password: PASSWORD,
    expectVersion: options.version ?? VERSION,
    timeouts: { request: 1000, ui: 1000, ...(options.timeouts || {}) }
  })
}

async function apiClient(t, options = {}) {
  const server = await mock(t, options)
  const client = clientFor(server, options)
  return { server, client }
}

async function loggedInClient(t, modes = {}) {
  const { server, client } = await apiClient(t, { modes })
  await checkLogin(client)
  await checkAuthMe(client)
  return { server, client }
}

async function fullRun(t, { modes = {}, run = {}, version = VERSION, prepare } = {}) {
  const server = await mock(t, { modes, version })
  if (prepare) await prepare(server)
  const liveRun = createLiveRun({
    base: server.url,
    adminUser: ADMIN,
    password: PASSWORD,
    expectVersion: version,
    labPrefix: `TeraLab live mock-${server.port}`,
    runUi: false,
    timeouts: RUN_TIMEOUTS,
    ...run
  })
  const result = await liveRun.execute()
  return { server, run: liveRun, result }
}

function check(result, name) {
  return result.checks.find((entry) => entry.name === name)
}

function names(result) {
  return result.checks.map((entry) => entry.name)
}

function json(result) {
  return JSON.stringify(result)
}

function stubResponse(status, body, headers = {}) {
  const payload = typeof body === 'string' ? body : JSON.stringify(body)
  return new Response(payload, { status, headers })
}

/**
 * A live client answered by `handler(new URL, fetchInit)` instead of the
 * network, so a single response shape can be pinned down without a server.
 */
function stubClient(handler) {
  return createLiveClient({
    base: 'http://127.0.0.1:9',
    adminUser: ADMIN,
    password: PASSWORD,
    expectVersion: VERSION,
    timeouts: { request: 500, ui: 500 },
    fetchImpl: async (url, init = {}) => handler(new URL(url), init)
  })
}

// --- API checks -----------------------------------------------------------

test('P5-API-001 health ok returns the expected version and a local timestamp', async (t) => {
  const { client } = await apiClient(t)
  const detail = await checkHealth(client)
  assert.equal(detail.version, VERSION)
  assert.ok(detail.skewSeconds <= 1, `skew ${detail.skewSeconds}`)
})

test('P5-API-002 health version mismatch fails closed', async (t) => {
  const { client } = await apiClient(t, { modes: { health: 'version-mismatch' } })
  await assert.rejects(checkHealth(client), /health version 0.0.1-mock != expected 1\.6\.0-mock/)
})

test('P5-API-003 health non-JSON body is a failure, not invented data', async (t) => {
  const { client } = await apiClient(t, { modes: { health: 'non-json' } })
  await assert.rejects(checkHealth(client), /health status is undefined/)
})

test('P5-API-004 health 500 reports the status', async (t) => {
  const { client } = await apiClient(t, { modes: { health: '500' } })
  await assert.rejects(checkHealth(client), /GET \/health: 500/)
})

test('P5-API-005 health timeout aborts the request', async (t) => {
  const { client } = await apiClient(t, {
    modes: { health: 'timeout', delays: { health: 5000 } },
    timeouts: { request: 100 }
  })
  // Observe only the client-side abort: the mock's recorded request races
  // this 100ms timeout when the server handler is delayed.
  await assert.rejects(checkHealth(client), /abort|timeout/i)
})

test('P5-API-006 health timestamp must be a number', async (t) => {
  const { client } = await apiClient(t, { modes: { health: 'bad-time' } })
  await assert.rejects(checkHealth(client), /not a unix timestamp/)
})

test('P5-API-007 health clock skew over 300s fails', async (t) => {
  const { client } = await apiClient(t, { modes: { health: 'skew' } })
  await assert.rejects(checkHealth(client), /s away from local time/)
})

test('P5-API-008 version ok reports the TeraLab product', async (t) => {
  const { client } = await apiClient(t)
  assert.deepEqual(await checkVersion(client), { version: VERSION, product: 'TeraLab' })
})

test('P5-API-009 version mismatch fails closed', async (t) => {
  const { client } = await apiClient(t, { modes: { version: 'mismatch' } })
  await assert.rejects(checkVersion(client), /version 9\.9\.9-mock != expected/)
})

test('P5-API-010 version with the wrong product fails', async (t) => {
  const { client } = await apiClient(t, { modes: { version: 'wrong-product' } })
  await assert.rejects(checkVersion(client), /unexpected product NotTeraLab/)
})

test('P5-API-011 version 500 reports the status', async (t) => {
  const { client } = await apiClient(t, { modes: { version: '500' } })
  await assert.rejects(checkVersion(client), /GET \/version: 500/)
})

test('P5-API-012 ui ok has the SPA markers and security headers', async (t) => {
  const { client } = await apiClient(t)
  assert.deepEqual(await checkUi(client), { status: 200, headers: true })
})

test('P5-API-013 ui missing a security header names it', async (t) => {
  const { client } = await apiClient(t, { modes: { ui: 'missing-headers' } })
  await assert.rejects(checkUi(client), /missing security headers: x-frame-options/)
})

test('P5-API-014 ui non-HTML content type fails', async (t) => {
  const { client } = await apiClient(t, { modes: { ui: 'non-html' } })
  await assert.rejects(checkUi(client), /content-type is application\/json/)
})

test('P5-API-015 ui 500 fails with the status', async (t) => {
  const { client } = await apiClient(t, { modes: { ui: '500' } })
  await assert.rejects(checkUi(client), /\/ui\/ returned 500/)
})

test('P5-API-016 ui document without the app mount is rejected', async (t) => {
  const { client } = await apiClient(t, { modes: { ui: 'no-app' } })
  await assert.rejects(checkUi(client), /does not look like the TeraLab SPA/)
})

test('P5-API-017 setup closed is accepted', async (t) => {
  const { client } = await apiClient(t, { modes: { setup: 'notfound' } })
  assert.deepEqual(await checkSetupClosed(client), { status: 404 })
})

test('P5-API-018 setup returning 200 is a failure (open and accepted modes)', async (t) => {
  for (const mode of ['accepted', 'open']) {
    const { client } = await apiClient(t, { modes: { setup: mode } })
    await assert.rejects(checkSetupClosed(client), /without a token was accepted/)
  }
})

test('P5-API-019 unexpected setup status is a failure', async (t) => {
  const { client } = await apiClient(t, { modes: { setup: '401' } })
  await assert.rejects(checkSetupClosed(client), /unexpected setup status 401/)
})

test('P5-API-020 login ok stores the cookie and CSRF token', async (t) => {
  const { server, client } = await apiClient(t)
  const detail = await checkLogin(client)
  assert.deepEqual(detail, { user: ADMIN, cookieSecure: false })
  assert.match(client.session.cookie, /^teralab_session=/)
  assert.ok(client.session.csrf.startsWith('mock-csrf-'))
  assert.equal(server.state.sessions.size, 1)
})

test('P5-API-021 login 401 fails without leaking the password', async (t) => {
  const { client } = await apiClient(t, { modes: { login: '401' } })
  await assert.rejects(checkLogin(client), /login failed: 401/)
})

test('P5-API-022 login 429 is surfaced as a rate-limit failure', async (t) => {
  const { client } = await apiClient(t, { modes: { login: '429' } })
  await assert.rejects(checkLogin(client), /login failed: 429/)
})

test('P5-API-023 login without csrf_token fails', async (t) => {
  const { client } = await apiClient(t, { modes: { login: 'missing-csrf' } })
  await assert.rejects(checkLogin(client), /missing csrf_token/)
})

test('P5-API-024 Secure session cookie over plain HTTP fails', async (t) => {
  const { client } = await apiClient(t, { modes: { login: 'secure-cookie' } })
  await assert.rejects(checkLogin(client), /session cookie is Secure over plain HTTP/)
})

test('P5-API-025 login without a session cookie fails', async (t) => {
  const { client } = await apiClient(t, { modes: { login: 'no-cookie' } })
  await assert.rejects(checkLogin(client), /did not set a session cookie/)
})

function cookieHeaders(cookies) {
  return { headers: { getSetCookie: () => cookies } }
}

test('P5-API-060 sessionCookie selects teralab_session in either header order', () => {
  const legacy = 'unetlab_session=legacy-synthetic; Path=/api/; HttpOnly; SameSite=Lax'
  const current = 'teralab_session=current-synthetic; Path=/; HttpOnly; SameSite=Lax'
  assert.deepEqual(sessionCookie(cookieHeaders([legacy, current])), {
    cookie: 'teralab_session=current-synthetic',
    secure: false
  })
  assert.deepEqual(sessionCookie(cookieHeaders([current, legacy])), {
    cookie: 'teralab_session=current-synthetic',
    secure: false
  })
})

test('P5-API-061 sessionCookie takes Secure from the selected header only', () => {
  const legacySecure = 'unetlab_session=legacy-synthetic; Path=/api/; Secure; HttpOnly'
  const currentPlain = 'teralab_session=current-synthetic; Path=/; HttpOnly'
  const legacyPlain = 'unetlab_session=legacy-synthetic; Path=/api/; HttpOnly'
  const currentSecure = 'teralab_session=current-synthetic; Path=/; Secure; HttpOnly'
  assert.deepEqual(sessionCookie(cookieHeaders([legacySecure, currentPlain])), {
    cookie: 'teralab_session=current-synthetic',
    secure: false
  })
  assert.deepEqual(sessionCookie(cookieHeaders([legacyPlain, currentSecure])), {
    cookie: 'teralab_session=current-synthetic',
    secure: true
  })
})

test('P5-API-062 sessionCookie fails closed without a current cookie', () => {
  const legacy = 'unetlab_session=legacy-synthetic; Path=/api/; Secure; HttpOnly'
  assert.deepEqual(sessionCookie(cookieHeaders([legacy])), { cookie: '', secure: false })
  assert.deepEqual(sessionCookie(cookieHeaders([])), { cookie: '', secure: false })
  assert.deepEqual(sessionCookie(cookieHeaders(['teralab_session=; Path=/'])), {
    cookie: '',
    secure: false
  })
})

test('P5-API-063 live login accepts dual-cookie responses in both header orders', async (t) => {
  for (const login of ['dual-legacy-first', 'dual-current-first']) {
    const { client } = await apiClient(t, { modes: { login } })
    const detail = await checkLogin(client)
    assert.deepEqual(detail, { user: ADMIN, cookieSecure: false })
    assert.match(client.session.cookie, /^teralab_session=mock-session-\d+$/)
    const me = await checkAuthMe(client)
    assert.deepEqual(me, { user: ADMIN, role: 'admin' })
  }
})

test('P5-API-064 live login rejects a legacy-only cookie response', async (t) => {
  const { client } = await apiClient(t, { modes: { login: 'legacy-only' } })
  await assert.rejects(checkLogin(client), /teralab_session/)
})

test('P5-API-026 auth/me rotates the CSRF token used by later mutations', async (t) => {
  const { server, client } = await apiClient(t)
  await checkLogin(client)
  const before = client.session.csrf
  const detail = await checkAuthMe(client)
  assert.deepEqual(detail, { user: ADMIN, role: 'admin' })
  assert.notEqual(client.session.csrf, before)
  const session = [...server.state.sessions.values()][0]
  assert.equal(client.session.csrf, session.csrf)
})

test('P5-API-027 auth/me for another user fails', async (t) => {
  const { client } = await apiClient(t, { modes: { me: 'wrong-user' } })
  await checkLogin(client)
  await assert.rejects(checkAuthMe(client), /returned not-admin/)
})

test('P5-API-028 auth/me without a rotation fails', async (t) => {
  const { client } = await apiClient(t, { modes: { me: 'no-csrf' } })
  await checkLogin(client)
  await assert.rejects(checkAuthMe(client), /did not rotate csrf_token/)
})

test('P5-API-029 auth/me requires the admin role', async (t) => {
  const { client } = await apiClient(t, { modes: { me: 'non-admin' } })
  await checkLogin(client)
  await assert.rejects(checkAuthMe(client), /requires an admin account \(got role user\)/)
})

test('P5-API-030 auth/me 401 fails', async (t) => {
  const { client } = await apiClient(t, { modes: { me: '401' } })
  await checkLogin(client)
  await assert.rejects(checkAuthMe(client), /GET \/auth\/me: 401/)
})

test('P5-API-031 templates include the VPCS and FRR ids', async (t) => {
  const { client } = await loggedInClient(t)
  assert.deepEqual(await checkTemplates(client), { count: 48 })
})

test('P5-API-032 templates missing a required id fail', async (t) => {
  const { client } = await loggedInClient(t, { templates: 'missing-ids' })
  await assert.rejects(checkTemplates(client), /template frr-bgp is missing/)
})

test('P5-API-033 templates must be an array', async (t) => {
  const { client } = await loggedInClient(t, { templates: 'not-array' })
  await assert.rejects(checkTemplates(client), /template list is not an array/)
})

test('P5-API-034 templates count must exceed 40', async (t) => {
  const { client } = await loggedInClient(t, { templates: 'too-few' })
  await assert.rejects(checkTemplates(client), /only 3 templates, expected > 40/)
})

test('P5-API-035 images must be an array', async (t) => {
  const { client } = await loggedInClient(t, { images: 'not-array' })
  await assert.rejects(checkCatalogues(client), /image list is not an array/)
})

test('P5-API-036 labs must be an array', async (t) => {
  const { client } = await loggedInClient(t, { labs: 'not-array' })
  await assert.rejects(checkCatalogues(client), /lab list is not an array/)
})

test('P5-API-037 catalogues report their counts', async (t) => {
  const { client } = await loggedInClient(t)
  assert.deepEqual(await checkCatalogues(client), { images: 1, labs: 0 })
})


// --- API failure shapes ---------------------------------------------------

test('P5-API-038 health at the 300s skew boundary is accepted and 301s is rejected', async () => {
  const now = 1_700_000_000_000
  const healthClient = (skew) => stubClient((url) => {
    assert.equal(url.pathname, '/api/v2/health')
    return stubResponse(200, { status: 'ok', version: VERSION, time: now / 1000 - skew })
  })
  assert.deepEqual(await checkHealth(healthClient(300), { now: () => now }), {
    version: VERSION,
    skewSeconds: 300
  })
  await assert.rejects(
    checkHealth(healthClient(301), { now: () => now }),
    /health time is 301s away from local time/
  )
})

test('P5-API-039 a health status other than ok fails closed', async () => {
  const client = stubClient(() => stubResponse(200, {
    status: 'degraded',
    version: VERSION,
    time: Math.floor(Date.now() / 1000)
  }))
  await assert.rejects(checkHealth(client), /health status is degraded/)
})

test('P5-API-040 a version payload without a version field fails closed', async () => {
  const client = stubClient((url) => {
    assert.equal(url.pathname, '/api/v2/version')
    return stubResponse(200, { product: 'TeraLab', license: 'AGPL-3.0-or-later' })
  })
  await assert.rejects(checkVersion(client), /version undefined != expected 1\.6\.0-mock/)
})

test('P5-API-041 ui with several missing security headers names all of them', async () => {
  const client = stubClient((url) => {
    assert.equal(url.pathname, '/ui/')
    return stubResponse(
      200,
      '<!doctype html><html><body><div id="app"></div>TeraLab</body></html>',
      {
        'Content-Type': 'text/html; charset=utf-8',
        'Content-Security-Policy': "default-src 'self'"
      }
    )
  })
  await assert.rejects(
    checkUi(client),
    /missing security headers: x-frame-options, x-content-type-options, referrer-policy/
  )
})

test('P5-API-042 setup returning 403 is accepted', async (t) => {
  const { client } = await apiClient(t)
  assert.deepEqual(await checkSetupClosed(client), { status: 403 })
})

test('P5-API-043 setup returning 409 is accepted', async (t) => {
  const { client } = await apiClient(t, { modes: { setup: '409' } })
  assert.deepEqual(await checkSetupClosed(client), { status: 409 })
})

test('P5-API-044 setup returning 422 is accepted', async (t) => {
  const { client } = await apiClient(t, { modes: { setup: '422' } })
  assert.deepEqual(await checkSetupClosed(client), { status: 422 })
})

test('P5-API-045 login 429 establishes no session', async (t) => {
  const { server, client } = await apiClient(t, { modes: { login: '429' } })
  await assert.rejects(checkLogin(client), /login failed: 429/)
  assert.equal(client.session, null)
  assert.equal(server.state.sessions.size, 0)
  assert.equal(server.requests.some((entry) => entry.path === '/api/v2/auth/me'), false)
})

test('P5-API-046 login with an empty username fails with 422', async (t) => {
  const { server, client } = await apiClient(t)
  client.adminUser = ''
  await assert.rejects(checkLogin(client), /login failed: 422/)
  assert.equal(client.session, null)
  assert.equal(server.state.sessions.size, 0)
})

test('P5-API-047 auth/me without a login is refused before the user comparison', async (t) => {
  const { server, client } = await apiClient(t)
  await assert.rejects(checkAuthMe(client), /GET \/auth\/me: 401/)
  assert.equal(client.session, null)
  assert.equal(server.state.sessions.size, 0)
})

test('P5-API-048 auth/me without a username is reported as no user', async () => {
  const client = stubClient((url) => {
    assert.equal(url.pathname, '/api/v2/auth/me')
    return stubResponse(200, { csrf_token: 'mock-csrf-stub', user: { id: 'u1', role: 'admin' } })
  })
  await assert.rejects(checkAuthMe(client), /\/auth\/me returned no user/)
})

test('P5-API-049 templates 500 fails with the status', async (t) => {
  const { client } = await loggedInClient(t, { templates: '500' })
  await assert.rejects(checkTemplates(client), /GET \/templates: 500/)
})

test('P5-API-050 images 500 fails with the status', async (t) => {
  const { client } = await loggedInClient(t, { images: '500' })
  await assert.rejects(checkCatalogues(client), /GET \/images: 500/)
})

test('P5-API-051 labs 500 fails with the status', async (t) => {
  const { client } = await loggedInClient(t, { labs: '500' })
  await assert.rejects(checkCatalogues(client), /GET \/labs: 500/)
})

test('P5-API-052 templates without a session is refused', async (t) => {
  const { server, client } = await apiClient(t)
  await assert.rejects(checkTemplates(client), /GET \/templates: 401/)
  assert.equal(server.requests.filter((entry) => entry.path === '/api/v2/templates').length, 1)
})

test('P5-API-053 a stale CSRF token is refused with 403', async (t) => {
  const { server, client } = await loggedInClient(t)
  client.session.csrf = 'stale-csrf-token-SYNTHETIC'
  await assert.rejects(createLiveLab(client, 'TeraLab stale csrf'), /POST \/labs: 403/)
  assert.equal(server.labs().length, 0)
  const creates = server.requests.filter(
    (entry) => entry.method === 'POST' && entry.path === '/api/v2/labs'
  )
  assert.equal(creates.length, 1)
})

// --- Lab lifecycle --------------------------------------------------------

test('P5-LAB-001 immediate start completes the whole disposable lab cycle', async (t) => {
  const { server, result } = await fullRun(t)
  assert.equal(result.pass, true, result.error)
  assert.deepEqual(names(result), [
    'health', 'version', 'ui', 'setup-closed', 'login', 'auth-me', 'templates',
    'catalogues', 'lab-create', 'standalone-network', 'lab-start', 'console',
    'lab-stop', 'lab-delete', 'lab-cleanup'
  ])
  assert.deepEqual(check(result, 'lab-start').detail, { state: 'running/ready' })
  assert.deepEqual(check(result, 'console').detail, { banner: 'VPCS', subprotocol: true })
  // The happy path deletes the lab in the lab-delete check, so cleanupLab
  // returns early exactly like the original live smoke (`attempted: false`).
  assert.deepEqual(result.cleanup, {
    attempted: false, stopped: true, deleted: true, purged: true, gone: true
  })
  assert.deepEqual(result.lab.removed, true)
  const deletes = server.requests.filter((entry) => entry.method === 'DELETE').map((entry) => entry.path)
  assert.deepEqual(deletes, ['/api/v2/labs/lab-1', '/api/v2/labs/trash/lab-1'])
})

test('P5-LAB-002 node status transitions through starting before running', async (t) => {
  const { server, result } = await fullRun(t, { modes: { nodePollsBeforeReady: 2 } })
  assert.equal(result.pass, true, result.error)
  assert.deepEqual(check(result, 'lab-start').detail, { state: 'running/ready' })
  const polls = server.requests.filter((entry) => entry.path === '/api/v2/labs/lab-1/nodes')
  assert.ok(polls.length >= 3, `polls ${polls.length}`)
})

test('P5-LAB-003 start timeout fails and still removes the lab', async (t) => {
  const { result } = await fullRun(t, { modes: { start: 'timeout' } })
  assert.equal(result.pass, false)
  assert.equal(check(result, 'lab-start').pass, false)
  assert.match(check(result, 'lab-start').detail, /did not become running\/ready/)
  assert.equal(check(result, 'lab-cleanup').pass, true)
  assert.equal(result.cleanup.gone, true)
  assert.equal(result.lab.removed, true)
})

test('P5-LAB-004 start error fails and still removes the lab', async (t) => {
  const { result } = await fullRun(t, { modes: { start: 'error' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-start').detail, /Lab start failed/)
  assert.equal(check(result, 'lab-cleanup').pass, true)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-005 invalid create fails before any cleanup is attempted', async (t) => {
  const { server, result } = await fullRun(t, { modes: { create: 'invalid' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-create').detail, /name is required/)
  assert.equal(result.lab.created, false)
  assert.equal(result.cleanup.attempted, false)
  assert.equal(server.requests.filter((entry) => entry.method === 'DELETE').length, 0)
})

test('P5-LAB-006 create without an id is a hard failure', async (t) => {
  const { result } = await fullRun(t, { modes: { create: 'no-id' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-create').detail, /lab create response has no id/)
  assert.equal(result.lab.created, false)
})

test('P5-LAB-007 duplicate lab name is reported', async (t) => {
  const { result } = await fullRun(t, { modes: { create: 'duplicate' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-create').detail, /409/)
  assert.equal(result.lab.created, false)
})

test('P5-LAB-008 console without a capability token fails before the WebSocket', async (t) => {
  const { server, result } = await fullRun(t, { modes: { console: 'no-token' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'console').detail, /missing the capability token/)
  assert.equal(server.requests.filter((entry) => entry.path === '/ws/console').length, 0)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-009 console endpoint 403 fails', async (t) => {
  const { result } = await fullRun(t, { modes: { console: '403' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'console').detail, /POST \/labs\/lab-1\/nodes\/1\/console: 403/)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-010 console WebSocket handshake failure fails', async (t) => {
  const { result } = await fullRun(t, { modes: { ws: 'fail' } })
  assert.equal(result.pass, false)
  assert.equal(check(result, 'console').pass, false)
  assert.equal(check(result, 'console').detail.length > 0, true)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-011 console closing before the VPCS banner fails', async (t) => {
  const { result } = await fullRun(t, { modes: { ws: 'no-banner' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'console').detail, /closed before printing VPCS/)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-012 chunked VPCS output is accumulated', async (t) => {
  const { result } = await fullRun(t, { modes: { ws: 'chunked' } })
  assert.equal(result.pass, true, result.error)
  assert.deepEqual(check(result, 'console').detail, { banner: 'VPCS', subprotocol: true })
})

test('P5-LAB-013 a wrong WebSocket subprotocol fails the console check', async (t) => {
  const { result } = await fullRun(t, { modes: { ws: 'wrong-protocol' } })
  assert.equal(result.pass, false)
  assert.equal(check(result, 'console').pass, false)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-014 stop failure does not prevent delete and purge', async (t) => {
  const { result } = await fullRun(t, { modes: { stop: 'error' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-stop').detail, /Lab stop failed/)
  assert.equal(result.cleanup.stopped, false)
  assert.equal(result.cleanup.deleted, true)
  assert.equal(result.cleanup.purged, true)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-015 delete failure leaves leftovers and fails the cleanup check', async (t) => {
  const { result } = await fullRun(t, { modes: { delete: 'error' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-delete').detail, /Lab delete failed/)
  assert.equal(result.cleanup.deleted, false)
  assert.equal(result.cleanup.gone, false)
  assert.equal(check(result, 'lab-cleanup').pass, false)
  assert.match(check(result, 'lab-cleanup').detail, /"leftovers":1/)
})

test('P5-LAB-016 a no-op purge leaves the lab in the trash', async (t) => {
  const { server, result } = await fullRun(t, { modes: { purge: 'noop' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-delete').detail, /1 disposable lab\(s\) still present/)
  assert.equal(result.cleanup.gone, false)
  assert.equal(check(result, 'lab-cleanup').pass, false)
  assert.equal(server.trash().length, 1)
})

test('P5-LAB-017 cleanup is memoised and repeats no destructive request', async (t) => {
  const { server, run } = await fullRun(t)
  const count = () => server.requests.filter((entry) => entry.method === 'DELETE').length
  const before = count()
  await run.cleanupAll()
  await run.cleanupAll()
  assert.equal(count(), before)
})

test('P5-LAB-018 abort records the signal and is idempotent', async (t) => {
  const { server, run } = await fullRun(t)
  const before = server.requests.length
  await run.abort('SIGTERM')
  await run.abort('SIGINT')
  assert.equal(run.aborted, true)
  assert.equal(server.requests.length, before)
  const result = run.result()
  assert.equal(result.pass, false)
  assert.equal(result.error, 'aborted by SIGTERM')
})


// --- Lab lifecycle failure boundaries -------------------------------------

test('P5-LAB-019 create 500 fails before cleanup and creates no lab', async (t) => {
  const { server, result } = await fullRun(t, { modes: { create: '500' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-create').detail, /POST \/labs: 500 .*Lab create failed/)
  assert.deepEqual(names(result), [
    'health', 'version', 'ui', 'setup-closed', 'login', 'auth-me', 'templates',
    'catalogues', 'lab-create'
  ])
  assert.equal(result.lab.created, false)
  assert.equal(result.cleanup.attempted, false)
  assert.equal(server.labs().length, 0)
})

test('P5-LAB-020 a start error skips the console and stops checks', async (t) => {
  const { server, result } = await fullRun(t, { modes: { start: 'error' } })
  assert.equal(result.pass, false)
  assert.deepEqual(names(result), [
    'health', 'version', 'ui', 'setup-closed', 'login', 'auth-me', 'templates',
    'catalogues', 'lab-create', 'standalone-network', 'lab-start', 'lab-cleanup'
  ])
  const consoles = server.requests.filter(
    (entry) => entry.path === '/api/v2/labs/lab-1/nodes/1/console'
  )
  assert.equal(consoles.length, 0)
  assert.equal(server.requests.filter((entry) => entry.path === '/ws/console').length, 0)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-021 the start timeout reports the last observed state', async (t) => {
  const { server, result } = await fullRun(t, {
    modes: { start: 'timeout' },
    run: { timeouts: { ...RUN_TIMEOUTS, labStart: 120, labPoll: 10 } }
  })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-start').detail, /within 0\.1s \(last starting\)$/)
  const polls = server.requests.filter((entry) => entry.path === '/api/v2/labs/lab-1/nodes')
  assert.ok(polls.length >= 2, `polls ${polls.length}`)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-022 readiness polling reports unknown when no node is listed', async () => {
  const client = stubClient((url) => {
    assert.match(url.pathname, /^\/api\/v2\/labs\/lab-empty\/nodes$/)
    return stubResponse(200, { data: { lab_id: 'lab-empty', nodes: [] } })
  })
  await assert.rejects(
    waitForNodeUp(client, 'lab-empty', { timeoutMs: 25, pollMs: 5, sleep: async () => {} }),
    /within 0s \(last unknown\)/
  )
})

test('P5-LAB-023 console endpoint 500 fails without a WebSocket attempt', async (t) => {
  const { server, result } = await fullRun(t, { modes: { console: '500' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'console').detail, /POST \/labs\/lab-1\/nodes\/1\/console: 500/)
  assert.equal(server.requests.filter((entry) => entry.path === '/ws/console').length, 0)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-024 an expired console token is refused at the handshake', async (t) => {
  const { server, result } = await fullRun(t, { modes: { console: 'expired' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'console').detail, /Unexpected server response: 403/)
  assert.equal(server.state.consoleTokens.size, 0)
  assert.equal(result.cleanup.gone, true)
})

test('P5-LAB-025 a failed purge fails the delete check and leaves the trash entry', async (t) => {
  const { server, result } = await fullRun(t, { modes: { purge: 'error' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-delete').detail, /trash purge failed: 500/)
  assert.equal(result.cleanup.deleted, true)
  assert.equal(result.cleanup.purged, false)
  assert.equal(result.cleanup.purgeError, 'status 500')
  assert.equal(result.cleanup.gone, false)
  assert.match(check(result, 'lab-cleanup').detail, /"purge":"status 500"/)
  assert.equal(server.trash().length, 1)
})

test('P5-LAB-026 a non-array trash listing fails cleanup closed', async (t) => {
  const { result } = await fullRun(t, { modes: { trash: 'not-array' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'lab-delete').detail, /not iterable/)
  assert.equal(result.cleanup.gone, false)
  const detail = JSON.parse(check(result, 'lab-cleanup').detail)
  assert.equal(detail.leftovers, null)
  assert.match(detail.list, /not iterable/)
  assert.equal(check(result, 'lab-cleanup').pass, false)
})

test('P5-LAB-027 a mid-test console failure still stops, deletes and purges once', async (t) => {
  const { server, result } = await fullRun(t, { modes: { ws: 'fail' } })
  assert.equal(result.pass, false)
  assert.equal(result.cleanup.stopped, true)
  assert.equal(result.cleanup.deleted, true)
  assert.equal(result.cleanup.purged, true)
  assert.equal(result.cleanup.gone, true)
  const destructive = server.requests
    .filter((entry) =>
      (entry.method === 'POST' && entry.path === '/api/v2/labs/lab-1/stop')
      || (entry.method === 'DELETE' && entry.path.startsWith('/api/v2/labs/')))
    .map((entry) => `${entry.method} ${entry.path}`)
  assert.deepEqual(destructive, [
    'POST /api/v2/labs/lab-1/stop',
    'DELETE /api/v2/labs/lab-1',
    'DELETE /api/v2/labs/trash/lab-1'
  ])
})

test('P5-LAB-028 an auth/me failure after login creates no lab', async (t) => {
  const { server, result } = await fullRun(t, { modes: { me: '401' } })
  assert.equal(result.pass, false)
  assert.match(check(result, 'auth-me').detail, /GET \/auth\/me: 401/)
  assert.deepEqual(names(result), [
    'health', 'version', 'ui', 'setup-closed', 'login', 'auth-me'
  ])
  assert.equal(result.lab.created, false)
  assert.equal(result.lab.removed, null)
  assert.equal(result.cleanup.attempted, false)
  assert.equal(server.labs().length, 0)
})

test('P5-LAB-029 a 404 trash purge after delete still counts as gone', async () => {
  const client = stubClient((url, init) => {
    const method = init.method || 'GET'
    if (method === 'DELETE' && url.pathname === '/api/v2/labs/lab-9') {
      return stubResponse(200, { status: 'success' })
    }
    if (method === 'DELETE' && url.pathname === '/api/v2/labs/trash/lab-9') {
      return stubResponse(404, { error: 'Trash entry not found.' })
    }
    if (method === 'GET' && url.pathname === '/api/v2/labs') {
      return stubResponse(200, { data: [] })
    }
    if (method === 'GET' && url.pathname === '/api/v2/labs/trash') {
      return stubResponse(200, { data: [] })
    }
    return stubResponse(500, { error: `unexpected ${method} ${url.pathname}` })
  })
  assert.deepEqual(await deleteLab(client, 'lab-9', 'TeraLab live'), { gone: true })
})

test("P5-LAB-030 cleanup leaves another operator's lab untouched", async (t) => {
  const foreign = 'Other operator lab'
  const { server, result } = await fullRun(t, {
    prepare: async (host) => {
      const other = clientFor(host)
      await checkLogin(other)
      await checkAuthMe(other)
      await createLiveLab(other, foreign)
    }
  })
  assert.equal(result.pass, true, result.error)
  assert.deepEqual(server.labs().map((lab) => lab.name), [foreign])
  assert.deepEqual(server.trash(), [])
  const deletes = server.requests
    .filter((entry) => entry.method === 'DELETE')
    .map((entry) => entry.path)
  assert.deepEqual(deletes, ['/api/v2/labs/lab-2', '/api/v2/labs/trash/lab-2'])
})

test('P5-LAB-031 a re-read keeps the standalone network and fails when it is missing', async (t) => {
  const positive = await fullRun(t)
  assert.equal(positive.result.pass, true, positive.result.error)
  assert.deepEqual(check(positive.result, 'standalone-network').detail, {
    id: '0', name: 'Net-1', interfaces: 1
  })
  const reads = positive.server.requests.filter(
    (entry) => entry.method === 'GET' && entry.path === '/api/v2/labs/lab-1'
  )
  assert.equal(reads.length, 1)

  const negative = await fullRun(t, { modes: { labRead: 'missing-network' } })
  assert.equal(negative.result.pass, false)
  const failed = check(negative.result, 'standalone-network')
  assert.equal(failed.pass, false)
  assert.match(failed.detail, /one-attachment network 0 is missing/)
  assert.match(negative.result.error, /one-attachment network 0 is missing/)
  assert.equal(negative.result.cleanup.gone, true)
})

// --- Evidence, redaction, configuration -----------------------------------

test('P5-EV-001 evidence has the expected shape and private permissions', async (t) => {
  const { result } = await fullRun(t)
  const dir = await mkdtemp(path.join(os.tmpdir(), 'teralab-live-evidence-'))
  t.after(() => rm(dir, { recursive: true, force: true }))
  const file = writeEvidenceFile(result, dir)
  assert.equal(file, path.join(dir, 'live-e2e.json'))
  const parsed = JSON.parse(await readFile(file, 'utf8'))
  assert.equal(parsed.tool, 'teralab-live-e2e')
  assert.equal(parsed.url, result.url)
  assert.equal(parsed.version, VERSION)
  assert.equal(parsed.pass, true)
  assert.equal(parsed.lab.removed, true)
  assert.equal(Array.isArray(parsed.checks), true)
  assert.equal((await stat(file)).mode & 0o777, 0o600)
})

test('P5-EV-002 an evidence directory with a trailing separator resolves live-e2e.json', async (t) => {
  const { result } = await fullRun(t)
  const dir = await mkdtemp(path.join(os.tmpdir(), 'teralab-live-evidence-'))
  t.after(() => rm(dir, { recursive: true, force: true }))
  const file = writeEvidenceFile(result, `${dir}${path.sep}`)
  assert.equal(file, path.join(dir, 'live-e2e.json'))
})

test('P5-EV-003 an echoed password is redacted from the evidence', async (t) => {
  const { result } = await fullRun(t, { modes: { login: 'echo' } })
  assert.equal(result.pass, false)
  assert.match(result.error, /login failed: 401/)
  assert.match(result.error, /\[redacted\]/)
  assert.equal(json(result).includes(PASSWORD), false)
  assert.equal(check(result, 'login').detail.includes(PASSWORD), false)
})

test('P5-EV-004 console tokens and CSRF tokens never reach the evidence', async (t) => {
  const { server, result } = await fullRun(t)
  const tokens = [...server.state.consoleTokens]
  assert.equal(tokens.length, 1)
  assert.equal(json(result).includes(tokens[0]), false)
  for (const session of server.state.sessions.values()) {
    assert.equal(json(result).includes(session.csrf), false)
    assert.equal(json(result).includes(session.id), false)
  }
})

test('P5-EV-005 a page error fails the recomputed result', async (t) => {
  const { run, result } = await fullRun(t)
  assert.equal(result.pass, true)
  run.recorder.pageErrors.push('mock page error')
  const recomputed = run.result()
  assert.equal(recomputed.pass, false)
  assert.deepEqual(recomputed.pageErrors, ['mock page error'])
})

test('P5-EV-006 output inside the repository is rejected', async () => {
  assert.throws(
    () => assertOutDirOutsideRepo(path.join(REPOSITORY_ROOT, 'ui', 'live-out')),
    /TERALAB_E2E_OUT must be outside the repository/
  )
  assert.throws(() => assertOutDirOutsideRepo(REPOSITORY_ROOT), /outside the repository/)
  assert.doesNotThrow(() => assertOutDirOutsideRepo('/var/tmp/teralab/teralab-live-out'))
})

test('P5-EV-007 the live URL is normalised and must be http(s)', () => {
  assert.equal(normalizeBaseUrl('http://127.0.0.1///'), 'http://127.0.0.1')
  assert.equal(normalizeBaseUrl('https://example.invalid/'), 'https://example.invalid')
  assert.throws(() => normalizeBaseUrl('ftp://example.invalid'), /TERALAB_LIVE_URL must be http\(s\)/)
})

test('P5-EV-008 per-request query modes override the server default', async (t) => {
  const server = await mock(t)
  const failing = await fetch(`${server.url}/api/v2/health?mock=health:500`)
  assert.equal(failing.status, 500)
  const mismatched = await fetch(`${server.url}/api/v2/health?mock=health:version-mismatch`)
  assert.equal((await mismatched.json()).version, '0.0.1-mock')
  const normal = await fetch(`${server.url}/api/v2/health`)
  assert.equal(normal.status, 200)
  assert.equal((await normal.json()).version, VERSION)
})

test('P5-EV-009 startup modes come from TERALAB_MOCK_LIVE_MODES', async (t) => {
  const server = await mock(t, {
    env: { TERALAB_MOCK_LIVE_MODES: JSON.stringify({ health: '500' }) }
  })
  const client = clientFor(server)
  await assert.rejects(checkHealth(client), /GET \/health: 500/)
  assert.throws(() => parseMockModes('{not-json'), SyntaxError)
  assert.throws(() => parseMockModes('[1]'), /must be a JSON object/)
})


// --- Evidence redaction boundaries ---------------------------------------

test('P5-EV-010 the recorded error is capped at 800 characters', async (t) => {
  const { run, result } = await fullRun(t)
  assert.equal(result.pass, true)
  await run.abort(`S${'x'.repeat(1200)}`)
  const aborted = run.result()
  assert.equal(aborted.pass, false)
  assert.equal(aborted.error.length, 800)
  assert.match(aborted.error, /^aborted by Sx/)
  assert.equal(aborted.cleanup.gone, true)
})

test('P5-EV-011 evidence timestamps and duration come from the injected clock', () => {
  const fixed = 1_700_000_000_000
  const run = createLiveRun({
    base: 'http://127.0.0.1:9',
    password: PASSWORD,
    expectVersion: VERSION,
    clock: () => fixed,
    randomSuffix: 'c0ffee'
  })
  const result = run.result()
  assert.equal(result.pass, true)
  assert.equal(result.startedAt, '2023-11-14T22:13:20.000Z')
  assert.equal(result.durationMs, 0)
  assert.equal(result.lab.prefix, 'TeraLab live 20231114221320-c0ffee')
  assert.equal(result.lab.created, false)
  assert.equal(result.lab.removed, null)
  assert.deepEqual(result.checks, [])
})

test('P5-EV-012 failed-run evidence carries the error and every check name', async (t) => {
  const { result } = await fullRun(t, { modes: { start: 'error' } })
  const dir = await mkdtemp(path.join(os.tmpdir(), 'teralab-live-evidence-'))
  t.after(() => rm(dir, { recursive: true, force: true }))
  const file = writeEvidenceFile(result, dir)
  const parsed = JSON.parse(await readFile(file, 'utf8'))
  assert.equal(parsed.pass, false)
  assert.match(parsed.error, /Lab start failed/)
  assert.deepEqual(parsed.checks.map((entry) => entry.name), names(result))
  assert.equal(parsed.checks.filter((entry) => entry.pass === false).length, 1)
  assert.equal(parsed.error.length <= 800, true)
})

test('P5-EV-013 client.safe redacts the password, cookie, CSRF and console token', async (t) => {
  const { client } = await loggedInClient(t)
  const cookie = client.session.cookie
  const csrf = client.session.csrf
  assert.notEqual(csrf, '')
  const safe = client.safe(`pwd=${PASSWORD} cookie=${cookie} csrf=${csrf}`)
  assert.equal(safe.includes(PASSWORD), false)
  assert.equal(safe.includes(cookie), false)
  assert.equal(safe.includes(csrf), false)
  assert.equal(safe.split('[redacted]').length - 1, 3)
  client.consoleToken = 'mock-console-token-SYNTHETIC'
  assert.equal(client.safe(`token=${client.consoleToken}`), 'token=[redacted]')
})

// --- Browser module without Chromium --------------------------------------

test('P5-UI-001 a missing Chromium binary is reported without launching', async () => {
  const smoke = createPlaywrightSmoke({
    base: 'http://127.0.0.1:1',
    adminUser: ADMIN,
    password: PASSWORD,
    chromePath: '/nonexistent/chromium'
  })
  await assert.rejects(
    smoke.run(),
    /Chromium not found at \/nonexistent\/chromium \(set TERALAB_CHROME\)/
  )
  assert.equal(smoke.browser, null)
  await smoke.close()
})

test('P5-UI-002 closing before running is idempotent and blocks the launch', async () => {
  const smoke = createPlaywrightSmoke({
    base: 'http://127.0.0.1:1',
    adminUser: ADMIN,
    password: PASSWORD,
    chromePath: '/nonexistent/chromium'
  })
  await smoke.close()
  await smoke.close()
  assert.equal(smoke.closed, true)
  await assert.rejects(smoke.run(), /playwright smoke is already closed/)
})

// --- Browser launch failure boundaries -----------------------------------

test('P5-UI-003 a non-Chromium executable fails the launch without a browser', async () => {
  const smoke = createPlaywrightSmoke({
    base: 'http://127.0.0.1:1',
    adminUser: ADMIN,
    password: PASSWORD,
    chromePath: NOT_CHROMIUM
  })
  await assert.rejects(smoke.run(), (error) => {
    assert.equal(error instanceof Error, true)
    return true
  })
  assert.equal(smoke.browser, null)
  assert.equal(smoke.closed, false)
  await smoke.close()
})

test('P5-UI-004 closing after a failed launch is idempotent', async () => {
  const smoke = createPlaywrightSmoke({
    base: 'http://127.0.0.1:1',
    adminUser: ADMIN,
    password: PASSWORD,
    chromePath: NOT_CHROMIUM
  })
  await assert.rejects(smoke.run())
  await smoke.close()
  await smoke.close()
  assert.equal(smoke.browser, null)
  assert.equal(smoke.closed, true)
  await assert.rejects(smoke.run(), /playwright smoke is already closed/)
})

// --- Live capture scenarios ------------------------------------------------

const CAPTURE_TOOLS = {
  capinfos: async () => ({ ok: true, packets: 3 }),
  tshark: async () => ({ lines: 3, icmp: true })
}
const NO_PROCESSES = async () => ({ stdout: '' })
const PING = async () => ({ icmp: true, via: 'test' })

function captureRunOptions(extra = {}) {
  return {
    runCapture: true,
    captureOptions: {
      tools: CAPTURE_TOOLS,
      exec: NO_PROCESSES,
      sendPing: PING,
      ...extra
    }
  }
}

async function captureLab(t, options = {}) {
  const server = await mock(t, options)
  const client = clientFor(server, options)
  await checkLogin(client)
  await checkAuthMe(client)
  const lab = (await client.call('POST', '/labs', {
    name: `capture-${server.port}`,
    nodes: [{ id: '1', name: 'CAP1', type: 'vpcs', interfaces: [{ id: 0, network_id: '0' }] }],
    networks: [{ id: '0', name: 'CapNet' }]
  })).data
  return { server, client, labId: String(lab.id) }
}

test('P5-CAP-001 the disposable lab has two connected VPCS nodes', () => {
  const lab = captureLabBody('two vpcs')
  assert.equal(lab.nodes.length, 2)
  assert.deepEqual(lab.nodes.map((node) => node.type), ['vpcs', 'vpcs'])
  assert.equal(lab.nodes.every((node) => node.interfaces[0].network_id === '0'), true)
  assert.equal(lab.networks.some((network) => network.id === '0'), true)
})

test('P5-CAP-002 the creation response pins the documented stream contract', async (t) => {
  const { client, labId } = await captureLab(t)
  const info = await createCapture(client, labId)
  assert.equal(info.format, 'pcapng')
  assert.equal(info.expiresIn, 60)
  assert.equal(info.streamPath, '/capture/stream')
  assert.equal(info.streamHeader, 'X-TeraLab-Capture-Token')
  assert.equal(info.wsPath, '/ws/capture')
  assert.equal(info.subprotocol, `teralab.capture.${info.token}`)
  assert.equal(json(client.secrets()).includes(info.token), true)
})

test('P5-CAP-003 a creation response without a subprotocol fails closed', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { capture: 'bad-shape' } })
  await assert.rejects(createCapture(client, labId), /subprotocol does not bind/)
})

test('P5-CAP-004 desktop creation never returns a raw or browser capability', async (t) => {
  const { client, labId } = await captureLab(t)
  const proof = desktopProof()
  const desktop = await createDesktopCapture(client, labId, proof)
  assert.equal(desktop.launchId, proof.launchId)
  assert.equal(desktop.exchangePath, '/api/v2/capture/desktop/exchange')
  assert.equal(desktop.limits.max_seconds > 0, true)
  assert.throws(() => parseDesktopInfo({
    ...proof, launch_id: proof.launchId, id: desktop.id, launch_code: 'x'.repeat(40),
    exchange_path: '/api/v2/capture/desktop/exchange',
    token: 'raw-token-should-never-reach-the-browser', limits: { max_seconds: 60 }
  }), /must not expose token/)
})

test('P5-CAP-005 S256 challenges bind the verifier without exposing it', () => {
  const proof = desktopProof()
  assert.equal(proof.challenge, s256Challenge(proof.verifier))
  assert.notEqual(proof.challenge, proof.verifier)
  assert.equal(proof.challenge.includes(proof.verifier), false)
})

test('P5-CAP-006 a validated raw stream yields pcapng bytes and safe counts', async (t) => {
  const { client, labId } = await captureLab(t)
  const info = await createCapture(client, labId)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-unit-'))
  t.after(() => rm(directory, { recursive: true, force: true }))
  const file = path.join(directory, 'raw.pcapng')
  const stream = await streamPcapng(client, info, file)
  assert.equal(stream.format, 'pcapng')
  assert.equal(stream.bytes > 0, true)
  assert.equal(stream.noStore, true)
  assert.equal(stream.uncompressed, true)
  const validated = await validatePcapng(file, CAPTURE_TOOLS)
  assert.equal(validated.packets, 3)
  assert.equal(hasPcapngMagic(await readFile(file)), true)
})

test('P5-CAP-007 a non-pcapng stream is rejected before validation', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { stream: 'bad-magic' } })
  const info = await createCapture(client, labId)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-unit-'))
  t.after(() => rm(directory, { recursive: true, force: true }))
  await assert.rejects(streamPcapng(client, info, path.join(directory, 'raw.pcapng')), /not pcapng/)
})

test('P5-CAP-008 a raw capability is single-use across streams', async (t) => {
  const { client, labId } = await captureLab(t)
  const info = await createCapture(client, labId)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-unit-'))
  t.after(() => rm(directory, { recursive: true, force: true }))
  await streamPcapng(client, info, path.join(directory, 'one.pcapng'))
  await assert.rejects(streamPcapng(client, info, path.join(directory, 'two.pcapng')), /401/)
})

test('P5-CAP-009 the analyzer receives exact binary pcapng and normalized events', async (t) => {
  const { client, labId } = await captureLab(t)
  const info = await createCapture(client, labId, '1', 0, { max_packets: 2 })
  const result = await collectBrowserCapture(client, info)
  assert.equal(result.format, 'pcapng')
  assert.equal(result.bytes > 0, true)
  assert.equal(result.binaryFrames >= 1, true)
  assert.equal(result.packets, 2)
  assert.equal(result.endReason, 'packet_limit')
  assert.equal(result.complete, true)
})

test('P5-CAP-010 a malformed event envelope fails the analyzer check', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { wsCapture: 'bad-event' } })
  const info = await createCapture(client, labId)
  await assert.rejects(collectBrowserCapture(client, info), /version|event/)
})

test('P5-CAP-011 a wrong WebSocket subprotocol is refused', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { wsCapture: 'wrong-protocol' } })
  const info = await createCapture(client, labId)
  await assert.rejects(collectBrowserCapture(client, info))
})

test('P5-CAP-012 an explicit stop produces a clean user end event', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { captureEndReason: 'user' } })
  const info = await createCapture(client, labId)
  const result = await collectBrowserCapture(client, info, {
    expectedEnd: 'user',
    onOpen: () => createLiveClientStop(client, labId, info.id)
  })
  assert.equal(result.endReason, 'user')
  assert.equal(result.complete, true)
})

test('P5-CAP-013 the desktop exchange returns a one-shot raw capability', async (t) => {
  const { client, labId } = await captureLab(t)
  const desktop = await createDesktopCapture(client, labId, desktopProof())
  const info = await exchangeDesktopCode(client, desktop)
  assert.equal(info.format, 'pcapng')
  assert.equal(info.interfaceIndex, 0)
  assert.equal(info.token.length >= 32, true)
  assert.equal(json(client.secrets()).includes(info.token), true)
})

test('P5-CAP-014 exchange replay and bad S256 proofs are rejected', async (t) => {
  const { client, labId } = await captureLab(t)
  const desktop = await createDesktopCapture(client, labId, desktopProof())
  const proof = desktopProof()
  const bad = await createDesktopCapture(client, labId, proof)
  assert.equal(await exchangeDesktopCode(client, desktop, { statusOnly: true }), 200)
  assert.ok(await exchangeDesktopCode(client, desktop, { statusOnly: true }) >= 400)
  assert.ok(await exchangeDesktopCode(client, {
    ...bad, codeVerifier: desktopProof().verifier
  }, { statusOnly: true }) >= 400)
})

test('P5-CAP-015 the public exchange request carries no cookie or CSRF header', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const desktop = await createDesktopCapture(client, labId, desktopProof())
  await exchangeDesktopCode(client, desktop)
  const exchange = server.requests.find((entry) => entry.path === '/api/v2/capture/desktop/exchange')
  assert.equal(Boolean(exchange), true)
  assert.equal(exchange.headers.cookie, undefined)
  assert.equal(exchange.headers['x-csrf-token'], undefined)
  assert.equal(exchange.body.launch_code, desktop.launchCode)
})

test('P5-CAP-016 a full live run executes the five capture scenarios safely', async (t) => {
  const { result } = await fullRun(t, { run: captureRunOptions() })
  assert.equal(result.pass, true, json(result))
  assert.equal(check(result, 'capture-scenarios')?.pass, true, json(result))
  assert.equal(check(result, 'capture-cleanup')?.pass, true)
  assert.equal(check(result, 'capture-lab-cleanup')?.pass, true)
  assert.equal(result.capture.executed, true)
  assert.equal(result.capture.raw.format, 'pcapng')
  assert.equal(result.capture.raw.trafficMatched, true)
  assert.equal(result.capture.raw.noOriginAccepted, true)
  assert.equal(result.capture.browser.limit.endReason, 'packet_limit')
  assert.equal(result.capture.browser.stop.endReason, 'user')
  assert.equal(result.capture.desktop.replayRejected, true)
  assert.equal(result.capture.desktop.badProofRejected, true)
  assert.equal(result.capture.cleanup.tempFiles, 0)
  assert.equal(json(result).includes(PASSWORD), false)
})

test('P5-CAP-017 evidence carries no capability, filter or packet field', async (t) => {
  const { server, result } = await fullRun(t, { run: captureRunOptions() })
  const tokens = [...server.state.captureTokens, ...[...server.state.launches.values()].map((launch) => launch.launchCode)]
  assert.equal(tokens.length > 0, true)
  const evidence = json(result)
  for (const secret of tokens) assert.equal(evidence.includes(secret), false)
  assert.equal(evidence.includes('icmp'), false)
  assert.equal(evidence.includes('mock frame'), false)
})

test('P5-CAP-018 cleanup refuses surviving capture processes and temp files', async (t) => {
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-cleanup-'))
  t.after(() => rm(directory, { recursive: true, force: true }))
  const before = await processSnapshot({ exec: NO_PROCESSES })
  const busy = async () => ({ stdout: '4242\n4243\n4244\n' })
  await assert.rejects(finishCaptureChecks({ directory, before, exec: busy }), /survived cleanup/)
  const clean = await finishCaptureChecks({ directory, before, exec: NO_PROCESSES })
  assert.equal(clean.tempFiles, 0)
  assert.equal(typeof clean.dumpcap, 'number')
})

test('P5-CAP-019 event validation pins the stable envelope', () => {
  assert.deepEqual(summarizeEvents([
    { v: 1, type: 'ready', id: 'a'.repeat(32), seq: 0, data: {} },
    { v: 1, type: 'packet', id: 'a'.repeat(32), seq: 1, data: {} },
    { v: 1, type: 'end', id: 'a'.repeat(32), seq: 2, data: { reason: 'user' } }
  ], 'user'), { packets: 1, statuses: 0, endReason: 'user', complete: false })
  assert.throws(() => validateEvent({ v: 2, type: 'end', id: 'x', seq: 1, data: {} }), /version/)
})

test('P5-CAP-020 a token-only raw stream without Origin is accepted', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const info = await createCapture(client, labId)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-origin-'))
  t.after(() => rm(directory, { recursive: true, force: true }))
  const file = path.join(directory, 'raw.pcapng')
  const result = await streamWithoutOrigin(client, info, file)
  assert.equal(result.noOriginAccepted, true)
  assert.equal(result.format, 'pcapng')
  assert.equal(hasPcapngMagic(await readFile(file)), true)

  const request = server.requests.find((entry) => entry.path === '/capture/stream')
  assert.equal(Boolean(request), true)
  assert.equal(request.status, 200)
  assert.equal(request.headers.origin, undefined)
  const tokenHeaders = Object.keys(request.headers)
    .filter((name) => name.toLowerCase() === 'x-teralab-capture-token')
  assert.equal(tokenHeaders.length, 1)
  assert.equal(request.headers[tokenHeaders[0]], info.token)
  // Evidence stays a boolean/count/format result: no token or filter text.
  const evidence = json({ noOriginAccepted: result.noOriginAccepted, format: result.format })
  assert.equal(evidence.includes(info.token), false)
  assert.equal(evidence.includes('icmp'), false)
})

test('P5-CAP-021 both VPCS nodes are addressed before an echo reply is accepted', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const result = await generateIcmpTraffic(client, labId, { timeoutMs: 1500 })
  assert.equal(result.matched, true)
  assert.equal(result.configuredNodes, 2)
  assert.equal(result.consoleSessions, 2)
  assert.equal(result.replies, 1)
  assert.equal(result.via, 'console')

  const consoleCalls = server.requests.filter((entry) => /\/nodes\/\d+\/console$/.test(entry.path))
  assert.deepEqual(consoleCalls.map((entry) => entry.node), ['1', '2'])
  const upgrades = server.requests.filter((entry) => entry.path === '/ws/console')
  assert.equal(upgrades.length, 2)
  assert.deepEqual(upgrades[0].commands, [`ip ${ICMP_ADDRESSES.target}`])
  assert.deepEqual(upgrades[1].commands,
    [`ip ${ICMP_ADDRESSES.source}`, `ping ${ICMP_ADDRESSES.target}`])

  // No console text, capability, filter or packet field enters the evidence.
  const evidence = json(result)
  assert.equal(evidence.includes('84 bytes'), false)
  assert.equal(evidence.includes('icmp_seq'), false)
  assert.equal(evidence.includes('10.10.10.'), false)
  for (const session of server.state.sessions.values()) {
    assert.equal(evidence.includes(session.csrf), false)
  }
})

test('P5-CAP-023 the deployed VPCS reply shape is accepted, timeouts are not', () => {
  const address = ICMP_ADDRESSES.target
  const real = '10.10.10.1 icmp_seq=1 ttl=64 time=1.234 ms'
  assert.equal(hasEchoReply(`VPCS> ping ${address}\r\n${real}\r\nVPCS> `, address), true)
  // Older VPCS wording stays accepted for other deployments.
  assert.equal(hasEchoReply(`84 bytes from ${address} icmp_seq=1 ttl=64`, address), true)
  assert.equal(hasEchoReply(`Reply from ${address}: bytes=84 time=1ms`, address), true)
  // Timeout lines, other addresses and the echoed ping command are not replies.
  assert.equal(hasEchoReply(`Request timeout for icmp_seq 1\r\nVPCS> `, address), false)
  assert.equal(hasEchoReply(`${address} icmp_seq=1 ttl=64 Request timeout for icmp_seq 2`, address), false)
  assert.equal(hasEchoReply('10.10.10.9 icmp_seq=1 ttl=64 time=1ms', address), false)
  assert.equal(hasEchoReply(`VPCS> ping ${address}`, address), false)
})

test('P5-CAP-022 a Request timeout line never counts as an echo reply', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { pingReply: 'timeout' } })
  await assert.rejects(generateIcmpTraffic(client, labId, { timeoutMs: 350 }),
    /ICMP console \(no echo reply\) timed out/)
})

test('P5-CAP-024 held raw stream ends with traffic and an explicit stop', async (t) => {
  const { server, client, labId } = await captureLab(t, { modes: { streamHold: 'until-stop' } })
  const info = await createCapture(client, labId)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-held-'))
  t.after(() => rm(directory, { recursive: true, force: true }))
  const file = path.join(directory, 'held.pcapng')
  let stopped = false
  const result = await streamWithoutOrigin(client, info, file, {
    onOpen: async () => {
      const traffic = await PING(client, labId)
      assert.equal(traffic.icmp, true)
      stopped = (await stopCapture(client, labId, info.id)).accepted
    }
  })
  assert.equal(stopped, true)
  assert.equal(result.noOriginAccepted, true)
  assert.equal(hasPcapngMagic(await readFile(file)), true)
  const streamIndex = server.requests.findIndex((entry) => entry.path === '/capture/stream')
  const stopIndex = server.requests.findIndex((entry) =>
    entry.method === 'DELETE' && entry.path.includes(`/captures/${info.id}`))
  assert.equal(streamIndex >= 0 && stopIndex > streamIndex, true)
})

test('P5-CAP-025 packet-limit capture generates traffic after the socket opens', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const info = await createCapture(client, labId, '1', 0, { max_packets: 3, max_seconds: 30 })
  const result = await collectBrowserCapture(client, info, {
    expectedEnd: 'packet_limit',
    onOpen: () => generateIcmpTraffic(client, labId, { timeoutMs: 1500, repeat: 2 })
  })
  assert.equal(result.endReason, 'packet_limit')
  assert.equal(result.packets >= 1, true)
  const wsIndex = server.requests.findIndex((entry) => entry.path === '/ws/capture')
  const consoleIndex = server.requests.findIndex((entry) => /\/nodes\/\d+\/console$/.test(entry.path))
  assert.equal(wsIndex >= 0 && consoleIndex > wsIndex, true)
})

test('P5-CAP-026 user-stop capture generates traffic before the DELETE', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const info = await createCapture(client, labId, '1', 0, { max_packets: 1000, max_seconds: 60 })
  let stopResult = null
  const result = await collectBrowserCapture(client, info, {
    expectedEnd: 'user',
    onOpen: async () => {
      await generateIcmpTraffic(client, labId, { timeoutMs: 1500, repeat: 2 })
      stopResult = await stopCapture(client, labId, info.id)
    }
  })
  assert.equal(result.endReason, 'user')
  assert.equal(stopResult?.accepted, true)
  const wsIndex = server.requests.findIndex((entry) => entry.path === '/ws/capture')
  const consoleIndex = server.requests.findIndex((entry) => /\/nodes\/\d+\/console$/.test(entry.path))
  const stopIndex = server.requests.findIndex((entry) =>
    entry.method === 'DELETE' && entry.path.includes(`/captures/${info.id}`))
  assert.equal(wsIndex >= 0 && consoleIndex > wsIndex && stopIndex > consoleIndex, true)
})

test('P5-CAP-027 raw and desktop streams end by autostop without a DELETE', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-autostop-'))
  t.after(() => rm(directory, { recursive: true, force: true }))

  const rawInfo = await createCapture(client, labId, '1', 0, {
    capture_filter: 'icmp', max_packets: 4, max_seconds: 15
  })
  const rawFile = path.join(directory, 'raw.pcapng')
  const rawStream = await streamWithoutOrigin(client, rawInfo, rawFile, {
    onOpen: async () => { assert.equal((await PING(client, labId)).icmp, true) }
  })
  assert.equal(hasPcapngMagic(await readFile(rawFile)), true)
  assert.equal(rawStream.noOriginAccepted, true)

  const desktop = await createDesktopCapture(client, labId, desktopProof(), {
    capture_filter: 'icmp', max_packets: 4, max_seconds: 15
  })
  const exchanged = await exchangeDesktopCode(client, desktop)
  const desktopFile = path.join(directory, 'desktop.pcapng')
  const desktopStream = await streamPcapng(client, exchanged, desktopFile, {
    onOpen: async () => { assert.equal((await PING(client, labId)).icmp, true) }
  })
  assert.equal(hasPcapngMagic(await readFile(desktopFile)), true)
  assert.equal(desktopStream.bytes > 0, true)

  const deletes = server.requests.filter((entry) => entry.method === 'DELETE'
    && entry.path.includes('/captures/'))
  assert.equal(deletes.length, 0)
})

test('P5-CAP-028 user stop waits for a captured event before the DELETE', async (t) => {
  const { server, client, labId } = await captureLab(t)
  const info = await createCapture(client, labId, '1', 0, { max_packets: 1000, max_seconds: 60 })
  const seen = []
  let capturedBeforeStop = 0
  let stopped = null
  const result = await collectBrowserCapture(client, info, {
    expectedEnd: 'user',
    onOpen: () => generateIcmpTraffic(client, labId, { timeoutMs: 1500, repeat: 3 }),
    onEvent: async (event) => {
      seen.push(event.type)
      if (stopped !== null) return
      const captured = Number(event.data?.captured ?? event.data?.count ?? 0)
      if (event.type === 'packet' || (event.type === 'status' && captured > 0)) {
        capturedBeforeStop = event.type === 'packet' ? 1 : captured
        stopped = await stopCapture(client, labId, info.id)
      }
    }
  })
  assert.equal(result.endReason, 'user')
  assert.equal(capturedBeforeStop >= 1, true)
  assert.equal(stopped?.accepted, true)
  assert.equal(seen.includes('packet') || seen.includes('status'), true)
  const wsIndex = server.requests.findIndex((entry) => entry.path === '/ws/capture')
  const consoleIndex = server.requests.findIndex((entry) => /\/nodes\/\d+\/console$/.test(entry.path))
  const stopIndex = server.requests.findIndex((entry) => entry.method === 'DELETE'
    && entry.path.includes(`/captures/${info.id}`))
  assert.equal(wsIndex >= 0 && consoleIndex > wsIndex && stopIndex > consoleIndex, true)
})

test('P5-CAP-029 a close after a valid end event keeps the end reason', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { wsCaptureClose: 'after-end' } })
  const info = await createCapture(client, labId, '1', 0, { max_packets: 3 })
  const result = await collectBrowserCapture(client, info, { timeoutMs: 1500 })
  assert.equal(result.endReason, 'packet_limit')
  assert.equal(result.complete, true)
  assert.equal(result.bytes > 0, true)
})

test('P5-CAP-030 a close before any terminal event still rejects', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { wsCaptureClose: 'before-end' } })
  const info = await createCapture(client, labId)
  await assert.rejects(collectBrowserCapture(client, info, { timeoutMs: 1500 }),
    /capture WebSocket closed before the end event/)
})

test('P5-CAP-031 an error frame followed by close settles only once', async (t) => {
  const { client, labId } = await captureLab(t, { modes: { wsCaptureClose: 'after-error' } })
  const info = await createCapture(client, labId)
  await assert.rejects(collectBrowserCapture(client, info, { timeoutMs: 1500 }), (error) => {
    assert.match(String(error.message), /capture reported an error event/)
    assert.doesNotMatch(String(error.message), /closed before the end event/)
    return true
  })
})

test('P5-CAP-032 four capture bursts stay within the per-node console cap', async (t) => {
  const server = await mock(t, { modes: { consoleCapacity: 4 } })
  const client = clientFor(server)
  await checkLogin(client)
  await checkAuthMe(client)
  const lab = (await client.call('POST', '/labs', captureLabBody(`console-cap-${server.port}`))).data
  const labId = String(lab.id)
  const directory = await mkdtemp(path.join(os.tmpdir(), 'teralab-cap-consolecap-'))
  t.after(() => rm(directory, { recursive: true, force: true }))

  // No sendPing injection: exercise the real two-session console path four
  // times, with a mock capacity equal to the agent's 60s-window budget of 4.
  const { detail } = await runLiveCaptureChecks(client, labId, {
    tempRoot: directory,
    tools: CAPTURE_TOOLS,
    exec: NO_PROCESSES
  })
  const counts = {}
  for (const entry of server.requests.filter((e) => /\/nodes\/\d+\/console$/.test(e.path))) {
    counts[entry.node] = (counts[entry.node] || 0) + 1
  }
  assert.deepEqual(counts, { 1: 4, 2: 4 })
  assert.equal(server.requests.some((entry) => entry.status === 429), false)
  assert.equal(detail.traffic.raw.consoleSessions, 2)
  assert.equal(detail.traffic.desktop.consoleSessions, 2)
  assert.equal(detail.raw.trafficMatched, true)
})

test('P5-CAP-033 exchange results omit interface_index but reject a wrong one', async (t) => {
  const body = {
    id: 'a'.repeat(32),
    token: 't'.repeat(40),
    expires_in: 60,
    format: 'pcapng',
    stream_method: 'POST',
    stream_path: '/capture/stream',
    stream_header: 'X-TeraLab-Capture-Token',
    limits: { max_packets: 4, max_bytes: 16777216, max_seconds: 15, snaplen: 0 }
  }
  assert.equal(Object.hasOwn(body, 'interface_index'), false)
  const parsed = parseExchangedInfo(body, 0)
  assert.equal(parsed.interfaceIndex, 0)
  assert.equal(parsed.streamPath, '/capture/stream')
  assert.throws(() => parseExchangedInfo({ ...body, interface_index: 1 }, 0),
    /interface index 1 != 0/)

  // End-to-end: the mock exchange now mirrors the real omitted field, and a
  // deliberately present mismatched index is still refused.
  const { client, labId } = await captureLab(t)
  const desktop = await createDesktopCapture(client, labId, desktopProof())
  assert.equal((await exchangeDesktopCode(client, desktop)).interfaceIndex, 0)
  const wrong = await captureLab(t, { modes: { exchangeIndex: 'wrong' } })
  const wrongDesktop = await createDesktopCapture(wrong.client, wrong.labId, desktopProof())
  await assert.rejects(exchangeDesktopCode(wrong.client, wrongDesktop),
    /interface index 1 != 0/)
})

const jsonResponse = (status, body) => stubResponse(status, body, { 'content-type': 'application/json' })

test('P5-MCP-001 optional MCP live scenario checks discover, scope, resources and revocation', async () => {
  let revoked = false
  const token = 'tl_synthetic_mcp_token_0001'
  const client = stubClient(async (url, init = {}) => {
    if (url.pathname === '/api/v2/system/tokens' && init.method === 'POST') {
      return jsonResponse(201, { data: { id: 'tok1', token } })
    }
    if (url.pathname === '/api/v2/system/tokens/tok1' && init.method === 'DELETE') {
      revoked = true
      return jsonResponse(200, { status: 'success' })
    }
    if (url.pathname === '/mcp' && init.method === 'POST') {
      if (revoked) return jsonResponse(401, { status: 'error', message: 'Invalid API token.' })
      const headers = init.headers || {}
      assert.equal(headers.Authorization, `Bearer ${token}`)
      assert.equal(Object.hasOwn(headers, 'Cookie'), false)
      const body = JSON.parse(init.body)
      if (body.method === 'server/discover') {
        return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { supportedVersions: ['2026-07-28'] } })
      }
      if (body.method === 'tools/list') {
        return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { tools: [{ name: 'list_labs' }] } })
      }
      if (body.method === 'resources/list') {
        return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { resources: [{ uri: 'teralab://server/info' }] } })
      }
      if (body.method === 'resources/read') {
        return jsonResponse(200, {
          jsonrpc: '2.0',
          id: 1,
          result: { contents: [{ uri: body.params.uri, text: JSON.stringify({ mcpProtocolVersion: '2026-07-28' }) }] }
        })
      }
      if (body.method === 'tools/call') {
        const name = body.params.name
        if (name === 'list_labs') {
          return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { structuredContent: { ok: true, data: [] } } })
        }
        return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { isError: true, structuredContent: { ok: false } } })
      }
      return jsonResponse(404, { jsonrpc: '2.0', id: 1, error: { code: -32601, message: 'no method' } })
    }
    return jsonResponse(404, { status: 'error', message: 'not found' })
  })
  client.session = { cookie: 'session=1', csrf: 'csrf-token' }
  const detail = await checkMcp(client)
  assert.deepEqual(detail, { protocolVersion: '2026-07-28', tools: 1, resources: 1, revoked: true })
  assert.equal(revoked, true)
  assert.equal(JSON.stringify(detail).includes(token), false)
  assert.equal(client.safe(`Bearer ${token}`), 'Bearer [redacted]')
})

test('P5-MCP-002 optional MCP live scenario rejects a read-only token that sees a write tool', async () => {
  const token = 'tl_synthetic_mcp_token_0002'
  const client = stubClient(async (url, init = {}) => {
    if (url.pathname === '/api/v2/system/tokens' && init.method === 'POST') {
      return jsonResponse(201, { data: { id: 'tok2', token } })
    }
    if (url.pathname === '/api/v2/system/tokens/tok2' && init.method === 'DELETE') {
      return jsonResponse(200, { status: 'success' })
    }
    if (url.pathname === '/mcp' && init.method === 'POST') {
      const body = JSON.parse(init.body)
      if (body.method === 'server/discover') {
        return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { supportedVersions: ['2026-07-28'] } })
      }
      if (body.method === 'tools/list') {
        return jsonResponse(200, { jsonrpc: '2.0', id: 1, result: { tools: [{ name: 'list_labs' }, { name: 'start_lab' }] } })
      }
    }
    return jsonResponse(404, { status: 'error' })
  })
  client.session = { cookie: 'session=1', csrf: 'csrf-token' }
  await assert.rejects(checkMcp(client), /read-only token sees a write tool/)
})

test('P5-MCP-003 opted-in live run records the MCP check in evidence', async (t) => {
  const { server, result } = await fullRun(t, { run: { runMcp: true } })
  assert.equal(result.pass, true)
  const mcp = check(result, 'mcp')
  assert.ok(mcp, 'missing mcp check in live result')
  assert.equal(mcp.pass, true)
  assert.deepEqual(mcp.detail, {
    protocolVersion: '2026-07-28',
    tools: 1,
    resources: 1,
    revoked: true
  })
  const dir = await mkdtemp(path.join(os.tmpdir(), 'teralab-mcp-evidence-'))
  t.after(() => rm(dir, { recursive: true, force: true }))
  const file = writeEvidenceFile(result, dir)
  const parsed = JSON.parse(await readFile(file, 'utf8'))
  const saved = parsed.checks.find((entry) => entry.name === 'mcp')
  assert.ok(saved)
  assert.equal(saved.pass, true)
  assert.equal(saved.detail.protocolVersion, '2026-07-28')
  for (const token of server.state.mcpTokens.values()) {
    assert.equal(json(result).includes(token), false)
  }
})

test('P5-MCP-004 opted-in live run fails hard and records an MCP failure', async (t) => {
  const { result } = await fullRun(t, { modes: { mcp: 'fail' }, run: { runMcp: true } })
  assert.equal(result.pass, false)
  const mcp = check(result, 'mcp')
  assert.ok(mcp, 'missing mcp check in failed result')
  assert.equal(mcp.pass, false)
  assert.match(String(mcp.detail), /MCP discover returned 500/)
  assert.match(String(result.error), /MCP discover returned 500/)
  assert.deepEqual(names(result).filter((name) => name === 'mcp'), ['mcp'])
})

async function createLiveClientStop(client, labId, captureId) {
  const result = await client.api('DELETE',
    `/labs/${labId}/nodes/1/interfaces/0/captures/${captureId}`)
  return result.response.ok || result.status === 404
}
