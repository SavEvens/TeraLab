// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Real-stack E2E through the installed Apache /ui/ + /api + /ws paths.
// Requires TERALAB_APACHE_URL (default http://127.0.0.1:18080), a running
// agent/API, TERALAB_ADMIN_PASSWORD or TERALAB_ADMIN_PASSWORD_FILE,
// TERALAB_TEST_IMAGE (a small disposable qcow2) and TERALAB_TEST_ISO (a small
// bootable ISO). TERALAB_EXPECT_VERSION overrides the repository
// TERALAB_VERSION.

import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { setTimeout as sleep } from 'node:timers/promises'
import { chromium } from 'playwright-core'
import WebSocket from 'ws'
import { adminPassword, expectedVersion, sessionCookie } from './live-utils.mjs'
import { apacheNode as node } from './lib/apache-fixture.mjs'

const base = (process.env.TERALAB_APACHE_URL || 'http://127.0.0.1:18080').replace(/\/$/, '')
const adminUser = process.env.TERALAB_ADMIN_USER || 'admin'
const outDir = process.env.TERALAB_E2E_OUT || path.join(os.tmpdir(), 'teralab-apache-e2e')

function requiredTestFile(name, description) {
  const value = process.env[name]
  if (!value) throw new Error(`${name} is required (${description})`)
  if (!existsSync(value)) throw new Error(`${name} does not exist: ${value}`)
  return value
}

let password
let qcow2
let iso
let expectVersion
try {
  password = adminPassword(process.env).password
  qcow2 = requiredTestFile('TERALAB_TEST_IMAGE', 'a small disposable qcow2 image')
  iso = requiredTestFile('TERALAB_TEST_ISO', 'a small bootable ISO for the VNC node')
  expectVersion = expectedVersion(process.env)
} catch (error) {
  console.error(`APACHE_E2E_ENV_ERROR ${error.message}`)
  process.exit(1)
}
mkdirSync(outDir, { recursive: true })

const stamp = Date.now()
const created = { labs: [], templates: [], images: [] }
let session = null

async function call(method, apiPath, body) {
  const headers = { Accept: 'application/json' }
  if (session) {
    headers.Cookie = session.cookie
    headers['X-CSRF-Token'] = session.csrf
  }
  if (body !== undefined && !(body instanceof FormData)) {
    headers['Content-Type'] = 'application/json'
    body = JSON.stringify(body)
  }
  const response = await fetch(`${base}/api/v2${apiPath}`, { method, headers, body })
  const text = await response.text()
  let data = null
  try { data = text ? JSON.parse(text) : null } catch {}
  if (!response.ok) throw new Error(`${method} ${apiPath}: ${response.status} ${text.slice(0, 300)}`)
  return data
}

async function login() {
  const response = await fetch(`${base}/api/v2/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ username: adminUser, password })
  })
  if (!response.ok) throw new Error(`login failed: ${response.status} ${await response.text()}`)
  const data = await response.json()
  const cookie = sessionCookie(response)
  if (!cookie.cookie) {
    throw new Error('login response did not set a session cookie (teralab_session)')
  }
  return { cookie: cookie.cookie, csrf: data.csrf_token, cookieSecure: cookie.secure }
}

/**
 * Pick the first visible locator from a list of acceptable selectors. The
 * capture dock gives each analyzer tab a stable `data-capture` marker; older
 * selectors are kept as fallbacks so this real-stack check survives small
 * layout changes in the Vue components.
 */
async function firstVisible(page, selectors) {
  for (const selector of selectors) {
    const locator = page.locator(selector)
    if (await locator.count()) return locator.first()
  }
  throw new Error(`none of these capture selectors is present: ${selectors.join(', ')}`)
}

function isPcapng(file) {
  if (!file) return false
  const magic = readFileSync(file).subarray(0, 4).toString('hex')
  return magic === '0a0d0d0a' || magic === '0d0a0a0d'
}

async function createLab(name, nodes, networks = [{ id: '0', name: 'Net-1' }]) {
  const lab = (await call('POST', '/labs', { name, nodes, networks })).data
  created.labs.push(lab.id)
  return lab
}

async function cleanup() {
  for (const id of created.labs) {
    try { await call('POST', `/labs/${id}/stop`) } catch {}
    try { await call('DELETE', `/labs/${id}`) } catch {}
    try { await call('DELETE', `/labs/trash/${id}`) } catch {}
  }
  for (const id of created.templates) {
    try { await call('DELETE', `/templates/${id}`) } catch {}
  }
  for (const id of created.images) {
    try { await call('DELETE', `/images/${id}`) } catch {}
  }
}

let browser
try {
  session = await login()
  const version = await call('GET', '/version')
  const health = await call('GET', '/health')
  if (version.version !== expectVersion || health.version !== expectVersion) {
    throw new Error(`version mismatch: ${version.version}/${health.version} (expected ${expectVersion})`)
  }
  if (session.cookieSecure) throw new Error('session cookie is Secure over plain HTTP')

  const vnc = await createLab(`Apache VNC ${stamp}`, [
    node(1, 'VNC1', 'qemu', {
      template: 'linux',
      iso,
      console: 'vnc'
    })
  ])
  const consoleLab = await createLab(`Apache Console ${stamp}`, [node(1, 'PC1', 'vpcs'), node(2, 'PC2', 'vpcs')])
  const nodes = Array.from({ length: 100 }, (_, index) => ({
    id: String(index + 1),
    name: `N${index + 1}`,
    type: 'qemu',
    cpu: 1,
    ram: 256,
    interfaces: [{ id: 0, network_id: String(index % 10) }],
    left: 60 + (index % 10) * 180,
    top: 60 + Math.floor(index / 10) * 110
  }))
  const networks = Array.from({ length: 10 }, (_, index) => ({ id: String(index), name: `Net-${index}` }))
  const big = await createLab(`Apache 100 ${stamp}`, nodes, networks)

  const chrome = process.env.TERALAB_CHROME || ['/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome'].find((candidate) => existsSync(candidate))
  if (!chrome) throw new Error('no Chromium/Chrome binary found')
  browser = await chromium.launch({ executablePath: chrome, headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] })
  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } })
  const errors = []
  page.on('pageerror', (error) => errors.push(error.message))
  page.on('console', (message) => {
    if (message.type() === 'error' && !message.text().includes('Failed to load resource')) errors.push(message.text())
  })
  page.on('response', async (response) => {
    if (response.status() >= 400 && response.url().includes('/api/v2/')) {
      console.error('HTTP', response.status(), response.url(), (await response.text().catch(() => '')).slice(0, 300))
    }
  })

  await page.goto(`${base}/ui/login`)
  await page.getByLabel('Username').fill(adminUser)
  await page.getByLabel('Password').fill(password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await page.waitForURL('**/ui/labs')

  // Drag-and-drop .unl import through Apache multipart handling.
  const dropped = `<?xml version="1.0" encoding="UTF-8"?>
<lab name="Dropped Apache ${stamp}" id="11111111-1111-4111-8111-${String(stamp).slice(-12)}" version="1">
<topology><nodes><node id="1" name="PC1" type="vpcs" console="telnet" cpu="1" ram="128" ethernet="1">
<interface id="0" name="eth0" type="ethernet" network_id="0"/></node></nodes>
<networks><network id="0" name="Net-1" type="bridge"/></networks></topology></lab>`
  const dropFile = path.join(outDir, 'dropped.unl')
  writeFileSync(dropFile, dropped)
  const droppedXml = Buffer.from(dropped, 'utf8').toString('base64')
  await page.evaluate((payload) => {
    const bytes = Uint8Array.from(atob(payload), (char) => char.charCodeAt(0))
    const transfer = new DataTransfer()
    transfer.items.add(new File([bytes], 'dropped.unl', { type: 'application/xml' }))
    document.querySelector('.labs').dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: transfer }))
  }, droppedXml)
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /imported/i.test(toast.textContent || '')), null, { timeout: 15000 })
  const droppedLink = page.getByRole('link', { name: new RegExp(`Dropped Apache ${stamp}`) })
  await droppedLink.waitFor({ timeout: 15000 }).catch(() => {})
  const droppedVisible = await droppedLink.count()
  if (!droppedVisible) throw new Error('drag-drop import did not appear in the lab list')
  const imported = (await call('GET', '/labs')).data.find((lab) => lab.name === `Dropped Apache ${stamp}`)
  if (imported) created.labs.push(imported.id)

  // Templates: duplicate, import, export through the UI.
  await page.getByRole('link', { name: 'Appliances' }).click()
  await page.waitForURL('**/ui/appliances')
  await page.getByRole('tab', { name: 'Templates' }).click()
  await page.waitForURL(/\/ui\/appliances\?tab=templates$/)
  await page.waitForFunction(() => document.querySelectorAll('.palette li').length > 40, null, { timeout: 20000 })
  await page.locator('.palette li', { hasText: 'linux' }).first().click()
  await page.waitForSelector('.template-editor textarea')
  const beforeTemplates = await page.locator('.palette li').count()
  const beforeTemplateIds = new Set((await call('GET', '/templates')).data.map((template) => template.id))
  await page.getByRole('button', { name: 'Duplicate' }).click()
  await page.waitForFunction((count) => document.querySelectorAll('.palette li').length > count, beforeTemplates, { timeout: 20000 })
  const copy = (await call('GET', '/templates')).data.find((template) => !beforeTemplateIds.has(template.id))
  if (copy) created.templates.push(copy.id)

  const importId = `apache-import-${stamp}`
  const importYaml = `schema: 1\nid: ${importId}\nname: Apache Import\nkind: vpcs\ndefaults:\n  ethernet: 1\noptions: {}\n`
  const importFile = path.join(outDir, 'import.yaml')
  writeFileSync(importFile, importYaml)
  const beforeImport = await page.locator('.palette li').count()
  await page.locator('.toolbar input[type=file]').setInputFiles(importFile)
  await page.waitForFunction((count) => document.querySelectorAll('.palette li').length > count, beforeImport, { timeout: 20000 })
  created.templates.push(importId)
  const downloadPromise = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Export' }).click()
  const exported = (await downloadPromise).suggestedFilename()
  if (!exported.endsWith('.yaml')) throw new Error(`template export filename invalid: ${exported}`)

  // Images: upload, rename, map template through the UI.
  await page.getByRole('link', { name: 'Appliances' }).click()
  await page.waitForURL('**/ui/appliances')
  await page.getByRole('tab', { name: 'Images' }).click()
  await page.waitForURL(/\/ui\/appliances\?tab=images$/)
  const beforeImageIds = new Set((await call('GET', '/images')).data.map((image) => image.id))
  await page.locator('.images-view input[type=file]').setInputFiles(qcow2)
  await page.getByRole('button', { name: 'Upload' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /uploaded/i.test(toast.textContent || '')), null, { timeout: 30000 })
  await page.waitForSelector('.images-view tbody tr')
  const uploaded = (await call('GET', '/images')).data.find((image) => !beforeImageIds.has(image.id))
  if (!uploaded) throw new Error('uploaded image not found')
  created.images.push(uploaded.id)
  const uploadedRow = () => page.locator('.images-view tbody tr').filter({ hasText: uploaded.path })
  await uploadedRow().getByRole('button', { name: 'Rename' }).click()
  await page.waitForSelector('.rename-modal')
  await page.locator('.rename-modal input[aria-label="Display name"]').fill(`Apache Image ${stamp}`)
  await page.locator('.rename-modal').getByRole('button', { name: 'Save' }).click()
  await page.waitForFunction((name) => document.querySelector('.images-view tbody')?.textContent.includes(name), `Apache Image ${stamp}`, { timeout: 10000 })
  await uploadedRow().locator('select').selectOption('linux')
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /Template mapped/i.test(toast.textContent || '')), null, { timeout: 10000 })
  const imageRow = await uploadedRow().innerText()

  // ISO fixture: upload through the same Images UI (kind=iso) so the VNC
  // node's iso reference exists in the image store at lab start. The
  // upload may return a pre-existing row (checksum match) instead of a
  // new one; only a newly created image is registered for cleanup.
  const beforeIsoIds = new Set((await call('GET', '/images')).data.map((image) => image.id))
  const expectedIsoReference = path.basename(iso).replace(/[^A-Za-z0-9._-]/g, '_').replace(/^\.+/, '')
  await page.getByLabel('Image kind').selectOption('iso')
  await page.locator('.images-view input[type=file]').setInputFiles(iso)
  await page.getByRole('button', { name: 'Upload' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /uploaded/i.test(toast.textContent || '')), null, { timeout: 30000 })
  let uploadedIso = null
  for (let attempt = 0; attempt < 60 && !uploadedIso; attempt++) {
    const allImages = (await call('GET', '/images')).data
    uploadedIso = allImages.find((image) => !beforeIsoIds.has(image.id) && image.kind === 'iso')
      || allImages.find((image) => image.kind === 'iso' && image.reference === expectedIsoReference)
    if (!uploadedIso) await sleep(500)
  }
  if (!uploadedIso) throw new Error('uploaded iso image not found')
  if (!beforeIsoIds.has(uploadedIso.id)) created.images.push(uploadedIso.id)
  if (uploadedIso.reference) {
    const vncLab = (await call('GET', `/labs/${vnc.id}`)).data
    const vncNode = (vncLab.node_list || []).find((node) => node.id === '1')
    if (vncNode && vncNode.iso !== uploadedIso.reference) {
      await call('PUT', `/labs/${vnc.id}`, {
        revision: vncLab.revision,
        nodes: (vncLab.node_list || []).map((node) => node.id === '1' ? { ...node, iso: uploadedIso.reference } : node)
      })
    }
  }

  // VNC console on a real QEMU node through Apache /ws/vnc.
  await page.getByRole('link', { name: 'Labs', exact: true }).click()
  await page.waitForURL('**/ui/labs')
  await page.getByRole('link', { name: new RegExp(`Apache VNC ${stamp}`) }).click()
  await page.waitForSelector('.lab-node')
  const imageSelect = page.locator('.inspector label').filter({ hasText: 'Image' }).locator('select')
  await page.locator('.lab-node').first().click()
  const imageOptions = await imageSelect.locator('option').allTextContents()
  if (!imageOptions.some((option) => option.includes(`Apache Image ${stamp}`))) {
    throw new Error('inspector image picker missing the uploaded image')
  }
  await page.getByRole('button', { name: 'Start lab' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /start/i.test(toast.textContent || '')), null, { timeout: 20000 })
  await page.getByRole('button', { name: 'Console' }).click()
  await page.waitForSelector('.vnc canvas', { state: 'attached', timeout: 30000 })
  await page.waitForFunction(() => {
    const canvas = document.querySelector('.vnc canvas')
    const rect = canvas?.getBoundingClientRect()
    return rect && rect.width > 100 && rect.height > 100
  }, null, { timeout: 20000 })
  await page.waitForTimeout(1500)
  const vncError = await page.locator('.vnc-wrap .error').count()
  await page.screenshot({ path: `${outDir}/apache-vnc.png`, fullPage: true })

  // Telnet WebSockets through Apache /ws/console on the two VPCS nodes.
  // The capability travels in Sec-WebSocket-Protocol, never in the URL.
  // Both nodes are addressed here (the smoke capture flow's mechanism:
  // ui/e2e/lib/live-capture.mjs) so the capture below has a proven
  // traffic source — PC2 pings PC1 once the capture dock is open. An
  // idle, unaddressed VPCS node emits no capturable frames.
  await call('POST', `/labs/${consoleLab.id}/start`)
  const consoleInfo = (await call('POST', `/labs/${consoleLab.id}/nodes/1/console`)).data
  if (!consoleInfo.token) throw new Error('console response is missing the capability token')
  const consoleWs = new URL(consoleInfo.ws_path, base)
  consoleWs.searchParams.delete('token')
  consoleWs.protocol = consoleWs.protocol === 'https:' ? 'wss:' : 'ws:'
  const ws = new WebSocket(consoleWs, [`teralab.console.${consoleInfo.token}`], { origin: new URL(base).origin })
  let consoleText = ''
  let consoleError = null
  ws.on('error', (error) => { consoleError = error })
  await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('telnet console timeout')), 15000)
    ws.on('message', (data) => {
      consoleText += data.toString()
      if (consoleText.includes('VPCS')) { clearTimeout(timer); resolve() }
    })
    ws.on('error', (error) => { clearTimeout(timer); reject(error) })
  })
  const promptAfter = (text, needle) => {
    const at = text.indexOf(needle)
    return at >= 0 && text.indexOf('>', at) >= 0
  }
  const waitForConsole = async (predicate, label) => {
    const deadline = Date.now() + 15000
    while (!predicate()) {
      if (consoleError) throw consoleError
      if (Date.now() > deadline) throw new Error(`console wait timeout: ${label}`)
      await sleep(100)
    }
  }
  await waitForConsole(() => consoleText.includes('>'), 'PC1 prompt')
  ws.send('ip 10.10.10.1\r')
  await waitForConsole(() => promptAfter(consoleText, 'ip 10.10.10.1'), 'PC1 addressing')

  const pc2Info = (await call('POST', `/labs/${consoleLab.id}/nodes/2/console`)).data
  if (!pc2Info.token) throw new Error('PC2 console response is missing the capability token')
  const pc2WsUrl = new URL(pc2Info.ws_path, base)
  pc2WsUrl.searchParams.delete('token')
  pc2WsUrl.protocol = pc2WsUrl.protocol === 'https:' ? 'wss:' : 'ws:'
  const pc2Ws = new WebSocket(pc2WsUrl, [`teralab.console.${pc2Info.token}`], { origin: new URL(base).origin })
  let pc2Text = ''
  let pc2Error = null
  pc2Ws.on('message', (data) => { pc2Text += data.toString() })
  pc2Ws.on('error', (error) => { pc2Error = error })
  const waitForPc2 = async (predicate, label) => {
    const deadline = Date.now() + 15000
    while (!predicate()) {
      if (pc2Error) throw pc2Error
      if (Date.now() > deadline) throw new Error(`PC2 console wait timeout: ${label}`)
      await sleep(100)
    }
  }
  await waitForPc2(() => /VPCS/i.test(pc2Text) && pc2Text.includes('>'), 'PC2 prompt')
  pc2Ws.send('ip 10.10.10.2\r')
  await waitForPc2(() => promptAfter(pc2Text, 'ip 10.10.10.2'), 'PC2 addressing')

  // Browser capture analyzer through the real Apache /ws/capture proxy: open
  // the node's Capture submenu, start a browser capture, inspect live rows,
  // details and hex, export pcapng, then stop. The console lab is still
  // running at this point, so its VPCS interface is a valid capture target.
  await page.goto(`${base}/ui/labs`)
  await page.getByRole('link', { name: new RegExp(`Apache Console ${stamp}`) }).click()
  await page.waitForSelector('.lab-node')
  await page.locator('.lab-node').first().click({ button: 'right' })
  const captureMenu = page.getByText('Capture', { exact: true }).first()
  await captureMenu.waitFor({ state: 'visible', timeout: 15000 })
  await captureMenu.hover()
  const interfaceItem = await firstVisible(page, [
    '.context-submenu [data-interface-index="0"]',
    '.context-menu button:has-text("eth0")',
    '.context-menu li:has-text("Port 0")'
  ])
  await interfaceItem.click()
  const browserAction = page.getByRole('button', { name: /View in browser/i })
  await browserAction.waitFor({ state: 'visible', timeout: 15000 })
  await browserAction.click()

  // Capture start is async: the store awaits the create-capture API
  // response before pushing the dock tab, so wait for the dock to
  // render instead of probing for it immediately after the click.
  await page.waitForSelector('[data-capture="active"]', { timeout: 20000 })
  pc2Ws.send('ping 10.10.10.1\rping 10.10.10.1\rping 10.10.10.1\r')

  const captureDock = await firstVisible(page, [
    '[data-capture="active"]', '.capture-view', '.capture-tab'
  ])
  await captureDock.waitFor({ state: 'visible', timeout: 20000 })
  await page.waitForSelector('[data-capture="active"] .capture-row', { timeout: 30000 })
  const packetRow = await firstVisible(page, [
    '[data-capture="active"] .capture-row',
    '.capture-view tbody tr', '.packet-row'
  ])
  await packetRow.waitFor({ state: 'visible', timeout: 30000 })
  await page.waitForFunction(() => {
    const rows = document.querySelectorAll('.capture-row, .capture-view tbody tr, .packet-row')
    return rows.length > 0 && [...rows].some((row) => (row.textContent || '').trim() !== '')
  }, null, { timeout: 30000 })
  const packetCount = await page.locator('.capture-row, .capture-view tbody tr, .packet-row').count()
  await packetRow.first().click()
  const details = await firstVisible(page, [
    '[data-capture="active"] .capture-details', '.capture-view .packet-details', '.protocol-tree'
  ])
  const hex = await firstVisible(page, [
    '[data-capture="active"] .capture-hex', '.capture-view .packet-hex', '.packet-hex'
  ])
  const detailsVisible = await details.isVisible()
  const hexVisible = await hex.isVisible()

  const captureDownloadPromise = page.waitForEvent('download', { timeout: 30000 })
  await page.getByRole('button', { name: /Export/i }).click()
  const captureDownload = await captureDownloadPromise
  const captureName = captureDownload.suggestedFilename()
  if (!captureName.endsWith('.pcapng')) throw new Error(`capture export filename invalid: ${captureName}`)
  const captureValid = isPcapng(await captureDownload.path())
  if (!captureValid) throw new Error('exported capture is not pcapng')
  try { ws.close() } catch {}
  try { pc2Ws.close() } catch {}

  // The editor now exposes Stop lab, Stop node and Stop capture in the same
  // viewport. This step stops only the active browser capture; keep the target
  // scoped to the active capture pane and use the exact accessible name.
  const activeCapturePane = page.locator('.console-pane[data-capture="active"]')
  await activeCapturePane.getByRole('button', { name: 'Stop capture', exact: true }).click()
  await page.waitForFunction(() => {
    const body = document.body?.textContent || ''
    return /stopped|complete/i.test(body)
  }, null, { timeout: 20000 }).catch(() => {})
  await call('POST', `/labs/${consoleLab.id}/stop`)

  // 100-node open and interaction FPS.
  await page.goto(`${base}/ui/labs`)
  const largeStart = Date.now()
  await page.getByRole('link', { name: new RegExp(`Apache 100 ${stamp}`) }).click()
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 100, null, { timeout: 20000 })
  const largeMs = Date.now() - largeStart
  await page.evaluate(() => {
    window.__frames = 0
    window.__done = false
    const start = performance.now()
    function loop(now) {
      window.__frames++
      if (now - start < 2000) requestAnimationFrame(loop)
      else window.__done = true
    }
    requestAnimationFrame(loop)
  })
  const box = await page.locator('.canvas').boundingBox()
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
  await page.mouse.down()
  for (let step = 0; step < 20; step++) {
    await page.mouse.move(box.x + box.width / 2 - step * 12, box.y + box.height / 2 - step * 4)
    await sleep(90)
  }
  await page.mouse.up()
  await page.waitForFunction(() => window.__done === true, null, { timeout: 5000 })
  const fps = Math.round((await page.evaluate(() => window.__frames)) / 2)
  await page.screenshot({ path: `${outDir}/apache-100.png`, fullPage: true })

  const result = {
    version: version.version,
    cookieSecure: session.cookieSecure,
    templateExport: exported,
    templateImport: importId,
    imageRow: imageRow.replace(/\s+/g, ' ').trim(),
    imageOptions,
    dragDrop: droppedVisible > 0,
    vncError,
    telnetConsole: consoleText.includes('VPCS'),
    capture: {
      submenu: true,
      packets: packetCount,
      details: detailsVisible,
      hex: hexVisible,
      format: captureValid ? 'pcapng' : 'unknown',
      stopped: true
    },
    largeMs,
    fps,
    pageErrors: errors
  }
  console.log(JSON.stringify(result, null, 2))

  if (errors.length) throw new Error(`page errors: ${errors.join('; ')}`)
  if (!imageRow.includes(`Apache Image ${stamp}`)) throw new Error('image rename failed')
  if (vncError !== 0) throw new Error('VNC reported an error')
  if (!consoleText.includes('VPCS')) throw new Error('telnet console did not produce VPCS output')
  if (packetCount < 1 || !detailsVisible || !hexVisible || !captureValid) {
    throw new Error('browser capture did not produce rows, details, hex and a valid pcapng export')
  }
  if (fps < 30) throw new Error(`low interaction fps: ${fps}`)
  if (largeMs > 10000) throw new Error(`slow 100-node open: ${largeMs}ms`)
  console.log('APACHE_UI_E2E_OK')
} catch (error) {
  if (browser) {
    const pages = browser.contexts().flatMap((context) => context.pages())
    if (pages[0]) {
      console.error('FAIL_URL', pages[0].url())
      console.error('FAIL_BODY', (await pages[0].locator('body').innerText().catch(() => '')).slice(0, 1200))
      await pages[0].screenshot({ path: `${outDir}/apache-failure.png`, fullPage: true }).catch(() => {})
    }
  }
  throw error
} finally {
  try { await cleanup() } catch (error) { console.error('CLEANUP_FAILED', error.message) }
  await browser?.close()
}
