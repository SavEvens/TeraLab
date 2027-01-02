// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { spawn } from 'node:child_process'
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { setTimeout as sleep } from 'node:timers/promises'
import { chromium, selectors } from 'playwright-core'
import { expectedVersion } from './live-utils.mjs'
import { startMockServer } from './mock-server.mjs'

// The UI uses data-test for stable, distributable test hooks.
selectors.setTestIdAttribute('data-test')

const uiPort = 5173
const mockPort = 8099
const outDir = process.env.TERALAB_E2E_OUT || path.join(os.tmpdir(), 'teralab-ui-e2e')
mkdirSync(outDir, { recursive: true })

// The rail footer renders the product version; derive it from TERALAB_VERSION
// (or TERALAB_EXPECT_VERSION) instead of pinning a literal in this test.
const expectedVersionPattern = new RegExp(
  expectedVersion(process.env).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'),
  'i'
)

// Generic, distributable YAML: template ids and a store reference only.
const yamlDocument = (name, { nodes = 2, networks = 1, image = false } = {}) => {
  const lines = ['schema: 1', `name: ${name}`]
  if (image) lines.push('defaults:', '  template: iol', '  image: base.qcow2')
  lines.push('nodes:')
  for (let index = 1; index <= nodes; index += 1) lines.push(`  R${index}:`, '    template: iol')
  if (networks) lines.push('networks:', '  lan-a: {}')
  lines.push('links:', '  - [R1.e0/0, R2.e0/0]')
  return `${lines.join('\n')}\n`
}
const YAML_FILE_DOCUMENT = yamlDocument('YAML File Lab', { image: true })
const YAML_PASTE_DOCUMENT = yamlDocument('Paste YAML Lab', { nodes: 3, image: true })
const YAML_APPLIED_DOCUMENT = yamlDocument('YAML Applied Lab', { nodes: 3 })

const mock = await startMockServer(mockPort)
const env = {
  ...process.env,
  PATH: `/home/savanna/.local/node/bin:${process.env.PATH}`,
  TERALAB_UI_API: `http://127.0.0.1:${mockPort}`,
  TERALAB_UI_WS: `ws://127.0.0.1:${mockPort}`
}
const uiDir = new URL('..', import.meta.url).pathname
const vite = spawn(`${uiDir}/node_modules/.bin/vite`, ['--host', '127.0.0.1', '--port', String(uiPort)], {
  cwd: uiDir,
  env,
  detached: true,
  stdio: 'ignore'
})
const watchdog = setTimeout(() => {
  console.error('E2E_TIMEOUT')
  process.exit(1)
}, 600000)
watchdog.unref()

async function waitFor(url, timeout = 30000) {
  const start = Date.now()
  while (Date.now() - start < timeout) {
    try {
      const response = await fetch(url)
      if (response.ok) return
    } catch {}
    await sleep(300)
  }
  throw new Error(`timeout waiting for ${url}`)
}

let browser
try {
  await waitFor(`http://127.0.0.1:${uiPort}/ui/login`)
  const chrome = process.env.TERALAB_CHROME || ['/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome'].find((path) => existsSync(path))
  if (!chrome) throw new Error('no Chromium/Chrome binary found')
  browser = await chromium.launch({
    executablePath: chrome,
    headless: true,
    args: ['--no-sandbox', '--disable-dev-shm-usage']
  })
  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } })
  const errors = []
  let firstRunSetupLink = 0
  page.on('pageerror', (error) => errors.push(error.message))
  page.on('console', (message) => {
    if (message.type() === 'error' && !message.text().includes('Failed to load resource')) {
      errors.push(`console: ${message.text()}`)
    }
  })
  page.on('response', (response) => {
    if (response.status() >= 400 && !response.url().includes('/api/v2/auth/me')) {
      console.error('HTTP', response.status(), response.url())
    }
  })

  // Bounding boxes of the Vue Flow chrome and the editor toolbars. Used to
  // prove the zoom controls and minimap are never covered by the bottom bar or
  // status line, including while the console dock is open.
  const readChromeLayout = () => page.evaluate(() => {
    const box = (selector) => {
      const element = document.querySelector(selector)
      if (!element) return null
      const rect = element.getBoundingClientRect()
      if (!rect.width || !rect.height) return null
      return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom }
    }
    const overlaps = (a, b) => !!(a && b && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top)
    const controls = box('.vue-flow__controls')
    const minimap = box('.vue-flow__minimap')
    const bottom = box('.ed-bottom')
    const status = box('.ed-status')
    return {
      controls,
      minimap,
      overlap: overlaps(controls, bottom) || overlaps(controls, status) || overlaps(minimap, bottom) || overlaps(minimap, status)
    }
  })

  // Leaving the editor goes through the dirty-draft guard. Accept the warning
  // when it appears; a clean editor navigates without one.
  const leaveEditor = async () => {
    const accept = (dialog) => dialog.accept()
    page.on('dialog', accept)
    try {
      await page.getByRole('link', { name: 'Back to Labs' }).click()
      await page.waitForURL('**/ui/labs')
    } finally {
      page.off('dialog', accept)
    }
  }

  // Node deletion now confirms through window.confirm. Wrap the click so the
  // expected answer is explicit and no dialog is left unhandled.
  const withDialog = async (decision, action) => {
    const handler = (dialog) => (decision === 'accept' ? dialog.accept() : dialog.dismiss())
    page.on('dialog', handler)
    try {
      await action()
    } finally {
      page.off('dialog', handler)
    }
  }

  const openLabMenu = async (target = page) => {
    await target.locator('[data-test="lab-menu"]').click()
    await target.waitForSelector('.editor-menu-panel', { timeout: 5000 })
  }
  const closeEditorMenu = async (target = page) => {
    if (await target.locator('.editor-menu-panel').count()) {
      await target.keyboard.press('Escape')
      await target.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 })
    }
  }
  const labMenuAction = async (label, target = page) => {
    await openLabMenu(target)
    const item = target.locator('.editor-menu-panel .editor-menu-item').filter({ hasText: label }).first()
    await item.click()
    await target.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 }).catch(() => {})
  }
  const labMenuTestIdAction = async (testId, target = page) => {
    await openLabMenu(target)
    await target.locator(`[data-test="${testId}"]`).first().click()
  }

  // General settle helper: wait until the stored revision and the save label
  // are quiet before the next interaction. A read-only open does not autosave;
  // the explicit check at the first editor open verifies that contract.
  const waitForEditorIdle = async (target) => {
    const deadline = Date.now() + 8000
    let lastRevision = null
    let stableSince = Date.now()
    while (Date.now() < deadline) {
      const state = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
      const label = await target.locator('.save-state').innerText().catch(() => '')
      if (state.lab.revision !== lastRevision || /unsaved|saving/i.test(label)) {
        lastRevision = state.lab.revision
        stableSince = Date.now()
      } else if (Date.now() - stableSince >= 1000) {
        return
      }
      await sleep(250)
    }
  }

  const loginStart = Date.now()
  await page.goto(`http://127.0.0.1:${uiPort}/ui/login`)
  await page.getByLabel('Username').waitFor({ timeout: 30000 })
  // A configured instance must not advertise first-run setup. The favicon
  // probe fetches the declared icon from the running app; the production
  // build-emission check lives in the deterministic unit asset test.
  const configuredSetupLinkCount = await page.locator('a[href="/ui/setup"]').count()
  const faviconProbe = await page.evaluate(async () => {
    const link = document.querySelector('link[rel="icon"][href$="/ui/favicon.ico"]')
    if (!link) return { declared: false, href: '', status: 0, bytes: 0 }
    // Vite's dev server prepends its /ui/ base to root-relative HTML hrefs;
    // the production build (and installed /ui/) keeps /ui/favicon.ico.
    const href = link.getAttribute('href')
    const installed = href.startsWith('/ui/ui/') ? href.slice('/ui'.length) : href
    const response = await fetch(new URL(installed, location.origin))
    const bytes = (await response.arrayBuffer()).byteLength
    return { declared: true, href: installed, status: response.status, bytes }
  })
  const sourceFaviconDeclared = readFileSync(path.join(uiDir, 'index.html'), 'utf8')
    .includes('href="/ui/favicon.ico"')
  if (!(await page.getByLabel('Username').count())) {
    console.error('URL', page.url())
    console.error('TITLE', await page.title())
    console.error('BODY', (await page.locator('body').innerText()).slice(0, 1000))
    console.error('HTML_HEAD', (await page.content()).slice(0, 1200))
    console.error('ERRORS', errors)
    await page.screenshot({ path: `${outDir}/login-debug.png`, fullPage: true })
  }
  await page.getByLabel('Username').fill('admin')
  await page.getByLabel('Password').fill('Teralab-Admin-2026!')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await page.waitForURL(`**/ui/labs`)
  const loginMs = Date.now() - loginStart

  // Navigation shell: exactly three rail destinations, version only in the
  // rail footer, and the footer survives the narrow/collapsed rail.
  const railLinks = (await page.locator('.rail .rail-link').allTextContents()).map((text) => text.trim())
  const railFooter = (await page.locator('.rail-footer').innerText()).replace(/\s+/g, ' ').trim()
  const shellHeaderCount = await page.locator('header, .topbar').count()
  const railFooterStatusCount = await page.locator('.rail-footer-status, .rail-footer .dot').count()
  const accountCardCount = await page.locator('.rail-footer .account-card').count()
  const accountLogoutCount = await page.locator('.rail-footer .account-card button[aria-label="Log out"]').count()
  const accountUsername = (await page.locator('.rail-footer .account-card .account-username').innerText()).trim()
  const accountRole = (await page.locator('.rail-footer .account-card .account-role').innerText()).trim()
  const versionBadges = await page.locator('.badge.version').count()
  const workspaceNames = await page.locator('.workspace-name').count()

  await page.setViewportSize({ width: 900, height: 1000 })
  const narrowRailVisible = await page.locator('.rail').isVisible()
  const narrowFooterVisible = await page.locator('.rail-footer').isVisible()
  const narrowFooterText = (await page.locator('.rail-footer').innerText()).replace(/\s+/g, ' ').trim()
  await page.setViewportSize({ width: 1440, height: 1000 })

  // D-02/D-07 responsive and accessibility checks. Each check reports its own
  // failure so a regression names the contract it broke, and the viewport is
  // restored before the rest of the suite resumes.
  const responsiveEvidence = {}
  const responsiveFailures = []
  const recordResponsive = async (name, check) => {
    try {
      responsiveEvidence[name] = await check()
    } catch (error) {
      responsiveFailures.push(`${name}: ${String(error.message).split('\n')[0]}`)
    }
  }

  await page.setViewportSize({ width: 768, height: 900 })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
  await page.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
  await recordResponsive('tabletNavigation', async () => {
    const toggle = page.locator('.nav-toggle')
    const name = await toggle.getAttribute('aria-label', { timeout: 3000 })
    if (!name) throw new Error('navigation toggle has no accessible name')
    const namedToggle = await page.getByRole('button', { name }).count()
    const expandedBefore = await toggle.getAttribute('aria-expanded')
    await toggle.click({ timeout: 3000 })
    const opened = await page.locator('#primary-nav.rail-open').count()
    const labsLink = page.locator('#primary-nav').getByRole('link', { name: 'Labs', exact: true })
    await labsLink.waitFor({ state: 'visible', timeout: 3000 })
    const labsLinkVisible = await labsLink.isVisible()
    const expandedAfter = await toggle.getAttribute('aria-expanded')
    await page.locator('#primary-nav').getByRole('link', { name: 'Appliances', exact: true })
      .click({ timeout: 3000 })
    await page.waitForURL('**/ui/appliances', { timeout: 5000 })
    const closedOnRoute = await page.locator('#primary-nav.rail-open').count()
    await page.waitForFunction(
      () => document.activeElement?.classList?.contains('nav-toggle') === true,
      null,
      { timeout: 3000 }
    )
    const focusAfterRoute = await page.evaluate(() => ({
      onToggle: document.activeElement?.classList?.contains('nav-toggle') === true,
      insideNav: !!document.activeElement?.closest('#primary-nav')
    }))
    // A visibility-hidden drawer must be skipped by Chromium's sequential
    // focus navigation even though it is still mounted in the DOM.
    const tabTargets = []
    for (let index = 0; index < 5; index += 1) {
      await page.keyboard.press('Tab')
      tabTargets.push(await page.evaluate(() => ({
        insideNav: !!document.activeElement?.closest('#primary-nav'),
        label: document.activeElement?.getAttribute('aria-label')
          || (document.activeElement?.textContent || '').trim().slice(0, 24)
      })))
    }
    const evidence = {
      name, namedToggle, expandedBefore, opened, labsLinkVisible,
      expandedAfter, closedOnRoute, focusAfterRoute, tabTargets
    }
    if (namedToggle !== 1 || expandedBefore !== 'false' || opened !== 1 || !labsLinkVisible
      || expandedAfter !== 'true' || closedOnRoute !== 0
      || !focusAfterRoute.onToggle || focusAfterRoute.insideNav
      || tabTargets.some((target) => target.insideNav)) {
      throw new Error(`tablet navigation drawer is not accessible: ${JSON.stringify(evidence)}`)
    }
    return evidence
  })

  await recordResponsive('tabletEditorLayout', async () => {
    const byWidth = {}
    for (const [width, height] of [[768, 1024], [700, 900]]) {
      await page.setViewportSize({ width, height })
      await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
      await page.waitForSelector('.ed-topbar', { timeout: 15000 })
      await page.waitForSelector('.ed-palette .add-node', { timeout: 10000 })
      const initial = await page.evaluate(() => {
        const box = (selector) => {
          const element = document.querySelector(selector)
          if (!element) return null
          const rect = element.getBoundingClientRect()
          if (!rect.width || !rect.height) return null
          return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom }
        }
        const topbar = box('.ed-topbar')
        const palette = box('.ed-palette')
        const inspector = box('.floating-inspector:not(.network-inspector)')
        const overlaps = (a, b) => !!(a && b && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top)
        return {
          topbar, palette, inspector,
          inspectorDefaultHidden: !inspector,
          paletteOverlap: overlaps(topbar, palette) || overlaps(topbar, box('.editor-workspace')),
          viewport: { width: window.innerWidth, height: window.innerHeight },
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
          paletteActions: [...document.querySelectorAll('.ed-palette .palette-action')].map((button) => {
            const rect = button.getBoundingClientRect()
            return { label: button.getAttribute('aria-label'), width: rect.width, height: rect.height }
          })
        }
      })
      // Open the contextual inspector by selecting a node; it must stay inside
      // the compact workspace sheet and never overlap the command bar.
      await page.locator('.lab-node').first().evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
      await page.waitForFunction(() => {
        const inspector = document.querySelector('.floating-inspector:not(.network-inspector)')
        return Boolean(inspector) && inspector.getBoundingClientRect().height > 0
      }, null, { timeout: 10000 })
      const selected = await page.evaluate(() => {
        const box = (selector) => {
          const element = document.querySelector(selector)
          if (!element) return null
          const rect = element.getBoundingClientRect()
          if (!rect.width || !rect.height) return null
          return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom }
        }
        const topbar = box('.ed-topbar')
        const inspector = box('.floating-inspector:not(.network-inspector)')
        const palette = box('.ed-palette')
        const status = box('.ed-status')
        const overlaps = (a, b) => !!(a && b && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top)
        return {
          inspector,
          inspectorOverlap: overlaps(topbar, inspector) || overlaps(palette, inspector) || overlaps(status, inspector),
          inspectorSheet: document.querySelector('.right-workspace')?.classList.contains('right-workspace') === true
        }
      })
      // View menu must remain usable and clamped at tablet width.
      await page.locator('[data-test="view-menu"]').click()
      await page.waitForSelector('.editor-menu-panel')
      const menu = await page.evaluate(() => {
        const panel = document.querySelector('.editor-menu-panel')
        const rect = panel?.getBoundingClientRect()
        return {
          text: panel?.innerText || '',
          rect: rect ? { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom } : null,
          viewport: { width: window.innerWidth, height: window.innerHeight }
        }
      })
      await page.keyboard.press('Escape')
      await page.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 })
      const layout = { ...initial, selected }
      byWidth[width] = layout
      const issues = []
      if (!initial.topbar || !initial.palette || !initial.inspectorDefaultHidden || initial.paletteOverlap) {
        issues.push(`layout:${JSON.stringify(layout)}`)
      }
      if (initial.scrollWidth > initial.clientWidth + 1) issues.push(`page overflow:${JSON.stringify(initial)}`)
      if (initial.paletteActions.length !== 5 || initial.paletteActions.some((action) => !action.label || action.width < 40 || action.height < 40)) {
        issues.push(`palette:${JSON.stringify(initial.paletteActions)}`)
      }
      if (!selected.inspector || selected.inspectorOverlap) issues.push(`inspector:${JSON.stringify(selected)}`)
      if (!menu.rect || menu.rect.left < -1 || menu.rect.right > menu.viewport.width + 1 || menu.rect.top < -1 || menu.rect.bottom > menu.viewport.height + 1) {
        issues.push(`view menu out of viewport:${JSON.stringify(menu)}`)
      }
      if (!['Grid', 'Snap', 'Minimap', 'Inspector', 'Presentation', 'Table'].every((label) => menu.text.includes(label))) {
        issues.push(`view menu missing items:${menu.text}`)
      }
      if (issues.length) throw new Error(`tablet editor layout failed at ${width}px: ${issues.join('; ')}`)
    }
    return byWidth
  })

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
  await page.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
  await recordResponsive('phoneLabActions', async () => {
    const scrollWrappers = await page.locator('.table-scroll .lab-table').count()
    const deleteButton = page.locator('.lab-table tbody tr button.danger').filter({ hasText: 'Delete' }).first()
    await deleteButton.scrollIntoViewIfNeeded({ timeout: 3000 })
    let clicked = false
    await withDialog('dismiss', async () => {
      await deleteButton.click({ timeout: 3000 })
      clicked = true
    })
    const evidence = { scrollWrappers, deleteReachable: clicked }
    if (!scrollWrappers || !clicked) {
      throw new Error(`phone lab actions are unreachable: ${JSON.stringify(evidence)}`)
    }
    return evidence
  })

  await recordResponsive('phoneEditor', async () => {
    await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await page.waitForSelector('.vue-flow__controls-button', { timeout: 15000 })
    const layout = await page.evaluate(() => {
      const box = (selector) => {
        const element = document.querySelector(selector)
        if (!element) return null
        const rect = element.getBoundingClientRect()
        if (!rect.width || !rect.height) return null
        return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom }
      }
      const topbar = box('.ed-topbar')
      const palette = box('.ed-palette')
      const inspector = box('.floating-inspector:not(.network-inspector)')
      const controls = box('.vue-flow__controls')
      const minimap = box('.vue-flow__minimap')
      const status = box('.ed-status')
      const overlaps = (a, b) => !!(a && b && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top)
      return {
        topbar, palette, controls, minimap, status, inspector,
        inspectorDefaultHidden: !inspector,
        overlap: overlaps(topbar, inspector) || overlaps(palette, inspector) || overlaps(status, inspector),
        controlsOverlap: overlaps(controls, status) || overlaps(minimap, status),
        paletteActions: [...document.querySelectorAll('.ed-palette .palette-action')].map((button) => {
          const rect = button.getBoundingClientRect()
          return {
            label: button.getAttribute('aria-label'),
            title: button.getAttribute('title'),
            width: rect.width,
            height: rect.height
          }
        }),
        pageScrollWidth: document.documentElement.scrollWidth,
        pageClientWidth: document.documentElement.clientWidth
      }
    })
    const controlNames = await page.locator('.vue-flow__controls-button').evaluateAll((buttons) => buttons.map((button) => ({
      ariaLabel: button.getAttribute('aria-label') || '',
      title: button.getAttribute('title') || '',
      text: (button.textContent || '').trim()
    })))
    // Every former bottom-toolbar command must be reachable via View on a phone.
    await page.locator('[data-test="view-menu"]').click()
    await page.waitForSelector('.editor-menu-panel')
    const viewMenu = await page.evaluate(() => {
      const panel = document.querySelector('.editor-menu-panel')
      const rect = panel?.getBoundingClientRect()
      return {
        text: panel?.innerText || '',
        rect: rect ? { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom } : null,
        viewport: { width: window.innerWidth, height: window.innerHeight }
      }
    })
    await page.locator('[data-test="view-table"]').click()
    await page.waitForSelector('.node-table')
    const tableViaMenu = await page.locator('.node-table').isVisible()
    await page.locator('[data-test="view-menu"]').click()
    await page.locator('[data-test="view-canvas"]').click()
    await page.waitForFunction(() => !document.querySelector('.node-table'), null, { timeout: 5000 })
    const canvasViaMenu = await page.locator('.vue-flow').isVisible()
    // Selecting a node opens the compact inspector sheet without colliding.
    await page.locator('.lab-node').first().click()
    await page.waitForFunction(() => {
      const inspector = document.querySelector('.floating-inspector:not(.network-inspector)')
      return Boolean(inspector) && inspector.getBoundingClientRect().height > 0
    }, null, { timeout: 10000 })
    const inspectorEvidence = await page.evaluate(() => {
      const box = (selector) => {
        const element = document.querySelector(selector)
        if (!element) return null
        const rect = element.getBoundingClientRect()
        if (!rect.width || !rect.height) return null
        return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom }
      }
      const overlaps = (a, b) => !!(a && b && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top)
      const topbar = box('.ed-topbar')
      const inspector = box('.floating-inspector:not(.network-inspector)')
      const palette = box('.ed-palette')
      const status = box('.ed-status')
      return {
        inspector,
        overlap: overlaps(topbar, inspector) || overlaps(palette, inspector) || overlaps(status, inspector),
        withinViewport: Boolean(inspector) && inspector.left >= -1 && inspector.right <= window.innerWidth + 1
          && inspector.top >= -1 && inspector.bottom <= window.innerHeight + 1
      }
    })
    await page.locator('.floating-inspector:not(.network-inspector) button[aria-label="Collapse inspector"]').click()
    await page.waitForFunction(() => !document.querySelector('.right-workspace')?.offsetParent, null, { timeout: 5000 })
    const longName = 'A deliberately long laboratory name for the phone top bar'
    await page.locator('.lab-name').fill(longName)
    const nameEvidence = await page.evaluate(() => {
      const input = document.querySelector('.lab-name')
      const topbar = document.querySelector('.ed-topbar')
      return {
        value: input?.value || '',
        title: input?.title || '',
        pageScrollWidth: document.documentElement.scrollWidth,
        pageClientWidth: document.documentElement.clientWidth,
        topbarScrollWidth: topbar?.scrollWidth || 0,
        topbarClientWidth: topbar?.clientWidth || 0
      }
    })
    const evidence = { layout, controlNames, viewMenu, tableViaMenu, canvasViaMenu, inspectorEvidence, nameEvidence }
    const issues = []
    if (!layout.topbar || !layout.palette || !layout.controls || !layout.minimap || !layout.inspectorDefaultHidden
      || layout.controlsOverlap || layout.pageScrollWidth > layout.pageClientWidth + 1) {
      issues.push(`chrome layout: ${JSON.stringify(layout)}`)
    }
    if (layout.paletteActions.length !== 5 || layout.paletteActions.some((action) => (
      !action.label || !action.title || action.width < 40 || action.height < 40
    ))) {
      issues.push(`phone palette actions: ${JSON.stringify(layout.paletteActions)}`)
    }
    if (controlNames.length < 4 || controlNames.some((name) => !name.ariaLabel && !name.title && !name.text)) {
      issues.push(`unnamed canvas controls: ${JSON.stringify(controlNames)}`)
    }
    if (!viewMenu.rect || viewMenu.rect.left < -1 || viewMenu.rect.right > viewMenu.viewport.width + 1
      || viewMenu.rect.top < -1 || viewMenu.rect.bottom > viewMenu.viewport.height + 1
      || !['Canvas', 'Table', 'Grid', 'Snap', 'Minimap', 'Inspector', 'Presentation'].every((label) => viewMenu.text.includes(label))) {
      issues.push(`phone view menu: ${JSON.stringify(viewMenu)}`)
    }
    if (!tableViaMenu || !canvasViaMenu) issues.push('phone canvas/table switch failed')
    if (!inspectorEvidence.inspector || inspectorEvidence.overlap || !inspectorEvidence.withinViewport) {
      issues.push(`phone inspector sheet: ${JSON.stringify(inspectorEvidence)}`)
    }
    if (nameEvidence.value !== longName || nameEvidence.title !== longName) {
      issues.push(`full lab name is not exposed at 390px: ${JSON.stringify(nameEvidence)}`)
    }
    if (nameEvidence.pageScrollWidth > nameEvidence.pageClientWidth
      || nameEvidence.topbarScrollWidth > nameEvidence.topbarClientWidth + 1) {
      issues.push(`phone editor overflows horizontally: ${JSON.stringify(nameEvidence)}`)
    }
    // Restore the shared mock lab name and leave the editor clean before the
    // next full navigation, so beforeunload does not interrupt the suite.
    await page.locator('.lab-name').fill('Editor Lab')
    await page.evaluate(() => document.activeElement?.blur())
    await page.keyboard.press('Control+s')
    await page.waitForFunction(() => /^saved/i.test(document.querySelector('.save-state')?.textContent || ''), null, { timeout: 10000 })
    if (issues.length) throw new Error(`phone editor checks failed: ${issues.join('; ')}`)
    return evidence
  })

  await recordResponsive('compactConsoleStatusActions', async () => {
    const evidence = {}
    for (const [width, height] of [[390, 844], [768, 1024]]) {
      await page.setViewportSize({ width, height })
      await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
      await page.waitForSelector('.lab-node', { timeout: 15000 })
      // Select the stopped R2 so Wipe selected is eligible for confirmation.
      await page.locator('.lab-node').filter({ hasText: 'R2' }).click()
      await page.waitForFunction(() => {
        const inspector = document.querySelector('.floating-inspector:not(.network-inspector)')
        return Boolean(inspector) && inspector.getBoundingClientRect().height > 0
      }, null, { timeout: 10000 })
      await page.getByRole('button', { name: 'Console', exact: true }).click()
      await page.waitForSelector('.console-dock')
      await page.waitForSelector('.xterm')
      await page.waitForTimeout(250)
      const layout = await page.evaluate(() => {
        const box = (element) => {
          if (!element) return null
          const rect = element.getBoundingClientRect()
          return {
            left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom,
            width: rect.width, height: rect.height
          }
        }
        const statusElement = document.querySelector('.ed-status')
        const dock = box(document.querySelector('.console-dock'))
        const status = box(statusElement)
        const statusStyle = statusElement ? getComputedStyle(statusElement) : null
        const buttons = ['duplicate-selection', 'paste-selection', 'wipe-selected'].map((id) => {
          const element = document.querySelector(`[data-test="${id}"]`)
          const rect = box(element)
          const point = rect
            ? document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2)
            : null
          return {
            id,
            box: rect,
            disabled: element ? element.disabled : null,
            label: element ? element.textContent.trim() : '',
            display: element ? getComputedStyle(element).display : null,
            visibility: element ? getComputedStyle(element).visibility : null,
            hit: Boolean(element && point && (element.contains(point) || point.contains(element)))
          }
        })
        const hint = document.querySelector('[data-test="duplicate-host-hint"]')
        return {
          viewport: { width: window.innerWidth, height: window.innerHeight },
          dock,
          status,
          statusDisplay: statusStyle?.display || '',
          statusVisibility: statusStyle?.visibility || '',
          buttons,
          hintText: hint ? hint.textContent.trim() : '',
          pageScrollWidth: document.documentElement.scrollWidth,
          pageClientWidth: document.documentElement.clientWidth
        }
      })
      let wipePrompt = ''
      const dialogPromise = page.waitForEvent('dialog', { timeout: 5000 })
      const clickPromise = page.locator('[data-test="wipe-selected"]').click({ timeout: 5000 })
      const dialog = await dialogPromise
      wipePrompt = dialog.message()
      await dialog.dismiss()
      await clickPromise
      await page.waitForTimeout(150)
      const after = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
      const evidenceForWidth = { layout, wipePrompt, nodesAfterCancel: after.lab.node_list.length }
      evidence[`${width}x${height}`] = evidenceForWidth
      const issues = []
      if (!layout.dock || !layout.status || layout.statusDisplay === 'none') {
        issues.push(`status hidden or missing: ${JSON.stringify(layout)}`)
      }
      if (layout.status && layout.dock && layout.status.bottom > layout.dock.top + 1) {
        issues.push(`status overlaps console dock: ${JSON.stringify({ status: layout.status, dock: layout.dock })}`)
      }
      if (layout.buttons.length !== 3 || layout.buttons.some((button) => (
        !button.box || button.box.width <= 0 || button.box.height <= 0
        || button.display === 'none' || button.visibility === 'hidden' || !button.hit
      ))) {
        issues.push(`status actions are not individually hit-testable: ${JSON.stringify(layout.buttons)}`)
      }
      if (layout.status && layout.status.left < -1 || layout.status && layout.status.right > layout.viewport.width + 1) {
        issues.push(`status out of viewport: ${JSON.stringify(layout.status)}`)
      }
      if (layout.pageScrollWidth > layout.pageClientWidth + 1) {
        issues.push(`page overflow with console open: ${layout.pageScrollWidth}/${layout.pageClientWidth}`)
      }
      if (!/1 selected node/.test(wipePrompt)) {
        issues.push(`wipe selected action was not reachable: ${JSON.stringify(wipePrompt)}`)
      }
      if (after.lab.node_list.length !== 2) {
        issues.push(`cancelling wipe changed nodes: ${after.lab.node_list.length}`)
      }
      if (issues.length) throw new Error(`compact console status actions failed at ${width}px: ${issues.join('; ')}`)
    }
    return evidence
  })

  await recordResponsive('inspectorScrollReachability', async () => {
    const evidence = {}
    const measurePane = async (pane, paneSelector, finalSelector, label) => {
      await pane.evaluate((element) => {
        element.querySelectorAll('details').forEach((section) => { section.open = true })
      })
      await page.waitForTimeout(120)
      const before = await page.evaluate((selector) => {
        const element = document.querySelector(selector)
        const box = (node) => {
          if (!node) return null
          const rect = node.getBoundingClientRect()
          return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height }
        }
        return {
          pane: {
            box: box(element),
            clientHeight: element.clientHeight,
            scrollHeight: element.scrollHeight,
            scrollTop: element.scrollTop,
            overflowY: getComputedStyle(element).overflowY
          },
          sections: [...element.querySelectorAll('details.inspector-section')].map((section) => ({
            section: section.dataset.section,
            open: section.open,
            clientHeight: section.clientHeight,
            scrollHeight: section.scrollHeight,
            box: box(section)
          })),
          pageScrollWidth: document.documentElement.scrollWidth,
          pageClientWidth: document.documentElement.clientWidth,
          bodyScrollHeight: document.documentElement.scrollHeight,
          bodyClientHeight: document.documentElement.clientHeight
        }
      }, paneSelector)
      const box = before.pane.box
      await page.mouse.move(box.left + box.width / 2, box.top + Math.min(box.height / 2, 120))
      await page.mouse.wheel(0, 6000)
      await page.waitForTimeout(200)
      const wheelScrollTop = await pane.evaluate((element) => element.scrollTop)

      const finalControl = pane.locator(finalSelector).last()
      await finalControl.scrollIntoViewIfNeeded()
      await page.waitForTimeout(120)
      const finalState = await finalControl.evaluate((element, paneSel) => {
        const paneEl = document.querySelector(paneSel)
        const rect = element.getBoundingClientRect()
        const paneRect = paneEl.getBoundingClientRect()
        const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2)
        return {
          tag: element.tagName,
          box: { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height },
          insidePane: rect.top >= paneRect.top - 1 && rect.bottom <= paneRect.bottom + 1
            && rect.left >= paneRect.left - 1 && rect.right <= paneRect.right + 1,
          hit: Boolean(hit && (hit === element || element.contains(hit) || hit.contains(element))),
          focusedBefore: document.activeElement === element
        }
      }, paneSelector)
      await finalControl.focus()
      const focused = await finalControl.evaluate((element) => document.activeElement === element)

      // Header/collapse control must remain usable; scroll back to the top
      // with a real wheel gesture, then hit-test the header button.
      await page.mouse.move(box.left + box.width / 2, box.top + Math.min(box.height / 2, 120))
      await page.mouse.wheel(0, -12000)
      await page.waitForTimeout(200)
      const topAfterWheel = await pane.evaluate((element) => element.scrollTop)
      const collapseButton = pane.locator('button[aria-label="Collapse inspector"]').first()
      const collapseState = await collapseButton.evaluate((element, paneSel) => {
        const paneEl = document.querySelector(paneSel)
        const rect = element.getBoundingClientRect()
        const paneRect = paneEl.getBoundingClientRect()
        const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2)
        return {
          box: { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height },
          insidePane: rect.top >= paneRect.top - 1 && rect.bottom <= paneRect.bottom + 1,
          hit: Boolean(hit && (hit === element || element.contains(hit) || hit.contains(element)))
        }
      }, paneSelector)
      await collapseButton.focus()
      const collapseFocused = await collapseButton.evaluate((element) => document.activeElement === element)

      const result = {
        before,
        wheelScrollTop,
        finalState,
        focused,
        topAfterWheel,
        collapseState,
        collapseFocused
      }
      const issues = []
      if (!before.pane.box || before.pane.overflowY !== 'auto') issues.push(`pane missing/not scrollable: ${JSON.stringify(before.pane)}`)
      if (before.pane.scrollHeight <= before.pane.clientHeight + 1) {
        issues.push(`pane content did not overflow/scroll: ${JSON.stringify(before.pane)}`)
      }
      if (wheelScrollTop <= 0) issues.push(`wheel did not scroll pane: ${wheelScrollTop}`)
      if (topAfterWheel !== 0 && topAfterWheel > 2) issues.push(`wheel did not return pane to top: ${topAfterWheel}`)
      if (before.sections.some((section) => !section.open || section.scrollHeight > section.clientHeight + 1)) {
        issues.push(`section clipped instead of natural height: ${JSON.stringify(before.sections)}`)
      }
      if (!finalState.insidePane || !finalState.hit || !focused) {
        issues.push(`final control not reachable: ${JSON.stringify(finalState)} focused=${focused}`)
      }
      if (!collapseState.insidePane || !collapseState.hit || !collapseFocused) {
        issues.push(`header collapse control not usable: ${JSON.stringify(collapseState)} focused=${collapseFocused}`)
      }
      if (before.pageScrollWidth > before.pageClientWidth + 1 || before.bodyScrollHeight > before.bodyClientHeight + 1) {
        issues.push(`page overflow: ${before.pageScrollWidth}/${before.pageClientWidth} ${before.bodyScrollHeight}/${before.bodyClientHeight}`)
      }
      evidence[label] = result
      if (issues.length) throw new Error(`${label} inspector scroll failed: ${issues.join('; ')}`)
    }

    for (const [width, height] of [[1440, 900], [1280, 720], [768, 1024], [390, 844]]) {
      await page.setViewportSize({ width, height })
      await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
      await page.waitForSelector('.lab-node', { timeout: 15000 })
      await page.locator('.lab-node').first().click({ button: 'right' })
      await page.waitForSelector('.context-menu')
      await page.locator('.context-menu').getByText('Open console', { exact: true }).click()
      await page.waitForSelector('.console-dock')
      await page.waitForSelector('.xterm')
      await page.waitForTimeout(200)
      const devicePane = page.locator('.floating-inspector:not(.network-inspector)')
      await devicePane.waitFor({ state: 'visible', timeout: 10000 })
      await measurePane(
        devicePane,
        '.floating-inspector:not(.network-inspector)',
        'details[data-section="advanced"] label:has-text("Serial ports") input',
        `device-${width}x${height}`
      )
      if (width === 1280 || width === 390) {
        // Use the same selection path as the other canvas tests when the
        // short console-open canvas leaves the node partly under the status bar.
        await page.locator('.network-node').first().evaluate((element) => {
          element.dispatchEvent(new MouseEvent('click', { bubbles: true }))
        })
        const networkPane = page.locator('.network-inspector')
        await networkPane.waitFor({ state: 'visible', timeout: 10000 })
        await measurePane(
          networkPane,
          '.network-inspector',
          '.inspector-actions button.danger',
          `network-${width}x${height}`
        )
      }
    }
    return evidence
  })

  await recordResponsive('editorBreakpoints', async () => {
    const sizes = [
      [1920, 1080], [1440, 900], [1366, 768], [1280, 720],
      [1024, 768], [768, 1024], [390, 844]
    ]
    const evidence = {}
    for (const [width, height] of sizes) {
      await page.setViewportSize({ width, height })
      await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
      await page.waitForSelector('.ed-topbar', { timeout: 15000 })
      await page.waitForSelector('.vue-flow__controls-button', { timeout: 15000 })
      await page.waitForSelector('.ed-palette .add-node', { timeout: 10000 })
      const layout = await page.evaluate(() => {
        const box = (selector) => {
          const element = document.querySelector(selector)
          if (!element) return null
          const rect = element.getBoundingClientRect()
          if (!rect.width || !rect.height) return null
          return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height }
        }
        const overlaps = (a, b) => !!(a && b && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top)
        const topbar = box('.ed-topbar')
        const palette = box('.ed-palette')
        const controls = box('.vue-flow__controls')
        const minimap = box('.vue-flow__minimap')
        const status = box('.ed-status')
        const labMenu = box('[data-test="lab-menu"]')
        const viewMenu = box('[data-test="view-menu"]')
        const actions = [...document.querySelectorAll('.ed-palette .palette-action')].map((button) => {
          const rect = button.getBoundingClientRect()
          return { label: button.getAttribute('aria-label'), width: rect.width, height: rect.height }
        })
        return {
          viewport: { width: window.innerWidth, height: window.innerHeight },
          topbar, palette, controls, minimap, status, labMenu, viewMenu,
          modeSwitchVisible: Boolean(box('.mode-switch')),
          actions,
          overlap: overlaps(controls, status) || overlaps(minimap, status) || overlaps(topbar, palette),
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
          bodyScrollHeight: document.documentElement.scrollHeight,
          bodyClientHeight: document.documentElement.clientHeight
        }
      })
      await page.locator('[data-test="lab-menu"]').click()
      await page.waitForSelector('.editor-menu-panel')
      const labMenu = await page.evaluate(() => {
        const panel = document.querySelector('.editor-menu-panel')
        const rect = panel?.getBoundingClientRect()
        return {
          text: panel?.innerText || '',
          rect: rect ? { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom } : null,
          viewport: { width: window.innerWidth, height: window.innerHeight }
        }
      })
      await page.keyboard.press('Escape')
      await page.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 })
      const layoutEvidence = { layout, labMenu }
      evidence[`${width}x${height}`] = layoutEvidence
      const issues = []
      if (!layout.topbar || !layout.palette || !layout.controls || !layout.minimap || !layout.status
        || !layout.labMenu || !layout.viewMenu) {
        issues.push(`missing chrome:${JSON.stringify(layout)}`)
      }
      if (layout.scrollWidth > layout.clientWidth + 1) issues.push(`horizontal page scroll:${JSON.stringify(layout)}`)
      if (layout.bodyScrollHeight > layout.bodyClientHeight + 1) issues.push(`vertical page scroll:${JSON.stringify(layout)}`)
      if (layout.overlap) issues.push(`chrome overlap:${JSON.stringify(layout)}`)
      if (layout.actions.length !== 5 || layout.actions.some((action) => !action.label || action.width < 40 || action.height < 40)) {
        issues.push(`palette actions:${JSON.stringify(layout.actions)}`)
      }
      if (width >= 1024 && layout.topbar.height > 64) issues.push(`desktop command bar not single-row:${layout.topbar.height}`)
      if (width >= 1024 && !layout.modeSwitchVisible) issues.push('desktop canvas/table switch hidden')
      if (width <= 820 && layout.modeSwitchVisible) issues.push('phone/tablet mode switch should live in View menu')
      if (!labMenu.rect || labMenu.rect.left < -1 || labMenu.rect.right > labMenu.viewport.width + 1
        || labMenu.rect.top < -1 || labMenu.rect.bottom > labMenu.viewport.height + 1
        || !['Save', 'Snapshots', 'Lab info', 'Wipe lab'].every((label) => labMenu.text.toLowerCase().includes(label.toLowerCase()))) {
        issues.push(`lab menu:${JSON.stringify(labMenu)}`)
      }
      if (issues.length) throw new Error(`editor breakpoint ${width}x${height} failed: ${issues.join('; ')}`)
    }
    return evidence
  })

  await recordResponsive('phoneSnapshotModal', async () => {
    await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await page.waitForSelector('.ed-topbar', { timeout: 15000 })
    await labMenuAction('Snapshots')
    await page.locator('.snapshot-modal input[aria-label="Snapshot name"]').fill('phone check')
    await page.getByRole('button', { name: 'Create snapshot' }).click()
    await page.waitForFunction(
      () => document.querySelector('.snapshot-modal tbody')?.textContent.includes('phone check'),
      null,
      { timeout: 10000 }
    )
    const deleteButton = page.locator('.snapshot-modal tbody button.danger').filter({ hasText: 'Delete' }).first()
    const box = await deleteButton.boundingBox()
    const tableWidth = await page.locator('.snapshot-modal .lab-table')
      .evaluate((element) => element.getBoundingClientRect().width)
    let clicked = false
    let clickError = ''
    try {
      await deleteButton.click({ timeout: 3000 })
      clicked = true
    } catch (error) {
      clickError = String(error.message).split('\n')[0]
    }
    const evidence = { box, tableWidth, clicked, clickError, viewportWidth: 390 }
    if (!box || box.x < 0 || box.x + box.width > 390 || !clicked) {
      throw new Error(`snapshot modal actions leave the phone viewport: ${JSON.stringify(evidence)}`)
    }
    return evidence
  })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
  await page.setViewportSize({ width: 1440, height: 1000 })
  if (responsiveFailures.length) {
    throw new Error(`responsive/a11y checks failed: ${responsiveFailures.join('; ')}`)
  }

  // Unknown URLs and missing labs get useful recovery UI instead of a blank
  // shell or an editor that looks editable.
  await page.goto(`http://127.0.0.1:${uiPort}/ui/nope-route`)
  await page.getByText('This page does not exist').waitFor()
  const notFoundText = (await page.locator('.not-found').innerText()).replace(/\s+/g, ' ').trim()
  const notFoundLabsLinks = await page.locator('.not-found a[href="/ui/labs"]').count()

  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/missing-lab`)
  await page.waitForURL('**/ui/labs')
  await page.waitForSelector('.lab-table tbody tr')
  const missingLabText = (await page.locator('.app-main').innerText()).replace(/\s+/g, ' ').trim()
  const missingLabControls = await page.locator('.ed-topbar, .add-node, .floating-inspector, .context-menu').count()

  // Legacy deep links land on the new destinations with the right tab.
  await page.goto(`http://127.0.0.1:${uiPort}/ui/templates`)
  await page.waitForURL(/\/ui\/appliances\?tab=templates$/)
  const templatesTabSelected = await page.getByRole('tab', { name: 'Templates' }).getAttribute('aria-selected')
  const templatesOwnHead = await page.locator('.templates .page-head').count()
  await page.getByRole('tab', { name: 'Images' }).click()
  await page.waitForURL(/\/ui\/appliances\?tab=images$/)
  const imagesOwnHeading = await page.locator('.images-view h1').count()

  await page.goto(`http://127.0.0.1:${uiPort}/ui/about`)
  await page.waitForURL(/\/ui\/system\?tab=About$/)
  const aboutTabSelected = await page.getByRole('tab', { name: 'About' }).getAttribute('aria-selected')
  const aboutText = await page.locator('.system-view .about-view').innerText()
  const aboutOwnHead = await page.locator('.about-view .page-head').count()
  const aboutDots = await page.locator('.about-view .dot').count()

  // System page smoke: host, settings, logs, and tokens.
  await page.getByRole('link', { name: 'System' }).click()
  await page.waitForURL('**/ui/system')
  await page.getByRole('tab', { name: 'Host' }).click()
  const systemHost = await page.locator('.system-grid').first().innerText()
  const systemVersionBadges = await page.locator('.system-view .page-head .badge').count()
  const systemPayloadCards = await page.locator('.system-grid').first().locator('pre.log-view').count()
  await page.getByRole('tab', { name: 'Settings' }).click()
  // A stored Etc/UTC is not enumerated by Chromium but must stay selected.
  await fetch(`http://127.0.0.1:${mockPort}/__timezone`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ timezone: 'Etc/UTC' })
  })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=Settings`)
  await page.locator('.settings-panel .field-grid select').first().waitFor()
  const timezoneSelection = await page.locator('.settings-panel .field-grid select').first().inputValue()
  const timezoneUtcOptions = await page.locator('.settings-panel .field-grid select').first()
    .locator('option[value="UTC"], option[value="Etc/UTC"]').count()
  await fetch(`http://127.0.0.1:${mockPort}/__timezone`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ timezone: 'UTC' })
  })
  const adminDemoTabCount = await page.getByRole('tab', { name: 'Demo', exact: true }).count()
  await page.getByRole('tab', { name: 'Demo', exact: true }).click()
  await page.locator('.demo-panel select[aria-label="Demo mode"]').waitFor({ state: 'visible' })
  await page.waitForFunction(() => document.querySelectorAll('.demo-templates input').length >= 2, null, { timeout: 10000 })
  const demoPanelTemplates = await page.locator('.demo-templates input').count()
  const demoSecretStatus = (await page.locator('.demo-panel .secret-field .badge').innerText()).trim()

  // The sweeper panel shows the last sweep plus host/guest counts, and the
  // action refreshes both the toast summary and the status block.
  await page.locator('[data-test="demo-status"]').waitFor({ state: 'visible' })
  const demoLastSweepBefore = (await page.locator('[data-test="demo-last-sweep"]').innerText()).trim()
  const demoMemoryBefore = (await page.locator('[data-test="demo-memory"]').innerText()).trim()
  const demoGuestsBefore = (await page.locator('[data-test="demo-guests"]').innerText()).trim()
  const demoNodesBefore = (await page.locator('[data-test="demo-nodes"]').innerText()).trim()
  const demoGuestLabs = (await page.locator('[data-test="demo-guest-labs"]').innerText()).trim()
  const demoGuestBytes = (await page.locator('[data-test="demo-guest-bytes"]').innerText()).trim()
  const demoGuestSnapshots = (await page.locator('[data-test="demo-guest-snapshots"]').innerText()).trim()
  await page.getByRole('button', { name: 'Sweep now' }).click()
  await page.waitForFunction(
    () => document.querySelector('[data-test="demo-last-sweep"]')?.textContent.trim() !== 'never',
    null,
    { timeout: 10000 }
  )
  const demoLastSweepAfter = (await page.locator('[data-test="demo-last-sweep"]').innerText()).trim()
  const demoMemoryAfter = (await page.locator('[data-test="demo-memory"]').innerText()).trim()
  await page.waitForFunction(
    () => [...document.querySelectorAll('.toast')].some((toast) => /Sweep complete: 2 guests purged, 3 labs wiped, 1 node stopped; 4 guest files and 2 snapshots removed\./.test(toast.textContent || '')),
    null,
    { timeout: 10000 }
  )
  const demoSweepToast = (await page.locator('.toasts').innerText()).replace(/\s+/g, ' ').trim()
  const demoSweepSummary = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lastDemoSweep
  await page.getByRole('tab', { name: 'Tokens' }).click()
  await page.locator('.token-form input').first().fill('e2e token')
  await page.getByRole('button', { name: 'Create token' }).click()
  await page.waitForFunction(() => document.querySelector('.token-once')?.textContent.includes('tl_mock_token'), null, { timeout: 10000 })
  await page.getByRole('tab', { name: 'About' }).click()
  await page.waitForURL(/\/ui\/system\?tab=About$/)
  const aboutTabAfterTokens = await page.getByRole('tab', { name: 'About' }).getAttribute('aria-selected')
  await page.getByRole('link', { name: 'Labs', exact: true }).click()
  await page.waitForURL('**/ui/labs')
  await page.waitForSelector('.lab-table tbody tr')

  // Create project dialog: name plus optional folder.
  await page.getByRole('button', { name: 'Create project' }).click()
  await page.waitForSelector('.create-project')
  await page.locator('.create-project input[aria-label="Project name"]').fill('Dialog Lab')
  await page.locator('.create-project input[aria-label="Project folder"]').fill('e2e-folder')
  await page.locator('.create-project').getByRole('button', { name: 'Create', exact: true }).click()
  await page.waitForFunction(() => !document.querySelector('.create-project'), null, { timeout: 10000 })
  await page.waitForURL((url) => /\/ui\/labs\/[^/]+$/.test(url.pathname), { timeout: 10000 })
  const createdEditorURL = page.url()
  await page.waitForFunction(() => document.querySelector('input[aria-label="Lab name"]')?.value === 'Dialog Lab', null, { timeout: 10000 })
  await page.waitForFunction(() => !document.querySelector('.editor .error.banner'), null, { timeout: 10000 })
  const createdState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const createdLab = (createdState.createdLabs || []).find((candidate) => candidate.name === 'Dialog Lab')
  const createdLabPath = createdLab?.path
  const createdLabFolder = createdState.lastMove?.folder
  await page.locator('.ed-back').click()
  await page.waitForURL('**/ui/labs')
  await page.waitForFunction(() => document.querySelector('.lab-table tbody')?.textContent.includes('Dialog Lab'), null, { timeout: 10000 })
  const createDialogClosed = await page.locator('.create-project').count()

  const labsStatusBefore = await page.locator('[data-lab-status="lab1"]').innerText()
  const stopButtonsBefore = await page.getByRole('button', { name: '■ Stop' }).count()
  const formatBadge = await page.locator('.lab-table .badge.format').first().innerText()
  const toolbarFileInputs = await page.locator('.toolbar input[type=file]').count()
  const importActionCount = await page.locator('.toolbar button').filter({ hasText: 'Import lab' }).count()
  const oldImportProjectButton = await page.getByRole('button', { name: 'Import project', exact: true }).count()
  const oldComposedBadges = await page.locator('.lab-composed-badge, .composed-badge').count()
  // Owner is shown as the current username, never the raw user id, and the
  // owner's own actions stay available.
  const ownedLabRow = page.locator('.lab-table tbody tr').filter({ hasText: 'Editor Lab' })
  const ownerCellText = (await ownedLabRow.locator('td').nth(1).innerText()).trim()
  const ownerActions = await ownedLabRow.locator('button').allTextContents()
  const importSingleLabFile = async (name, mimeType, buffer) => {
    await page.locator('.toolbar [data-test="open-project-import"]').click()
    await page.waitForSelector('[data-test="project-import-dialog"]')
    await page.locator('[data-test="project-single-input"]').setInputFiles({ name, mimeType, buffer })
  }
  const closeImportReport = async () => {
    const text = (await page.locator('.import-report').innerText()).replace(/\s+/g, ' ').trim()
    await page.locator('.import-report').getByRole('button', { name: 'Close' }).click()
    await page.waitForSelector('[data-test="project-import-dialog"]', { state: 'detached', timeout: 10000 })
    return text
  }
  await importSingleLabFile(
    'eve-lab.unl',
    'application/xml',
    Buffer.from('<?xml version="1.0"?><lab name="EVE Lab"><topology/></lab>')
  )
  await page.waitForSelector('.import-report')
  const importReport = await closeImportReport()

  // Importing the same file twice produces distinct visible names and ids.
  await importSingleLabFile(
    'eve-lab.unl',
    'application/xml',
    Buffer.from('<?xml version="1.0"?><lab name="EVE Lab"><topology/></lab>')
  )
  await page.waitForSelector('.import-report')
  const secondImportReport = await closeImportReport()
  await page.waitForFunction(() => [...document.querySelectorAll('.lab-table tbody tr')]
    .some((row) => row.textContent.includes('eve-lab-2')), null, { timeout: 10000 })
  const importRows = await page.locator('.lab-table tbody tr').filter({ hasText: 'eve-lab' }).allTextContents()
  const importIds = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json())
    .createdLabs.filter((created) => /^eve-lab/.test(created.name)).map((created) => created.id)

  // The unified Import lab dialog's single-file picker still accepts generic
  // YAML; detection is reported as Simple Teralab YAML and dispatch stays server-side.
  await importSingleLabFile(
    'generic-lab.yaml',
    'application/yaml',
    Buffer.from(YAML_FILE_DOCUMENT)
  )
  await page.waitForSelector('.import-report')
  const yamlImportReport = await closeImportReport()
  await page.waitForFunction(() => [...document.querySelectorAll('.lab-table tbody tr')].some((row) => row.textContent.includes('YAML File Lab')), null, { timeout: 10000 })
  const simpleYamlRow = page.locator('.lab-table tbody tr').filter({ hasText: 'YAML File Lab' }).first()
  const simpleYamlBadge = (await simpleYamlRow.locator('.badge.format').innerText()).trim()
  const simpleYamlBadgeCount = await simpleYamlRow.locator('.badge.format').count()

  // YAML imports (like Create) keep their original display name on collision;
  // only the .unl target-path pipeline suffixes it.
  await importSingleLabFile(
    'generic-lab.yaml',
    'application/yaml',
    Buffer.from(YAML_FILE_DOCUMENT)
  )
  await page.waitForSelector('.import-report')
  await closeImportReport()
  await page.waitForFunction(() => [...document.querySelectorAll('.lab-table tbody tr')]
    .filter((row) => row.textContent.includes('YAML File Lab')).length >= 2, null, { timeout: 10000 })
  const yamlCollision = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json())
    .createdLabs.filter((created) => /^YAML File Lab/.test(created.name))
    .map((created) => ({ id: created.id, name: created.name }))

  // Paste-YAML is the second mode of the Create project dialog: validate in
  // place, then create through the virtual-file import path and move it.
  await page.getByRole('button', { name: 'Create project' }).click()
  await page.getByRole('tab', { name: 'From YAML' }).click()
  const yamlNameFieldHidden = await page.locator('.create-project input[aria-label="Project name"]').count()
  await page.locator('.create-project textarea[aria-label="Lab YAML"]').fill(YAML_PASTE_DOCUMENT)
  await page.locator('.create-project input[aria-label="Project folder"]').fill('yaml-folder')
  await page.locator('.create-project').getByRole('button', { name: 'Validate' }).click()
  await page.waitForFunction(() => document.querySelector('.yaml-counts')?.textContent.includes('3 nodes'), null, { timeout: 10000 })
  const pasteValidationText = (await page.locator('.create-project .yaml-validation').innerText()).replace(/\s+/g, ' ').trim()
  const pasteWarningCount = await page.locator('.create-project .yaml-warnings li').count()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].length === 0, null, { timeout: 10000 }).catch(() => {})
  await page.locator('.create-project').getByRole('button', { name: 'Create from YAML' }).click()
  await page.waitForFunction(() => !document.querySelector('.create-project'), null, { timeout: 10000 })
  await page.waitForURL((url) => /\/ui\/labs\/[^/]+$/.test(url.pathname), { timeout: 10000 })
  const pasteEditorURL = page.url()
  await page.waitForFunction(() => document.querySelector('input[aria-label="Lab name"]')?.value === 'Paste YAML Lab', null, { timeout: 10000 })
  await page.waitForFunction(() => !document.querySelector('.editor .error.banner'), null, { timeout: 10000 })
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /created from YAML with 1 warning/i.test(toast.textContent || '')), null, { timeout: 10000 })
  const pasteToast = (await page.locator('.toasts').innerText()).replace(/\s+/g, ' ').trim()
  const pasteState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const pasteLab = (pasteState.createdLabs || []).find((candidate) => candidate.name === 'Paste YAML Lab')
  const pasteFolder = pasteState.lastMove?.folder
  const pasteDialogClosed = await page.locator('.create-project').count()
  await page.locator('.ed-back').click()
  await page.waitForURL('**/ui/labs')
  await page.waitForFunction(() => document.querySelector('.lab-table tbody')?.textContent.includes('Paste YAML Lab'), null, { timeout: 10000 })

  // Images: upload, rename, map a template.
  await page.getByRole('link', { name: 'Appliances' }).click()
  await page.waitForURL('**/ui/appliances')
  await page.getByRole('tab', { name: 'Images' }).click()
  await page.waitForURL(/\/ui\/appliances\?tab=images$/)
  const imageFile = path.join(outDir, 'base.qcow2')
  writeFileSync(imageFile, 'QFI\xfb' + '\0'.repeat(64))
  await page.locator('.images-view input[type=file]').setInputFiles(imageFile)
  await page.getByRole('button', { name: 'Upload' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /uploaded/i.test(toast.textContent || '')), null, { timeout: 10000 })
  await page.waitForSelector('.images-view tbody tr')
  await page.getByRole('button', { name: 'Rename' }).click()
  await page.waitForSelector('.rename-modal')
  const renamePrefill = {
    name: await page.locator('.rename-modal input[aria-label="Display name"]').inputValue(),
    reference: await page.locator('.rename-modal input[aria-label="Reference"]').inputValue()
  }
  await page.locator('.rename-modal input[aria-label="Display name"]').fill('Renamed base')
  await page.locator('.rename-modal').getByRole('button', { name: 'Save' }).click()
  await page.waitForFunction(() => document.querySelector('.images-view tbody')?.textContent.includes('Renamed base'), null, { timeout: 10000 })
  await page.locator('.images-view tbody tr').first().locator('select').selectOption('linux')
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /Template mapped/i.test(toast.textContent || '')), null, { timeout: 10000 })
  // A second qemu image mapped elsewhere: the Linux node's Inspector must not
  // offer it once Linux has its own mapping.
  await fetch(`http://127.0.0.1:${mockPort}/__extra-image`, { method: 'POST' })
  const imageRow = await page.locator('.images-view tbody tr').first().innerText()

  await page.getByRole('link', { name: 'Labs', exact: true }).click()
  await page.waitForURL('**/ui/labs')
  const editorStart = Date.now()
  await page.getByRole('link', { name: 'Editor Lab' }).click()
  await page.waitForURL(`**/ui/labs/lab1`)
  await page.waitForSelector('.lab-node')
  const editorMs = Date.now() - editorStart

  // D-01 regression: a read-only open must not dirty the lab. Vue Flow's
  // post-render node bookkeeping used to trip the deep watcher and issue a PUT
  // after ~1 s. Wait past that debounce and check revision, requests and label.
  const readOnlyBefore = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  await sleep(2600)
  const readOnlyAfter = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const readOnlyOpen = {
    revisionBefore: readOnlyBefore.lab.revision,
    revisionAfter: readOnlyAfter.lab.revision,
    puts: readOnlyAfter.labPutCount - readOnlyBefore.labPutCount,
    label: await page.locator('.save-state').innerText()
  }
  if (readOnlyOpen.puts !== 0 || readOnlyOpen.revisionAfter !== readOnlyOpen.revisionBefore
    || /unsaved|saving/i.test(readOnlyOpen.label)) {
    throw new Error(`read-only editor open dirtied the lab: ${JSON.stringify(readOnlyOpen)}`)
  }

  const editorButtons = (await page.locator('.editor button').allTextContents()).map((text) => text.trim())
  await openLabMenu()
  const yamlButtonWithoutMarker = await page.locator('.editor-menu-panel .yaml-source-button').count()
  const labInfoWithoutMarker = (await page.locator('[data-test="lab-info"]').innerText()).replace(/\s+/g, ' ').trim()
  await page.keyboard.press('Escape')
  await page.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 })
  const addLinkTop = await page.locator('.ed-palette button.add-link').count()
  const addLinkBottom = await page.locator('.ed-bottom').count()
  const addLinkEnabled = await page.locator('.ed-palette button.add-link').isEnabled()
  const palettePrimaryActions = await page.locator('.ed-palette .palette-action').evaluateAll((buttons) => buttons.map((button) => ({
    label: button.getAttribute('aria-label'),
    title: button.getAttribute('title')
  })))
  const editorChrome = await readChromeLayout()

  // Editor refinements: Undo/Redo lead the action group, the inspector toggle
  // is gone, and hover-dragging a device badge routes to the existing dialogs.
  await page.mouse.move(20, 980)
  const editorTopActions = await page.locator('.ed-actions button').evaluateAll((buttons) => buttons
    .slice(0, 2)
    .map((button) => button.getAttribute('aria-label') || (button.textContent || '').trim()))
  if (editorTopActions[0] !== 'Undo' || editorTopActions[1] !== 'Redo') {
    throw new Error(`Undo/Redo do not lead the top-bar actions: ${JSON.stringify(editorTopActions)}`)
  }
  const undoBox = await page.locator('.ed-actions button[aria-label="Undo"]').boundingBox()
  const redoBox = await page.locator('.ed-actions button[aria-label="Redo"]').boundingBox()
  const labMenuBox = await page.locator('[data-test="lab-menu"]').boundingBox()
  const addNodeBox = await page.locator('.ed-palette .add-node').boundingBox()
  const undoRedoLeftOfAddNode = Boolean(
    undoBox && redoBox && labMenuBox
    && undoBox.x + undoBox.width <= labMenuBox.x
    && redoBox.x + redoBox.width <= labMenuBox.x
  )
  const paletteAddNodeVisible = Boolean(addNodeBox && addNodeBox.width > 0 && addNodeBox.height > 0)
  const inspectorToggleButtons = await page.locator(
    '.ed-topbar button[title="Toggle inspector"], .ed-topbar button[aria-label="Toggle inspector"]'
  ).count()
  const floatingInspectorDefaultVisible = await page.locator('.floating-inspector').first().isVisible()
  let floatingInspectorVisible = false

  const deviceTwo = page.locator('.lab-node').nth(1)
  const deviceOne = page.locator('.lab-node').nth(0)
  const networkOne = page.locator('.network-node').first()
  const linkBadge = deviceTwo.locator('.link-handle')
  const opacity = (locator) => locator.evaluate((element) => getComputedStyle(element).opacity)
  const linkBadgeBeforeHover = await opacity(linkBadge)
  await deviceTwo.locator('.node-icon').hover()
  await page.waitForFunction(() => {
    const badge = document.querySelectorAll('.lab-node')[1]?.querySelector('.link-handle')
    return Boolean(badge) && getComputedStyle(badge).opacity === '1'
  }, null, { timeout: 5000 })
  const linkBadgeAfterHover = await opacity(linkBadge)

  // Press the badge, drag to the target icon, confirm the dashed preview, and
  // release. The dialog is cancelled so the later edge-count assertions see
  // the unchanged lab.
  const dragLinkBadge = async (target) => {
    await deviceTwo.locator('.node-icon').hover()
    await page.waitForFunction(() => {
      const badge = document.querySelectorAll('.lab-node')[1]?.querySelector('.link-handle')
      return Boolean(badge) && getComputedStyle(badge).opacity === '1'
    }, null, { timeout: 5000 })
    const from = await linkBadge.boundingBox()
    const to = await target.boundingBox()
    if (!from || !to) throw new Error('link drag endpoints are not visible')
    await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
    await page.mouse.down()
    await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 16 })
    await page.waitForSelector('.vue-flow__connection-path', { state: 'attached', timeout: 5000 })
    // A straight preview path has a zero-height box, so Playwright's
    // isVisible() would reject it; check the rendered stroke instead.
    const previewVisible = await page.locator('.vue-flow__connection-path').first().evaluate((path) => {
      const style = getComputedStyle(path)
      return style.display !== 'none' && style.visibility !== 'hidden' && style.stroke !== 'none'
    })
    await page.waitForTimeout(60)
    await page.mouse.up()

    return previewVisible
  }

  const linkDragPreview = await dragLinkBadge(deviceOne.locator('.node-icon'))
  await page.waitForSelector('.link-modal:not(.attach-network-dialog)')
  const linkDragValues = {
    nodeA: await page.locator('.link-modal select[aria-label="Node A"]').inputValue(),
    nodeB: await page.locator('.link-modal select[aria-label="Node B"]').inputValue(),
    interfaceA: await page.locator('.link-modal select[aria-label="Interface A"]').inputValue(),
    interfaceAText: (await page.locator('.link-modal select[aria-label="Interface A"] option:checked').evaluate((option) => option.textContent)).trim()
  }
  await page.locator('.link-modal').getByRole('button', { name: 'Cancel' }).click()
  await page.waitForSelector('.link-modal', { state: 'detached' })

  const attachDragPreview = await dragLinkBadge(networkOne.locator('.node-icon'))
  await page.waitForSelector('.attach-network-dialog')
  const attachDragValues = {
    network: await page.locator('.attach-network-dialog select[aria-label="Network"]').inputValue(),
    node: await page.locator('.attach-network-dialog select[aria-label="Node"]').inputValue(),
    interface: await page.locator('.attach-network-dialog select[aria-label="Interface"]').inputValue(),
    interfaceText: (await page.locator('.attach-network-dialog select[aria-label="Interface"] option:checked').evaluate((option) => option.textContent)).trim()
  }
  await page.locator('.attach-network-dialog').getByRole('button', { name: 'Cancel' }).click()
  await page.waitForSelector('.attach-network-dialog', { state: 'detached' })

  // Snapshot create/list.
  await labMenuAction('Snapshots')
  await page.locator('.snapshot-modal input').fill('before changes')
  await page.getByRole('button', { name: 'Create snapshot' }).click()
  await page.waitForFunction(() => document.querySelector('.snapshot-modal tbody')?.textContent.includes('before changes'), null, { timeout: 10000 })
  await page.getByRole('button', { name: 'Close' }).click()

  // Context menus: canvas, node, and link.
  await page.locator('.canvas').click({ button: 'right', position: { x: 700, y: 800 } })
  await page.waitForSelector('.context-menu')
  const canvasMenu = await page.locator('.context-menu').innerText()
  await page.screenshot({ path: `${outDir}/context-menu.png`, fullPage: true })
  await page.keyboard.press('Escape')
  await page.locator('.lab-node').first().click({ button: 'right' })
  await page.waitForSelector('.context-menu')
  const nodeMenu = await page.locator('.context-menu').innerText()
  await page.keyboard.press('Escape')
  await page.locator('.vue-flow__edge[data-id="e-0-1-0"] .vue-flow__edge-path').click({ button: 'right', force: true })
  await page.waitForSelector('.context-menu')
  const edgeMenu = await page.locator('.context-menu').innerText()
  await page.locator('.context-menu').getByText('Delete link', { exact: true }).click()
  // A spoke edge owns one interface: the peer stays attached and the network
  // object remains.
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 2, null, { timeout: 10000 })
  const networkNodesAfterLinkDelete = await page.locator('.network-node').count()

  await page.locator('.lab-node').first().click({ button: 'right' })
  await page.locator('.context-menu').getByText('Add link…', { exact: true }).click()
  await page.waitForSelector('.link-modal')
  const linkInterfaceOptions = await page.locator('select[aria-label="Interface A"] option').allTextContents()
  await page.getByRole('button', { name: 'Create link' }).click()
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 3, null, { timeout: 10000 })
  const linkMenuRecreated = await page.locator('.vue-flow__edge').count()
  const linkTagsAfterRecreate = await page.locator('.link-port-tag').allTextContents()
  const initialNodes = await page.locator('.lab-node').count()

  // Add node: templates grouped by image mapping.
  await page.locator('.add-node').click()
  await page.waitForSelector('.template-picker')
  const pickerReady = await page.locator('[data-group="ready"]').innerText()
  const pickerNeedsImage = await page.locator('[data-group="needs-image"]').innerText()
  await page.screenshot({ path: `${outDir}/add-node.png` })
  // Escape from the focused filter must dismiss the picker without adding.
  await page.locator('.template-picker input[aria-label="Filter templates"]').focus()
  await page.keyboard.press('Escape')
  await page.waitForSelector('.template-picker', { state: 'detached' })
  const escapeClosedPicker = await page.locator('.template-picker').count()
  await page.locator('.add-node').click()
  await page.waitForSelector('.template-picker')
  await page.locator('[data-group="needs-image"] li').filter({ hasText: 'Cisco IOL' }).getByRole('button', { name: 'Add' }).click()
  await page.waitForFunction((count) => document.querySelectorAll('.lab-node').length > count, initialNodes)
  const addedNodes = await page.locator('.lab-node').count()

  // Multi-add: a count of 3 in one picker action appends three nodes.
  const nodeCountBeforeBatch = await page.locator('.ed-status span strong').first().innerText()
  await page.locator('.add-node').click()
  await page.waitForSelector('.template-picker')
  await page.locator('.picker-count input').fill('3')
  await page.locator('[data-group="ready"] li').filter({ hasText: 'Linux' }).getByRole('button', { name: 'Add', exact: true }).click()
  await page.waitForFunction((count) => document.querySelectorAll('.lab-node').length === count + 3, addedNodes)
  const batchNodes = await page.locator('.lab-node').count()
  const nodeCountAfterBatch = await page.locator('.ed-status span strong').first().innerText()
  // The batch cascade can place the last node outside the viewport; select it
  // through the same click handler instead of scrolling the canvas.
  await page.locator('.lab-node').last().evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
  await page.waitForFunction(() => document.querySelector('.inspector input')?.value === 'Linux6', null, { timeout: 10000 })
  const addedImageSelect = page.locator('.inspector label').filter({ hasText: 'Image' }).locator('select')
  const addedImageValue = await addedImageSelect.inputValue()
  const addedImageOptions = (await addedImageSelect.locator('option').allTextContents()).map((text) => text.trim())

  // Explicit link dialog with an IOL interface (e0/0, e0/1).
  await page.locator('.ed-palette button.add-link').click()
  await page.waitForSelector('.link-modal')
  await page.locator('select[aria-label="Node A"]').selectOption('3')
  const iolOptions = await page.locator('select[aria-label="Interface A"] option').allTextContents()
  await page.locator('select[aria-label="Interface A"]').selectOption('1')
  await page.locator('select[aria-label="Node B"]').selectOption('2')
  const linkSummary = await page.locator('.link-summary').innerText()
  await page.screenshot({ path: `${outDir}/add-link.png` })
  await page.getByRole('button', { name: 'Create link' }).click()
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 4, null, { timeout: 10000 })
  const linkTags = await page.locator('.link-port-tag').allTextContents()
  await page.waitForTimeout(1600)
  const linkedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const iolNode = linkedState.node_list.find((node) => node.id === '3')
  const batchNode = linkedState.node_list.find((node) => node.id === '4')
  const r2Node = linkedState.node_list.find((node) => node.id === '2')
  const interfaceLink = {
    iol: iolNode?.interfaces?.[1]?.network_id,
    r2: r2Node?.interfaces?.[0]?.network_id
  }
  await page.waitForTimeout(400)
  await page.screenshot({ path: `${outDir}/links.png` })

  // Docker nodes: the ready group always lists them, the picker seeds the
  // node's container reference from the template, and the Inspector offers the
  // locally pulled images while the store image row disappears.
  await page.locator('.add-node').click()
  await page.waitForSelector('.template-picker')
  const dockerTile = page.locator('[data-group="ready"] li').filter({ hasText: 'FRR Router' })
  const dockerTileText = (await dockerTile.innerText()).replace(/\s+/g, ' ').trim()
  await dockerTile.getByRole('button', { name: 'Add' }).click()
  await page.waitForFunction((count) => document.querySelectorAll('.lab-node').length > count, batchNodes)
  await page.locator('.lab-node').last().evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
  await page.waitForFunction(() => document.querySelector('.inspector input')?.value === 'FRR Router7', null, { timeout: 10000 })
  const dockerImageInput = page.locator('.inspector input[list="docker-image-options"]')
  const dockerImageValue = await dockerImageInput.inputValue()
  const dockerImagePlaceholder = await dockerImageInput.getAttribute('placeholder')
  const dockerImageHint = (await page.locator('.inspector p.hint').first().innerText()).replace(/\s+/g, ' ').trim()
  const dockerImageOptions = await page.locator('datalist#docker-image-options option').evaluateAll((options) => options.map((option) => option.value))
  const dockerTypeValue = await page.locator('.inspector label').filter({ hasText: 'Type' }).locator('select').inputValue()
  const dockerConsoleOptions = await page.locator('.inspector label').filter({ hasText: 'Console' }).locator('select option').evaluateAll((options) => options.map((option) => option.value))
  const dockerHiddenRows = {
    nic: await page.locator('.inspector label').filter({ hasText: 'NIC driver' }).count(),
    serial: await page.locator('.inspector label').filter({ hasText: 'Serial ports' }).count(),
    iso: await page.locator('.inspector label').filter({ hasText: 'ISO' }).count(),
    config: await page.locator('.inspector label').filter({ hasText: 'Startup config' }).count()
  }
  await dockerImageInput.fill('alpine:3.20')
  await page.waitForTimeout(1800)
  const dockerLab = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const dockerNode = dockerLab.node_list.find((node) => node.id === '7')

  // Switching an existing qemu node to docker clears the store image and swaps
  // the image row to the free-text container field; switching back clears it
  // so no container reference can leak into the store-image select.
  await page.locator('.lab-node').filter({ hasText: 'Linux4' }).evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
  await page.waitForFunction(() => document.querySelector('.inspector input')?.value === 'Linux4', null, { timeout: 10000 })
  const kindSelect = page.locator('.inspector label').filter({ hasText: 'Type' }).locator('select')
  await kindSelect.selectOption('docker')
  await page.waitForSelector('.inspector input[list="docker-image-options"]')
  const switchedDockerImage = await page.locator('.inspector input[list="docker-image-options"]').inputValue()
  const switchedConsoleOptions = await page.locator('.inspector label').filter({ hasText: 'Console' }).locator('select option').evaluateAll((options) => options.map((option) => option.value))
  await kindSelect.selectOption('qemu')
  await page.waitForSelector('.inspector label:has-text("Image") select')
  const switchedBackImage = await page.locator('.inspector label').filter({ hasText: 'Image' }).locator('select').inputValue()

  // Inspector edit triggers autosave; selecting opens the contextual inspector.
  await page.locator('.lab-node').first().click()
  await page.waitForFunction(() => {
    const inspector = document.querySelector('.floating-inspector:not(.network-inspector)')
    return Boolean(inspector) && inspector.getBoundingClientRect().height > 0
  }, null, { timeout: 10000 })
  floatingInspectorVisible = await page.locator('.floating-inspector:not(.network-inspector)').isVisible()
  const imageSelect = page.locator('.inspector label').filter({ hasText: 'Image' }).locator('select')
  const imageOptions = await imageSelect.locator('option').allTextContents()
  const nameInput = page.locator('.inspector input').first()
  await nameInput.fill('Renamed R1')
  const nicSelect = page.locator('.inspector select').filter({ has: page.locator('option[value="e1000"]') })
  await nicSelect.selectOption('virtio')
  const serialInput = page.locator('.inspector label').filter({ hasText: 'Serial ports' }).locator('input')
  await serialInput.fill('2')
  await page.waitForTimeout(1800)
  const savedText = await page.locator('.save-state').innerText()
  const saved = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const savedNode = saved.node_list.find((node) => node.id === '1')
  const nodeFields = { nic: savedNode?.nic, serial: savedNode?.serial }

  // Force one conflict and check the dialog.
  await fetch(`http://127.0.0.1:${mockPort}/__conflict`, { method: 'POST' })
  await nameInput.fill('Conflict R1')
  await page.waitForSelector('.modal', { timeout: 8000 })
  const conflictText = await page.locator('.modal').innerText()
  await page.getByRole('button', { name: 'Cancel' }).click()

  // D-01 recovery: cancelling suppresses the PUT/409 loop but keeps the remote
  // revision and a persistent control. Ctrl+S still retries on demand.
  const putCountAfterCancel = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).labPutCount
  await page.waitForTimeout(1600)
  const putCountAfterDebounce = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).labPutCount
  const conflictBannerText = await page.getByTestId('conflict-banner').innerText()
  const resolveControlCount = await page.getByTestId('resolve-conflict').count()
  const draftDirtyAfterCancel = /unsaved/i.test(await page.locator('.save-state').innerText())
  await page.getByTestId('resolve-conflict').click()
  const reopenedConflictText = (await page.locator('.modal').innerText()).replace(/\s+/g, ' ').trim()
  await page.getByRole('button', { name: 'Cancel' }).click()
  const putCountBeforeRetry = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).labPutCount
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(1200)
  const putCountAfterRetry = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).labPutCount
  const retriedModalCount = await page.locator('.modal').count()
  const retriedConflictText = retriedModalCount
    ? (await page.locator('.modal').innerText()).replace(/\s+/g, ' ').trim()
    : ''
  const retriedSaveLabel = (await page.locator('.save-state').innerText()).trim()
  if (retriedModalCount) await page.getByRole('button', { name: 'Cancel' }).click()

  // Console tab over the mock WebSocket.
  await page.locator('.lab-node').first().click()
  const consoleStart = Date.now()
  await page.getByRole('button', { name: 'Console' }).click()
  await page.waitForSelector('.console-dock')
  await page.waitForSelector('.xterm')
  const consoleMs = Date.now() - consoleStart
  await page.waitForTimeout(500)
  const resizeFrames = mock.wsMessages.flat().filter((message) => message.startsWith('{"type":"resize"'))
  const heightBefore = await page.locator('.console-body').evaluate((element) => element.getBoundingClientRect().height)
  const cssHeightBefore = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--console-h').trim())
  const handleBox = await page.locator('.console-resize').boundingBox()
  await page.mouse.move(handleBox.x + handleBox.width / 2, handleBox.y + handleBox.height / 2)
  await page.mouse.down()
  await page.mouse.move(handleBox.x + handleBox.width / 2, handleBox.y - 90, { steps: 6 })
  await page.mouse.up()
  await page.waitForTimeout(250)
  const heightAfter = await page.locator('.console-body').evaluate((element) => element.getBoundingClientRect().height)
  const cssHeightAfter = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--console-h').trim())
  const dockStoredHeight = await page.evaluate(() => localStorage.getItem('teralab.console-h.user1'))
  const chromeLayoutConsole = await readChromeLayout()
  const terminalBounds = await page.evaluate(() => {
    const screen = document.querySelector('.console-pane .xterm-screen')?.getBoundingClientRect()
    const pane = document.querySelector('.console-pane')?.getBoundingClientRect()
    return { screenBottom: screen?.bottom ?? 0, paneBottom: pane?.bottom ?? 0 }
  })
  const consoleTab = await page.locator('.console-dock .tabs button').first().innerText()

  // B-16: an explicit Reconnect must request a fresh capability. Revoke the
  // first capability after the initial handshake, then require a second
  // console-open request and a successful connection with a different token.
  const readConsoleState = async () => (
    await (await fetch(`http://127.0.0.1:${mockPort}/__console-state`)).json()
  ).data
  const initialConsoleDeadline = Date.now() + 10000
  let consoleBefore = await readConsoleState()
  while (consoleBefore.connections < 1 && Date.now() < initialConsoleDeadline) {
    await sleep(100)
    consoleBefore = await readConsoleState()
  }
  if (consoleBefore.connections < 1) {
    throw new Error(`console never connected before Reconnect: ${JSON.stringify(consoleBefore)}`)
  }
  await fetch(`http://127.0.0.1:${mockPort}/__revoke-console`, { method: 'POST' })
  await page.getByRole('button', { name: 'Reconnect', exact: true }).click()
  let consoleAfter = consoleBefore
  const reconnectDeadline = Date.now() + 20000
  while (
    (consoleAfter.requests < consoleBefore.requests + 1
      || consoleAfter.connections < consoleBefore.connections + 1)
    && Date.now() < reconnectDeadline
  ) {
    await sleep(150)
    consoleAfter = await readConsoleState()
  }
  await page.waitForTimeout(250)
  const reconnectButtonReady = await page.getByRole('button', { name: 'Reconnect', exact: true }).isEnabled()
  const consolePaneText = await page.locator('.console-pane').innerText().catch(() => '')
  const consoleReconnect = {
    requests: consoleAfter.requests - consoleBefore.requests,
    connections: consoleAfter.connections - consoleBefore.connections,
    distinctTokens: consoleAfter.distinct,
    rejected: consoleAfter.rejected - consoleBefore.rejected,
    tokenInUrl: consoleAfter.urlsHaveToken,
    tokenInOutput: /mock\d+/.test(consolePaneText),
    buttonReady: reconnectButtonReady
  }

  // Live capture: canonical interface submenu, browser analyzer, explicit stop,
  // export, automatic limit/error paths and the loopback desktop-helper actions.
  const captureEvidence = {}
  const readCaptureState = async () => (
    await (await fetch(`http://127.0.0.1:${mockPort}/__capture-state`)).json()
  ).data
  const setCaptureMode = async (mode) => {
    await fetch(`http://127.0.0.1:${mockPort}/__capture-mode`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ mode })
    })
  }
  const openCaptureDialog = async () => {
    await page.locator('.lab-node').first().click({ button: 'right' })
    await page.waitForSelector('.context-menu')
    const parent = page.locator('.context-item.has-children', { hasText: 'Capture' })
    await parent.hover()
    const child = parent.locator('.context-submenu .context-item').first()
    const submenuText = (await parent.locator('.context-submenu').innerText()).replace(/\s+/g, ' ').trim()
    captureEvidence.submenuHasPorts = /\beth0\b/.test(submenuText)
    await child.click()
    await page.waitForSelector('.capture-start')
  }
  // The dialog probes the helper on mount. Sample availability only after that
  // asynchronous probe has settled; otherwise a slower CI host can observe the
  // initial button state instead of the resolved helper/Wireshark status.
  const waitForDesktopState = async ({ enabled, guidance = '' }) => page.waitForFunction((expected) => {
    const button = document.querySelector('[data-test="capture-open-desktop"]')
    const hint = document.querySelector('[data-test="desktop-guidance"]')
    if (!button) return false
    const guidanceOk = !expected.guidance
      || (!!hint && new RegExp(expected.guidance, 'i').test(hint.textContent || ''))
    return expected.enabled ? !button.disabled : (button.disabled && guidanceOk)
  }, { enabled, guidance }, { timeout: 12000 })
  const closeCaptureTabs = async () => {
    let count = await page.locator('.console-dock button[aria-label="Close capture"]:visible').count()
    while (count > 0) {
      await page.locator('.console-dock button[aria-label="Close capture"]:visible').first().click()
      await page.waitForTimeout(60)
      const next = await page.locator('.console-dock button[aria-label="Close capture"]:visible').count()
      if (next >= count) throw new Error('capture tab did not close')
      count = next
    }
  }
  await fetch(`http://127.0.0.1:${mockPort}/__capture-reset`, { method: 'POST' })

  // The helper is not installed in this environment: the desktop action must
  // be disabled while View in browser stays available.
  await openCaptureDialog()
  await waitForDesktopState({ enabled: false, guidance: 'Capture Helper|install' })
  captureEvidence.helperAbsentDisabled = await page.getByTestId('capture-open-desktop').isDisabled()
  captureEvidence.helperAbsentGuidance = /Capture Helper|install/i.test(await page.getByTestId('desktop-guidance').innerText())
  captureEvidence.browserStillEnabled = await page.getByTestId('capture-view-browser').isEnabled()
  await page.getByTestId('capture-view-browser').click()
  await page.waitForSelector('.capture-view')
  await page.waitForFunction(() => document.querySelectorAll('[data-test="capture-rows"] tr').length >= 3, null, { timeout: 12000 })
  captureEvidence.liveRows = await page.locator('[data-test="capture-rows"] tr').count()
  const timeCells = (await page.locator('[data-test="capture-rows"] tr td:nth-child(2)').allTextContents()).map((text) => text.trim())
  captureEvidence.timeCellsFormatted = timeCells.length >= 3
    && timeCells.every((text) => /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/.test(text))
  const rowText = await page.locator('[data-test="capture-rows"]').innerText()
  captureEvidence.hasSummary = /ICMP/.test(rowText)
  captureEvidence.markupRenderedAsText = rowText.includes('<img src=x onerror="alert(1)">')
  captureEvidence.markupElements = await page.locator('.capture-list img, .capture-list script').count()
  await page.locator('[data-test="capture-rows"] tr').first().click()
  captureEvidence.hasDetails = /Internet Protocol/.test(await page.locator('.capture-detail').innerText())
  captureEvidence.hasHex = /45 00/.test(await page.locator('.hex-bytes').first().innerText())
  captureEvidence.hasCounters = /captured/i.test(await page.locator('.capture-toolbar').innerText())

  // S-01 at phone width: the shared dock must still expose both tab controls,
  // and reselecting the capture must restore its pane without a new capture.
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(150)
  const phoneDock = await page.evaluate(() => {
    const tabs = [...document.querySelectorAll('.console-dock .tabs [role="tab"]')]
    const dock = document.querySelector('.console-dock .tabs')
    const rect = dock?.getBoundingClientRect()
    return {
      visible: !!dock && rect.width > 0 && rect.height > 0,
      insideViewport: !!rect && rect.left >= 0 && rect.right <= window.innerWidth + 1,
      labels: tabs.map((tab) => (tab.textContent || '').trim()),
      captureTabs: tabs.filter((tab) => tab.classList.contains('capture')).length,
      consoleTabs: tabs.filter((tab) => !tab.classList.contains('capture')).length
    }
  })
  await page.locator('.console-dock .tabs button.capture').click()
  await page.waitForTimeout(100)
  phoneDock.capturePaneVisible = await page.locator('.console-pane[data-capture="active"]').isVisible()
  phoneDock.captureRows = await page.locator('[data-test="capture-rows"] tr').count()
  captureEvidence.phoneDock = phoneDock
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.waitForTimeout(150)

  const downloadReady = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Export pcapng' }).click()
  const download = await downloadReady
  const downloadPath = await download.path()
  const filename = download.suggestedFilename()
  captureEvidence.exportFilenameValid = /^.+-.+-.+-.+\.pcapng$/.test(filename) && !/[\\/:*?"<>|]/.test(filename)
  captureEvidence.exportMagic = readFileSync(downloadPath).subarray(0, 4).toString('hex')

  // Regression guard for the live Apache harness: Stop lab, Stop node and
  // Stop capture coexist here, so the capture stop must be an exact scoped
  // target rather than a broad /^Stop/i role query.
  const stopCaptureTarget = page.locator('.console-pane[data-capture="active"]')
    .getByRole('button', { name: 'Stop capture', exact: true })
  const stopRoleTargets = {
    broadStop: await page.getByRole('button', { name: /^Stop/i }).count(),
    stopLab: await page.getByRole('button', { name: 'Stop lab', exact: true }).count(),
    stopNode: await page.getByRole('button', { name: 'Stop node', exact: true }).count(),
    stopCaptureScoped: await stopCaptureTarget.count(),
    stopCaptureVisible: await stopCaptureTarget.isVisible()
  }
  captureEvidence.stopRoleTargets = stopRoleTargets
  if (stopRoleTargets.broadStop < 3 || stopRoleTargets.stopLab !== 1
    || stopRoleTargets.stopNode !== 1 || stopRoleTargets.stopCaptureScoped !== 1
    || !stopRoleTargets.stopCaptureVisible) {
    throw new Error(`Stop role target evidence is wrong: ${JSON.stringify(stopRoleTargets)}`)
  }
  await stopCaptureTarget.click()
  captureEvidence.stoppedStatus = await page.getByTestId('capture-status').innerText()
  captureEvidence.sessionRetained = await page.locator('.capture-view').count()
  const normalCaptureState = await readCaptureState()
  captureEvidence.requests = normalCaptureState.requests
  captureEvidence.connections = normalCaptureState.connections
  captureEvidence.binaryFrames = normalCaptureState.binaryFrames
  captureEvidence.eventFrames = normalCaptureState.eventFrames
  captureEvidence.urlsHaveToken = normalCaptureState.urlsHaveToken
  captureEvidence.protocolsValid = normalCaptureState.protocolsValid

  // A clean automatic limit ends with a complete session, not a partial one.
  await closeCaptureTabs()
  await setCaptureMode('limit')
  await openCaptureDialog()
  await page.getByTestId('capture-view-browser').click()
  await page.waitForFunction(() => /ended: packet_limit/.test(document.querySelector('[data-test="capture-end"]')?.textContent || ''), null, { timeout: 12000 })
  captureEvidence.limitEnd = await page.getByTestId('capture-end').innerText()
  captureEvidence.limitStatus = await page.getByTestId('capture-status').innerText()

  // A dissector/capture error must be labelled partial with a fresh-capture hint.
  await closeCaptureTabs()
  await setCaptureMode('error')
  await openCaptureDialog()
  await page.getByTestId('capture-view-browser').click()
  await page.waitForSelector('[data-test="capture-error"]', { timeout: 12000 })
  captureEvidence.errorText = /capture_error/i.test(await page.getByTestId('capture-error').innerText())
  captureEvidence.errorStatus = await page.getByTestId('capture-status').innerText()

  // Desktop success: intercept only the fixed loopback helper origin.
  await closeCaptureTabs()
  await setCaptureMode('normal')
  const helperLaunchBodies = []
  let helperHandshakeStatuses = 0
  const helperRoute = async (route) => {
    const target = route.request().url()
    const reply = (payload, status = 200) => route.fulfill({
      status, contentType: 'application/json', body: JSON.stringify(payload)
    })
    if (target.endsWith('/v1/handshake')) {
      helperHandshakeStatuses += 1
      return reply({
        v: 1, launch_id: 'e2e-launch',
        code_challenge: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ',
        code_challenge_method: 'S256', wireshark_installed: true
      })
    }
    if (target.endsWith('/v1/launch')) {
      helperLaunchBodies.push(route.request().postDataJSON())
      return reply({ v: 1, status: 'launched' })
    }
    return route.abort()
  }
  await page.route('http://127.0.0.1:17654/**', helperRoute)
  await openCaptureDialog()
  // Helper present: wait for the resolved enabled state before sampling and
  // clicking (this keeps the earlier race fix at the same 12s bound).
  await waitForDesktopState({ enabled: true })
  captureEvidence.desktopEnabledWithHelper = await page.getByTestId('capture-open-desktop').isEnabled()
  await page.getByTestId('capture-open-desktop').click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /Wireshark launched/i.test(toast.textContent || '')), null, { timeout: 12000 })
  captureEvidence.desktopTabCount = await page.locator('.console-dock button.capture').count()
  captureEvidence.helperHandshakes = helperHandshakeStatuses
  const helperBody = helperLaunchBodies[0] || {}
  captureEvidence.helperLaunchKeys = Object.keys(helperBody).sort()
  captureEvidence.helperLaunchHandoff = helperBody.launch_code !== undefined
    && helperBody.launch_id === 'e2e-launch'
    && helperBody.code_challenge === 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ'
    && helperBody.code_challenge_method === undefined
    && helperBody.token === undefined
    && helperBody.code_verifier === undefined
    && helperBody.cookie === undefined
    && !JSON.stringify(helperBody).includes('csrf')
    && !JSON.stringify(helperBody).includes('Bearer')
  captureEvidence.desktopCreates = (await readCaptureState()).desktopCreates
  await page.unroute('http://127.0.0.1:17654/**', helperRoute)

  // Wireshark-missing and absent-helper fallbacks keep the browser action.
  await page.route('http://127.0.0.1:17654/**', (route) => route.fulfill({
    status: 200, contentType: 'application/json',
    body: JSON.stringify({
      v: 1, launch_id: 'e2e-launch',
      code_challenge: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ',
      code_challenge_method: 'S256', wireshark_installed: false
    })
  }))
  await openCaptureDialog()
  await waitForDesktopState({ enabled: false, guidance: 'Wireshark|wireshark\\.org' })
  captureEvidence.wiresharkMissingDisabled = await page.getByTestId('capture-open-desktop').isDisabled()
  captureEvidence.wiresharkGuidance = /Wireshark|wireshark\.org/i.test(await page.getByTestId('desktop-guidance').innerText())
  await page.getByRole('button', { name: 'Cancel' }).click()
  await page.unroute('http://127.0.0.1:17654/**')

  // A running node with a disconnected interface cannot start a capture.
  await fetch(`http://127.0.0.1:${mockPort}/__capture-disconnected`, { method: 'POST' })
  // The shared leaveEditor dialog handler accepts the dirty-draft warning.
  await page.reload()
  await page.waitForSelector('.lab-node')
  await waitForEditorIdle(page)
  await page.locator('.lab-node').first().click({ button: 'right' })
  await page.waitForSelector('.context-menu')
  await page.locator('.context-item.has-children', { hasText: 'Capture' }).hover()
  captureEvidence.disconnectedDisabled = await page.locator('.context-submenu .context-item[aria-disabled="true"]').count()
  await page.keyboard.press('Escape')

  // Logout closes every browser capture and leaves no capability in the DOM.
  await openCaptureDialog()
  await page.getByTestId('capture-view-browser').click()
  await page.waitForSelector('.capture-view')
  await leaveEditor()
  await page.waitForURL('**/ui/labs')
  const captureDockBeforeLogout = await page.locator('.console-dock button.capture').count()
  await page.getByRole('button', { name: 'Log out' }).click()
  await page.waitForURL('**/ui/login')
  captureEvidence.dockBeforeLogout = captureDockBeforeLogout
  captureEvidence.dockAfterLogout = await page.locator('.console-dock button.capture').count()
  captureEvidence.noCapabilityInDom = await page.evaluate(() => !document.body.innerHTML.includes('mockcap'))
  captureEvidence.noStoredCapture = await page.evaluate(() => Object.keys(localStorage).every((key) => !/capture/i.test(key)))
  await page.getByLabel('Username').fill('admin')
  await page.getByLabel('Password').fill('Teralab-Admin-2026!')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await page.waitForURL('**/ui/labs')
  await page.getByRole('link', { name: 'Editor Lab' }).click()
  await page.waitForURL('**/ui/labs/lab1')
  await page.waitForSelector('.lab-node')
  // The disconnected-interface check reloads the page, which clears the
  // module-level console dock. Restore it so the later console assertions use
  // the same shared dock as before.
  await page.locator('.lab-node').first().click()
  await page.getByRole('button', { name: 'Console' }).click()
  await page.waitForSelector('.xterm')

  await page.waitForTimeout(1000)
  // The conflict was cancelled above, so the draft stays dirty. Intentional
  // navigation now goes through the same discard warning as session expiry.
  await leaveEditor()
  const dockPersists = await page.locator('.console-dock').count()
  await page.getByRole('link', { name: 'Editor Lab' }).click()
  await page.waitForURL('**/ui/labs/lab1')
  await page.waitForSelector('.lab-node')

  // Text and picture objects plus the accessible table view.
  await page.locator('.add-node').click()
  await page.waitForSelector('.template-picker')
  await page.locator('.picker-special button', { hasText: 'Add text' }).click()
  await page.waitForSelector('.text-node')
  await page.locator('.add-node').click()
  await page.waitForSelector('.template-picker')
  await page.locator('.picker-special button', { hasText: 'Add picture' }).click()
  await page.waitForSelector('.picture-node')

  // Selecting actual text/picture annotations shows only annotation fields
  // and actions; no device, console, runtime, capture or link controls leak.
  const readAnnotationInspector = async (badge) => {
    await page.waitForFunction((kind) => (
      document.querySelector('.floating-inspector:not(.network-inspector) .inspector-heading .badge')?.textContent.trim() === kind
    ), badge, { timeout: 10000 })
    return page.locator('.floating-inspector:not(.network-inspector)').evaluate((pane) => ({
      labels: [...pane.querySelectorAll('label')].map((label) => label.firstChild?.textContent?.trim() || ''),
      buttons: [...pane.querySelectorAll('button')].map((button) => button.textContent.trim()).filter(Boolean),
      sections: [...pane.querySelectorAll('details[data-section]')].map((section) => section.dataset.section),
      inputs: [...pane.querySelectorAll('input')].map((input) => input.value)
    }))
  }
  await page.locator('.text-node').evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
  const textAnnotationInspector = await readAnnotationInspector('text')
  if (JSON.stringify(textAnnotationInspector.labels) !== JSON.stringify(['Name'])
    || JSON.stringify(textAnnotationInspector.buttons) !== JSON.stringify(['Delete'])
    || JSON.stringify(textAnnotationInspector.sections) !== JSON.stringify(['annotation'])
    || !/^Text/.test(textAnnotationInspector.inputs[0] || '')) {
    throw new Error(`text annotation inspector leaked device fields/actions: ${JSON.stringify(textAnnotationInspector)}`)
  }
  await page.locator('.picture-node').evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
  const pictureAnnotationInspector = await readAnnotationInspector('picture')
  if (JSON.stringify(pictureAnnotationInspector.labels) !== JSON.stringify(['Name', 'Image'])
    || JSON.stringify(pictureAnnotationInspector.buttons) !== JSON.stringify(['Delete'])
    || JSON.stringify(pictureAnnotationInspector.sections) !== JSON.stringify(['annotation'])
    || !/^Picture/.test(pictureAnnotationInspector.inputs[0] || '')) {
    throw new Error(`picture annotation inspector leaked device fields/actions: ${JSON.stringify(pictureAnnotationInspector)}`)
  }
  await page.getByRole('button', { name: 'Table' }).click()
  await page.waitForSelector('.node-table')
  const tableRows = await page.locator('.node-table tbody tr').count()
  const xtermCount = await page.locator('.xterm').count()

  await page.getByRole('button', { name: 'Start lab' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /start/i.test(toast.textContent || '')), null, { timeout: 12000 })
  const startToast = await page.locator('.toasts').innerText()
  await page.waitForFunction(() => document.querySelector('.device-table [data-node-state]')?.textContent.includes('running'), null, { timeout: 12000 })
  const tableStateCells = (await page.locator('.device-table [data-node-state]').allTextContents()).map((text) => text.trim())
  const tableHeaders = (await page.locator('.device-table thead th').allTextContents()).map((text) => text.trim())
  const tableCellCounts = await page.locator('.device-table tbody tr').evaluateAll((rows) => rows.map((row) => row.querySelectorAll('td').length))

  await page.getByRole('button', { name: 'Canvas', exact: true }).click()
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length > 0, null, { timeout: 10000 })
  await page.screenshot({ path: `${outDir}/editor.png`, fullPage: true })

  // Labs menu: running status and stop control.
  await leaveEditor()
  await page.waitForFunction(() => document.querySelector('[data-lab-status="lab1"]')?.textContent.includes('Running'), null, { timeout: 10000 })
  const labsStatusRunning = await page.locator('[data-lab-status="lab1"]').innerText()
  const stopButtonsRunning = await page.getByRole('button', { name: '■ Stop' }).count()
  await page.screenshot({ path: `${outDir}/labs-running.png` })
  await page.getByRole('button', { name: '■ Stop' }).click()
  await page.waitForFunction(() => document.querySelector('[data-lab-status="lab1"]')?.textContent.includes('Stopped'), null, { timeout: 15000 })
  const labsStatusAfterStop = await page.locator('[data-lab-status="lab1"]').innerText()
  const stopButtonsAfter = await page.getByRole('button', { name: '■ Stop' }).count()

  // Large-lab open budgets (50 and 100 nodes).
  await fetch(`http://127.0.0.1:${mockPort}/__fifty`, { method: 'POST' })
  const fiftyStart = Date.now()
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 50, null, { timeout: 15000 })
  const fiftyMs = Date.now() - fiftyStart

  await fetch(`http://127.0.0.1:${mockPort}/__large`, { method: 'POST' })
  const largeStart = Date.now()
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 100, null, { timeout: 15000 })
  const largeMs = Date.now() - largeStart
  await page.screenshot({ path: `${outDir}/editor-100.png`, fullPage: true })

  // Deleting a device detaches only the interfaces that belonged to it: the
  // peer stays attached and the standalone network object remains.
  await fetch(`http://127.0.0.1:${mockPort}/__linked`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  // Two endpoints on two devices collapse to one direct edge; the network node
  // is hidden but the network object stays in the lab.
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 0, null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 1, null, { timeout: 10000 })
  const linkedNetworkNodesBefore = await page.locator('.network-node').count()
  const linkedDirectTags = await page.locator('.link-port-tag').allTextContents()
  const linkedBefore = await page.locator('.ed-status span strong').allTextContents()
  await page.locator('.lab-node').nth(1).click({ button: 'right' })
  await page.waitForSelector('.context-menu')
  await withDialog('accept', () => page.locator('.context-menu').getByText('Delete', { exact: true }).click())
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 1, null, { timeout: 10000 })
  // The peer stays attached, so the network is now visible with one spoke.
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 1, null, { timeout: 10000 })
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 1, null, { timeout: 10000 })
  const linkedNetworkBadgeAfter = await page.locator('.network-node .network-badge').innerText()
  const linkedAfter = await page.locator('.ed-status span strong').allTextContents()
  const pruneDeadline = Date.now() + 10000
  let prunedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  while (prunedState.node_list.length !== 1 && Date.now() < pruneDeadline) {
    await sleep(200)
    prunedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  }
  const linkedRemaining = prunedState.node_list.map((node) => ({ id: node.id, network_id: node.interfaces[0]?.network_id ?? null }))
  const linkedNetworksAfterSave = prunedState.network_list.length

  // Network objects: an existing lab renders its network node; adding a bridge
  // network persists id/name/type/position/icon; attaching an interface adds a
  // spoke; deleting a link, device or network keeps the object until it is
  // explicitly deleted.
  await fetch(`http://127.0.0.1:${mockPort}/__network-lab`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 1, null, { timeout: 15000 })
  const networkNodesBefore = await page.locator('.network-node').count()
  const networkLabelBefore = await page.locator('.network-node .node-label').first().innerText()
  const networkEdgesBefore = await page.locator('.vue-flow__edge').count()

  // A VPCS node receives only its supported engine fields: no store image,
  // ISO, NIC driver, Serial ports or NVRAM, and only the telnet console.
  await page.locator('.lab-node').first().evaluate((element) => element.dispatchEvent(new MouseEvent('click', { bubbles: true })))
  await page.waitForFunction(() => (
    document.querySelector('.floating-inspector:not(.network-inspector) .inspector-heading .badge')?.textContent.trim() === 'vpcs'
  ), null, { timeout: 10000 })
  const vpcsInspector = await page.locator('.floating-inspector:not(.network-inspector)').evaluate((pane) => ({
    labels: [...pane.querySelectorAll('label')].map((label) => label.firstChild?.textContent?.trim() || ''),
    sections: [...pane.querySelectorAll('details[data-section]')].map((section) => section.dataset.section),
    fields: [...pane.querySelectorAll('label')].map((label) => ({
      label: label.firstChild?.textContent?.trim() || '',
      options: [...label.querySelectorAll('select option')].map((option) => option.value)
    }))
  }))
  const vpcsConsole = vpcsInspector.fields.find((field) => field.label === 'Console')
  if (vpcsInspector.labels.some((label) => ['Image', 'ISO', 'NIC driver', 'Serial ports', 'NVRAM (KiB)'].includes(label))
    || vpcsInspector.sections.includes('advanced')
    || JSON.stringify(vpcsConsole?.options) !== JSON.stringify(['telnet'])) {
    throw new Error(`VPCS inspector leaked unsupported engine fields: ${JSON.stringify(vpcsInspector)}`)
  }

  await page.locator('.add-network').click()
  await page.waitForSelector('.network-picker')
  await page.locator('.network-picker input[aria-label="Network name"]').fill('lan-b')
  await page.locator('.network-picker select[aria-label="Network type"]').selectOption('bridge')
  await page.locator('.network-picker .add-network-confirm').click()
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 2, null, { timeout: 10000 })
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(500)
  let networkState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const addedNetwork = networkState.network_list.find((network) => network.name === 'lan-b')
  const addedNetworkFields = addedNetwork
    ? {
        id: addedNetwork.id,
        name: addedNetwork.name,
        type: addedNetwork.type,
        left: addedNetwork.left,
        top: addedNetwork.top,
        icon: addedNetwork.attributes?.icon
      }
    : null

  // Attach PC2 eth0 to lan-b: the spoke appears and the saved interface
  // references the new network.
  await page.locator('.lab-node').nth(1).click({ button: 'right' })
  await page.waitForSelector('.context-menu')
  await page.locator('.context-menu').getByText('Attach to network…', { exact: true }).click()
  await page.waitForSelector('.attach-network-dialog')
  await page.locator('.attach-network-dialog select[aria-label="Network"]').selectOption(addedNetwork.id)
  await page.locator('.attach-network-dialog select[aria-label="Node"]').selectOption('2')
  await page.locator('.attach-network-dialog select[aria-label="Interface"]').selectOption('0')
  const attachSummary = (await page.locator('.attach-network-dialog .link-summary').innerText()).replace(/\s+/g, ' ').trim()
  await page.getByRole('button', { name: 'Attach interface' }).click()
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 2, null, { timeout: 10000 })
  const spokeEdgesAfterAttach = await page.locator('.vue-flow__edge').count()
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(500)
  networkState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const attachedInterfaceNetwork = networkState.node_list.find((node) => node.id === '2')?.interfaces?.[0]?.network_id

  // Delete one link: only that interface detaches; both networks remain.
  await page.locator('.vue-flow__edge-path').first().click({ button: 'right', force: true })
  await page.waitForSelector('.context-menu')
  await page.locator('.context-menu').getByText('Delete link', { exact: true }).click()
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 1, null, { timeout: 10000 })
  const networksAfterLinkDelete = await page.locator('.network-node').count()
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(500)
  networkState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const savedNetworksAfterLinkDelete = networkState.network_list.length

  // Delete a device: its interfaces go, the network object stays.
  await fetch(`http://127.0.0.1:${mockPort}/__network-lab`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await page.locator('.lab-node').first().click({ button: 'right' })
  await page.waitForSelector('.context-menu')
  await withDialog('accept', () => page.locator('.context-menu').getByText('Delete', { exact: true }).click())
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 1, null, { timeout: 10000 })
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 1, null, { timeout: 10000 })
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(500)
  const deviceDeletedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const savedNetworkListAfterDeviceDelete = deviceDeletedState.network_list.length

  // Delete a network: every interface that used it detaches and its spokes go.
  await fetch(`http://127.0.0.1:${mockPort}/__network-lab`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 1, null, { timeout: 15000 })
  await page.locator('.network-node').first().click({ button: 'right' })
  await page.waitForSelector('.context-menu')
  await page.locator('.context-menu').getByText('Delete network', { exact: true }).click()
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 0, null, { timeout: 10000 })
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 0, null, { timeout: 10000 })
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(500)
  const networkDeletedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const savedNetworkListAfterNetworkDelete = networkDeletedState.network_list.length
  const detachedAfterNetworkDelete = networkDeletedState.node_list.find((node) => node.id === '1')?.interfaces?.[0]?.network_id

  // Three separate top-bar adds must not reuse an occupied slot.
  await fetch(`http://127.0.0.1:${mockPort}/__network-lab`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await waitForEditorIdle(page)
  const initialFlowCount = await page.locator('.vue-flow__node').count()
  for (let index = 0; index < 3; index += 1) {
    await page.locator('.ed-palette .add-node').click()
    await page.waitForSelector('.template-picker')
    await page.locator('.template-picker [data-group="ready"] li')
      .filter({ hasText: 'Linux' }).getByRole('button', { name: 'Add', exact: true }).click()
    await page.waitForFunction((count) => document.querySelectorAll('.lab-node').length === count, 3 + index)
  }
  // Read the rendered flow positions directly: an incidental autosave must
  // not decide whether the placement evidence exists.
  const flowPositions = await page.locator('.vue-flow__node').evaluateAll((elements) => elements.map((element) => {
    const match = /translate\(\s*([-\d.]+)px,\s*([-\d.]+)px\)/.exec(element.style.transform || '')
    return { x: Number(match?.[1] ?? 0), y: Number(match?.[2] ?? 0) }
  }))
  const placementPositions = flowPositions.slice(initialFlowCount)
  const occupiedPositions = flowPositions.slice(0, initialFlowCount)
  const footprintsOverlap = (a, b) => a.x < b.x + 96 + 16 && a.x + 96 + 16 > b.x
    && a.y < b.y + 86 + 16 && a.y + 86 + 16 > b.y

  // Inspector deletion: Cancel leaves the graph and its attachment untouched;
  // Accept removes the node once, detaches its interface and keeps the network.
  await fetch(`http://127.0.0.1:${mockPort}/__network-lab`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await page.locator('.lab-node').first().click()
  let deleteConfirmMessage = ''
  const captureDeleteDialog = (dialog) => { deleteConfirmMessage = dialog.message(); dialog.dismiss() }
  page.on('dialog', captureDeleteDialog)
  try {
    await page.locator('.inspector .row button.danger').click()
    await page.waitForTimeout(300)
  } finally {
    page.off('dialog', captureDeleteDialog)
  }
  const cancelledDeleteCount = await page.locator('.lab-node').count()
  const cancelledDeleteState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const cancelledAttachment = cancelledDeleteState.node_list.find((node) => node.id === '1')?.interfaces?.[0]?.network_id
  await withDialog('accept', () => page.locator('.inspector .row button.danger').click())
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 1, null, { timeout: 10000 })
  await page.keyboard.press('Control+s')
  await waitForEditorIdle(page)
  const acceptedDeleteState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const acceptedNodeCount = acceptedDeleteState.node_list.length
  const acceptedNetworkCount = acceptedDeleteState.network_list.length
  const acceptedAttachments = acceptedDeleteState.node_list.flatMap((node) => node.interfaces.map((iface) => iface.network_id))

  // RAM: zero and 1 TiB are rejected visibly and never reach the server;
  // boundary values save.
  await page.locator('.lab-node').first().click()
  const ramField = page.locator('.inspector label').filter({ hasText: 'RAM (MiB)' }).locator('input')
  await ramField.fill('0')
  await ramField.press('Tab')
  const ramZeroError = await page.locator('.inspector .field-error').innerText()
  const ramZeroDirty = await page.locator('.save-state').innerText()
  await ramField.fill('1048576')
  await ramField.press('Tab')
  const ramTeraError = await page.locator('.inspector .field-error').innerText()
  const ramStateBeforeBoundaries = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  await ramField.fill('64')
  await ramField.press('Tab')
  await waitForEditorIdle(page)
  const ram64State = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  await ramField.fill('131072')
  await ramField.press('Tab')
  await waitForEditorIdle(page)
  const ramMaxState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const ramBeforeBoundaries = ramStateBeforeBoundaries.node_list[0]?.ram
  const ramAt64 = ram64State.node_list[0]?.ram
  const ramAtMax = ramMaxState.node_list[0]?.ram

  // A failed status request leaves every Table state as unknown.
  await fetch(`http://127.0.0.1:${mockPort}/__status-unavailable`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForSelector('.lab-node')
  await page.getByRole('button', { name: 'Table' }).click()
  await page.waitForSelector('.device-table [data-node-state]')
  const unknownStateCells = (await page.locator('.device-table [data-node-state]').allTextContents()).map((text) => text.trim())
  await fetch(`http://127.0.0.1:${mockPort}/__status-ok`, { method: 'POST' })

  // Collapse and expand: one attachment shows the network node; a second
  // endpoint makes it a direct link; a third brings the node and three spokes
  // back. The saved network object survives every step.
  await fetch(`http://127.0.0.1:${mockPort}/__network-lab`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 1, null, { timeout: 15000 })
  const collapseStartBadge = await page.locator('.network-node .network-badge').innerText()
  const collapseStartEdges = await page.locator('.vue-flow__edge').count()

  const attach = async (nodeIndex, nodeId, portIndex) => {
    await page.locator('.lab-node').nth(nodeIndex).click({ button: 'right' })
    await page.waitForSelector('.context-menu')
    await page.locator('.context-menu').getByText('Attach to network…', { exact: true }).click()
    await page.waitForSelector('.attach-network-dialog')
    await page.locator('.attach-network-dialog select[aria-label="Network"]').selectOption('1')
    await page.locator('.attach-network-dialog select[aria-label="Node"]').selectOption(nodeId)
    await page.locator('.attach-network-dialog select[aria-label="Interface"]').selectOption(String(portIndex))
    await page.getByRole('button', { name: 'Attach interface' }).click()
  }

  await attach(1, '2', 0)
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 0, null, { timeout: 10000 })
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 1, null, { timeout: 10000 })
  const collapsedNetworkNodes = await page.locator('.network-node').count()
  const collapsedEdges = await page.locator('.vue-flow__edge').count()

  // A second attachment makes the network a direct link; a third brings the
  // network node and its three spokes back.
  await attach(0, '1', 1)
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 1, null, { timeout: 10000 })
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 3, null, { timeout: 10000 })
  const expandedNetworkNodes = await page.locator('.network-node').count()
  const expandedBadge = await page.locator('.network-node .network-badge').innerText()
  const expandedEdges = await page.locator('.vue-flow__edge').count()

  // The third attachment schedules the editor's debounced autosave, and the
  // editor coalesces saves: a Ctrl+S pressed while an earlier save is in flight
  // is intentionally dropped. Wait for the editor's save state to settle and
  // explicitly save from an idle state, then wait for the mock to persist all
  // three references instead of reading after a fixed delay.
  const expandedDeadline = Date.now() + 15000
  let expandedState = null
  let expandedRefs = []
  while (Date.now() < expandedDeadline) {
    expandedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
    expandedRefs = expandedState.node_list
      .flatMap((node) => node.interfaces.map((iface) => iface.network_id))
      .filter((networkId) => String(networkId) === '1')
    if (expandedRefs.length === 3) break
    const saveLabel = (await page.locator('.save-state').innerText().catch(() => '')).trim()
    // "Saving…" means a save is in flight and Ctrl+S would be dropped;
    // "Unsaved changes" means the debounced autosave is still pending.
    if (saveLabel && !/Saving|Unsaved/i.test(saveLabel)) {
      await page.keyboard.press('Control+s')
    }
    await sleep(150)
  }
  const expandedNetwork = expandedState?.network_list.find((network) => network.name === 'lan-a')

  // YAML source panel: hidden without a marker, Apply greyed while a node runs
  // or the text is unchanged, then apply and staleness after a canvas edit.
  // A late conflict/snapshot modal can still be fading out when this block
  // starts; wait for actionability instead of clicking through its backdrop.
  const waitForNoModalBackdrop = async () => {
    const backdrop = page.locator('.modal-backdrop')
    if (await backdrop.count()) {
      // A stale overlay is a test artefact (late conflict/YAML/capture dialog),
      // not part of the YAML assertions. Dismiss it through its own control so
      // the following click can never land on the backdrop instead of the
      // toolbar button.
      const dismiss = backdrop.getByRole('button', { name: /^(Close|Cancel)$/ }).first()
      if (await dismiss.count()) await dismiss.click({ timeout: 5000 })
      else await backdrop.click({ force: true, position: { x: 1, y: 1 }, timeout: 5000 })
    }
    await page.waitForFunction(() => !document.querySelector('.modal-backdrop'), null, { timeout: 10000 })
  }
  await fetch(`http://127.0.0.1:${mockPort}/__yaml`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await openLabMenu()
  const yamlButtonWithMarker = await page.locator('.editor-menu-panel .yaml-source-button').count()
  await page.keyboard.press('Escape')
  await page.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 })
  const readYamlPanelLayout = () => page.evaluate(() => {
    const rect = (element) => {
      if (!element) return null
      const box = element.getBoundingClientRect()
      return { width: box.width, height: box.height, left: box.left, right: box.right, top: box.top, bottom: box.bottom }
    }
    const backdrop = document.querySelector('.modal-backdrop')
    const dialog = document.querySelector('[data-test="yaml-panel"]')
    const textarea = document.querySelector('.yaml-panel textarea[aria-label="Lab YAML source"]')
    const closeButton = document.querySelector('.yaml-panel .yaml-panel-close')
    return {
      viewport: { width: window.innerWidth, height: window.innerHeight },
      backdrop: rect(backdrop),
      dialog: rect(dialog),
      grid: rect(document.querySelector('[data-test="yaml-panel-grid"]')),
      sidebar: rect(document.querySelector('[data-test="yaml-panel-sidebar"]')),
      editorColumn: rect(document.querySelector('[data-test="yaml-panel-editor-column"]')),
      editorPane: rect(document.querySelector('[data-test="yaml-editor-pane"]')),
      textarea: rect(textarea),
      heading: dialog?.querySelector('h2')?.textContent?.trim() || '',
      buttonFont: closeButton ? Number.parseFloat(getComputedStyle(closeButton).fontSize) : null,
      editorFont: textarea ? Number.parseFloat(getComputedStyle(textarea).fontSize) : null
    }
  })
  await waitForNoModalBackdrop()
  await labMenuAction('YAML source')
  await page.waitForSelector('.yaml-panel')
  const yamlPanelLayout = await readYamlPanelLayout()
  await page.setViewportSize({ width: 700, height: 900 })
  await page.waitForFunction(() => window.innerWidth === 700)
  const yamlPanelSmallLayout = await readYamlPanelLayout()
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.waitForFunction(() => window.innerWidth === 1440 && document.querySelector('[data-test="yaml-panel"]'))
  const yamlPanelMarker = (await page.locator('.yaml-panel .yaml-marker').innerText()).replace(/\s+/g, ' ').trim()
  const yamlRunningHint = (await page.locator('.yaml-panel .yaml-running').innerText()).trim()
  const yamlApplyDisabledRunning = await page.locator('.yaml-panel .yaml-apply').isDisabled()
  await page.locator('.yaml-panel').getByRole('button', { name: 'Close' }).click()
  await page.waitForFunction(() => !document.querySelector('.yaml-panel'))

  await fetch(`http://127.0.0.1:${mockPort}/__yaml-stopped`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await waitForNoModalBackdrop()
  await labMenuAction('YAML source')
  await page.waitForSelector('.yaml-panel')
  const yamlApplyDisabledUnchanged = await page.locator('.yaml-panel .yaml-apply').isDisabled()
  await page.locator('.yaml-panel textarea[aria-label="Lab YAML source"]').fill(YAML_APPLIED_DOCUMENT)
  await page.locator('.yaml-panel').getByRole('button', { name: 'Validate' }).click()
  await page.waitForFunction(() => document.querySelector('.yaml-panel .yaml-counts')?.textContent.includes('3 nodes'), null, { timeout: 10000 })
  const yamlValidateText = (await page.locator('.yaml-panel .yaml-validation').innerText()).replace(/\s+/g, ' ').trim()
  const yamlApplyEnabled = await page.locator('.yaml-panel .yaml-apply').isEnabled()
  await page.locator('.yaml-panel .yaml-apply').click()
  await page.waitForFunction(() => !document.querySelector('.yaml-panel'), null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 3, null, { timeout: 15000 })
  const appliedState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const appliedLabName = appliedState.lab.name
  const appliedRevision = appliedState.lab.revision
  const appliedSourceName = appliedState.lab.extensions?.source?.name
  const appliedNodeCount = appliedState.lab.node_list.length

  // A canvas edit bumps the lab revision; the marker stays behind, so the panel
  // warns and a later Apply replaces the canvas state. The editor's `loading`
  // state is internal and exposes no DOM/event readiness signal; the
  // apply-driven load resolves ancillary template/image/node requests after the
  // nodes render and clears `dirty` last. This short settle keeps that late
  // resolution from discarding the edit we are about to type.
  await page.waitForTimeout(500)
  await page.locator('.ed-topbar input.lab-name').fill('Canvas Edited')
  const staleDeadline = Date.now() + 12000
  let staleState = appliedState
  while (staleState.lab.revision <= appliedRevision && Date.now() < staleDeadline) {
    await sleep(250)
    staleState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  }
  await waitForNoModalBackdrop()
  await labMenuAction('YAML source')
  await page.waitForSelector('.yaml-panel .yaml-stale', { timeout: 10000 })
  const yamlStaleText = (await page.locator('.yaml-panel .yaml-stale').innerText()).trim()
  const yamlReapplyText = (await page.locator('.yaml-panel .yaml-reapply').innerText()).trim()
  const yamlStaleApplyEnabled = await page.locator('.yaml-panel .yaml-apply').isEnabled()
  const staleSource = await page.locator('.yaml-panel textarea[aria-label="Lab YAML source"]').inputValue()
  await page.locator('.yaml-panel .yaml-apply').click()
  await page.waitForFunction(() => !document.querySelector('.yaml-panel'), null, { timeout: 15000 })
  const resolvedDeadline = Date.now() + 12000
  let resolvedState = staleState
  while (resolvedState.lab.revision <= staleState.lab.revision && Date.now() < resolvedDeadline) {
    await sleep(250)
    resolvedState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  }
  const canvasEditOverwritten = resolvedState.lab.name === 'YAML Applied Lab'
  const resolvedRevision = resolvedState.lab.revision
  const reappliedUnchanged = resolvedState.lastYamlApply?.yaml === staleSource
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 3, null, { timeout: 15000 })
  await waitForNoModalBackdrop()
  await labMenuAction('YAML source')
  await page.waitForSelector('.yaml-panel')
  const yamlStaleAfterReapply = await page.locator('.yaml-panel .yaml-stale').count()
  const yamlReapplyAfterReapply = await page.locator('.yaml-panel .yaml-reapply').count()
  await page.locator('.yaml-panel').getByRole('button', { name: 'Close' }).click()
  await page.waitForFunction(() => !document.querySelector('.yaml-panel'))

  // A YAML lab declares lan-a: the two-endpoint bridge now renders as one
  // direct edge, the network stays in the Table, and a save keeps both
  // interface references.
  await fetch(`http://127.0.0.1:${mockPort}/__yaml`, { method: 'POST' })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 2, null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.network-node').length === 0, null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length === 1, null, { timeout: 15000 })
  const yamlNetworkCount = await page.locator('.network-node').count()
  const yamlDirectEdgeCount = await page.locator('.vue-flow__edge').count()
  const yamlDirectTags = await page.locator('.link-port-tag').allTextContents()
  await page.locator('button.mode-table').click()
  await page.waitForSelector('.network-table')
  const yamlTableNetworks = (await page.locator('.network-table').innerText()).replace(/\s+/g, ' ').trim()
  await page.keyboard.press('Control+s')
  await page.waitForTimeout(500)
  const yamlSavedState = (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const yamlSavedNetworkName = yamlSavedState.network_list.find((network) => network.name === 'lan-a')?.name ?? null
  const yamlSavedNetworkInterface = yamlSavedState.node_list[0]?.interfaces?.[0]?.network_id
  const yamlSavedPeerInterface = yamlSavedState.node_list[1]?.interfaces?.[0]?.network_id

  // Composed project workspace: stored source editing, conflicts, validation
  // with diagnostics/resolved preview, apply guards, staleness and replace.
  await fetch(`http://127.0.0.1:${mockPort}/__composed`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ running: true })
  })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 1, null, { timeout: 15000 })
  await openLabMenu()
  const composedYamlButton = await page.locator('.editor-menu-panel .yaml-source-button').count()
  const composedWorkspaceButton = await page.locator('[data-test="open-project-workspace"]').count()
  const composedLabInfo = (await page.locator('[data-test="lab-info"]').innerText()).replace(/\s+/g, ' ').trim()
  await page.keyboard.press('Escape')
  await page.waitForFunction(() => !document.querySelector('.editor-menu-panel'), null, { timeout: 5000 })
  await waitForNoModalBackdrop()
  await labMenuTestIdAction('open-project-workspace')
  await page.waitForSelector('[data-test="project-workspace"]')
  await page.waitForFunction(() => document.querySelector('[data-test="project-file-lab.yaml"]') && document.querySelector('[data-test="project-file-devices/r1.yaml"]'))
  const readWorkspaceLayout = () => page.evaluate(() => {
    const rect = (element) => {
      if (!element) return null
      const box = element.getBoundingClientRect()
      return { width: box.width, height: box.height, left: box.left, right: box.right, top: box.top, bottom: box.bottom }
    }
    const backdrop = document.querySelector('.modal-backdrop')
    const dialog = document.querySelector('[data-test="project-workspace"]')
    const treeFile = document.querySelector('.project-tree-file')
    const closeButton = document.querySelector('[data-test="project-workspace-close"]')
    const textarea = document.querySelector('[data-test="project-file-content"]')
    const meta = document.querySelector('.project-workspace-meta')
    return {
      viewport: { width: window.innerWidth, height: window.innerHeight },
      backdrop: rect(backdrop),
      dialog: rect(dialog),
      grid: rect(document.querySelector('[data-test="project-workspace-grid"]')),
      sidebar: rect(document.querySelector('[data-test="project-workspace-sidebar"]')),
      editorColumn: rect(document.querySelector('[data-test="project-workspace-editor-column"]')),
      editorPane: rect(document.querySelector('.project-editor-pane')),
      textarea: rect(textarea),
      treeFont: treeFile ? Number.parseFloat(getComputedStyle(treeFile).fontSize) : null,
      treeTransform: treeFile ? getComputedStyle(treeFile).textTransform : null,
      buttonFont: closeButton ? Number.parseFloat(getComputedStyle(closeButton).fontSize) : null,
      metaFont: meta ? Number.parseFloat(getComputedStyle(meta).fontSize) : null,
      editorFont: textarea ? Number.parseFloat(getComputedStyle(textarea).fontSize) : null
    }
  })
  const composedWorkspaceLayout = await readWorkspaceLayout()
  await page.setViewportSize({ width: 700, height: 900 })
  const composedWorkspaceSmallLayout = await readWorkspaceLayout()
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.waitForFunction(() => window.innerWidth === 1440 && document.querySelector('[data-test="project-workspace"]'))
  const composedMeta = (await page.locator('[data-test="project-workspace-meta"]').innerText()).replace(/\s+/g, ' ').trim()
  const composedInitialStaleness = await page.locator('[data-test="project-staleness"]').getAttribute('data-state')
  const composedCounts = (await page.locator('[data-test="project-composition-counts"]').innerText()).trim()
  const composedInstanceTree = (await page.locator('[data-test="project-instance-tree"]').innerText()).replace(/\s+/g, ' ').trim()
  const composedAllocationText = (await page.locator('[data-test="project-allocation-ledger"]').innerText()).replace(/\s+/g, ' ').trim()
  const composedReplaceButton = await page.locator('[data-test="project-replace-folder"]').count()
  const composedExportHref = await page.locator('[data-test="project-export-lab"]').getAttribute('href')
  await page.locator('[data-test="project-file-devices/r1.yaml"]').click()
  await page.waitForFunction(() => document.querySelector('[data-test="project-selected-path"]')?.textContent.trim() === 'devices/r1.yaml')
  const composedDraftContent = 'apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1, name: R1}\ntemplate: vpcs\n# workspace-draft\n'
  await page.locator('[data-test="project-file-content"]').fill(composedDraftContent)
  const composedDirtyVisible = await page.locator('[data-test="project-file-dirty"]').count()
  await page.locator('[data-test="project-save-draft"]').click()
  await page.waitForFunction(() => document.querySelector('[data-test="project-saved-revision"]')?.textContent.trim() === '2', null, { timeout: 10000 })
  const composedSourceStaleness = await page.locator('[data-test="project-staleness"]').getAttribute('data-state')
  const composedStateAfterSave = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const composedSavedRevision = composedStateAfterSave.project?.projectRevision
  const composedLabRevisionAfterSave = composedStateAfterSave.lab.revision

  // A stale project revision conflict is shown inline and preserves the draft.
  await fetch(`http://127.0.0.1:${mockPort}/__project-conflict`, { method: 'POST' })
  await page.locator('[data-test="project-file-content"]').fill('conflicting local draft\n')
  await page.locator('[data-test="project-save-draft"]').click()
  await page.waitForFunction(() => /changed in another session/i.test(document.querySelector('[data-test="project-workspace-error"]')?.textContent || ''), null, { timeout: 10000 })
  const composedConflictError = (await page.locator('[data-test="project-workspace-error"]').innerText()).trim()
  const composedConflictDraftKept = (await page.locator('[data-test="project-file-content"]').inputValue()) === 'conflicting local draft\n'
  // Reloading with an unsaved draft asks for confirmation. Cancelling keeps
  // the draft and inline error; accepting discards it and restores the saved file.
  let composedReloadPrompt = ''
  const cancelReloadDialog = (dialog) => { composedReloadPrompt = dialog.message(); dialog.dismiss() }
  page.on('dialog', cancelReloadDialog)
  try {
    await page.getByRole('button', { name: 'Reload project' }).click()
  } finally {
    page.off('dialog', cancelReloadDialog)
  }
  await page.waitForFunction(() => /changed in another session/i.test(
    document.querySelector('[data-test="project-workspace-error"]')?.textContent || ''
  ) && document.querySelector('[data-test="project-file-content"]')?.value === 'conflicting local draft\n')
  const composedReloadCancelledError = (await page.locator('[data-test="project-workspace-error"]').innerText()).trim()
  const composedReloadCancelledDraft = (await page.locator('[data-test="project-file-content"]').inputValue()) === 'conflicting local draft\n'
  const acceptReloadDialog = (dialog) => dialog.accept()
  page.on('dialog', acceptReloadDialog)
  try {
    await page.getByRole('button', { name: 'Reload project' }).click()
  } finally {
    page.off('dialog', acceptReloadDialog)
  }
  await page.waitForFunction(() => !document.querySelector('[data-test="project-workspace-error"]'))
  await page.waitForFunction((expected) => document.querySelector('[data-test="project-file-content"]')?.value === expected, composedDraftContent)
  const composedReloadAcceptedContent = await page.locator('[data-test="project-file-content"]').inputValue()

  await page.locator('[data-test="project-validate-saved"]').click()
  await page.waitForSelector('.project-workspace-validation .ok', { timeout: 10000 })
  const composedValidationText = (await page.locator('.project-workspace-validation').innerText()).replace(/\s+/g, ' ').trim()
  const composedResolvedPreview = (await page.locator('[data-test="resolved-preview"]').innerText()).replace(/\s+/g, ' ').trim()
  const composedDownloadResolved = await page.locator('[data-test="download-resolved-yaml"]').count()
  const composedApplyDisabledRunning = await page.locator('[data-test="project-apply-saved"]').isDisabled()
  const composedApplyRunningTitle = await page.locator('[data-test="project-apply-saved"]').getAttribute('title')

  // Stop the node, reload, validate the saved revision and apply it.
  await fetch(`http://127.0.0.1:${mockPort}/__node-state`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ lab: 'lab1', node: 1, state: 'stopped' })
  })
  await page.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 1, null, { timeout: 15000 })
  await waitForNoModalBackdrop()
  await labMenuTestIdAction('open-project-workspace')
  await page.waitForSelector('[data-test="project-workspace"]')
  await page.waitForFunction(() => document.querySelector('[data-test="project-saved-revision"]')?.textContent.trim() === '2')
  await page.locator('[data-test="project-validate-saved"]').click()
  await page.waitForSelector('.project-workspace-validation .ok', { timeout: 10000 })
  const composedApplyEnabledStopped = await page.locator('[data-test="project-apply-saved"]').isEnabled()
  await page.locator('[data-test="project-apply-saved"]').click()
  await page.waitForFunction(() => !document.querySelector('[data-test="project-workspace"]'), null, { timeout: 15000 })
  await page.waitForFunction(() => document.querySelectorAll('.lab-node').length === 1, null, { timeout: 15000 })
  const composedAppliedState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const composedApplyRevision = composedAppliedState.lastComposedApply?.projectRevision
  const composedAppliedLabRevision = composedAppliedState.lab.revision
  const composedAppliedExtensionRevision = composedAppliedState.lab.extensions?.compose?.project_revision

  // Reopen: source and canvas agree; replace the working copy from a folder.
  await waitForNoModalBackdrop()
  await labMenuTestIdAction('open-project-workspace')
  await page.waitForSelector('[data-test="project-workspace"]')
  await page.waitForFunction(() => document.querySelector('[data-test="project-saved-revision"]')?.textContent.trim() === '2')
  const composedAfterApplyStaleness = await page.locator('[data-test="project-staleness"]').getAttribute('data-state')
  await page.locator('[data-test="project-replace-folder"]').click()
  await page.waitForSelector('[data-test="project-import-dialog"]')
  const composedReplaceSingleFileInput = await page.locator('input[data-test="project-single-input"]').count()
  const composedReplaceFolderInput = await page.locator('input[data-test="project-folder-input"]').count()
  const replaceDir = path.join(outDir, `composed-replace-${Date.now()}`)
  mkdirSync(replaceDir, { recursive: true })
  writeFileSync(path.join(replaceDir, 'lab.yaml'), 'apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: replaced\n  name: Replaced Project\ntopology:\n  source: ./topology.yaml\n')
  writeFileSync(path.join(replaceDir, 'topology.yaml'), 'apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: replaced-root}\ndevices:\n  - {id: R1, template: vpcs}\n')
  await page.locator('input[data-test="project-folder-input"]').setInputFiles(replaceDir)
  await page.waitForSelector('.project-completed .ok', { timeout: 10000 })
  const composedReplaceDoneFiles = await page.locator('[data-test="project-file-done"]').count()
  await page.locator('[data-test="project-commit"]').click()
  await page.waitForSelector('[data-test="project-import-dialog"]', { state: 'detached', timeout: 10000 })
  await page.waitForSelector('[data-test="project-workspace"]', { timeout: 10000 })
  await page.waitForFunction(() => document.querySelector('[data-test="project-saved-revision"]')?.textContent.trim() === '3', null, { timeout: 10000 })
  const composedReplacedStaleness = await page.locator('[data-test="project-staleness"]').getAttribute('data-state')
  const composedReplaceState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
  const composedReplacedRevision = composedReplaceState.project?.projectRevision
  const composedReplaceLabRevision = composedReplaceState.lab.revision
  await page.locator('[data-test="project-workspace-close"]').click()
  await page.waitForFunction(() => !document.querySelector('[data-test="project-workspace"]'))

  await leaveEditor()
  await page.getByRole('link', { name: 'Appliances' }).click()
  await page.waitForURL('**/ui/appliances')
  await page.getByRole('tab', { name: 'Images' }).click()
  await page.waitForURL(/\/ui\/appliances\?tab=images$/)
  await page.waitForSelector('.images-view tbody tr', { timeout: 10000 })
  let remainingImages = await page.locator('.images-view tbody tr').count()
  while (remainingImages > 0) {
    page.once('dialog', (dialog) => dialog.accept())
    await page.getByRole('button', { name: 'Delete' }).first().click()
    await page.waitForFunction((count) => document.querySelectorAll('.images-view tbody tr').length < count, remainingImages, { timeout: 10000 })
    remainingImages = await page.locator('.images-view tbody tr').count()
  }
  const imagesAfterDelete = await page.locator('.images-view tbody tr').count()

  // System -> Users: full lifecycle, guards, and the self-service password dialog.
  await page.getByRole('link', { name: 'System' }).click()
  await page.waitForURL('**/ui/system')
  await page.getByRole('tab', { name: 'Users' }).click()
  await page.waitForSelector('.users-table tbody tr')
  const usersRowsAdmin = await page.locator('.users-table tbody tr').count()
  const usersAdminRow = (await page.locator('.users-table tbody tr[data-user="admin"]').innerText()).replace(/\s+/g, ' ').trim()
  const usersSelfBadge = (await page.locator('.users-table tbody tr[data-user="admin"] .badge.you').innerText()).trim()

  await page.locator('tr[data-user="admin"]').getByRole('button', { name: 'Edit' }).click()
  await page.waitForSelector('.edit-user-modal')
  const selfRoleDisabled = await page.locator('.edit-user-modal select[aria-label="Role"]').isDisabled()
  await page.locator('.edit-user-modal').getByRole('button', { name: 'Cancel' }).click()

  await page.getByRole('button', { name: 'Add user' }).click()
  await page.waitForSelector('.add-user-modal')
  await page.locator('.add-user-modal input[aria-label="Username"]').fill('e2e-editor')
  await page.locator('.add-user-modal select[aria-label="Role"]').selectOption('editor')
  await page.locator('.add-user-modal input[aria-label="Email"]').fill('e2e-editor@example.test')
  await page.locator('.add-user-modal input[aria-label="Display name"]').fill('E2E Editor')
  await page.locator('.add-user-modal input[aria-label="Expires on"]').fill('2026-12-31')
  await page.locator('.add-user-modal button[type="submit"]').click()
  await page.waitForSelector('.add-user-modal .token-once code', { timeout: 10000 })
  const addGeneratedPassword = (await page.locator('.add-user-modal .token-once code').innerText()).trim()
  const addPasswordOnceVisible = await page.locator('.add-user-modal form').count()
  await page.locator('.add-user-modal').getByRole('button', { name: 'Close' }).click()
  await page.waitForFunction(() => !document.querySelector('.add-user-modal'))
  await page.waitForFunction(() => [...document.querySelectorAll('.users-table tbody tr')].some((row) => row.dataset.user === 'e2e-editor'))
  const createdUsersState = await (await fetch(`http://127.0.0.1:${mockPort}/__users-state`)).json()
  const createdUserExpiration = createdUsersState.users.find((user) => user.username === 'e2e-editor')?.expiration
  await page.getByRole('button', { name: 'Add user' }).click()
  await page.waitForSelector('.add-user-modal')
  const addPasswordCleared = await page.locator('.add-user-modal .token-once').count()
  await page.locator('.add-user-modal').getByRole('button', { name: 'Cancel' }).click()

  const newUserRow = page.locator('.users-table tbody tr[data-user="e2e-editor"]')
  await newUserRow.getByRole('button', { name: 'Edit' }).click()
  await page.waitForSelector('.edit-user-modal')
  await page.locator('.edit-user-modal input[aria-label="Display name"]').fill('E2E Renamed')
  await page.locator('.edit-user-modal select[aria-label="Role"]').selectOption('user')
  await page.locator('.edit-user-modal input[aria-label="Expires on"]').fill('2027-06-01')
  await page.locator('.edit-user-modal button[type="submit"]').click()
  await page.waitForFunction(() => !document.querySelector('.edit-user-modal'))
  await page.waitForFunction(() => document.querySelector('tr[data-user="e2e-editor"]')?.textContent.includes('E2E Renamed'))
  const editedUserRole = (await newUserRow.locator('.badge.role').innerText()).trim()

  await newUserRow.getByRole('button', { name: 'Reset password' }).click()
  await page.waitForSelector('.reset-password-modal')
  await page.locator('.reset-password-modal button[type="submit"]').click()
  await page.waitForSelector('.reset-password-modal .token-once code')
  const resetGeneratedPassword = (await page.locator('.reset-password-modal .token-once code').innerText()).trim()
  await page.locator('.reset-password-modal').getByRole('button', { name: 'Close' }).click()
  await page.waitForFunction(() => !document.querySelector('.reset-password-modal'))

  page.once('dialog', (dialog) => dialog.accept())
  await newUserRow.getByRole('button', { name: 'Force logout' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /revoked/i.test(toast.textContent || '')), null, { timeout: 10000 })

  await newUserRow.getByRole('button', { name: 'Delete' }).click()
  await page.waitForSelector('.delete-user-modal')
  const deleteDialogText = (await page.locator('.delete-user-modal').innerText()).replace(/\s+/g, ' ').trim()
  await page.locator('.delete-user-modal input[aria-label="Also delete their labs"]').check()
  await page.locator('.delete-user-modal').getByRole('button', { name: 'Delete user' }).click()
  await page.waitForFunction(() => !document.querySelector('.delete-user-modal'))
  await page.waitForFunction(() => !document.querySelector('tr[data-user="e2e-editor"]'))
  const deleteWithLabs = (await (await fetch(`http://127.0.0.1:${mockPort}/__users-state`)).json()).lastUserAction

  await page.getByRole('button', { name: 'Add user' }).click()
  await page.waitForSelector('.add-user-modal')
  await page.locator('.add-user-modal input[aria-label="Username"]').fill('e2e-temp')
  await page.locator('.add-user-modal input[aria-label="Password"]').fill('Typed-Password-123!')
  await page.locator('.add-user-modal button[type="submit"]').click()
  await page.waitForFunction(() => !document.querySelector('.add-user-modal'))
  await page.waitForFunction(() => [...document.querySelectorAll('.users-table tbody tr')].some((row) => row.dataset.user === 'e2e-temp'))
  const typedCreateAction = (await (await fetch(`http://127.0.0.1:${mockPort}/__users-state`)).json()).lastUserAction
  const typedAddSecretPanel = await page.locator('.add-user-modal .token-once').count()
  const tempUserRow = page.locator('.users-table tbody tr[data-user="e2e-temp"]')
  await tempUserRow.getByRole('button', { name: 'Reset password' }).click()
  await page.waitForSelector('.reset-password-modal')
  await page.locator('.reset-password-modal input[aria-label="New password"]').fill('Typed-Reset-1234!')
  await page.locator('.reset-password-modal button[type="submit"]').click()
  await page.waitForFunction(() => !document.querySelector('.reset-password-modal'))
  const typedResetAction = (await (await fetch(`http://127.0.0.1:${mockPort}/__users-state`)).json()).lastUserAction
  const typedResetSecretPanel = await page.locator('.reset-password-modal .token-once').count()
  await tempUserRow.getByRole('button', { name: 'Delete' }).click()
  await page.locator('.delete-user-modal').getByRole('button', { name: 'Delete user' }).click()
  await page.waitForFunction(() => !document.querySelector('tr[data-user="e2e-temp"]'))
  const deleteWithoutLabs = (await (await fetch(`http://127.0.0.1:${mockPort}/__users-state`)).json()).lastUserAction

  await page.locator('tr[data-user="admin"]').getByRole('button', { name: 'Delete' }).click()
  await page.locator('.delete-user-modal').getByRole('button', { name: 'Delete user' }).click()
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /own account/i.test(toast.textContent || '')), null, { timeout: 10000 })
  const selfDeleteDialogOpen = await page.locator('.delete-user-modal').count()
  await page.locator('.delete-user-modal').getByRole('button', { name: 'Cancel' }).click()

  await page.getByRole('tab', { name: 'Settings' }).click()
  await page.waitForURL(/\/ui\/system\?tab=Settings$/)
  await page.getByRole('button', { name: 'Change password' }).click()
  await page.waitForSelector('.password-modal')
  await page.locator('.password-modal input[aria-label="Current password"]').fill('Teralab-Admin-2026!')
  await page.locator('.password-modal input[aria-label="New password"]').fill('New-Admin-Password-2026!')
  await page.locator('.password-modal input[aria-label="Confirm new password"]').fill('Mismatch-Password-2026!')
  await page.locator('.password-modal button[type="submit"]').click()
  const passwordMismatchText = (await page.locator('.password-modal .error').innerText()).trim()
  await page.locator('.password-modal input[aria-label="Confirm new password"]').fill('New-Admin-Password-2026!')
  await page.locator('.password-modal button[type="submit"]').click()
  await page.waitForFunction(() => !document.querySelector('.password-modal'))
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((toast) => /Password changed/i.test(toast.textContent || '')), null, { timeout: 10000 })

  await page.getByRole('button', { name: 'Log out' }).click()
  await page.waitForURL('**/ui/login')
  await page.getByLabel('Username').fill('viewer')
  await page.getByLabel('Password').fill('Teralab-Viewer-2026!')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await page.waitForURL('**/ui/labs')
  await page.getByRole('link', { name: 'System' }).click()
  await page.waitForURL('**/ui/system')
  await page.waitForSelector('[role="tab"]')
  const viewerHasHostTab = await page.getByRole('tab', { name: 'Host', exact: true }).count()
  const viewerHasUsersTab = await page.getByRole('tab', { name: 'Users' }).count()
  const viewerHasDemoTab = await page.getByRole('tab', { name: 'Demo', exact: true }).count()
  const viewerHasLogsTab = await page.getByRole('tab', { name: 'Logs', exact: true }).count()
  const viewerHasBackupTab = await page.getByRole('tab', { name: 'Backup', exact: true }).count()
  const viewerTabNames = await page.getByRole('tab').allTextContents()
  const viewerAdminPanelCounts = {
    host: await page.locator('.system-grid').count(),
    logs: await page.locator('.log-view').count(),
    backup: await page.getByRole('button', { name: 'Download backup' }).count(),
    demo: await page.locator('.demo-panel').count(),
    users: await page.locator('.users-table').count(),
    guestLimits: await page.getByLabel('Max guest sessions').count(),
    allowedTemplates: await page.locator('[role="group"][aria-label="Allowed templates"]').count(),
    turnstile: await page.getByLabel('Turnstile secret key').count(),
    sweeper: await page.locator('[data-test="demo-status"]').count()
  }
  const viewerSettingsFormCount = await page.locator('[data-test="instance-settings-form"]').count()
  const viewerAiSettingsInSettings = await page.locator('#ai-mcp .ai-settings-form').count()
  const viewerAiTabCount = await page.getByRole('tab', { name: 'AI & MCP', exact: true }).count()
  let viewerAiSettingsAvailable = 0
  let viewerAiMcpHeadingCount = 0
  let viewerProviderManagerButton = 0
  if (viewerAiTabCount === 1) {
    await page.getByRole('tab', { name: 'AI & MCP', exact: true }).click()
    await page.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    viewerAiSettingsAvailable = await page.locator('#ai-mcp .ai-settings-form').count()
    viewerAiMcpHeadingCount = await page.getByRole('heading', { name: 'AI & MCP' }).count()
    viewerProviderManagerButton = await page.locator('[data-test="open-provider-manager"]').count()
  }
  const viewerRetentionHeadingCount = await page.getByRole('heading', { name: 'Retention and limits' }).count()
  const viewerSessionTtlFields = await page.getByLabel('Session TTL (seconds)').count()
  const viewerMaxUploadFields = await page.getByLabel('Max upload (bytes)').count()
  const usersForbidden = await page.evaluate(async () => (await fetch('/api/v2/users', { credentials: 'same-origin' })).status)
  const remainingUsernames = (await (await fetch(`http://127.0.0.1:${mockPort}/__users-state`)).json()).users.map((user) => user.username)

  // Demo entry: disabled returns 404, the concurrency cap returns 403, and the
  // enabled flow mints a guest with an isolated empty lab list.
  const guestDisabledStatus = (await fetch(`http://127.0.0.1:${mockPort}/api/v2/auth/guest`, { method: 'POST' })).status
  await page.getByRole('button', { name: 'Log out' }).click()
  await page.waitForURL('**/ui/login')
  const setDemo = (payload) => fetch(`http://127.0.0.1:${mockPort}/__demo`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload)
  })
  await setDemo({ enabled: true, landing: 'demo', max_guests: 0, turnstile: false })
  const guestFullStatus = (await fetch(`http://127.0.0.1:${mockPort}/api/v2/auth/guest`, { method: 'POST' })).status
  await setDemo({ enabled: true, landing: 'demo', max_guests: 10, turnstile: true })
  const guestWithoutTokenStatus = (await fetch(`http://127.0.0.1:${mockPort}/api/v2/auth/guest`, { method: 'POST' })).status

  // The shipped 3x site key is an interactive widget: it emits no token until
  // execute() starts a challenge. The mock refuses a tokenless guest request
  // while Turnstile is on, so reaching the labs list through this stubbed
  // widget proves the UI asked it to execute and forwarded the callback token.
  const captchaContext = await browser.newContext()
  let executeOnSubmitCount = 0
  let executeOnSubmitWidgetId = ''
  let renderedTurnstileActions = []
  try {
    const captchaPage = await captchaContext.newPage()
    await captchaPage.addInitScript(() => {
      window.__turnstileExecutions = 0
      window.__turnstileActionOptions = {}
      window.turnstile = {
        render: (_element, options) => {
          const action = options.action || 'default'
          window.__turnstileActionOptions[action] = options
          return `e2e-turnstile-${action}`
        },
        execute: (widgetId) => {
          window.__turnstileExecutions += 1
          window.__turnstileWidgetId = widgetId
          const action = widgetId.replace(/^e2e-turnstile-/, '')
          setTimeout(() => window.__turnstileActionOptions[action]?.callback?.('e2e-turnstile-token'), 0)
        },
        reset: () => {},
        remove: () => {}
      }
    })
    await captchaPage.goto(`http://127.0.0.1:${uiPort}/ui/login`)
    await captchaPage.getByRole('button', { name: 'Enter demo' }).waitFor({ timeout: 10000 })
    renderedTurnstileActions = await captchaPage.evaluate(() => Object.keys(window.__turnstileActionOptions))
    await captchaPage.getByRole('button', { name: 'Enter demo' }).click()
    await captchaPage.waitForURL('**/ui/labs', { timeout: 10000 })
    await captchaPage.waitForFunction(() => document.querySelector('.labs'), null, { timeout: 10000 })
    executeOnSubmitCount = await captchaPage.evaluate(() => window.__turnstileExecutions)
    executeOnSubmitWidgetId = await captchaPage.evaluate(() => window.__turnstileWidgetId)
  } finally {
    await captchaContext.close()
  }
  await setDemo({ enabled: true, landing: 'demo', max_guests: 10, turnstile: false })
  await page.reload()
  await page.getByRole('button', { name: 'Enter demo' }).waitFor({ timeout: 10000 })
  await page.waitForFunction(() => new URL(window.location.href).searchParams.get('mode') === 'demo', null, { timeout: 10000 })
  const demoLandingUrl = page.url()
  const demoPanelPrimary = await page.locator('[data-test="demo-panel"]').evaluate((element) => element.classList.contains('is-primary'))
  await page.getByRole('button', { name: 'Enter demo' }).click()
  await page.waitForURL('**/ui/labs')
  await page.waitForFunction(() => document.querySelector('.labs .empty')?.textContent.includes('No labs yet'), null, { timeout: 10000 })
  const guestEmpty = (await page.locator('.labs .empty').innerText()).trim()
  const guestMe = await page.evaluate(async () => (await fetch('/api/v2/auth/me', { credentials: 'same-origin' })).json())

  // Session recovery across two tabs. Enabling the mock's rotation mode makes
  // GET /auth/me rotate the shared session token exactly like the real API.
  await fetch(`http://127.0.0.1:${mockPort}/__csrf`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ rotation: true })
  })
  // The preceding demo flow leaves landing=demo; reset it so the recovery login
  // is the credential entry point rather than a demo-mode redirect.
  await fetch(`http://127.0.0.1:${mockPort}/__demo`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ enabled: false, landing: 'login', max_guests: 10, turnstile: false })
  })
  const recoveryContext = await browser.newContext()
  const recoveryErrors = []
  const collectRecoveryErrors = (target, label) => {
    target.on('pageerror', (error) => recoveryErrors.push(`${label} pageerror: ${error.message}`))
    target.on('console', (message) => {
      if (message.type() === 'error' && !message.text().includes('Failed to load resource')) {
        recoveryErrors.push(`${label} console: ${message.text()}`)
      }
    })
  }
  let staleCsrfRecovered = false
  let recoveredRevision = null
  let staleRevisionConflict = ''
  let expiredDraftWarning = ''
  let expiredDraftKept = false
  let expiredSessionNext = ''
  try {
    const tabA = await recoveryContext.newPage()
    const tabB = await recoveryContext.newPage()
    collectRecoveryErrors(tabA, 'tabA')
    collectRecoveryErrors(tabB, 'tabB')
    await tabA.goto(`http://127.0.0.1:${uiPort}/ui/login`)
    await tabA.getByLabel('Username').waitFor({ timeout: 15000 })
    const recoveryLoginUrl = new URL(tabA.url())
    if (recoveryLoginUrl.searchParams.get('mode') === 'demo') {
      throw new Error(`recovery login opened demo mode: ${tabA.url()}`)
    }
    await tabA.getByLabel('Username').fill('admin')
    await tabA.getByLabel('Password').fill('Teralab-Admin-2026!')
    await tabA.getByRole('button', { name: 'Sign in' }).click()
    await tabA.waitForURL('**/ui/labs')
    await tabA.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await tabA.waitForSelector('.lab-node', { timeout: 15000 })
    await waitForEditorIdle(tabA)
    await tabB.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await tabB.waitForSelector('.lab-node', { timeout: 15000 })
    await waitForEditorIdle(tabB)

    // Booting another tab calls GET /auth/me and rotates the shared session
    // token. Land it on the lab list (not the editor) so the boot cannot also
    // autosave a new revision; B then holds a stale token against an unchanged
    // revision.
    const tabC = await recoveryContext.newPage()
    collectRecoveryErrors(tabC, 'tabC')
    await tabC.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await tabC.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
    await tabC.close()
    await tabB.locator('.ed-topbar input.lab-name').fill('Recovered Draft')
    await tabB.waitForFunction(() => /Saved/.test(document.querySelector('.save-state')?.textContent || ''), null, { timeout: 15000 })
    const recoveredState = await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()
    recoveredRevision = recoveredState.lab.revision
    staleCsrfRecovered = recoveredState.lab.name === 'Recovered Draft'
      && !/unsaved/i.test(await tabB.locator('.save-state').innerText())

    // A loaded before B saved, so its revision is stale. After the CSRF refresh
    // the replay must reach the existing revision conflict dialog unchanged.
    await tabA.locator('.ed-topbar input.lab-name').fill('Stale Draft')
    await tabA.waitForSelector('.modal', { timeout: 15000 })
    staleRevisionConflict = (await tabA.locator('.modal').innerText()).replace(/\s+/g, ' ').trim()
    await tabA.getByRole('button', { name: 'Reload remote' }).click()
    await tabA.waitForFunction(() => !document.querySelector('.modal'))

    // Log out in A, then mutate in B. The mutation is unsaved, so the redirect
    // to login must warn before dropping B's draft.
    await tabA.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await tabA.getByRole('button', { name: 'Log out' }).click()
    await tabA.waitForURL('**/ui/login')
    await tabB.locator('.ed-topbar input.lab-name').fill('Expired Draft')
    const firstWarning = tabB.waitForEvent('dialog', { timeout: 15000 })
    await tabB.keyboard.press('Control+s')
    const warning = await firstWarning
    expiredDraftWarning = warning.message()
    await warning.dismiss()
    await tabB.waitForTimeout(300)
    expiredDraftKept = new URL(tabB.url()).pathname.endsWith('/ui/labs/lab1')
      && (await tabB.locator('.ed-topbar input.lab-name').inputValue()) === 'Expired Draft'

    const secondWarning = tabB.waitForEvent('dialog', { timeout: 15000 })
    await tabB.locator('.ed-topbar input.lab-name').fill('Expired Draft Copy')
    const acceptance = await secondWarning
    await acceptance.accept()
    await tabB.waitForURL((url) => url.pathname.endsWith('/ui/login'), { timeout: 15000 })
    expiredSessionNext = new URL(tabB.url()).searchParams.get('next') || ''
  } finally {
    await recoveryContext.close()
  }
  if (recoveryErrors.length) {
    throw new Error(`session recovery page errors: ${recoveryErrors.join('; ')}`)
  }

  // B4 dirty same-record navigation regression in its own session. A synthetic
  // popstate navigates between two lab ids without unmounting EditorView, so
  // the dirty guard and per-load generation must protect the draft and ensure
  // lab2 never receives lab1's graph, revision or autosave.
  const dirtyNavigation = { cancelled: null, accepted: null }
  const dirtyContext = await browser.newContext()
  const dirtyErrors = []
  try {
    const dirtyPage = await dirtyContext.newPage()
    dirtyPage.on('pageerror', (error) => dirtyErrors.push(error.message))
    dirtyPage.on('console', (message) => {
      if (message.type() === 'error' && !message.text().includes('Failed to load resource')) {
        dirtyErrors.push(`console: ${message.text()}`)
      }
    })
    await dirtyPage.goto(`http://127.0.0.1:${uiPort}/ui/login`)
    await dirtyPage.getByLabel('Username').waitFor({ timeout: 15000 })
    await dirtyPage.getByLabel('Username').fill('admin')
    await dirtyPage.getByLabel('Password').fill('Teralab-Admin-2026!')
    await dirtyPage.getByRole('button', { name: 'Sign in' }).click()
    await dirtyPage.waitForURL('**/ui/labs')
    await dirtyPage.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await dirtyPage.waitForSelector('.lab-node', { timeout: 15000 })
    await dirtyPage.locator('input.lab-name').fill('Browser Draft A')
    const dirtyState = async () => (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json())
    const dirtyBefore = await dirtyState()
    const pushLabRoute = async (labId) => {
      await dirtyPage.evaluate((id) => {
        const current = window.history.state || {}
        const next = {
          ...current,
          back: current.current ?? null,
          current: `/labs/${id}`,
          forward: null,
          replaced: false,
          position: Number(current.position || 0) + 1,
          scroll: null
        }
        window.history.pushState(next, '', `/ui/labs/${id}`)
        window.dispatchEvent(new PopStateEvent('popstate', { state: window.history.state }))
      }, labId)
    }

    const cancelDialog = dirtyPage.waitForEvent('dialog', { timeout: 3000 }).catch(() => null)
    const cancelNavigation = pushLabRoute('lab2')
    const cancelPrompt = await cancelDialog
    if (cancelPrompt) {
      dirtyNavigation.cancelMessage = cancelPrompt.message()
      await cancelPrompt.dismiss()
    }
    await cancelNavigation.catch(() => {})
    await dirtyPage.waitForFunction(
      () => location.pathname.endsWith('/ui/labs/lab1'), null, { timeout: 3000 }
    ).catch(() => {})
    const cancelState = await dirtyState()
    dirtyNavigation.cancelled = {
      prompted: !!cancelPrompt,
      path: new URL(dirtyPage.url()).pathname,
      draft: await dirtyPage.locator('input.lab-name').inputValue().catch(() => ''),
      lab2Gets: cancelState.lab2GetCount - dirtyBefore.lab2GetCount
    }

    const acceptDialog = dirtyPage.waitForEvent('dialog', { timeout: 3000 }).catch(() => null)
    const acceptNavigation = pushLabRoute('lab2')
    const acceptPrompt = await acceptDialog
    if (acceptPrompt) await acceptPrompt.accept()
    await acceptNavigation.catch(() => {})
    let dirtyLoadedB = true
    await dirtyPage.waitForFunction(
      () => document.querySelector('input.lab-name')?.value === 'Other Lab', null, { timeout: 4000 }
    ).catch(() => { dirtyLoadedB = false })
    await sleep(1600)
    const afterLoad = await dirtyState()
    const loadedName = await dirtyPage.locator('input.lab-name').inputValue().catch(() => '')
    const loadedNodes = await dirtyPage.locator('.lab-node').allTextContents().catch(() => [])
    const loadedSaveState = await dirtyPage.locator('.save-state').innerText().catch(() => '')
    const putsAfterLoad = afterLoad.lab2PutCount - dirtyBefore.lab2PutCount
    if (dirtyLoadedB) {
      await dirtyPage.locator('input.lab-name').fill('Other Lab Edited')
      await dirtyPage.waitForFunction(
        () => /Unsaved changes/i.test(document.querySelector('.save-state')?.textContent || ''),
        null,
        { timeout: 3000 }
      ).catch(() => {})
      await dirtyPage.waitForFunction(
        () => /^Saved/i.test(document.querySelector('.save-state')?.textContent || ''),
        null,
        { timeout: 6000 }
      ).catch(() => {})
    }
    const afterEdit = await dirtyState()
    dirtyNavigation.accepted = {
      prompted: !!acceptPrompt,
      path: new URL(dirtyPage.url()).pathname,
      loadedB: dirtyLoadedB,
      name: loadedName,
      nodes: loadedNodes,
      saveState: loadedSaveState,
      putsAfterLoad,
      putsTotal: afterEdit.lab2PutCount - dirtyBefore.lab2PutCount,
      lastPut: (afterEdit.lab2Puts || []).at(-1) || null
    }
  } finally {
    await dirtyContext.close()
  }
  if (dirtyErrors.length) {
    throw new Error(`dirty navigation page errors: ${dirtyErrors.join('; ')}`)
  }

  // A first-run health state shows the setup link in a signed-out browser;
  // a configured state (checked at initial login) hides it.
  await fetch(`http://127.0.0.1:${mockPort}/__setup-required`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ required: true })
  })
  const firstRunContext = await browser.newContext()
  try {
    const firstRunPage = await firstRunContext.newPage()
    await firstRunPage.goto(`http://127.0.0.1:${uiPort}/ui/login`)
    await firstRunPage.getByLabel('Username').waitFor({ timeout: 30000 })
    firstRunSetupLink = await firstRunPage.locator('a[href="/ui/setup"]').count()
  } finally {
    await firstRunContext.close()
    await fetch(`http://127.0.0.1:${mockPort}/__setup-required`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ required: false })
    })
  }

  // Host network (uplink) flow in its own session. The admin adds a host
  // network, an editor can use and save it but cannot introduce or change a
  // binding, and admin-only operations are hinted in the UI and enforced by
  // the mock API. Error switches exercise the picker and start states.
  const mockFetch = (endpoint, payload) => fetch(`http://127.0.0.1:${mockPort}${endpoint}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload || {})
  })
  const hostState = async () => (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).lab
  const mockHostState = async () => (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json()).host
  await mockFetch('/__csrf', { rotation: false })
  await mockFetch('/__host-network', {})
  const hostContext = await browser.newContext()
  const hostPage = await hostContext.newPage()
  const hostErrors = []
  hostPage.on('pageerror', (error) => hostErrors.push(error.message))
  hostPage.on('console', (message) => {
    if (message.type() === 'error' && !message.text().includes('Failed to load resource')) {
      hostErrors.push(`console: ${message.text()}`)
    }
  })
  const hostLogin = async (username) => {
    await hostPage.goto(`http://127.0.0.1:${uiPort}/ui/login`)
    await hostPage.getByLabel('Username').fill(username)
    await hostPage.getByLabel('Password').fill(`${username}-password`)
    await hostPage.getByRole('button', { name: 'Sign in' }).click()
    await hostPage.waitForURL('**/ui/labs')
    await hostPage.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await hostPage.waitForSelector('.network-node', { timeout: 15000 })
    await waitForEditorIdle(hostPage)
  }
  const hostOpenPicker = async () => {
    await hostPage.locator('.add-network').click()
    await hostPage.waitForSelector('.network-picker')
    await hostPage.locator('.network-picker select[aria-label="Network type"]').selectOption('host')
  }

  await hostLogin('admin')
  const hostRequestsBeforeAdmin = (await mockHostState()).requests
  await hostOpenPicker()
  const hostTypeOptions = await hostPage.locator('.network-picker select[aria-label="Network type"] option')
    .evaluateAll((options) => options.map((option) => option.value))
  const hostCount = {
    value: await hostPage.locator('.network-picker input[aria-label="Network count"]').inputValue(),
    disabled: await hostPage.locator('.network-picker input[aria-label="Network count"]').isDisabled()
  }
  const hostUplinkOptions = await hostPage.locator('.network-picker select[aria-label="Host uplink"] option')
    .evaluateAll((options) => options.map((option) => option.value))
  const hostSecurityWarning = (await hostPage.locator('.network-picker .host-security-warning').innerText()).replace(/\s+/g, ' ').trim()
  await hostPage.locator('.network-picker select[aria-label="Host uplink"]').selectOption('br0')
  await hostPage.locator('.network-picker .add-network-confirm').click()
  await hostPage.waitForFunction(() => document.querySelectorAll('.network-node').length === 2, null, { timeout: 10000 })
  const adminHostNodeIcon = await hostPage.locator('.network-node .node-icon img').last().getAttribute('src')
  await hostPage.keyboard.press('Control+s')
  await waitForEditorIdle(hostPage)
  const afterAdminAdd = await hostState()
  const adminAddedHost = afterAdminAdd.network_list.find((network) => network.type === 'host' && network.name !== 'WAN')

  await hostPage.locator('.lab-node').first().click({ button: 'right' })
  await hostPage.locator('.context-menu').getByText('Attach to network…', { exact: true }).click()
  await hostPage.waitForSelector('.attach-network-dialog')
  await hostPage.locator('.attach-network-dialog select[aria-label="Network"]').selectOption(adminAddedHost.id)
  await hostPage.locator('.attach-network-dialog select[aria-label="Interface"]').selectOption('0')
  await hostPage.getByRole('button', { name: 'Attach interface' }).click()
  await hostPage.keyboard.press('Control+s')
  await waitForEditorIdle(hostPage)
  const afterAdminAttach = await hostState()
  const hostAttachedInterface = afterAdminAttach.node_list[0]?.interfaces?.[0]?.network_id

  // No allowlisted uplinks and an unreachable agent both disable Add inline.
  await mockFetch('/__host-uplinks', { uplinks: [], unreachable: false, bridgeMissing: false })
  await hostPage.reload()
  await hostPage.waitForSelector('.network-node', { timeout: 15000 })
  await hostOpenPicker()
  const emptyUplinksError = (await hostPage.locator('.host-picker-error').innerText()).replace(/\s+/g, ' ').trim()
  const emptyUplinksAddDisabled = await hostPage.locator('.network-picker .add-network-confirm').isDisabled()
  await hostPage.locator('.network-picker button[aria-label="Close"]').click()

  await mockFetch('/__host-uplinks', { uplinks: ['br0'], unreachable: true })
  await hostPage.reload()
  await hostPage.waitForSelector('.network-node', { timeout: 15000 })
  await hostOpenPicker()
  const unreachableError = (await hostPage.locator('.host-picker-error').innerText()).replace(/\s+/g, ' ').trim()
  const unreachableAddDisabled = await hostPage.locator('.network-picker .add-network-confirm').isDisabled()
  await hostPage.locator('.network-picker button[aria-label="Close"]').click()

  // A missing host bridge fails at start before any node is started.
  await mockFetch('/__host-uplinks', { uplinks: ['br0'], unreachable: false, bridgeMissing: true })
  await hostPage.reload()
  await hostPage.waitForSelector('.network-node', { timeout: 15000 })
  await hostPage.getByRole('button', { name: 'Start lab' }).click()
  await hostPage.waitForFunction(() => [...document.querySelectorAll('.toast')]
    .some((toast) => /not an available Linux bridge/i.test(toast.textContent || '')), null, { timeout: 15000 })
  const startHostError = (await hostPage.locator('.toast').first().innerText()).replace(/\s+/g, ' ').trim()

  await mockFetch('/__host-uplinks', { uplinks: ['br0', 'pnet0'], unreachable: false, bridgeMissing: false })
  const hostRequestsBeforeEditor = (await mockHostState()).requests
  // The editor route renders the app shell in bare mode, so leave it before
  // using the shell's Log out control.
  await hostPage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
  await hostPage.locator('button[aria-label="Log out"]').click()
  await hostPage.waitForURL('**/ui/login')
  await hostPage.getByLabel('Username').fill('editor')
  await hostPage.getByLabel('Password').fill('editor-password')
  await hostPage.getByRole('button', { name: 'Sign in' }).click()
  await hostPage.waitForURL('**/ui/labs')
  await hostPage.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
  await hostPage.waitForSelector('.network-node', { timeout: 15000 })
  await waitForEditorIdle(hostPage)
  const hostRequestsAfterEditorOpen = (await mockHostState()).requests
  const hostNonAdminRequests = (await mockHostState()).nonAdminRequests
  await hostPage.locator('.add-network').click()
  await hostPage.waitForSelector('.network-picker')
  const editorTypeOptions = await hostPage.locator('.network-picker select[aria-label="Network type"] option')
    .evaluateAll((options) => options.map((option) => option.value))
  await hostPage.locator('.network-picker button[aria-label="Close"]').click()

  // An editor may attach a node interface to the admin-provided uplink.
  await hostPage.locator('.lab-node').first().click({ button: 'right' })
  await hostPage.locator('.context-menu').getByText('Attach to network…', { exact: true }).click()
  await hostPage.waitForSelector('.attach-network-dialog')
  await hostPage.locator('.attach-network-dialog select[aria-label="Network"]').selectOption(adminAddedHost.id)
  await hostPage.locator('.attach-network-dialog select[aria-label="Interface"]').selectOption('1')
  await hostPage.getByRole('button', { name: 'Attach interface' }).click()
  await hostPage.waitForFunction(() => document.querySelectorAll('.vue-flow__edge').length >= 2, null, { timeout: 10000 })

  await hostPage.locator('.network-node').last().click()
  await hostPage.waitForSelector('.network-inspector [data-test="host-uplink-readonly"]')
  const editorReadOnlyBinding = (await hostPage.locator('[data-test="host-uplink-readonly"]').innerText()).replace(/\s+/g, ' ').trim()
  const editorReadOnlyType = await hostPage.locator('.network-inspector select[aria-label="Network type"]').isDisabled()
  const editorDeleteButtons = await hostPage.locator('.network-inspector .delete-network').count()
  const editorHostUplinkSummary = (await hostPage.locator('.network-inspector details[data-section="host-uplink"] > summary').allTextContents())
    .map((text) => text.trim()).join('')
  const editorHostUplinkSectionCount = await hostPage.locator('.network-inspector details[data-section="host-uplink"]').count()
  const editorHostResourceSectionCount = await hostPage.locator('.network-inspector details[data-section="resources"]').count()
  await hostPage.locator('.network-inspector input[aria-label="Network name"]').fill('WAN-editor')
  await hostPage.keyboard.press('Control+s')
  await waitForEditorIdle(hostPage)
  const afterEditorSave = await hostState()
  const editorSavedHost = afterEditorSave.network_list.find((network) => network.name === 'WAN-editor')

  const currentLab = afterEditorSave
  const putAsEditor = (networks) => fetch(`http://127.0.0.1:${mockPort}/api/v2/labs/lab1`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ name: currentLab.name, revision: currentLab.revision, nodes: currentLab.node_list, networks })
  })
  const editorAddStatus = await putAsEditor([
    ...currentLab.network_list,
    { id: '9', name: 'Bad', type: 'host', uplink: 'br0', left: 0, top: 0, attributes: {} }
  ])
  const editorAddBody = await editorAddStatus.json()
  const editorRebindStatus = await putAsEditor(currentLab.network_list.map((network) => (
    network.type === 'host' ? { ...network, uplink: 'pnet0' } : network
  )))
  const editorRebindBody = await editorRebindStatus.json()
  const editorDeleteStatus = await putAsEditor(currentLab.network_list.filter((network) => network.type !== 'host'))
  const editorDeleteBody = await editorDeleteStatus.json()

  await labMenuAction('YAML source', hostPage)
  await hostPage.waitForSelector('.yaml-host-hint')
  const editorYamlHint = (await hostPage.locator('.yaml-host-hint').innerText()).replace(/\s+/g, ' ').trim()
  const editorYamlApplyDisabled = await hostPage.locator('.yaml-apply').isDisabled()
  await hostPage.locator('.yaml-panel').getByRole('button', { name: 'Close' }).click()
  const editorDuplicateDisabled = await hostPage.locator('[data-test="duplicate-selection"]').isDisabled()
  const editorDuplicateHint = await hostPage.locator('[data-test="duplicate-host-hint"]').count()
  await labMenuAction('Snapshots', hostPage)
  await hostPage.waitForSelector('[data-test="restore-host-hint"]')
  const editorRestoreHint = (await hostPage.locator('[data-test="restore-host-hint"]').innerText()).replace(/\s+/g, ' ').trim()
  const editorRestoreDisabled = await hostPage.locator('[data-test="restore-snapshot"]').isDisabled()
  await hostPage.locator('.snapshot-modal').getByRole('button', { name: 'Close' }).click()

  const adminOnlyPost = async (endpoint) => fetch(`http://127.0.0.1:${mockPort}/api/v2/labs/lab1${endpoint}`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ yaml: 'schema: 1\nname: X\n', revision: currentLab.revision })
  }).then(async (response) => ({ status: response.status, message: (await response.json()).message }))
  const editorApplyDenied = await adminOnlyPost('/apply')
  const editorDuplicateDenied = await adminOnlyPost('/duplicate')
  const editorRestoreDenied = await adminOnlyPost(`/snapshots/snap1/restore`)
  const hostPolicyEvents = (await mockHostState()).policyEvents
  const hostEvidence = {
    hostTypeOptions, hostCount, hostUplinkOptions,
    hostSecurityWarning, adminHostNodeIcon,
    adminAddedHost: adminAddedHost
      ? { id: adminAddedHost.id, name: adminAddedHost.name, type: adminAddedHost.type, uplink: adminAddedHost.uplink }
      : null,
    hostAttachedInterface,
    hostRequestsBeforeAdmin, hostRequestsBeforeEditor, hostRequestsAfterEditorOpen, hostNonAdminRequests,
    editorTypeOptions, editorReadOnlyBinding, editorReadOnlyType, editorDeleteButtons,
    editorHostUplinkSummary, editorHostUplinkSectionCount, editorHostResourceSectionCount,
    editorSavedHost: editorSavedHost ? { name: editorSavedHost.name, type: editorSavedHost.type, uplink: editorSavedHost.uplink } : null,
    editorAttachedInterface: afterEditorSave.node_list[0]?.interfaces?.[1]?.network_id,
    emptyUplinksError, emptyUplinksAddDisabled, unreachableError, unreachableAddDisabled,
    startHostError,
    editorAddStatus: editorAddStatus.status, editorAddMessage: editorAddBody.message,
    editorRebindStatus: editorRebindStatus.status, editorRebindMessage: editorRebindBody.message,
    editorDeleteStatus: editorDeleteStatus.status, editorDeleteMessage: editorDeleteBody.message,
    editorYamlHint, editorYamlApplyDisabled, editorDuplicateDisabled, editorDuplicateHint,
    editorRestoreHint, editorRestoreDisabled,
    editorApplyDenied, editorDuplicateDenied, editorRestoreDenied,
    hostPolicyEvents, pageErrors: hostErrors
  }
  await hostContext.close()

  // Browser acceptance for the shell, responsive navigation, account card,
  // Settings AI & MCP integration, links and session behavior.
  const acceptanceErrors = []
  const watchAcceptancePage = (target, label) => {
    target.on('pageerror', (error) => acceptanceErrors.push(`${label} pageerror: ${error.message}`))
    target.on('console', (message) => {
      if (message.type() === 'error' && !message.text().includes('Failed to load resource')) {
        acceptanceErrors.push(`${label} console: ${message.text()}`)
      }
    })
  }
  const loginUi = async (target, username, password = `${username}-password`) => {
    await target.goto(`http://127.0.0.1:${uiPort}/ui/login`)
    await target.getByLabel('Username').waitFor({ timeout: 15000 })
    await target.getByLabel('Username').fill(username)
    await target.getByLabel('Password').fill(password)
    await target.getByRole('button', { name: 'Sign in' }).click()
    await target.waitForURL('**/ui/labs')
  }
  const readMockState = async () => (await (await fetch(`http://127.0.0.1:${mockPort}/__state`)).json())
  const waitForMockState = async (predicate, timeout = 8000) => {
    const deadline = Date.now() + timeout
    while (Date.now() < deadline) {
      const state = await readMockState()
      if (predicate(state)) return state
      await sleep(100)
    }
    throw new Error('timed out waiting for mock state')
  }
  const shellRect = async (target, selector) => target.locator(selector).evaluate((element) => {
    const rect = element.getBoundingClientRect()
    return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height }
  })

  const shellAcceptance = {
    desktop: {},
    compact: {},
    mobile: {},
    adminSettings: {},
    viewerSettings: {},
    editor: {},
    errors: acceptanceErrors
  }

  // Desktop layout and scrolling.
  const shellContext = await browser.newContext()
  let shellPage
  try {
    shellPage = await shellContext.newPage()
    watchAcceptancePage(shellPage, 'shell')
    await loginUi(shellPage, 'admin')
    await shellPage.setViewportSize({ width: 1440, height: 1000 })
    const routeGeometry = {}
    for (const [name, path] of [
      ['labs', '/ui/labs'],
      ['appliances', '/ui/appliances'],
      ['system', '/ui/system?tab=Settings']
    ]) {
      await shellPage.goto(`http://127.0.0.1:${uiPort}${path}`)
      await shellPage.waitForSelector('.app-main', { timeout: 15000 })
      if (name === 'system') await shellPage.waitForSelector('[data-test="instance-settings-form"]', { timeout: 15000 })
      routeGeometry[name] = await shellPage.evaluate(() => {
        const rect = (element) => {
          const box = element.getBoundingClientRect()
          return { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
        }
        const main = document.querySelector('.app-main')
        const rail = document.querySelector('.rail')
        const card = document.querySelector('.account-card')
        const version = document.querySelector('.rail-footer-version')
        const header = document.querySelector('header, .topbar')
        const footer = document.querySelector('.rail-footer')
        return {
          header: !!header,
          main: rect(main),
          rail: rect(rail),
          card: rect(card),
          version: rect(version),
          footer: rect(footer),
          statusNodes: document.querySelectorAll('.rail-footer-status, .rail-footer .dot').length,
          footerText: (footer?.innerText || '').replace(/\s+/g, ' ').trim(),
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth
        }
      })
    }
    await shellPage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=Settings`)
    await shellPage.waitForSelector('[data-test="instance-settings-form"]', { timeout: 15000 })
    const desktopBeforeScroll = await shellPage.evaluate(() => {
      const main = document.querySelector('.app-main')
      const footer = document.querySelector('.rail-footer')
      const rect = (element) => {
        const box = element.getBoundingClientRect()
        return { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
      }
      return {
        mainScrollTop: main.scrollTop,
        mainScrollHeight: main.scrollHeight,
        mainClientHeight: main.clientHeight,
        windowScrollY: window.scrollY,
        footer: rect(footer)
      }
    })
    const desktopAfterScroll = await shellPage.evaluate(() => {
      const main = document.querySelector('.app-main')
      main.scrollTop = 220
      const footer = document.querySelector('.rail-footer')
      const box = footer.getBoundingClientRect()
      return {
        mainScrollTop: main.scrollTop,
        windowScrollY: window.scrollY,
        footer: { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
      }
    })
    shellAcceptance.desktop.routeGeometry = routeGeometry
    shellAcceptance.desktop.scroll = { before: desktopBeforeScroll, after: desktopAfterScroll }

    await shellPage.setViewportSize({ width: 1181, height: 1000 })
    await shellPage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await shellPage.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
    shellAcceptance.desktop.wideEdge = await shellPage.evaluate(() => {
      const rect = (element) => {
        const box = element.getBoundingClientRect()
        return { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
      }
      const rail = document.querySelector('.rail')
      const main = document.querySelector('.app-main')
      const card = document.querySelector('.account-card')
      const version = document.querySelector('.rail-footer-version')
      const toggle = document.querySelector('.nav-toggle')
      return {
        rail: rect(rail),
        main: rect(main),
        card: rect(card),
        version: rect(version),
        toggleDisplay: toggle ? getComputedStyle(toggle).display : '',
        brandWordDisplay: getComputedStyle(document.querySelector('.brand-word')).display,
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth
      }
    })
  } finally {
    await shellContext.close()
  }

  // Compact rail with a long mixed-case username.
  const longUsername = 'LongMixedCaseUser'
  await mockFetch('/__user-fixture', { action: 'remove', username: longUsername })
  await mockFetch('/__user-fixture', { action: 'add', username: longUsername, role: 'user' })
  const compactContext = await browser.newContext()
  try {
    const compactPage = await compactContext.newPage()
    watchAcceptancePage(compactPage, 'compact')
    await loginUi(compactPage, longUsername, 'Synthetic-Long-2026!')
    const widths = {}
    for (const width of [1180, 900, 821]) {
      await compactPage.setViewportSize({ width, height: 900 })
      await compactPage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
      await compactPage.waitForSelector('.rail', { timeout: 15000 })
      const beforeFocus = await compactPage.evaluate(() => {
        const rect = (element) => {
          const box = element.getBoundingClientRect()
          return { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
        }
        const rail = document.querySelector('.rail')
        const card = document.querySelector('.account-card')
        const logout = card?.querySelector('button[aria-label="Log out"]')
        const version = document.querySelector('.rail-footer-version')
        const identity = document.querySelector('.account-identity')
        const toggle = document.querySelector('.nav-toggle')
        return {
          rail: rect(rail),
          card: rect(card),
          logout: rect(logout),
          version: rect(version),
          brandWordDisplay: getComputedStyle(document.querySelector('.brand-word')).display,
          accountTextDisplay: getComputedStyle(document.querySelector('.account-text')).display,
          avatarDisplay: getComputedStyle(document.querySelector('.account-avatar')).display,
          identityTabIndex: identity?.tabIndex,
          identityLabel: identity?.getAttribute('aria-label') || '',
          identityTitle: identity?.getAttribute('title') || '',
          linkLabels: [...document.querySelectorAll('.rail-link')].map((link) => link.getAttribute('aria-label') || ''),
          toggleDisplay: toggle ? getComputedStyle(toggle).display : '',
          railScrollWidth: rail?.scrollWidth || 0,
          railClientWidth: rail?.clientWidth || 0,
          pageScrollWidth: document.documentElement.scrollWidth,
          pageClientWidth: document.documentElement.clientWidth
        }
      })
      await compactPage.locator('.rail-link').last().focus()
      await compactPage.keyboard.press('Tab')
      const focusEvidence = await compactPage.evaluate(() => {
        const active = document.activeElement
        const tooltip = active?.querySelector?.('.account-tooltip')
        const box = tooltip?.getBoundingClientRect()
        return {
          activeClass: active?.className || '',
          activeLabel: active?.getAttribute('aria-label') || '',
          tooltipText: (tooltip?.textContent || '').trim(),
          tooltipDisplay: tooltip ? getComputedStyle(tooltip).display : '',
          tooltipBox: box ? { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height } : null,
          viewport: { width: innerWidth, height: innerHeight }
        }
      })
      widths[width] = { beforeFocus, focusEvidence }
    }
    shellAcceptance.compact.widths = widths
    // Logout works from the compact account card via keyboard.
    await compactPage.locator('.rail-link').last().focus()
    await compactPage.keyboard.press('Tab')
    await compactPage.keyboard.press('Tab')
    const compactLogoutFocus = await compactPage.evaluate(
      () => document.activeElement?.getAttribute('aria-label') || document.activeElement?.className || ''
    )
    await compactPage.keyboard.press('Enter')
    await compactPage.waitForURL('**/ui/login')
    shellAcceptance.compact.logout = {
      focused: compactLogoutFocus,
      landedOnLogin: new URL(compactPage.url()).pathname === '/ui/login'
    }
  } finally {
    await compactContext.close()
    await mockFetch('/__user-fixture', { action: 'remove', username: longUsername })
  }

  // Mobile drawer behavior, resize across the breakpoint and mobile logout.
  const mobileContext = await browser.newContext()
  const mobileWidths = {}
  try {
    const mobilePage = await mobileContext.newPage()
    watchAcceptancePage(mobilePage, 'mobile')
    await loginUi(mobilePage, 'admin')
    for (const [width, height] of [[820, 900], [768, 900], [390, 844]]) {
      await mobilePage.setViewportSize({ width, height })
      await mobilePage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
      await mobilePage.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
      const closed = await mobilePage.evaluate(() => {
        const toggle = document.querySelector('.nav-toggle')
        const rail = document.querySelector('.rail')
        const box = toggle.getBoundingClientRect()
        return {
          toggleVisible: box.width > 0 && box.height > 0 && getComputedStyle(toggle).display !== 'none',
          toggleLabel: toggle.getAttribute('aria-label'),
          toggleControls: toggle.getAttribute('aria-controls'),
          expanded: toggle.getAttribute('aria-expanded'),
          railVisibility: getComputedStyle(rail).visibility,
          scrim: document.querySelectorAll('.nav-scrim').length,
          toggleBox: { left: box.left, top: box.top, right: box.right, bottom: box.bottom }
        }
      })
      await mobilePage.evaluate(() => document.activeElement?.blur?.())
      const tabTargets = []
      for (let index = 0; index < 6; index += 1) {
        await mobilePage.keyboard.press('Tab')
        tabTargets.push(await mobilePage.evaluate(() => !!document.activeElement?.closest?.('#primary-nav')))
      }
      await mobilePage.locator('.nav-toggle').click()
      await mobilePage.waitForSelector('#primary-nav.rail-open')
      await mobilePage.waitForFunction(
        () => Math.abs(document.querySelector('#primary-nav').getBoundingClientRect().left) <= 1,
        null,
        { timeout: 3000 }
      )
      const opened = await mobilePage.evaluate(() => {
        const rect = (element) => {
          const box = element.getBoundingClientRect()
          return { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
        }
        const rail = document.querySelector('#primary-nav')
        const scrim = document.querySelector('.nav-scrim')
        const toggle = document.querySelector('.nav-toggle')
        const card = document.querySelector('.account-card')
        const username = document.querySelector('.account-username')
        const toggleBox = toggle.getBoundingClientRect()
        return {
          rail: rect(rail),
          scrim: rect(scrim),
          toggleVisible: toggleBox.width > 0 && toggleBox.height > 0 && getComputedStyle(toggle).display !== 'none',
          card: rect(card),
          usernameDisplay: getComputedStyle(username).display,
          username: username.textContent.trim(),
          activeRole: document.activeElement?.className || '',
          activeText: (document.activeElement?.textContent || '').trim(),
          logoutVisible: !!card.querySelector('button[aria-label="Log out"]')?.getClientRects().length
        }
      })
      const firstLinkFocused = await mobilePage.evaluate(
        () => document.activeElement?.matches?.('#primary-nav .rail-link') === true
          && (document.activeElement?.textContent || '').trim() === 'Labs'
      )
      const waitDrawerClosed = async () => mobilePage.waitForFunction(
        () => !document.querySelector('#primary-nav.rail-open')
          && !document.querySelector('.nav-scrim')
          && document.activeElement?.classList?.contains('nav-toggle') === true,
        null,
        { timeout: 5000 }
      )
      await mobilePage.keyboard.press('Escape')
      await waitDrawerClosed()
      const escapeFocus = await mobilePage.evaluate(
        () => document.activeElement?.classList?.contains('nav-toggle') === true
          && document.querySelectorAll('.nav-scrim').length === 0
      )
      await mobilePage.locator('.nav-toggle').click()
      await mobilePage.waitForSelector('#primary-nav.rail-open')
      await mobilePage.mouse.click(width - 6, height - 6)
      await waitDrawerClosed()
      const scrimFocus = await mobilePage.evaluate(
        () => document.activeElement?.classList?.contains('nav-toggle') === true
          && document.querySelectorAll('.nav-scrim').length === 0
      )
      await mobilePage.locator('.nav-toggle').click()
      await mobilePage.waitForSelector('#primary-nav.rail-open')
      await mobilePage.locator('#primary-nav').getByRole('link', { name: 'Appliances', exact: true }).click()
      await mobilePage.waitForURL('**/ui/appliances')
      await waitDrawerClosed()
      const routeFocus = await mobilePage.evaluate(
        () => document.querySelectorAll('#primary-nav.rail-open, .nav-scrim').length === 0
          && document.activeElement?.classList?.contains('nav-toggle') === true
      )
      mobileWidths[width] = { closed, tabTargets, opened, firstLinkFocused, escapeFocus, scrimFocus, routeFocus }
    }
    // Resizing across the mobile breakpoint closes the open drawer and scrim.
    await mobilePage.setViewportSize({ width: 390, height: 844 })
    await mobilePage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await mobilePage.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
    await mobilePage.locator('.nav-toggle').click()
    await mobilePage.waitForSelector('#primary-nav.rail-open')
    await mobilePage.setViewportSize({ width: 900, height: 900 })
    await mobilePage.waitForFunction(
      () => !document.querySelector('#primary-nav.rail-open') && !document.querySelector('.nav-scrim'),
      null,
      { timeout: 5000 }
    )
    const resizeAcross = await mobilePage.evaluate(() => ({
      drawerOpen: !!document.querySelector('#primary-nav.rail-open'),
      scrim: document.querySelectorAll('.nav-scrim').length,
      toggleDisplay: getComputedStyle(document.querySelector('.nav-toggle')).display,
      focusedToggle: document.activeElement?.classList?.contains('nav-toggle') === true
    }))
    // Short landscape viewport keeps the drawer usable and the footer reachable.
    await mobilePage.setViewportSize({ width: 768, height: 390 })
    await mobilePage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await mobilePage.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
    await mobilePage.locator('.nav-toggle').click()
    await mobilePage.waitForSelector('#primary-nav.rail-open')
    await mobilePage.waitForFunction(
      () => Math.abs(document.querySelector('#primary-nav').getBoundingClientRect().left) <= 1,
      null,
      { timeout: 3000 }
    )
    const landscape = await mobilePage.evaluate(() => {
      const rail = document.querySelector('#primary-nav')
      rail.scrollTop = rail.scrollHeight
      const card = document.querySelector('.account-card')
      const version = document.querySelector('.rail-footer-version')
      const logout = card.querySelector('button[aria-label="Log out"]')
      const rect = (element) => {
        const box = element.getBoundingClientRect()
        return { left: box.left, top: box.top, right: box.right, bottom: box.bottom, width: box.width, height: box.height }
      }
      return {
        railScrollHeight: rail.scrollHeight,
        railClientHeight: rail.clientHeight,
        card: rect(card),
        version: rect(version),
        logout: rect(logout),
        viewport: { width: innerWidth, height: innerHeight },
        pageScrollWidth: document.documentElement.scrollWidth,
        pageClientWidth: document.documentElement.clientWidth
      }
    })
    await mobilePage.keyboard.press('Escape')
    // Mobile logout, protected redirect, and bare login/setup shell.
    await mobilePage.setViewportSize({ width: 390, height: 844 })
    await mobilePage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await mobilePage.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
    await mobilePage.locator('.nav-toggle').click()
    await mobilePage.waitForSelector('#primary-nav.rail-open')
    await mobilePage.locator('.account-card button[aria-label="Log out"]').click()
    await mobilePage.waitForURL('**/ui/login')
    const loginShell = await mobilePage.evaluate(() => ({
      rail: document.querySelectorAll('.rail').length,
      toggle: document.querySelectorAll('.nav-toggle').length,
      card: document.querySelectorAll('.account-card').length
    }))
    await mobilePage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=Settings`)
    await mobilePage.waitForURL((url) => url.pathname === '/ui/login', { timeout: 10000 })
    const protectedNext = new URL(mobilePage.url()).searchParams.get('next') || ''
    await mobilePage.goto(`http://127.0.0.1:${uiPort}/ui/setup`)
    await mobilePage.waitForSelector('.auth-shell', { timeout: 10000 })
    const setupShell = await mobilePage.evaluate(() => ({
      rail: document.querySelectorAll('.rail').length,
      toggle: document.querySelectorAll('.nav-toggle').length,
      card: document.querySelectorAll('.account-card').length
    }))
    shellAcceptance.mobile = {
      widths: mobileWidths,
      resizeAcross,
      landscape,
      logout: { loginShell, protectedNext, setupShell }
    }
  } finally {
    await mobileContext.close()
  }

  // Admin Settings integration, AI save/clear/loading/error/disabled states,
  // bookmark and named-route handling, generation shortcut and editor dialog.
  await mockFetch('/__ai', {
    fail_load: false,
    ai_enabled: true,
    mcp_enabled: true,
    reset_users: true
  })
  const adminContext = await browser.newContext()
  try {
    const adminPage = await adminContext.newPage()
    watchAcceptancePage(adminPage, 'admin-ai')
    await loginUi(adminPage, 'admin')
    await adminPage.setViewportSize({ width: 1440, height: 1000 })
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=Settings`)
    await adminPage.waitForSelector('[data-test="instance-settings-form"]', { timeout: 15000 })
    const sectionOrder = await adminPage.evaluate(() => {
      const panel = document.querySelector('.settings-panel:not(.ai-mcp-panel)')
      return [...panel.querySelectorAll('.account-block, [data-test="instance-settings-form"]')].map((element) => {
        if (element.matches('[data-test="instance-settings-form"]')) return 'instance'
        if (element.classList.contains('maintenance-block')) return 'maintenance'
        return 'account'
      })
    })
    const separateAi = await adminPage.evaluate(() => ({
      tabVisible: [...document.querySelectorAll('[role="tab"]')].some((tab) => tab.textContent.trim() === 'AI & MCP'),
      aiInsideSettings: !!document.querySelector('.settings-panel:not(.ai-mcp-panel) #ai-mcp')
    }))
    await adminPage.getByRole('tab', { name: 'AI & MCP', exact: true }).click()
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    const fieldsetWidths = await adminPage.evaluate(() => {
      const panel = document.querySelector('.ai-mcp-panel').getBoundingClientRect()
      return [...document.querySelectorAll('#ai-mcp fieldset')].map((fieldset) => {
        const box = fieldset.getBoundingClientRect()
        return { left: box.left, right: box.right, width: box.width, panelRight: panel.right, panelLeft: panel.left }
      })
    })
    const stateBeforeAiSave = await readMockState()
    const syntheticAiSecret = 'tl_e2e_synthetic_token_123'
    await adminPage.locator('#ai-mcp input[aria-label="Model"]').fill('e2e-model')
    await adminPage.locator('#ai-mcp input[aria-label="MCP API token"]').fill(syntheticAiSecret)
    await adminPage.getByRole('button', { name: 'Save AI settings' }).click()
    await adminPage.waitForFunction(
      () => /AI settings saved/i.test(document.querySelector('#ai-mcp .ai-settings-panel')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const stateAfterAiSave = await waitForMockState(
      (state) => state.aiSettingsPuts > stateBeforeAiSave.aiSettingsPuts
    )
    const saveEvidence = {
      tokenCleared: (await adminPage.locator('#ai-mcp input[aria-label="MCP API token"]').inputValue()) === '',
      secretInDom: (await adminPage.content()).includes(syntheticAiSecret),
      aiSettingsPuts: stateAfterAiSave.aiSettingsPuts - stateBeforeAiSave.aiSettingsPuts,
      systemSettingsPuts: stateAfterAiSave.systemSettingsPuts - stateBeforeAiSave.systemSettingsPuts
    }
    await adminPage.locator('[data-test="test-mcp"]').click()
    await adminPage.locator('[data-test="test-model"]').click()
    await adminPage.waitForFunction(
      () => {
        const text = document.querySelector('#ai-mcp .ai-test-results')?.textContent || ''
        return text.includes('MCP: MCP connection succeeded.') && text.includes('Model: Model connection succeeded.')
      },
      null,
      { timeout: 10000 }
    )
    const stateAfterTests = await readMockState()
    saveEvidence.aiTestRequests = stateAfterTests.aiTestRequests
    saveEvidence.systemSettingsPutsAfterTests = stateAfterTests.systemSettingsPuts - stateBeforeAiSave.systemSettingsPuts

    // Unsaved credentials disappear when leaving and re-entering Settings.
    const unsavedSecret = 'tl_e2e_unsaved_secret_456'
    await adminPage.locator('#ai-mcp input[aria-label="MCP API token"]').fill(unsavedSecret)
    await adminPage.getByRole('tab', { name: 'Host', exact: true }).click()
    await adminPage.waitForFunction(() => !location.hash && new URL(location.href).searchParams.get('tab') === 'Host')
    await adminPage.getByRole('tab', { name: 'AI & MCP', exact: true }).click()
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 10000 })
    const unsavedSecretCleared = {
      tokenEmpty: (await adminPage.locator('#ai-mcp input[aria-label="MCP API token"]').inputValue()) === '',
      secretInDom: (await adminPage.content()).includes(unsavedSecret),
      hashCleared: new URL(adminPage.url()).hash === ''
    }

    // Direct bookmark redirect, refresh, visible focused heading and tab change.
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/ai-settings?from=bookmark&tab=Host`)
    await adminPage.waitForURL((url) => url.pathname === '/ui/system'
      && url.searchParams.get('tab') === 'AI & MCP'
      && url.searchParams.get('from') === 'bookmark'
      && url.hash === '', { timeout: 10000 })
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    const headingFocused = async () => adminPage.waitForFunction(
      () => {
        const heading = document.querySelector('#ai-mcp h2')
        if (!heading || document.activeElement !== heading) return false
        const box = heading.getBoundingClientRect()
        return box.width > 0 && box.height > 0 && box.top >= 0 && box.left >= 0
          && box.top < window.innerHeight && box.bottom <= window.innerHeight + 1
      },
      null,
      { timeout: 8000 }
    )
    await headingFocused()
    const redirectUrl = adminPage.url()
    await sleep(400)
    const redirectStable = adminPage.url() === redirectUrl
    await adminPage.reload()
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    await headingFocused()
    const refreshedHeading = await adminPage.evaluate(() => ({
      hash: location.hash,
      tab: new URL(location.href).searchParams.get('tab'),
      focusedId: document.activeElement?.id || ''
    }))
    await adminPage.getByRole('tab', { name: 'Host', exact: true }).click()
    await adminPage.waitForFunction(() => !location.hash && new URL(location.href).searchParams.get('tab') === 'Host')
    await adminPage.getByRole('tab', { name: 'AI & MCP', exact: true }).click()
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 10000 })
    const ordinarySettings = await adminPage.evaluate(() => ({
      hash: location.hash,
      tab: new URL(location.href).searchParams.get('tab'),
      focusedHeading: document.activeElement?.id === 'ai-mcp-title'
    }))

    // Failed AI load leaves the rest of Settings usable and retry recovers.
    await mockFetch('/__ai', { fail_load: true })
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=AI%20%26%20MCP`)
    await adminPage.waitForFunction(
      () => /AI settings are temporarily unavailable/.test(document.querySelector('#ai-mcp [role="alert"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const failedLoad = await adminPage.evaluate(() => ({
      alert: document.querySelector('#ai-mcp [role="alert"]')?.textContent || '',
      account: !!document.querySelector('.account-block h2')?.textContent.includes('Account'),
      instanceForm: !!document.querySelector('[data-test="instance-settings-form"]'),
      passwordButton: !!document.querySelector('.account-block button'),
      retryButton: [...document.querySelectorAll('#ai-mcp button')].some((button) => button.textContent.trim() === 'Retry')
    }))
    await mockFetch('/__ai', { fail_load: false })
    await adminPage.locator('#ai-mcp').getByRole('button', { name: 'Retry' }).click()
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 10000 })

    // Disabled feature messages remain clear and the admin runtime switch
    // updates the effective state without a config edit or service reload.
    await mockFetch('/__ai', { ai_enabled: false, mcp_enabled: false })
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=AI%20%26%20MCP`)
    await adminPage.waitForFunction(
      () => {
        const text = document.querySelector('#ai-mcp')?.textContent || ''
        return text.includes('The AI assistant is disabled')
          && text.includes('MCP is disabled on this server')
      },
      null,
      { timeout: 10000 }
    )
    const disabledMessages = (await adminPage.locator('#ai-mcp').innerText()).replace(/\s+/g, ' ').trim()
    const runtimePanelVisible = await adminPage.locator('[data-test="ai-runtime-panel"]').isVisible()
    const runtimeStateBefore = (await adminPage.locator('[data-test="ai-runtime-state"]').innerText()).trim()
    const runtimeToggle = adminPage.locator('[data-test="ai-runtime-toggle"]')
    const runtimeCheckedBefore = await runtimeToggle.isChecked()
    const runtimeStateBeforeToggle = await readMockState()
    await mockFetch('/__ai', { ai_runtime_fail: true })
    await runtimeToggle.click()
    await adminPage.waitForFunction(
      () => /AI runtime update failed/i.test(document.querySelector('[data-test="ai-runtime-error"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const runtimeError = (await adminPage.locator('[data-test="ai-runtime-error"]').innerText()).trim()
    const runtimeStateAfterError = (await adminPage.locator('[data-test="ai-runtime-state"]').innerText()).trim()
    const runtimeCheckedAfterError = await runtimeToggle.isChecked()
    const runtimeStateAfterErrorMock = await readMockState()
    await mockFetch('/__ai', { ai_runtime_fail: false })
    await runtimeToggle.click()
    await adminPage.waitForFunction(
      () => document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() === 'On',
      null,
      { timeout: 10000 }
    )
    const runtimeStateAfterToggle = (await adminPage.locator('[data-test="ai-runtime-state"]').innerText()).trim()
    const runtimeCheckedAfterToggle = await runtimeToggle.isChecked()
    const runtimeStateAfterToggleMock = await readMockState()
    const runtimeEvidence = {
      panelVisible: runtimePanelVisible,
      stateBefore: runtimeStateBefore,
      checkedBefore: runtimeCheckedBefore,
      error: runtimeError,
      stateAfterError: runtimeStateAfterError,
      checkedAfterError: runtimeCheckedAfterError,
      noUpdateOnError: runtimeStateAfterErrorMock.aiRuntimeUpdates === runtimeStateBeforeToggle.aiRuntimeUpdates,
      stateAfterToggle: runtimeStateAfterToggle,
      checkedAfterToggle: runtimeCheckedAfterToggle,
      updates: runtimeStateAfterToggleMock.aiRuntimeUpdates - runtimeStateBeforeToggle.aiRuntimeUpdates,
      lastRuntime: runtimeStateAfterToggleMock.aiLastRuntime
    }

    // Built-in automatic readiness reflects both effective AI and MCP gates
    // and updates in-place in both directions without discarding drafts.
    await mockFetch('/__ai', { ai_enabled: false, mcp_enabled: true, reset_users: true })
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=AI%20%26%20MCP`)
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    await adminPage.waitForFunction(
      () => /unavailable while the AI assistant is disabled/i.test(
        document.querySelector('[data-test="mcp-automatic-status"]')?.textContent || ''
      ),
      null,
      { timeout: 10000 }
    )
    const automaticGateBefore = await adminPage.evaluate(() => ({
      runtime: document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() || '',
      credential: document.querySelector('[data-test="mcp-credential-status"]')?.textContent?.trim() || '',
      badgeLive: document.querySelector('[data-test="mcp-credential-status"] .badge')?.classList.contains('live') === true,
      automatic: document.querySelector('[data-test="mcp-automatic-status"]')?.textContent?.trim() || ''
    }))
    await adminPage.locator('#ai-mcp input[aria-label="Model"]').fill('draft-e2e-model')
    await adminPage.locator('#ai-mcp input[aria-label="Provider API key"]').fill('sk_e2e_draft_guard')
    await adminPage.locator('[data-test="ai-runtime-toggle"]').click()
    await adminPage.waitForFunction(
      () => document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() === 'On'
        && /without creating a token/i.test(document.querySelector('[data-test="mcp-automatic-status"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const automaticGateOn = await adminPage.evaluate(() => ({
      runtime: document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() || '',
      credential: document.querySelector('[data-test="mcp-credential-status"]')?.textContent?.trim() || '',
      badgeLive: document.querySelector('[data-test="mcp-credential-status"] .badge')?.classList.contains('live') === true,
      automatic: document.querySelector('[data-test="mcp-automatic-status"]')?.textContent?.trim() || '',
      model: document.querySelector('#ai-mcp input[aria-label="Model"]')?.value || '',
      key: document.querySelector('#ai-mcp input[aria-label="Provider API key"]')?.value || ''
    }))
    await adminPage.locator('[data-test="ai-runtime-toggle"]').click()
    await adminPage.waitForFunction(
      () => document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() === 'Off'
        && /unavailable while the AI assistant is disabled/i.test(
          document.querySelector('[data-test="mcp-automatic-status"]')?.textContent || ''
        ),
      null,
      { timeout: 10000 }
    )
    const automaticGateAfter = await adminPage.evaluate(() => ({
      runtime: document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() || '',
      credential: document.querySelector('[data-test="mcp-credential-status"]')?.textContent?.trim() || '',
      badgeLive: document.querySelector('[data-test="mcp-credential-status"] .badge')?.classList.contains('live') === true,
      automatic: document.querySelector('[data-test="mcp-automatic-status"]')?.textContent?.trim() || '',
      model: document.querySelector('#ai-mcp input[aria-label="Model"]')?.value || '',
      key: document.querySelector('#ai-mcp input[aria-label="Provider API key"]')?.value || ''
    }))
    const automaticGateEvidence = {
      before: automaticGateBefore,
      on: automaticGateOn,
      after: automaticGateAfter
    }

    // Generation setup failure links to the same Settings section; tabs still work.
    await mockFetch('/__ai', { ai_enabled: true, mcp_enabled: true, reset_users: true })
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/labs`)
    await adminPage.waitForSelector('.lab-table tbody tr', { timeout: 15000 })
    await adminPage.locator('[data-test="open-generate-lab"]').click()
    await adminPage.waitForSelector('[data-test="generate-lab-dialog"]', { timeout: 10000 })
    await adminPage.waitForSelector('[data-test="generate-open-settings"]', { timeout: 10000 })
    await adminPage.locator('[data-test="generate-open-settings"]').click()
    await adminPage.waitForURL((url) => url.pathname === '/ui/system'
      && url.searchParams.get('tab') === 'AI & MCP'
      && url.hash === '', { timeout: 10000 })
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    await headingFocused()
    const shortcut = {
      dialogClosed: (await adminPage.locator('[data-test="generate-lab-dialog"]').count()) === 0,
      url: adminPage.url()
    }
    await adminPage.getByRole('tab', { name: 'Host', exact: true }).click()
    await adminPage.waitForFunction(() => !location.hash && new URL(location.href).searchParams.get('tab') === 'Host')
    await adminPage.getByRole('tab', { name: 'AI & MCP', exact: true }).click()
    await adminPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 10000 })
    shortcut.tabsAfter = await adminPage.evaluate(() => ({
      tab: new URL(location.href).searchParams.get('tab'),
      hash: location.hash
    }))

    // Editor remains bare and its in-place AI settings dialog still works.
    await adminPage.goto(`http://127.0.0.1:${uiPort}/ui/labs/lab1`)
    await adminPage.waitForSelector('.ed-topbar', { timeout: 15000 })
    await adminPage.waitForSelector('[data-test="open-assistant"]', { timeout: 15000 })
    const editorBare = await adminPage.evaluate(() => ({
      rail: document.querySelectorAll('.rail').length,
      toggle: document.querySelectorAll('.nav-toggle').length,
      card: document.querySelectorAll('.account-card').length,
      topbar: document.querySelectorAll('.ed-topbar').length
    }))
    await adminPage.locator('[data-test="open-assistant"]').click()
    await adminPage.waitForSelector('#ai-assistant-drawer', { timeout: 10000 })
    await adminPage.locator('[data-test="assistant-open-settings"]').click()
    await adminPage.waitForSelector('.ai-settings-dialog', { timeout: 10000 })
    await adminPage.waitForSelector('.ai-settings-dialog .ai-settings-form', { timeout: 10000 })
    const editorDialog = await adminPage.evaluate(() => ({
      path: location.pathname,
      dialogOpen: !!document.querySelector('.ai-settings-dialog'),
      form: !!document.querySelector('.ai-settings-dialog .ai-settings-form'),
      manageButton: !!document.querySelector('.ai-settings-dialog [data-test="open-provider-manager"]')
    }))
    await adminPage.keyboard.press('Escape')
    await adminPage.waitForFunction(() => !document.querySelector('.ai-settings-dialog'), null, { timeout: 5000 })
    editorDialog.dialogClosed = (await adminPage.locator('.ai-settings-dialog').count()) === 0
    editorDialog.drawerKept = (await adminPage.locator('#ai-assistant-drawer').count()) === 1

    // Assistant answers render as safe Markdown with plain user text,
    // truthful truncation notes and a >=1/3 viewport drawer on desktop/wide
    // viewports (near-full width on mobile) without horizontal overflow.
    const assistantMarkdown = [
      '## Topology summary',
      '',
      'R1 is **connected** to `Net-1` at saved revision 3.',
      '',
      '- Observation: one link',
      '- Suggestion: inspect redundancy',
      '',
      '1. First step',
      '2. Second step',
      '',
      '```text',
      'R1 eth0 -> Net-1',
      '```',
      '',
      'Literal <script>alert(1)</script> and ![remote image](https://images.example.test/pic.png) and [unsafe](javascript:alert(1)) stay text.',
      '',
      'See [TeraLab docs](https://example.test/docs).'
    ].join('\n')
    await mockFetch('/__ai', {
      assistant_answer: assistantMarkdown,
      assistant_truncated: true,
      assistant_truncation_reason: 'provider_length'
    })
    const assistantUserText = 'Show **plain** [user](https://example.test) text'
    await adminPage.locator('textarea[aria-label="Follow-up question"]').fill(assistantUserText)
    await adminPage.locator('.ai-followup button[type="submit"]').click()
    await adminPage.waitForSelector('.ai-message.assistant [data-test="assistant-markdown"]', { timeout: 10000 })
    await adminPage.waitForSelector('[data-test="assistant-truncated-note"]', { timeout: 10000 })
    const assistantRendered = await adminPage.evaluate(() => {
      const markdown = document.querySelector('.ai-message.assistant [data-test="assistant-markdown"]')
      const user = document.querySelector('.ai-message.user .ai-message-text')
      const note = document.querySelector('[data-test="assistant-truncated-note"]')
      return {
        headingText: markdown?.querySelector('h4')?.textContent?.trim() || '',
        strongText: markdown?.querySelector('strong')?.textContent?.trim() || '',
        inlineCode: markdown?.querySelector('code.ai-md-inline-code')?.textContent?.trim() || '',
        codeBlock: markdown?.querySelector('pre.ai-md-code code')?.textContent?.trim() || '',
        unorderedCount: markdown?.querySelectorAll('ul.ai-md-list li').length || 0,
        orderedCount: markdown?.querySelectorAll('ol.ai-md-list li').length || 0,
        linkHref: markdown?.querySelector('a')?.getAttribute('href') || '',
        linkRel: markdown?.querySelector('a')?.getAttribute('rel') || '',
        scriptCount: document.querySelectorAll('.ai-message.assistant script').length,
        imageCount: document.querySelectorAll('.ai-message.assistant img').length,
        unsafeLinkCount: [...(markdown?.querySelectorAll('a') || [])]
          .filter((anchor) => !/^https?:\/\//i.test(anchor.getAttribute('href') || '')).length,
        assistantText: markdown?.textContent || '',
        userText: user?.textContent?.trim() || '',
        userMarkupCount: user?.querySelectorAll('strong, a, code').length || 0,
        noteText: note?.textContent?.trim() || '',
        noteReason: note?.getAttribute('data-reason') || '',
        assistantMessageCount: document.querySelectorAll('.ai-message.assistant').length,
        userMessageCount: document.querySelectorAll('.ai-message.user').length
      }
    })
    const measureAssistantDrawer = () => adminPage.evaluate(() => {
      const drawer = document.querySelector('#ai-assistant-drawer')
      const rect = drawer?.getBoundingClientRect()
      const root = document.documentElement
      return {
        viewport: { width: window.innerWidth, height: window.innerHeight },
        width: rect?.width || 0,
        left: rect?.left || 0,
        right: rect?.right || 0,
        top: rect?.top || 0,
        bottom: rect?.bottom || 0,
        pageScrollWidth: root.scrollWidth,
        pageClientWidth: root.clientWidth,
        editorPresent: Boolean(document.querySelector('.editor')),
        topbarPresent: Boolean(document.querySelector('.ed-topbar'))
      }
    })
    const assistantDrawerDesktop = await measureAssistantDrawer()
    await adminPage.setViewportSize({ width: 2560, height: 1440 })
    await adminPage.waitForFunction(() => window.innerWidth === 2560 && document.querySelector('#ai-assistant-drawer'), null, { timeout: 10000 })
    const assistantDrawerWide = await measureAssistantDrawer()
    await adminPage.setViewportSize({ width: 390, height: 844 })
    await adminPage.waitForFunction(() => window.innerWidth === 390 && document.querySelector('#ai-assistant-drawer'), null, { timeout: 10000 })
    const assistantDrawerMobile = await measureAssistantDrawer()
    await adminPage.setViewportSize({ width: 1440, height: 1000 })
    await adminPage.waitForFunction(() => window.innerWidth === 1440 && document.querySelector('#ai-assistant-drawer'), null, { timeout: 10000 })
    const assistantMockState = await readMockState()
    const editorAssistant = {
      rendered: assistantRendered,
      expectedUserText: assistantUserText,
      drawer: {
        desktop: assistantDrawerDesktop,
        wide: assistantDrawerWide,
        mobile: assistantDrawerMobile
      },
      requests: assistantMockState.aiAssistantRequests || []
    }

    shellAcceptance.adminSettings = {
      sectionOrder,
      separateAi,
      fieldsetWidths,
      save: saveEvidence,
      unsavedSecretCleared,
      redirectUrl,
      redirectStable,
      refreshedHeading,
      ordinarySettings,
      failedLoad,
      disabledMessages: disabledMessages.slice(0, 1200),
      runtime: runtimeEvidence,
      automaticGate: automaticGateEvidence,
      shortcut
    }
    shellAcceptance.editor = { bare: editorBare, dialog: editorDialog, assistant: editorAssistant }
  } finally {
    await adminContext.close()
  }

  // Administrator shared-provider setup: add -> load -> select -> save -> test,
  // manual fallback on failure, switching/stale suppression and safe removal.
  await mockFetch('/__ai', {
    fail_load: false,
    ai_enabled: true,
    mcp_enabled: true,
    reset_users: true,
    discover_fail: false,
    discover_empty: false,
    discover_delay_scenario: 'none'
  })
  const providerContext = await browser.newContext()
  try {
    const providerPage = await providerContext.newPage()
    watchAcceptancePage(providerPage, 'provider-ai')
    await loginUi(providerPage, 'admin')
    await providerPage.setViewportSize({ width: 1440, height: 1000 })
    await providerPage.goto(`http://127.0.0.1:${uiPort}/ui/system?tab=AI%20%26%20MCP`)
    await providerPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    const tokenShortcutHref = await providerPage.locator('#ai-mcp [data-test="mcp-token-shortcut"]').getAttribute('href')
    const managerButton = providerPage.locator('[data-test="open-provider-manager"]')
    const managerVisible = await managerButton.isVisible()
    await managerButton.click()
    await providerPage.waitForSelector('[data-test="open-add-provider"]', { timeout: 10000 })
    const dialog = providerPage.locator('[data-test="provider-manager-dialog"]')
    const modalFocused = await providerPage.evaluate(() => document.activeElement?.id === 'ai-provider-manager-title')
    // Real keyboard focus trap: Shift+Tab from the initially focused heading
    // wraps to the last control, Tab wraps back to first, Escape closes and
    // restores focus to the Manage providers trigger.
    await providerPage.keyboard.press('Shift+Tab')
    const shiftTabWrapped = await providerPage.evaluate(() => {
      const modal = document.querySelector('[data-test="provider-manager-dialog"]')
      const items = modal ? [...modal.querySelectorAll(
        'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'
      )] : []
      return { inside: !!modal?.contains(document.activeElement), last: document.activeElement === items.at(-1) }
    })
    await providerPage.keyboard.press('Tab')
    const tabWrapped = await providerPage.evaluate(() => {
      const modal = document.querySelector('[data-test="provider-manager-dialog"]')
      const items = modal ? [...modal.querySelectorAll(
        'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'
      )] : []
      return { inside: !!modal?.contains(document.activeElement), first: document.activeElement === items[0] }
    })
    await providerPage.keyboard.press('Escape')
    await providerPage.waitForFunction(() => !document.querySelector('[data-test="provider-manager-dialog"]'), null, { timeout: 5000 })
    const escapeRestoredFocus = await providerPage.evaluate(
      () => document.activeElement?.getAttribute('data-test') === 'open-provider-manager'
    )
    const keyboardTrap = { modalFocused, shiftTabWrapped, tabWrapped, escapeRestoredFocus }
    await managerButton.click()
    await providerPage.waitForSelector('[data-test="open-add-provider"]', { timeout: 10000 })
    const configProviderText = await dialog.locator('.ai-provider-item')
      .filter({ hasText: 'Local approved model' }).innerText()
    const addFormHiddenInitially = (await dialog.locator('[data-test="provider-manager-add-form"]').count()) === 0
    const addButton = dialog.locator('[data-test="open-add-provider"]')
    const addButtonLabel = (await addButton.innerText()).trim()
    await addButton.focus()
    await providerPage.keyboard.press('Space')
    await providerPage.waitForSelector('[data-test="provider-manager-add-form"]', { timeout: 5000 })
    const addUrlFocusedOnReveal = await providerPage.evaluate(
      () => document.activeElement?.getAttribute('aria-label') === 'New provider URL'
    )
    await dialog.locator('input[aria-label="New provider URL"]').fill('http://192.168.1.99:1234/v1')
    await dialog.locator('[data-test="cancel-add-provider"]').click()
    await providerPage.waitForFunction(
      () => !document.querySelector('[data-test="provider-manager-add-form"]'),
      null,
      { timeout: 5000 }
    )
    const cancelFocusReturned = await providerPage.evaluate(
      () => document.activeElement?.getAttribute('data-test') === 'open-add-provider'
    )
    await addButton.focus()
    await providerPage.keyboard.press('Enter')
    await providerPage.waitForSelector('[data-test="provider-manager-add-form"]', { timeout: 5000 })
    const addDraftCleared = (await dialog.locator('input[aria-label="New provider URL"]').inputValue()) === ''
    const addUrlFocusedOnEnterReveal = await providerPage.evaluate(
      () => document.activeElement?.getAttribute('aria-label') === 'New provider URL'
    )

    await dialog.locator('input[aria-label="New provider URL"]').fill('http://192.168.1.29:14444/v1')
    const addHttpWarning = (await dialog.locator('[data-test="add-http-warning"]').innerText()).replace(/\s+/g, ' ').trim()
    const lanConfirmation = (await dialog.locator('[data-test="lan-origin-confirmation"]').innerText()).replace(/\s+/g, ' ').trim()
    const addDisabledBeforeConfirm = await dialog.locator('[data-test="provider-manager-add-form"] button[type="submit"]').isDisabled()
    await dialog.locator('[data-test="confirm-lan-origin-checkbox"]').check()
    await dialog.locator('input[aria-label="New provider label"]').fill('E2E provider')
    await dialog.locator('[data-test="provider-manager-add-form"] button[type="submit"]').click()
    await providerPage.waitForFunction(
      () => /Added/i.test(document.querySelector('[data-test="provider-manager-message"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const addFormHiddenAfterAdd = (await dialog.locator('[data-test="provider-manager-add-form"]').count()) === 0
    const addButtonAfterAdd = (await dialog.locator('[data-test="open-add-provider"]').innerText()).trim()
    const providerListAfterAdd = (await dialog.locator('.ai-provider-item').allTextContents()).join(' | ')
    await dialog.locator('[data-test="close-provider-manager"]').click()
    await providerPage.waitForFunction(() => !document.querySelector('[data-test="provider-manager-dialog"]'), null, { timeout: 5000 })
    const focusRestored = await providerPage.evaluate(
      () => document.activeElement?.getAttribute('data-test') === 'open-provider-manager'
    )
    const selectedAfterAdd = await providerPage.locator('#ai-mcp select[aria-label="Model provider"]').inputValue()
    const selectedHttpWarning = (await providerPage.locator('[data-test="http-provider-warning"]').innerText()).replace(/\s+/g, ' ').trim()
    const transientSecret = 'sk_e2e_transient_provider_secret'
    await providerPage.locator('#ai-mcp input[aria-label="Provider API key"]').fill(transientSecret)
    await providerPage.locator('[data-test="load-models"]').click()
    await providerPage.waitForFunction(
      () => /Loaded/i.test(document.querySelector('[data-test="discovery-message"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    await providerPage.waitForSelector('#ai-model-listbox [role="option"]', { timeout: 5000 })
    const loadedOptions = await providerPage.locator('#ai-model-listbox [role="option"]').allTextContents()
    await providerPage.locator('#ai-model-listbox [role="option"]')
      .filter({ hasText: 'custom-1-model' }).click()
    const selectedModel = await providerPage.locator('#ai-mcp input[aria-label="Model"]').inputValue()
    await providerPage.getByRole('button', { name: 'Save AI settings' }).click()
    await providerPage.waitForFunction(
      () => /AI settings saved/i.test(document.querySelector('#ai-mcp .ai-settings-panel')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const afterWorkflowSave = await waitForMockState(
      (state) => state.aiLastSave?.model === 'custom-1-model'
    )
    await providerPage.locator('[data-test="test-model"]').click()
    await providerPage.waitForFunction(
      () => /Model: Model connection succeeded/.test(document.querySelector('#ai-mcp .ai-test-results')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const afterWorkflowTest = await readMockState()
    const workflow = {
      managerVisible,
      modalFocused,
      keyboardTrap,
      addFormHiddenInitially,
      addButtonLabel,
      addUrlFocusedOnReveal,
      cancelFocusReturned,
      addDraftCleared,
      addUrlFocusedOnEnterReveal,
      addFormHiddenAfterAdd,
      addButtonAfterAdd,
      configReadOnly: /config\/env · read-only/i.test(configProviderText),
      tokenShortcutHref,
      addHttpWarning,
      lanConfirmation,
      addDisabledBeforeConfirm,
      addState: afterWorkflowSave.aiLastProviderAdd,
      providerListAfterAdd,
      focusRestored,
      selectedAfterAdd,
      selectedHttpWarning,
      loadedOptions,
      selectedModel,
      providerCreates: afterWorkflowSave.aiProviderCreates,
      lastSave: afterWorkflowSave.aiLastSave,
      keyClearedAfterSave: (await providerPage.locator('#ai-mcp input[aria-label="Provider API key"]').inputValue()) === '',
      secretInDom: (await providerPage.content()).includes(transientSecret),
      modelTestRecorded: afterWorkflowTest.aiTestRequests.includes('model')
    }

    // Manual entry remains available when discovery fails.
    await mockFetch('/__ai', { discover_fail: true })
    await providerPage.locator('[data-test="load-models"]').click()
    await providerPage.waitForSelector('[data-test="discovery-error"]', { timeout: 10000 })
    const discoveryError = await providerPage.locator('[data-test="discovery-error"]').innerText()
    const manualEnabled = await providerPage.locator('#ai-mcp input[aria-label="Model"]').isEnabled()
    await providerPage.locator('#ai-mcp input[aria-label="Model"]').fill('manual-e2e-model')
    await providerPage.getByRole('button', { name: 'Save AI settings' }).click()
    const afterManualSave = await waitForMockState(
      (state) => state.aiLastSave?.model === 'manual-e2e-model'
    )
    const manual = {
      discoveryError: discoveryError.slice(0, 160),
      manualEnabled,
      savedModel: afterManualSave.aiLastSave.model
    }

    // Switching provider clears the unsaved key and suppresses the stale response.
    await mockFetch('/__ai', { discover_fail: false, discover_delay_scenario: 'none' })
    await providerPage.locator('[data-test="open-provider-manager"]').click()
    await providerPage.waitForSelector('[data-test="open-add-provider"]', { timeout: 10000 })
    const secondDialog = providerPage.locator('[data-test="provider-manager-dialog"]')
    await secondDialog.locator('[data-test="open-add-provider"]').click()
    await providerPage.waitForSelector('[data-test="provider-manager-add-form"]', { timeout: 5000 })
    await secondDialog.locator('input[aria-label="New provider URL"]').fill('https://second.example/v1')
    await secondDialog.locator('input[aria-label="New provider label"]').fill('E2E second')
    await secondDialog.locator('[data-test="provider-manager-add-form"] button[type="submit"]').click()
    await providerPage.waitForFunction(
      () => /Added/i.test(document.querySelector('[data-test="provider-manager-message"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    await secondDialog.locator('[data-test="close-provider-manager"]').click()
    await providerPage.waitForFunction(() => !document.querySelector('[data-test="provider-manager-dialog"]'), null, { timeout: 5000 })
    await providerPage.waitForFunction(
      () => document.querySelector('#ai-mcp select[aria-label="Model provider"]')?.value === 'custom-2',
      null,
      { timeout: 10000 }
    )
    await providerPage.locator('#ai-mcp input[aria-label="Provider API key"]').fill('sk_e2e_switch_key')
    await mockFetch('/__ai', { discover_delay_scenario: 'slow' })
    await providerPage.locator('[data-test="load-models"]').click()
    await providerPage.locator('#ai-mcp select[aria-label="Model provider"]').selectOption('custom-1')
    const keyClearedOnSwitch = (await providerPage.locator('#ai-mcp input[aria-label="Provider API key"]').inputValue()) === ''
    await mockFetch('/__ai', { discover_delay_scenario: 'none' })
    const discoveryCountBefore = (await readMockState()).aiModelDiscoveries.length
    await providerPage.locator('[data-test="load-models"]').click()
    await providerPage.waitForFunction(
      () => /Loaded/i.test(document.querySelector('[data-test="discovery-message"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    await sleep(1200)
    const staleOptions = await providerPage.locator('#ai-model-listbox [role="option"]').allTextContents()
    const afterSwitchState = await readMockState()
    const staleDiscoveries = afterSwitchState.aiModelDiscoveries.slice(discoveryCountBefore)
    const stale = {
      keyClearedOnSwitch,
      staleOptions,
      staleResponseNotShown: !(await providerPage.content()).includes('custom-2-model'),
      currentRequestKeyless: staleDiscoveries[0]?.provider === 'custom-1' && staleDiscoveries[0]?.has_api_key === false,
      message: (await providerPage.locator('[data-test="discovery-message"]').innerText()).slice(0, 120)
    }

    // Removing the saved selected provider is confirmed inline and clears the selection.
    await providerPage.locator('[data-test="open-provider-manager"]').click()
    await providerPage.waitForSelector('[data-test="provider-manager-dialog"]', { timeout: 10000 })
    await providerPage.waitForFunction(
      () => /E2E provider/.test(document.querySelector('[data-test="provider-manager-dialog"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const removeDialog = providerPage.locator('[data-test="provider-manager-dialog"]')
    const savedItem = removeDialog.locator('.ai-provider-item').filter({ hasText: 'E2E provider' })
    await savedItem.locator('[data-test="remove-provider"]').click()
    const removeNeedsConfirm = (await readMockState()).aiProviderDeletes === 0
    await savedItem.locator('[data-test="confirm-remove-provider"]').click()
    await providerPage.waitForFunction(
      () => /Removed "E2E provider"/.test(document.querySelector('[data-test="provider-manager-message"]')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    await removeDialog.locator('[data-test="close-provider-manager"]').click()
    await providerPage.waitForFunction(() => !document.querySelector('[data-test="provider-manager-dialog"]'), null, { timeout: 5000 })
    const removal = {
      removeNeedsConfirm,
      selectionCleared: (await providerPage.locator('#ai-mcp select[aria-label="Model provider"]').inputValue()) === '',
      keyCleared: (await providerPage.locator('#ai-mcp input[aria-label="Provider API key"]').inputValue()) === '',
      warningShown: /selected model endpoint is no longer approved/.test(
        await providerPage.locator('#ai-mcp').innerText()
      ),
      providerDeletes: (await readMockState()).aiProviderDeletes
    }
    shellAcceptance.aiProviderSetup = { workflow, manual, stale, removal }
  } finally {
    await providerContext.close()
  }

  // Per-user AI settings for a regular signed-in user.
  await mockFetch('/__ai', { fail_load: false, ai_enabled: true, mcp_enabled: true, reset_users: true })
  const viewerContext = await browser.newContext()
  try {
    const viewerPage = await viewerContext.newPage()
    watchAcceptancePage(viewerPage, 'viewer-ai')
    await loginUi(viewerPage, 'viewer')
    await viewerPage.goto(`http://127.0.0.1:${uiPort}/ui/ai-settings`)
    await viewerPage.waitForURL((url) => url.pathname === '/ui/system'
      && url.searchParams.get('tab') === 'AI & MCP'
      && url.hash === '', { timeout: 10000 })
    await viewerPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    const beforeViewerSave = await readMockState()
    const viewerAccess = await viewerPage.evaluate(() => ({
      instanceForm: !!document.querySelector('[data-test="instance-settings-form"]'),
      maintenance: !!document.querySelector('.maintenance-block'),
      passwordButton: [...document.querySelectorAll('.account-block button')].some((button) => button.textContent.includes('Change password')),
      tabs: [...document.querySelectorAll('[role="tab"]')].map((tab) => tab.textContent.trim()),
      aiForm: !!document.querySelector('#ai-mcp .ai-settings-form'),
      providerManagerButton: !!document.querySelector('[data-test="open-provider-manager"]'),
      providerManagerDialog: !!document.querySelector('[data-test="provider-manager-dialog"]'),
      removeProviderButtons: document.querySelectorAll('[data-test="remove-provider"]').length,
      tokenShortcutHref: document.querySelector('[data-test="mcp-token-shortcut"]')?.getAttribute('href') || '',
      runtimePanel: !!document.querySelector('[data-test="ai-runtime-panel"]'),
      runtimeState: document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() || '',
      runtimeToggle: !!document.querySelector('[data-test="ai-runtime-toggle"]'),
      mcpAutomaticStatus: document.querySelector('[data-test="mcp-automatic-status"]')?.textContent?.trim() || '',
      mcpCredentialStatus: document.querySelector('[data-test="mcp-credential-status"]')?.textContent?.trim() || '',
      manualTokenHint: document.querySelector('[data-test="mcp-token-shortcut"]')?.parentElement?.textContent?.trim() || '',
      providerKeylessWarning: document.querySelector('[data-test="provider-keyless-warning"]')?.textContent?.trim() || '',
      mcpTokenInputEmpty: (document.querySelector('#ai-mcp input[aria-label="MCP API token"]')?.value || '') === '',
      mcpTokenPlaceholder: document.querySelector('#ai-mcp input[aria-label="MCP API token"]')?.getAttribute('placeholder') || ''
    }))
    const providerKeyInput = viewerPage.locator('#ai-mcp input[aria-label="Provider API key"]')
    await providerKeyInput.fill('sk_e2e_transient_keyless_check')
    const keylessWarningHiddenWithKey = (await viewerPage.locator('[data-test="provider-keyless-warning"]').count()) === 0
    await providerKeyInput.fill('')
    const keylessWarningRestoredWithoutKey = (await viewerPage.locator('[data-test="provider-keyless-warning"]').count()) === 1
    await viewerPage.locator('[data-test="test-mcp"]').click()
    await viewerPage.waitForFunction(
      () => /MCP: MCP connection succeeded/.test(document.querySelector('#ai-mcp .ai-test-results')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    await viewerPage.locator('#ai-mcp input[aria-label="Model"]').fill('viewer-model')
    await viewerPage.getByRole('button', { name: 'Save AI settings' }).click()
    await viewerPage.waitForFunction(
      () => /AI settings saved/i.test(document.querySelector('#ai-mcp .ai-settings-panel')?.textContent || ''),
      null,
      { timeout: 10000 }
    )
    const afterViewerSave = await waitForMockState(
      (state) => state.aiSettingsPuts > beforeViewerSave.aiSettingsPuts
    )
    const viewerKeylessWarning = {
      hiddenWithTypedKey: keylessWarningHiddenWithKey,
      restoredWithoutKey: keylessWarningRestoredWithoutKey,
      mcpTestWithoutManualToken: afterViewerSave.aiTestRequests.includes('mcp')
    }
    await mockFetch('/__ai', { ai_enabled: false })
    await viewerPage.reload()
    await viewerPage.waitForSelector('#ai-mcp .ai-settings-form', { timeout: 15000 })
    const viewerDisabled = await viewerPage.evaluate(() => ({
      state: document.querySelector('[data-test="ai-runtime-state"]')?.textContent?.trim() || '',
      toggle: !!document.querySelector('[data-test="ai-runtime-toggle"]'),
      message: document.querySelector('[data-test="ai-runtime-disabled-message"]')?.textContent || ''
    }))
    await mockFetch('/__ai', { ai_enabled: true })
    shellAcceptance.viewerSettings = {
      access: viewerAccess,
      keylessWarning: viewerKeylessWarning,
      disabled: viewerDisabled,
      aiSettingsPuts: afterViewerSave.aiSettingsPuts - beforeViewerSave.aiSettingsPuts,
      systemSettingsPuts: afterViewerSave.systemSettingsPuts - beforeViewerSave.systemSettingsPuts
    }
  } finally {
    await viewerContext.close()
  }

  const result = {
    shellAcceptance,
    hostNetwork: hostEvidence,
    loginMs,
    configuredSetupLinkCount,
    firstRunSetupLink,
    faviconProbe,
    sourceFaviconDeclared,
    notFoundText,
    notFoundLabsLinks,
    missingLabText,
    missingLabControls,
    timezoneSelection,
    timezoneUtcOptions,
    escapeClosedPicker,
    editorMs,
    readOnlyOpen,
    consoleMs,
    consoleUrlCount: mock.wsUrls.length,
    consoleUrlsClean: !mock.wsUrls.some((url) => /[?&](?:access_?|auth_?)?token=/i.test(url)),
    consoleProtocolCount: mock.wsProtocols.length,
    consoleProtocolsValid: mock.wsProtocols.every((protocol) => /^teralab\.console\.[A-Za-z0-9._~!#$%&'*+\-^`|]+$/.test(protocol || '')),
    consoleReconnect,
    capture: captureEvidence,
    terminalBounds,
    canvasMenu: canvasMenu.replace(/\s+/g, ' ').trim(),
    nodeMenu: nodeMenu.replace(/\s+/g, ' ').trim(),
    edgeMenu: edgeMenu.replace(/\s+/g, ' ').trim(),
    linkMenuRecreated,
    linkInterfaceOptions,
    linkTagsAfterRecreate,
    pickerReady: pickerReady.replace(/\s+/g, ' ').trim(),
    pickerNeedsImage: pickerNeedsImage.replace(/\s+/g, ' ').trim(),
    dockerTileText,
    dockerImageValue,
    dockerImagePlaceholder,
    dockerImageHint,
    dockerImageOptions,
    dockerTypeValue,
    dockerConsoleOptions,
    dockerHiddenRows,
    dockerNodeImage: dockerNode?.image,
    dockerNodeType: dockerNode?.type,
    dockerNodeConsole: dockerNode?.console,
    switchedDockerImage,
    switchedConsoleOptions,
    switchedBackImage,
    iolOptions,
    linkSummary: linkSummary.replace(/\s+/g, ' ').trim(),
    linkTags,
    interfaceLink,
    labsStatusBefore: labsStatusBefore.replace(/\s+/g, ' ').trim(),
    formatBadge: formatBadge.trim(),
    toolbarFileInputs,
    importActionCount,
    oldImportProjectButton,
    oldComposedBadges,
    simpleYamlBadge,
    simpleYamlBadgeCount,
    importReport: importReport.replace(/\s+/g, ' ').trim(),
    secondImportReport: secondImportReport.replace(/\s+/g, ' ').trim(),
    importRows,
    importIds,
    ownerCellText,
    ownerActions,
    labsStatusRunning: labsStatusRunning.replace(/\s+/g, ' ').trim(),
    labsStatusAfterStop: labsStatusAfterStop.replace(/\s+/g, ' ').trim(),
    stopButtonsBefore,
    stopButtonsRunning,
    stopButtonsAfter,
    railLinks,
    railFooter,
    shellHeaderCount,
    railFooterStatusCount,
    accountCardCount,
    accountLogoutCount,
    accountUsername,
    accountRole,
    versionBadges,
    workspaceNames,
    narrowRailVisible,
    narrowFooterVisible,
    narrowFooterText,
    responsiveEvidence,
    templatesTabSelected,
    templatesOwnHead,
    imagesOwnHeading,
    aboutTabSelected,
    aboutTabAfterTokens,
    aboutOwnHead,
    aboutText: aboutText.replace(/\s+/g, ' ').trim().slice(0, 120),
    aboutDots,
    createdLabPath,
    createdLabFolder,
    createdEditorURL,
    createDialogClosed,
    yamlImportReport,
    yamlCollision,
    yamlNameFieldHidden,
    pasteValidationText,
    pasteWarningCount,
    pasteToast,
    pasteEditorURL,
    pasteLabPath: pasteLab?.path,
    pasteFolder,
    pasteDialogClosed,
    yamlButtonWithoutMarker,
    yamlButtonWithMarker,
    yamlPanelLayout,
    yamlPanelSmallLayout,
    yamlPanelMarker,
    yamlRunningHint,
    yamlApplyDisabledRunning,
    yamlApplyDisabledUnchanged,
    yamlValidateText,
    yamlApplyEnabled,
    appliedLabName,
    appliedRevision,
    appliedSourceName,
    appliedNodeCount,
    yamlStaleText,
    yamlReapplyText,
    yamlStaleApplyEnabled,
    canvasEditOverwritten,
    resolvedRevision,
    reappliedUnchanged,
    yamlStaleAfterReapply,
    yamlReapplyAfterReapply,
    composedYamlButton,
    composedWorkspaceButton,
    composedWorkspaceLayout,
    composedWorkspaceSmallLayout,
    composedMeta,
    composedInitialStaleness,
    composedCounts,
    composedInstanceTree,
    composedAllocationText,
    composedReplaceButton,
    composedExportHref,
    composedDirtyVisible,
    composedSourceStaleness,
    composedSavedRevision,
    composedLabRevisionAfterSave,
    composedConflictError,
    composedConflictDraftKept,
    composedReloadPrompt,
    composedReloadCancelledError,
    composedReloadCancelledDraft,
    composedReloadAcceptedContent,
    composedValidationText,
    composedResolvedPreview,
    composedDownloadResolved,
    composedApplyDisabledRunning,
    composedApplyRunningTitle,
    composedApplyEnabledStopped,
    composedApplyRevision,
    composedAppliedLabRevision,
    composedAppliedExtensionRevision,
    composedAfterApplyStaleness,
    composedReplaceSingleFileInput,
    composedReplaceFolderInput,
    composedReplaceDoneFiles,
    composedReplacedStaleness,
    composedReplacedRevision,
    composedReplaceLabRevision,
    systemHost: systemHost.replace(/\s+/g, ' ').trim().slice(0, 240),
    systemVersionBadges,
    systemPayloadCards,
    editorButtons,
    yamlButtonWithoutMarker,
    labInfoWithoutMarker,
    palettePrimaryActions,
    paletteAddNodeVisible,
    floatingInspectorDefaultVisible,
    composedLabInfo,
    addLinkTop,
    addLinkBottom,
    addLinkEnabled,
    editorChrome,
    editorTopActions,
    undoRedoLeftOfAddNode,
    inspectorToggleButtons,
    floatingInspectorVisible,
    linkBadgeBeforeHover,
    linkBadgeAfterHover,
    linkDragPreview,
    linkDragValues,
    attachDragPreview,
    attachDragValues,
    nodeCountBeforeBatch,
    nodeCountAfterBatch,
    batchNodes,
    resizeFrames,
    heightBefore,
    heightAfter,
    cssHeightBefore,
    cssHeightAfter,
    dockStoredHeight,
    chromeLayoutConsole,
    initialNodes,
    addedNodes,
    savedText,
    conflictText: conflictText.replace(/\s+/g, ' ').trim(),
    conflictBannerText: conflictBannerText.replace(/\s+/g, ' ').trim(),
    resolveControlCount,
    draftDirtyAfterCancel,
    putCountAfterCancel,
    putCountAfterDebounce,
    putCountBeforeRetry,
    putCountAfterRetry,
    reopenedConflictText,
    retriedModalCount,
    retriedConflictText,
    retriedSaveLabel,
    consoleTab,
    nodeFields,
    imageRow: imageRow.replace(/\s+/g, ' ').trim(),
    imageOptions,
    addedImageValue,
    addedImageOptions,
    batchNodeImage: batchNode?.image,
    iolNodeImage: iolNode?.image,
    renamePrefill,
    dockPersists,
    tableRows,
    tableHeaders,
    tableCellCounts,
    tableStateCells,
    xtermCount,
    startToast: startToast.replace(/\s+/g, ' ').trim(),
    fiftyMs,
    largeMs,
    linkedBefore,
    linkedAfter,
    linkedRemaining,
    linkedNetworksAfterSave,
    networkNodesAfterLinkDelete,
    networkNodesBefore,
    networkLabelBefore,
    networkEdgesBefore,
    addedNetworkFields,
    attachSummary,
    spokeEdgesAfterAttach,
    attachedInterfaceNetwork,
    networksAfterLinkDelete,
    savedNetworksAfterLinkDelete,
    savedNetworkListAfterDeviceDelete,
    savedNetworkListAfterNetworkDelete,
    detachedAfterNetworkDelete,
    placementPositions,
    occupiedPositions,
    deleteConfirmMessage: deleteConfirmMessage.replace(/\s+/g, ' ').trim(),
    cancelledDeleteCount,
    cancelledAttachment,
    acceptedNodeCount,
    acceptedNetworkCount,
    acceptedAttachments,
    ramZeroError: ramZeroError.replace(/\s+/g, ' ').trim(),
    ramZeroDirty: ramZeroDirty.replace(/\s+/g, ' ').trim(),
    ramTeraError: ramTeraError.replace(/\s+/g, ' ').trim(),
    ramBeforeBoundaries,
    ramAt64,
    ramAtMax,
    unknownStateCells,
    yamlNetworkCount,
    yamlSavedNetworkName,
    yamlSavedNetworkInterface,
    imagesAfterDelete,
    usersRowsAdmin,
    usersAdminRow,
    usersSelfBadge,
    selfRoleDisabled,
    addGeneratedOnce: addGeneratedPassword.length >= 16,
    createdUserExpiration,
    addPasswordOnceVisible,
    addPasswordCleared,
    editedUserRole,
    resetGeneratedOnce: resetGeneratedPassword.length >= 16,
    deleteDialogText,
    deleteWithLabs,
    deleteWithoutLabs,
    selfDeleteDialogOpen,
    passwordMismatchText,
    typedCreateAction,
    typedAddSecretPanel,
    typedResetAction,
    typedResetSecretPanel,
    adminDemoTabCount,
    demoPanelTemplates,
    demoSecretStatus,
    demoLastSweepBefore,
    demoLastSweepAfter,
    demoMemoryBefore,
    demoMemoryAfter,
    demoGuestsBefore,
    demoNodesBefore,
    demoSweepToast,
    demoSweepSummary,
    viewerHasHostTab,
    viewerHasUsersTab,
    viewerHasDemoTab,
    viewerHasLogsTab,
    viewerHasBackupTab,
    viewerAdminPanelCounts,
    viewerTabNames,
    viewerSettingsFormCount,
    viewerAiSettingsInSettings,
    viewerAiTabCount,
    viewerAiSettingsAvailable,
    viewerAiMcpHeadingCount,
    viewerProviderManagerButton,
    viewerRetentionHeadingCount,
    viewerSessionTtlFields,
    viewerMaxUploadFields,
    usersForbidden,
    remainingUsernames,
    guestDisabledStatus,
    guestFullStatus,
    guestWithoutTokenStatus,
    executeOnSubmitCount,
    executeOnSubmitWidgetId,
    demoLandingUrl,
    demoPanelPrimary,
    guestEmpty,
    guestMe: guestMe.user,
    staleCsrfRecovered,
    recoveredRevision,
    staleRevisionConflict,
    expiredDraftWarning,
    expiredDraftKept,
    expiredSessionNext,
    dirtyNavigation,
    pageErrors: errors
  }
  if (configuredSetupLinkCount !== 0 || firstRunSetupLink !== 1) {
    throw new Error(`setup link did not follow health state: ${configuredSetupLinkCount}/${firstRunSetupLink}`)
  }
  if (!sourceFaviconDeclared) throw new Error('index.html no longer declares /ui/favicon.ico')
  if (!faviconProbe.declared || faviconProbe.status !== 200 || faviconProbe.bytes < 1) {
    throw new Error(`declared favicon did not fetch: ${JSON.stringify(faviconProbe)}`)
  }
  if (!/does not exist/i.test(notFoundText) || notFoundLabsLinks !== 1) {
    throw new Error(`unknown route did not render the 404 recovery view: ${notFoundText}/${notFoundLabsLinks}`)
  }
  if (missingLabControls !== 0 || !/labs/i.test(missingLabText)) {
    throw new Error(`missing lab left a phantom editor: ${missingLabControls}/${missingLabText.slice(0, 120)}`)
  }
  if (timezoneSelection !== 'Etc/UTC' || timezoneUtcOptions < 2) {
    throw new Error(`stored timezone was lost: ${timezoneSelection}/${timezoneUtcOptions}`)
  }
  if (escapeClosedPicker !== 0) throw new Error('Escape did not remove the Add node picker')
  if (/teralab\.console\.|teralab\.capture\.|mockcap|mocklaunch/.test(JSON.stringify(result))) {
    throw new Error('a capability leaked into E2E evidence')
  }
  console.log(JSON.stringify(result, null, 2))
  if (errors.length) throw new Error(`page errors: ${errors.join('; ')}`)
  if (addedNodes !== initialNodes + 1) throw new Error('palette add failed')
  if (!/saved/i.test(savedText)) throw new Error('autosave did not complete')
  if (systemVersionBadges !== 0) throw new Error('system page still shows a version badge')
  if (systemPayloadCards !== 0 || systemHost.includes('Host status payload')) throw new Error('system host tab still shows the raw JSON payload card')
  if (!/CPU usage/i.test(systemHost) || !/\d+(?:\.\d+)?%/.test(systemHost)) throw new Error(`system host tab has no CPU usage percentage: ${systemHost}`)
  if (aboutDots !== 0) throw new Error('about page still shows status dots')
  const normalizedRailLinks = railLinks.map((text) => text.toUpperCase())
  if (normalizedRailLinks.length !== 3 || normalizedRailLinks.join(',') !== 'LABS,APPLIANCES,SYSTEM') {
    throw new Error(`rail should list exactly Labs/Appliances/System: ${JSON.stringify(railLinks)}`)
  }
  if (shellHeaderCount !== 0) throw new Error(`application shell still renders a top header: ${shellHeaderCount}`)
  if (railFooterStatusCount !== 0) throw new Error(`rail footer still renders the System online status/dot: ${railFooterStatusCount}`)
  if (accountCardCount !== 1 || accountLogoutCount !== 1) {
    throw new Error(`rail account card/logout missing: ${accountCardCount}/${accountLogoutCount}`)
  }
  if (accountUsername !== 'admin' || accountRole !== 'admin') {
    throw new Error(`rail account identity is wrong: ${accountUsername}/${accountRole}`)
  }
  if (versionBadges !== 0) throw new Error(`version badge still rendered outside the rail footer: ${versionBadges}`)
  if (workspaceNames !== 0) throw new Error('workspace name chrome is still rendered')
  if (!expectedVersionPattern.test(railFooter)) throw new Error(`rail footer is missing the version: ${railFooter}`)
  if (!narrowRailVisible || !narrowFooterVisible) throw new Error('collapsed rail hides its footer')
  if (!expectedVersionPattern.test(narrowFooterText)) throw new Error(`collapsed rail footer is missing the version: ${narrowFooterText}`)
  if (/system online/i.test(narrowFooterText)) throw new Error(`collapsed rail footer still shows the status words: ${narrowFooterText}`)
  if (templatesTabSelected !== 'true' || templatesOwnHead !== 0) throw new Error(`/templates redirect did not select the embedded Templates tab: ${templatesTabSelected}/${templatesOwnHead}`)
  if (imagesOwnHeading !== 0) throw new Error('embedded Images view still renders its own heading')
  if (aboutTabSelected !== 'true' || aboutTabAfterTokens !== 'true' || aboutOwnHead !== 0) {
    throw new Error(`/about redirect did not select the embedded About tab: ${aboutTabSelected}/${aboutTabAfterTokens}/${aboutOwnHead}`)
  }
  if (createDialogClosed !== 0) throw new Error('create project dialog stayed open after success')
  if (!createdLab || !createdEditorURL.endsWith(`/ui/labs/${createdLab.id}`)) {
    throw new Error(`create project did not open the editor: ${createdEditorURL}`)
  }
  if (!createdLab || !createdLabPath?.includes('e2e-folder/')) throw new Error(`created project landed in the wrong folder: ${createdLabPath}`)
  if (createdLabFolder !== 'e2e-folder') throw new Error(`move request used the wrong folder: ${createdLabFolder}`)
  if (!/image_unmapped/i.test(yamlImportReport)) {
    throw new Error(`YAML file import report incomplete: ${yamlImportReport}`)
  }
  if (yamlNameFieldHidden !== 0) throw new Error('paste-YAML mode still shows the project name field')
  if (pasteWarningCount < 1 || !/image_unmapped/.test(pasteValidationText)) {
    throw new Error(`paste-YAML validation did not show warnings: ${pasteValidationText}`)
  }
  if (!/3 nodes/.test(pasteValidationText) || !/1 networks/.test(pasteValidationText) || !/1 links/.test(pasteValidationText)) {
    throw new Error(`paste-YAML validation counts are wrong: ${pasteValidationText}`)
  }
  if (!pasteLab?.path?.includes('yaml-folder/')) throw new Error(`paste-YAML project landed in the wrong folder: ${pasteLab?.path}`)
  if (pasteFolder !== 'yaml-folder') throw new Error(`paste-YAML move used the wrong folder: ${pasteFolder}`)
  if (pasteDialogClosed !== 0) throw new Error('paste-YAML dialog stayed open after success')
  if (!pasteLab || !pasteEditorURL.endsWith(`/ui/labs/${pasteLab.id}`)) {
    throw new Error(`paste-YAML did not open the editor: ${pasteEditorURL}`)
  }
  if (!/created from YAML with 1 warning/i.test(pasteToast)) throw new Error(`paste-YAML warning toast missing: ${pasteToast}`)
  if (yamlButtonWithoutMarker !== 0) throw new Error('YAML button is shown for a lab without a source marker')
  if (yamlButtonWithMarker !== 1) throw new Error('YAML button is missing for a lab with a source marker')
  const yp = yamlPanelLayout
  const ypRatio = yp?.dialog?.width / yp?.backdrop?.width
  if (!(Math.abs(ypRatio - 0.8) <= 0.015)) {
    throw new Error(`Simple Teralab YAML panel width is not 80% of its parent: ratio=${ypRatio} ${JSON.stringify(yp)}`)
  }
  if (!/Simple Teralab YAML/.test(yp.heading || '')) throw new Error(`Simple Teralab YAML panel heading is wrong: ${yp.heading}`)
  if (!(yp.sidebar.width < yp.editorColumn.width / 2) || !(yp.editorPane.width > yp.grid.width * 0.6) || !(yp.textarea.width >= yp.editorPane.width * 0.9)) {
    throw new Error(`Simple Teralab YAML editor is not dominant: ${JSON.stringify(yp)}`)
  }
  if (!(yp.buttonFont <= 9.5) || !(yp.editorFont >= 11)) {
    throw new Error(`Simple Teralab YAML typography is not compact/readable: ${JSON.stringify(yp)}`)
  }
  if (yp.dialog.left < 0 || yp.dialog.right > yp.viewport.width || yp.dialog.top < 0 || yp.dialog.bottom > yp.viewport.height) {
    throw new Error(`Simple Teralab YAML panel exceeds the desktop viewport: ${JSON.stringify(yp)}`)
  }
  const yps = yamlPanelSmallLayout
  if (!yps || yps.dialog.left < 0 || yps.dialog.right > yps.viewport.width || yps.dialog.top < 0 || yps.dialog.bottom > yps.viewport.height) {
    throw new Error(`Simple Teralab YAML panel exceeds the small viewport: ${JSON.stringify(yps)}`)
  }
  if (!(yps.editorColumn.width >= yps.dialog.width * 0.8) || !(yps.textarea.width >= yps.dialog.width * 0.75)) {
    throw new Error(`Simple Teralab YAML editor is not usable on a small viewport: ${JSON.stringify(yps)}`)
  }
  if (!/triangle\.yaml/.test(yamlPanelMarker) || !/sha256:aaaaaaaaaaaa/.test(yamlPanelMarker)) {
    throw new Error(`YAML panel marker metadata is wrong: ${yamlPanelMarker}`)
  }
  if (!/Stop and wipe/.test(yamlRunningHint) || !yamlApplyDisabledRunning) {
    throw new Error(`Apply is not disabled while a node runs: ${yamlRunningHint}/${yamlApplyDisabledRunning}`)
  }
  if (!yamlApplyDisabledUnchanged) throw new Error('Apply is enabled while the YAML text is unchanged')
  if (!/3 nodes/.test(yamlValidateText) || !/1 networks/.test(yamlValidateText)) {
    throw new Error(`editor YAML validation counts are wrong: ${yamlValidateText}`)
  }
  if (!yamlApplyEnabled) throw new Error('Apply is disabled for a valid, changed, stopped lab')
  if (appliedLabName !== 'YAML Applied Lab' || appliedRevision < 3 || appliedNodeCount !== 3) {
    throw new Error(`apply did not replace the lab: ${appliedLabName}/${appliedRevision}/${appliedNodeCount}`)
  }
  if (appliedSourceName !== 'triangle.yaml') throw new Error(`apply did not restamp the source name: ${appliedSourceName}`)
  if (!/canvas has changed since this YAML was applied/.test(yamlStaleText)) {
    throw new Error(`staleness warning missing: ${yamlStaleText}`)
  }
  if (!yamlStaleApplyEnabled) throw new Error('Apply is disabled for an unchanged stale source')
  if (!/replace the canvas changes/.test(yamlReapplyText)) throw new Error(`re-apply confirmation missing: ${yamlReapplyText}`)
  if (!canvasEditOverwritten) throw new Error('apply did not win over the canvas edit')
  if (!reappliedUnchanged) throw new Error('re-apply did not post the unchanged stored YAML')
  if (!(resolvedRevision > appliedRevision)) throw new Error(`resolve apply did not bump the revision: ${appliedRevision} -> ${resolvedRevision}`)
  if (yamlStaleAfterReapply !== 0 || yamlReapplyAfterReapply !== 0) {
    throw new Error(`staleness warning did not clear after re-apply: ${yamlStaleAfterReapply}/${yamlReapplyAfterReapply}`)
  }

  const ws = composedWorkspaceLayout
  const wsRatio = ws?.dialog?.width / ws?.backdrop?.width
  if (!(Math.abs(wsRatio - 0.8) <= 0.015)) {
    throw new Error(`project workspace width is not 80% of its parent: ratio=${wsRatio} ${JSON.stringify(ws)}`)
  }
  if (!(ws.sidebar.width < ws.editorColumn.width / 2) || !(ws.editorPane.width > ws.grid.width * 0.6) || !(ws.textarea.width >= ws.editorPane.width * 0.9)) {
    throw new Error(`project workspace editor is not dominant: ${JSON.stringify(ws)}`)
  }
  if (!(ws.treeFont <= 10.5) || ws.treeTransform !== 'none' || !(ws.buttonFont <= 9.5) || !(ws.metaFont <= 10) || !(ws.editorFont >= 11)) {
    throw new Error(`project workspace typography is not compact/readable: ${JSON.stringify(ws)}`)
  }
  if (ws.dialog.left < 0 || ws.dialog.right > ws.viewport.width || ws.dialog.top < 0 || ws.dialog.bottom > ws.viewport.height) {
    throw new Error(`project workspace exceeds the desktop viewport: ${JSON.stringify(ws)}`)
  }
  const small = composedWorkspaceSmallLayout
  if (!small || small.dialog.left < 0 || small.dialog.right > small.viewport.width || small.dialog.top < 0 || small.dialog.bottom > small.viewport.height) {
    throw new Error(`project workspace exceeds the small viewport: ${JSON.stringify(small)}`)
  }
  if (!(small.editorColumn.width >= small.dialog.width * 0.8) || !(small.textarea.width >= small.dialog.width * 0.75)) {
    throw new Error(`project workspace editor is not usable on a small viewport: ${JSON.stringify(small)}`)
  }
  if (!/root lab\.yaml/.test(composedMeta) || !/saved rev 1/.test(composedMeta) || !/applied project rev 1/.test(composedMeta)) {
    throw new Error(`composed workspace metadata is wrong: ${composedMeta}`)
  }
  if (composedInitialStaleness !== 'current') throw new Error(`initial composition staleness is ${composedInitialStaleness}`)
  if (!/1 nodes · 1 networks · 0 links/.test(composedCounts)) throw new Error(`composition counts are wrong: ${composedCounts}`)
  if (!/root/.test(composedInstanceTree)) throw new Error(`instance tree missing root: ${composedInstanceTree}`)
  if (!/10\.0\.0\.0\/24/.test(composedAllocationText)) throw new Error(`allocation ledger missing CIDR: ${composedAllocationText}`)
  if (composedReplaceButton !== 1) throw new Error('replace source button missing')
  if (composedExportHref !== '/api/v2/labs/lab1/export') throw new Error(`normal export link wrong: ${composedExportHref}`)
  if (composedDirtyVisible !== 1) throw new Error('edited project draft did not show dirty state')
  if (composedSourceStaleness !== 'source_newer') throw new Error(`saved draft staleness is ${composedSourceStaleness}`)
  if (composedSavedRevision !== 2) throw new Error(`saved project revision is ${composedSavedRevision}`)
  if (composedLabRevisionAfterSave !== 2) throw new Error(`draft save changed the compiled lab revision: ${composedLabRevisionAfterSave}`)
  if (!/changed in another session/.test(composedConflictError) || !composedConflictDraftKept) {
    throw new Error(`project conflict handling is wrong: ${composedConflictError}/${composedConflictDraftKept}`)
  }
  if (!/unsaved/i.test(composedReloadPrompt) || !/devices\/r1\.yaml/.test(composedReloadPrompt)) {
    throw new Error(`project reload confirmation prompt is wrong: ${composedReloadPrompt}`)
  }
  if (!/changed in another session/.test(composedReloadCancelledError) || !composedReloadCancelledDraft) {
    throw new Error(`cancelled project reload lost the draft: ${composedReloadCancelledError}/${composedReloadCancelledDraft}`)
  }
  if (composedReloadAcceptedContent !== composedDraftContent) {
    throw new Error(`accepted project reload did not restore saved content: ${composedReloadAcceptedContent}`)
  }
  if (!/Saved revision is valid/.test(composedValidationText) || !/ResolvedPlan/.test(composedResolvedPreview)) {
    throw new Error(`saved validation/resolved preview is wrong: ${composedValidationText} / ${composedResolvedPreview}`)
  }
  if (composedDownloadResolved !== 1) throw new Error('resolved YAML download button missing')
  if (!composedApplyDisabledRunning || !/Stop the lab/.test(composedApplyRunningTitle || '')) {
    throw new Error(`saved apply was not blocked while running: ${composedApplyDisabledRunning}/${composedApplyRunningTitle}`)
  }
  if (!composedApplyEnabledStopped) throw new Error('saved apply stayed disabled after stopping the lab')
  if (composedApplyRevision !== 2 || composedAppliedLabRevision !== 3 || composedAppliedExtensionRevision !== 2) {
    throw new Error(`saved apply did not compile the exact revision: ${composedApplyRevision}/${composedAppliedLabRevision}/${composedAppliedExtensionRevision}`)
  }
  if (composedAfterApplyStaleness !== 'current') throw new Error(`post-apply staleness is ${composedAfterApplyStaleness}`)
  if (composedReplaceSingleFileInput !== 0 || composedReplaceFolderInput !== 1) {
    throw new Error(`replace source inputs are wrong: single=${composedReplaceSingleFileInput} folder=${composedReplaceFolderInput}`)
  }
  if (composedReplaceDoneFiles !== 2) throw new Error(`replace upload did not complete per-file state: ${composedReplaceDoneFiles}`)
  if (composedReplacedRevision !== 3 || composedReplaceLabRevision !== 3 || composedReplacedStaleness !== 'source_newer') {
    throw new Error(`folder replace did not advance only the source draft: ${composedReplacedRevision}/${composedReplaceLabRevision}/${composedReplacedStaleness}`)
  }
  if (editorButtons.includes('Save') || editorButtons.includes('Validate') || editorButtons.some((text) => /^Align/.test(text))) {
    throw new Error(`removed editor controls still present: ${editorButtons}`)
  }
  if (addLinkTop !== 1 || addLinkBottom !== 0) throw new Error(`Add link is not a one-click palette action only: palette=${addLinkTop} oldBottom=${addLinkBottom}`)
  if (!addLinkEnabled) throw new Error('Add link palette action is disabled')
  const expectedPalette = ['Add node', 'Add link', 'Add network', 'Add text annotation', 'Add picture annotation']
  if (JSON.stringify(palettePrimaryActions.map((action) => action.label)) !== JSON.stringify(expectedPalette)
    || palettePrimaryActions.some((action) => !action.title)) {
    throw new Error(`palette primary actions are incomplete: ${JSON.stringify(palettePrimaryActions)}`)
  }
  if (!paletteAddNodeVisible) throw new Error('Add node palette action is not visible')
  if (editorTopActions[0] !== 'Undo' || editorTopActions[1] !== 'Redo') {
    throw new Error(`Undo/Redo do not lead the top-bar actions: ${JSON.stringify(editorTopActions)}`)
  }
  if (!undoRedoLeftOfAddNode) throw new Error('Undo/Redo are not rendered before the Lab/View menus')
  if (inspectorToggleButtons !== 0) throw new Error('Toggle inspector button is still present')
  if (floatingInspectorDefaultVisible) throw new Error('floating inspector is visible without a selection')
  if (!floatingInspectorVisible) throw new Error('inspector did not open contextually after selecting a node')
  if (!/rev \d+/i.test(labInfoWithoutMarker) || !/No external source/i.test(labInfoWithoutMarker)) {
    throw new Error(`Lab info is missing revision/source for a canvas lab: ${labInfoWithoutMarker}`)
  }
  if (yamlButtonWithoutMarker !== 0) throw new Error('YAML entry is shown for a lab without a source marker')
  if (composedYamlButton !== 0 || composedWorkspaceButton !== 1 || !/Project source/.test(composedLabInfo)) {
    throw new Error(`composed lab source entries are wrong: yaml=${composedYamlButton} workspace=${composedWorkspaceButton} info=${composedLabInfo}`)
  }
  if (linkBadgeBeforeHover !== '0') throw new Error(`link badge is visible before hover: ${linkBadgeBeforeHover}`)
  if (linkBadgeAfterHover !== '1') throw new Error(`link badge did not appear on hover: ${linkBadgeAfterHover}`)
  if (!linkDragPreview) throw new Error('device-to-device drag did not show the connection preview')
  if (linkDragValues.nodeA !== '2' || linkDragValues.nodeB !== '1') {
    throw new Error(`drop link preselection is wrong: ${JSON.stringify(linkDragValues)}`)
  }
  if (linkDragValues.interfaceA !== '1' || !linkDragValues.interfaceAText.startsWith('eth1')) {
    throw new Error(`drop link free interface is wrong: ${JSON.stringify(linkDragValues)}`)
  }
  if (!attachDragPreview) throw new Error('device-to-network drag did not show the connection preview')
  if (attachDragValues.network !== '0' || attachDragValues.node !== '2' || attachDragValues.interface !== '1') {
    throw new Error(`attach drop preselection is wrong: ${JSON.stringify(attachDragValues)}`)
  }
  if (!attachDragValues.interfaceText.startsWith('eth1')) {
    throw new Error(`attach drop free interface is wrong: ${JSON.stringify(attachDragValues)}`)
  }
  if (batchNodes !== addedNodes + 3) throw new Error(`picker count=3 added ${batchNodes - addedNodes} nodes`)
  if (Number.parseInt(nodeCountBeforeBatch, 10) + 3 !== Number.parseInt(nodeCountAfterBatch, 10)) {
    throw new Error(`status bar node count did not rise by 3: ${nodeCountBeforeBatch} -> ${nodeCountAfterBatch}`)
  }
  if (editorChrome.overlap) throw new Error(`Vue Flow chrome overlaps the toolbar/status bar: ${JSON.stringify(editorChrome)}`)
  if (chromeLayoutConsole.overlap) throw new Error(`Vue Flow chrome overlaps the toolbar with the console open: ${JSON.stringify(chromeLayoutConsole)}`)
  if (resizeFrames.length) throw new Error(`console sent resize frames: ${JSON.stringify(resizeFrames)}`)
  if (!mock.wsUrls.length) throw new Error('console never opened a WebSocket')
  if (mock.wsUrls.some((url) => /[?&](?:access_?|auth_?)?token=/i.test(url))) {
    throw new Error(`console token leaked into the WebSocket URL: ${JSON.stringify(mock.wsUrls)}`)
  }
  if (mock.wsProtocols.some((protocol) => !/^teralab\.console\.[A-Za-z0-9._~!#$%&'*+\-^`|]+$/.test(protocol || ''))) {
    throw new Error(`console did not use the capability subprotocol: ${JSON.stringify(mock.wsProtocols)}`)
  }
  if (consoleReconnect.requests !== 1) {
    throw new Error(`Reconnect did not request exactly one fresh capability: ${JSON.stringify(consoleReconnect)}`)
  }
  if (consoleReconnect.connections !== 1) {
    throw new Error(`Reconnect did not establish exactly one new console session: ${JSON.stringify(consoleReconnect)}`)
  }
  if (!consoleReconnect.distinctTokens) throw new Error('Reconnect replayed the revoked capability instead of a fresh one')
  if (consoleReconnect.rejected !== 0) {
    throw new Error(`a revoked console capability was retried: ${JSON.stringify(consoleReconnect)}`)
  }
  if (consoleReconnect.tokenInUrl) throw new Error('console capability appeared in a WebSocket URL')
  if (consoleReconnect.tokenInOutput) throw new Error('console capability appeared in the terminal output')
  if (!consoleReconnect.buttonReady) throw new Error('Reconnect button did not return to a usable state after the successful refresh')

  const cap = captureEvidence
  if (!cap.stopRoleTargets || cap.stopRoleTargets.broadStop < 3
    || cap.stopRoleTargets.stopLab !== 1 || cap.stopRoleTargets.stopNode !== 1
    || cap.stopRoleTargets.stopCaptureScoped !== 1 || !cap.stopRoleTargets.stopCaptureVisible) {
    throw new Error(`Stop role target evidence is wrong: ${JSON.stringify(cap.stopRoleTargets)}`)
  }
  if (!cap.submenuHasPorts) throw new Error('Capture submenu did not list canonical interfaces')
  if (!cap.helperAbsentDisabled || !cap.helperAbsentGuidance || !cap.browserStillEnabled) {
    throw new Error(`absent-helper fallback is wrong: ${JSON.stringify(cap)}`)
  }
  if (cap.liveRows < 3 || !cap.hasSummary || !cap.hasDetails || !cap.hasHex || !cap.hasCounters) {
    throw new Error(`live analyzer did not render rows/details/hex: ${JSON.stringify(cap)}`)
  }
  if (!cap.timeCellsFormatted) throw new Error(`Time cells did not show formatted local date/time: ${JSON.stringify(timeCells)}`)
  if (!cap.markupRenderedAsText || cap.markupElements !== 0) throw new Error('markup-like packet field was rendered as HTML')
  if (!cap.exportFilenameValid || cap.exportMagic !== '0a0d0d0a') throw new Error('pcapng export is missing or malformed')
  if (!/stopped/i.test(cap.stoppedStatus) || cap.sessionRetained !== 1) throw new Error('stop did not retain a completed session')
  if (cap.requests < 1 || cap.connections < 1 || cap.binaryFrames < 1 || cap.eventFrames < 4) {
    throw new Error(`capture stream counters are wrong: ${JSON.stringify(cap)}`)
  }
  if (cap.urlsHaveToken || !cap.protocolsValid) throw new Error('capture capability leaked into a URL or used a wrong subprotocol')
  if (!/packet_limit/.test(cap.limitEnd) || !/stopped/i.test(cap.limitStatus)) throw new Error(`automatic limit was not clean: ${JSON.stringify(cap)}`)
  if (!cap.errorText || !/error/i.test(cap.errorStatus)) throw new Error(`capture error was not labelled: ${JSON.stringify(cap)}`)
  if (!cap.desktopEnabledWithHelper || cap.helperHandshakes < 2 || cap.desktopTabCount !== 0 || cap.desktopCreates !== 1) {
    throw new Error(`desktop launch did not stay separate from the browser analyzer: ${JSON.stringify(cap)}`)
  }
  if (!cap.helperLaunchHandoff || JSON.stringify(cap.helperLaunchKeys) !== JSON.stringify(['code_challenge', 'launch_code', 'launch_id', 'server_base', 'v'])) {
    throw new Error(`helper handoff carried more than the launch code: ${JSON.stringify(cap.helperLaunchKeys)}`)
  }
  if (!cap.wiresharkMissingDisabled || !cap.wiresharkGuidance) throw new Error('Wireshark-missing fallback is wrong')
  if (cap.disconnectedDisabled < 1) throw new Error('a disconnected interface was enabled')
  if (cap.dockBeforeLogout < 1 || cap.dockAfterLogout !== 0 || !cap.noCapabilityInDom || !cap.noStoredCapture) {
    throw new Error(`logout did not clear capture state: ${JSON.stringify(cap)}`)
  }
  if (!(heightAfter > heightBefore + 50)) throw new Error(`dock drag did not resize the console body: ${heightBefore} -> ${heightAfter}`)
  if (!(Number.parseFloat(cssHeightAfter) > Number.parseFloat(cssHeightBefore))) throw new Error(`--console-h did not change: ${cssHeightBefore} -> ${cssHeightAfter}`)
  if (!dockStoredHeight || Number(dockStoredHeight) !== Math.round(Number.parseFloat(cssHeightAfter))) {
    throw new Error(`dock height was not persisted: ${dockStoredHeight} vs ${cssHeightAfter}`)
  }
  if (!canvasMenu.includes('Add node')) throw new Error(`canvas context menu missing Add node: ${canvasMenu}`)
  if (!nodeMenu.includes('Open console')) throw new Error('node context menu missing Open console')
  if (!nodeMenu.includes('Stop node') || nodeMenu.includes('Start node') || nodeMenu.includes('Wipe node')) {
    throw new Error(`running node menu offers the wrong controls: ${nodeMenu}`)
  }
  if (!edgeMenu.includes('Delete link')) throw new Error('link context menu missing Delete link')
  if (linkMenuRecreated !== 3) throw new Error(`context-menu link creation failed: ${linkMenuRecreated} edges`)
  if (!linkInterfaceOptions.some((option) => option.includes('eth0'))) throw new Error(`link dialog missing interfaces: ${linkInterfaceOptions}`)
  if (!pickerReady.includes('Linux') || pickerReady.includes('Cisco IOL')) throw new Error('template picker ready group is wrong')
  if (!pickerNeedsImage.includes('Cisco IOL') || pickerNeedsImage.includes('Linux')) throw new Error('template picker needs-image group is wrong')
  if (!pickerReady.includes('FRR Router') || !pickerReady.includes('frrouting/frr:v8.4.1')) {
    throw new Error(`docker template is not in the ready group: ${pickerReady}`)
  }
  if (pickerNeedsImage.includes('FRR Router')) throw new Error(`docker template asked for an image mapping: ${pickerNeedsImage}`)
  if (!dockerTileText.includes('docker · frrouting/frr:v8.4.1')) {
    throw new Error(`docker tile does not name the container image: ${dockerTileText}`)
  }
  if (dockerImageValue !== 'frrouting/frr:v8.4.1') throw new Error(`added docker node has the wrong image: ${dockerImageValue}`)
  if (dockerImagePlaceholder !== 'frrouting/frr:v8.4.1') throw new Error(`docker image placeholder is wrong: ${dockerImagePlaceholder}`)
  if (!/frrouting\/frr:v8\.4\.1/.test(dockerImageHint) || !/Pulled images are offered/.test(dockerImageHint)) {
    throw new Error(`docker image hint is wrong: ${dockerImageHint}`)
  }
  if (!dockerImageOptions.includes('frrouting/frr:v8.4.1') || !dockerImageOptions.includes('alpine:3.20')) {
    throw new Error(`docker datalist is missing pulled images: ${JSON.stringify(dockerImageOptions)}`)
  }
  if (dockerTypeValue !== 'docker') throw new Error(`docker node type is wrong: ${dockerTypeValue}`)
  if (dockerConsoleOptions.includes('vnc') || !dockerConsoleOptions.includes('telnet')) {
    throw new Error(`docker console offers the wrong kinds: ${JSON.stringify(dockerConsoleOptions)}`)
  }
  if (dockerHiddenRows.nic || dockerHiddenRows.serial || dockerHiddenRows.iso || dockerHiddenRows.config) {
    throw new Error(`docker node still shows qemu-only rows: ${JSON.stringify(dockerHiddenRows)}`)
  }
  if (dockerNode?.image !== 'alpine:3.20' || dockerNode?.type !== 'docker' || dockerNode?.console !== 'telnet') {
    throw new Error(`docker node was not saved correctly: ${JSON.stringify(dockerNode)}`)
  }
  if (switchedDockerImage !== '') throw new Error(`container image was not cleared on kind switch: ${switchedDockerImage}`)
  if (switchedConsoleOptions.includes('vnc')) throw new Error(`switched docker console offers vnc: ${JSON.stringify(switchedConsoleOptions)}`)
  if (switchedBackImage !== '') throw new Error(`container reference leaked into the store image: ${switchedBackImage}`)
  if (!iolOptions.some((option) => option.startsWith('e0/0'))) throw new Error(`IOL interface labels missing: ${iolOptions}`)
  if (!iolOptions.some((option) => option.startsWith('e0/1'))) throw new Error(`IOL interface labels missing: ${iolOptions}`)
  if (!/joins/.test(linkSummary)) throw new Error(`link summary wrong: ${linkSummary}`)
  if (!linkTags.includes('e0/1')) throw new Error(`link end tag missing IOL port: ${linkTags}`)
  if (!interfaceLink.iol || interfaceLink.iol !== interfaceLink.r2) throw new Error(`chosen interfaces were not linked: ${JSON.stringify(interfaceLink)}`)
  if (stopButtonsBefore !== 0) throw new Error('stop button shown for a stopped lab')
  if (!/stopped/i.test(labsStatusBefore)) throw new Error(`labs status should start stopped: ${labsStatusBefore}`)
  if (!/legacy/i.test(formatBadge)) throw new Error(`lab format badge missing: ${formatBadge}`)
  if (toolbarFileInputs !== 0 || importActionCount !== 1 || oldImportProjectButton !== 0) {
    throw new Error(`Labs toolbar import controls are not unified: inputs=${toolbarFileInputs} actions=${importActionCount} old=${oldImportProjectButton}`)
  }
  if (oldComposedBadges !== 0) throw new Error('old composed badge still rendered')
  if (simpleYamlBadge !== 'Simple YAML' || simpleYamlBadgeCount !== 1) {
    throw new Error(`simple YAML list provenance badge is wrong: ${simpleYamlBadge}/${simpleYamlBadgeCount}`)
  }
  if (!/image_unmapped/i.test(importReport) || !importReport.includes('pnet0')) throw new Error(`import report incomplete: ${importReport}`)
  if (!/running/i.test(labsStatusRunning) || stopButtonsRunning !== 1) throw new Error('running lab status/stop button missing')
  if (!/stopped/i.test(labsStatusAfterStop) || stopButtonsAfter !== 0) throw new Error('stopping the lab did not clear the status/button')
  if (!/AGPL-3.0-or-later/.test(aboutText)) throw new Error('about page missing licence')
  if (terminalBounds.screenBottom > terminalBounds.paneBottom + 1) throw new Error(`terminal clipped: ${JSON.stringify(terminalBounds)}`)
  if (nodeFields.nic !== 'virtio' || nodeFields.serial !== 2) throw new Error('node nic/serial were not saved')
  if (!imageRow.includes('Renamed base')) throw new Error('image rename failed')
  if (renamePrefill.name !== 'base' || renamePrefill.reference !== 'base.qcow2') {
    throw new Error(`rename dialog was not prefilled: ${JSON.stringify(renamePrefill)}`)
  }
  if (!imageOptions.some((option) => option.includes('Renamed base'))) throw new Error('inspector image picker missing uploaded image')
  if (imageOptions.some((option) => option.includes('Other image'))) {
    throw new Error(`inspector lists an image that is not mapped to the template: ${JSON.stringify(imageOptions)}`)
  }
  if (addedImageValue !== 'base.qcow2') throw new Error(`added node did not get the mapped image: ${addedImageValue}`)
  if (!addedImageOptions.some((option) => option.includes('Renamed base'))) {
    throw new Error(`inspector image picker missing the mapped image: ${JSON.stringify(addedImageOptions)}`)
  }
  if (addedImageOptions.some((option) => option.includes('Other image'))) {
    throw new Error(`inspector lists a non-mapped image: ${JSON.stringify(addedImageOptions)}`)
  }
  if (batchNode?.image !== 'base.qcow2') throw new Error(`saved batch node has the wrong image: ${batchNode?.image}`)
  if (iolNode?.image !== '') throw new Error(`unmapped template got an image: ${iolNode?.image}`)
  if (!/save conflict/i.test(conflictText)) throw new Error('conflict dialog missing')
  if (putCountAfterDebounce !== putCountAfterCancel || resolveControlCount !== 1 || !draftDirtyAfterCancel) {
    throw new Error(`cancelled conflict did not stay recoverable: ${JSON.stringify({
      putCountAfterCancel, putCountAfterDebounce, resolveControlCount, draftDirtyAfterCancel
    })}`)
  }
  const dismissedRevision = (conflictText.match(/remote revision (\d+)/) || [])[1]
  if (!dismissedRevision || !new RegExp(`revision ${dismissedRevision}`).test(conflictBannerText)
    || !new RegExp(`remote revision ${dismissedRevision}`).test(reopenedConflictText)) {
    throw new Error(`Resolve did not reuse the dismissed revision: ${conflictBannerText}/${reopenedConflictText}`)
  }
  const retried = retriedModalCount === 1
    && /save conflict/i.test(retriedConflictText) && /remote revision/i.test(retriedConflictText)
  const retriedSuccessfully = retriedModalCount === 0 && /^saved/i.test(retriedSaveLabel)
  if (putCountAfterRetry !== putCountBeforeRetry + 1 || (!retried && !retriedSuccessfully)) {
    throw new Error(`Ctrl+S after Cancel did not surface a current result: ${JSON.stringify({
      putCountBeforeRetry, putCountAfterRetry, retriedModalCount, retriedConflictText, retriedSaveLabel
    })}`)
  }
  if (Object.values(viewerAdminPanelCounts).some((count) => count !== 0)) {
    throw new Error(`admin panels leaked into the viewer DOM: ${JSON.stringify(viewerAdminPanelCounts)}`)
  }
  if (!captureEvidence.phoneDock?.visible || !captureEvidence.phoneDock.insideViewport
    || captureEvidence.phoneDock.captureTabs !== 1 || captureEvidence.phoneDock.consoleTabs !== 1
    || !captureEvidence.phoneDock.capturePaneVisible || captureEvidence.phoneDock.captureRows < 1) {
    throw new Error(`phone capture/console tabs are not usable: ${JSON.stringify(captureEvidence.phoneDock)}`)
  }
  if (!consoleTab.trim()) throw new Error('console tab missing')
  if (xtermCount < 1) throw new Error('xterm not mounted')
  if (tableRows < 5) throw new Error('table fallback missing nodes')
  if (dockPersists !== 1) throw new Error('console dock did not persist across routes')
  // Owner-approved loaded-host allowance: measured open times range 2.9-7.4 s
  // on this host. Still a coarse guard that catches pathological regressions.
  if (fiftyMs > 10000) throw new Error(`50-node editor open took ${fiftyMs}ms`)
  // Coarse regression guard, not an SLA. A loaded CI/dev host (for example an
  // unrelated VM competing for CPU) can push a 100-node open past 10s without
  // any editor regression; keep the measurement and all graph correctness
  // assertions, but allow a loaded-host margin before flagging a real slowdown.
  if (largeMs > 20000) throw new Error(`100-node editor open took ${largeMs}ms`)
  if (linkedBefore[0] !== '2' || linkedBefore[1] !== '1' || linkedBefore[2] !== '1') {
    throw new Error(`linked lab did not load 2 nodes / 1 network / 1 direct link: ${linkedBefore}`)
  }
  if (linkedNetworkNodesBefore !== 0) {
    throw new Error(`two-endpoint bridge still rendered a network node: ${linkedNetworkNodesBefore}`)
  }
  if (linkedDirectTags.length !== 2 || !linkedDirectTags.includes('e0/0')) {
    throw new Error(`direct link did not show both port tags: ${JSON.stringify(linkedDirectTags)}`)
  }
  if (linkedAfter[0] !== '1' || linkedAfter[1] !== '1' || linkedAfter[2] !== '1') {
    throw new Error(`node deletion did not detach only its interface: ${linkedAfter}`)
  }
  if (linkedNetworkBadgeAfter !== '1') {
    throw new Error(`network did not stay visible with one attachment: ${linkedNetworkBadgeAfter}`)
  }
  if (linkedRemaining.length !== 1) throw new Error(`node deletion left ${linkedRemaining.length} nodes: ${JSON.stringify(linkedRemaining)}`)
  if (linkedRemaining[0].network_id !== '1') {
    throw new Error(`peer port was detached from the standalone network: ${JSON.stringify(linkedRemaining)}`)
  }
  if (linkedNetworksAfterSave !== 1) {
    throw new Error(`saved lab lost the standalone network: ${JSON.stringify(prunedState.network_list)}`)
  }
  if (networkNodesBefore !== 1 || networkLabelBefore !== 'lan-a' || networkEdgesBefore !== 1) {
    throw new Error(`existing network did not render: ${networkNodesBefore}/${networkLabelBefore}/${networkEdgesBefore}`)
  }
  if (networkNodesAfterLinkDelete !== 1) throw new Error('deleting a link removed the network node')
  if (!addedNetworkFields || addedNetworkFields.name !== 'lan-b' || addedNetworkFields.type !== 'bridge') {
    throw new Error(`added network was not persisted: ${JSON.stringify(addedNetworkFields)}`)
  }
  if (addedNetworkFields.icon !== 'lan.png') throw new Error(`added network icon is wrong: ${addedNetworkFields.icon}`)
  if (!Number.isInteger(addedNetworkFields.left) || !Number.isInteger(addedNetworkFields.top)) {
    throw new Error(`added network position is not persisted: ${JSON.stringify(addedNetworkFields)}`)
  }
  if (!/joins lan-b/.test(attachSummary)) throw new Error(`attach summary is wrong: ${attachSummary}`)
  if (spokeEdgesAfterAttach !== 2) throw new Error(`attach did not add a spoke: ${spokeEdgesAfterAttach}`)
  if (attachedInterfaceNetwork !== addedNetworkFields.id) {
    throw new Error(`attached interface was not saved: ${attachedInterfaceNetwork} != ${addedNetworkFields.id}`)
  }
  if (networksAfterLinkDelete !== 2) throw new Error(`link deletion removed a network node: ${networksAfterLinkDelete}`)
  if (savedNetworksAfterLinkDelete !== 2) {
    throw new Error(`saved lab lost a network after link deletion: ${savedNetworksAfterLinkDelete}`)
  }
  if (savedNetworkListAfterDeviceDelete !== 1) {
    throw new Error(`device deletion removed the network: ${savedNetworkListAfterDeviceDelete}`)
  }
  if (savedNetworkListAfterNetworkDelete !== 0 || detachedAfterNetworkDelete !== '') {
    throw new Error(`network deletion did not detach its interfaces: ${savedNetworkListAfterNetworkDelete}/${detachedAfterNetworkDelete}`)
  }
  // Owner label/search, import collision naming and Table alignment.
  if (ownerCellText !== 'admin' || /user1/.test(ownerCellText)) {
    throw new Error(`owner label is not the current username: ${ownerCellText}`)
  }
  if (!ownerActions.includes('Delete')) throw new Error(`owner actions lost Delete: ${ownerActions}`)
  if (importIds.length !== 2 || new Set(importIds).size !== 2) throw new Error(`import ids collided: ${JSON.stringify(importIds)}`)
  if (!importRows.some((row) => /\beve-lab\b/.test(row)) || !importRows.some((row) => /eve-lab-2/.test(row))) {
    throw new Error(`repeated imports did not get distinct names: ${JSON.stringify(importRows)}`)
  }
  if (yamlCollision.length !== 2 || yamlCollision.some((lab) => lab.name !== 'YAML File Lab')
    || new Set(yamlCollision.map((lab) => lab.id)).size !== 2) {
    throw new Error(`YAML imports should keep their unsuffixed name and distinct ids: ${JSON.stringify(yamlCollision)}`)
  }
  if (tableHeaders.join(',') !== 'Name,Type,Image,Ports,State'
    || tableCellCounts.some((count) => count !== tableHeaders.length)) {
    throw new Error(`Table headers/cells are misaligned: ${JSON.stringify({ tableHeaders, tableCellCounts })}`)
  }
  if (!tableStateCells.some((state) => /running/i.test(state))) throw new Error(`Table did not show running state: ${tableStateCells}`)
  if (unknownStateCells.length < 1 || unknownStateCells.some((state) => !/^unknown$/i.test(state))) {
    throw new Error(`failed status request did not show unknown: ${unknownStateCells}`)
  }
  // Deterministic placement: three separate adds, no overlap with the graph.
  if (placementPositions.length !== 3 || new Set(placementPositions.map((position) => `${position.x}:${position.y}`)).size !== 3) {
    throw new Error(`top-bar adds reused a position: ${JSON.stringify(placementPositions)}`)
  }
  for (const position of placementPositions) {
    for (const occupied of occupiedPositions) {
      if (footprintsOverlap(position, occupied)) throw new Error(`new node overlaps existing object: ${JSON.stringify({ position, occupied })}`)
    }
  }
  placementPositions.forEach((position, index) => placementPositions.slice(index + 1).forEach((later) => {
    if (footprintsOverlap(position, later)) throw new Error(`new nodes overlap: ${JSON.stringify(placementPositions)}`)
  }))
  // Confirmation: cancel is a no-op, accept deletes once and detaches the port.
  if (!/PC1/.test(deleteConfirmMessage) || !/interfaces.*detached/i.test(deleteConfirmMessage)
    || !/networks.*remain/i.test(deleteConfirmMessage) || !/stopped and wiped.*saved/i.test(deleteConfirmMessage)) {
    throw new Error(`delete confirmation message incomplete: ${deleteConfirmMessage}`)
  }
  if (cancelledDeleteCount !== 2 || cancelledAttachment !== '1') {
    throw new Error(`cancelled deletion changed the lab: ${cancelledDeleteCount}/${cancelledAttachment}`)
  }
  if (acceptedNodeCount !== 1 || acceptedNetworkCount !== 1 || acceptedAttachments.includes('1')) {
    throw new Error(`accepted deletion changed the wrong objects: ${JSON.stringify({ acceptedNodeCount, acceptedNetworkCount, acceptedAttachments })}`)
  }
  // RAM: client validation and the mock server both reject zero and 1 TiB.
  if (!/64 and 131072/i.test(ramZeroError) || !/64 and 131072/i.test(ramTeraError)) {
    throw new Error(`RAM errors missing: ${JSON.stringify({ ramZeroError, ramTeraError })}`)
  }
  if (!/unsaved/i.test(ramZeroDirty)) throw new Error(`invalid RAM claimed a save: ${ramZeroDirty}`)
  if (ramBeforeBoundaries !== 128 || ramAt64 !== 64 || ramAtMax !== 131072) {
    throw new Error(`RAM boundaries were not saved correctly: ${JSON.stringify({ ramBeforeBoundaries, ramAt64, ramAtMax })}`)
  }
  if (collapseStartBadge !== '1' || collapseStartEdges !== 1) {
    throw new Error(`one-attachment network did not render visibly: ${collapseStartBadge}/${collapseStartEdges}`)
  }
  if (collapsedNetworkNodes !== 0 || collapsedEdges !== 1) {
    throw new Error(`two-endpoint network did not collapse: ${collapsedNetworkNodes}/${collapsedEdges}`)
  }
  if (expandedNetworkNodes !== 1 || expandedBadge !== '3' || expandedEdges !== 3) {
    throw new Error(`third attachment did not expand the network: ${expandedNetworkNodes}/${expandedBadge}/${expandedEdges}`)
  }
  if (!expandedNetwork || expandedRefs.length !== 3) {
    throw new Error(`expanded network was not saved with three refs: ${JSON.stringify(expandedRefs)}`)
  }
  if (yamlNetworkCount !== 0 || yamlDirectEdgeCount !== 1) {
    throw new Error(`YAML two-endpoint bridge did not render as a direct link: ${yamlNetworkCount}/${yamlDirectEdgeCount}`)
  }
  if (!yamlDirectTags.includes('e0/0') || yamlDirectTags.length !== 2) {
    throw new Error(`YAML direct link lost its port tags: ${JSON.stringify(yamlDirectTags)}`)
  }
  if (!yamlTableNetworks.includes('lan-a')) {
    throw new Error(`YAML network is missing from the Table view: ${yamlTableNetworks}`)
  }
  if (yamlSavedNetworkName !== 'lan-a' || yamlSavedNetworkInterface !== '1' || yamlSavedPeerInterface !== '1') {
    throw new Error(`YAML network did not survive a save: ${yamlSavedNetworkName}/${yamlSavedNetworkInterface}/${yamlSavedPeerInterface}`)
  }
  if (imagesAfterDelete !== 0) throw new Error('image delete failed')
  if (usersRowsAdmin !== 3) throw new Error(`users tab listed ${usersRowsAdmin} users`)
  if (!usersAdminRow.includes('(you)') || !usersAdminRow.includes('admin')) throw new Error(`admin row is missing the self marker or role: ${usersAdminRow}`)
  if (usersSelfBadge !== '(you)') throw new Error(`self marker is wrong: ${usersSelfBadge}`)
  if (!selfRoleDisabled) throw new Error('role select is editable for your own account')
  if (addGeneratedPassword.length < 16) throw new Error('created user did not get a generated one-time password')
  const expectedCreatedExpiration = Math.floor(new Date('2026-12-31T23:59:59').getTime() / 1000)
  if (createdUserExpiration !== expectedCreatedExpiration) {
    throw new Error(`create sent expiration ${createdUserExpiration}, expected end-of-day ${expectedCreatedExpiration}`)
  }
  if (addPasswordOnceVisible !== 0) throw new Error('create form is still visible after generating a password')
  if (addPasswordCleared !== 0) throw new Error('generated password survived closing the add dialog')
  if (editedUserRole.toLowerCase() !== 'user') throw new Error(`edited user role was not applied: ${editedUserRole}`)
  if (resetGeneratedPassword.length < 16) throw new Error('password reset did not return a generated password')
  if (!/kept/i.test(deleteDialogText) || !/running/i.test(deleteDialogText)) {
    throw new Error(`delete dialog does not explain the lab policy: ${deleteDialogText}`)
  }
  if (deleteWithLabs?.type !== 'delete' || deleteWithLabs.delete_labs !== true) {
    throw new Error(`delete with labs sent the wrong flag: ${JSON.stringify(deleteWithLabs)}`)
  }
  if (deleteWithoutLabs?.type !== 'delete' || deleteWithoutLabs.delete_labs !== false) {
    throw new Error(`delete without labs sent the wrong flag: ${JSON.stringify(deleteWithoutLabs)}`)
  }
  if (selfDeleteDialogOpen !== 1) throw new Error('self-delete guard closed the dialog')
  if (!/do not match/i.test(passwordMismatchText)) throw new Error(`password confirmation was not validated: ${passwordMismatchText}`)
  if (typedCreateAction?.type !== 'create' || typedCreateAction.password_generated !== false) {
    throw new Error(`typed create reported a generated password: ${JSON.stringify(typedCreateAction)}`)
  }
  if (typedAddSecretPanel !== 0) throw new Error('typed create showed a one-time password panel')
  if (typedResetAction?.type !== 'password' || typedResetAction.password_generated !== false) {
    throw new Error(`typed reset reported a generated password: ${JSON.stringify(typedResetAction)}`)
  }
  if (typedResetSecretPanel !== 0) throw new Error('typed reset showed a one-time password panel')
  if (adminDemoTabCount !== 1) throw new Error(`admin Demo tab count is ${adminDemoTabCount}`)
  if (demoPanelTemplates < 2) throw new Error(`demo allowlist loaded ${demoPanelTemplates} templates`)
  if (demoSecretStatus !== 'configured') throw new Error(`demo secret status is ${demoSecretStatus}`)
  if (demoLastSweepBefore !== 'never') throw new Error(`demo last sweep did not start empty: ${demoLastSweepBefore}`)
  if (!demoLastSweepAfter || demoLastSweepAfter === 'never') {
    throw new Error(`demo last sweep did not refresh after sweeping: ${demoLastSweepAfter}`)
  }
  if (demoMemoryBefore !== '8192 MB' || demoMemoryAfter !== '6144 MB') {
    throw new Error(`demo memory status did not refresh: ${demoMemoryBefore} -> ${demoMemoryAfter}`)
  }
  if (demoGuestsBefore !== '0' || demoNodesBefore !== '1') {
    throw new Error(`demo counts are wrong: guests=${demoGuestsBefore} nodes=${demoNodesBefore}`)
  }
  if (demoGuestLabs !== '2' || demoGuestBytes !== '1.5 MiB' || demoGuestSnapshots !== '1') {
    throw new Error(`demo guest footprint is wrong: labs=${demoGuestLabs} bytes=${demoGuestBytes} snapshots=${demoGuestSnapshots}`)
  }
  if (!/Sweep complete: 2 guests purged, 3 labs wiped, 1 node stopped; 4 guest files and 2 snapshots removed\./.test(demoSweepToast)) {
    throw new Error(`demo sweep toast is wrong: ${demoSweepToast}`)
  }
  if (
    demoSweepSummary?.guests_purged !== 2 ||
    demoSweepSummary?.labs_wiped !== 3 ||
    demoSweepSummary?.nodes_reaped !== 1 ||
    demoSweepSummary?.guest_files_removed !== 4 ||
    demoSweepSummary?.snapshots_removed !== 2
  ) {
    throw new Error(`demo sweep summary is wrong: ${JSON.stringify(demoSweepSummary)}`)
  }
  if (viewerHasHostTab !== 0) throw new Error('non-admin still sees the admin-only Host tab')
  if (viewerHasUsersTab !== 0) throw new Error('non-admin still sees the Users tab')
  if (viewerHasDemoTab !== 0) throw new Error('non-admin still sees the Demo tab')
  if (viewerHasLogsTab !== 0) throw new Error('non-admin still sees the admin-only Logs tab')
  if (viewerHasBackupTab !== 0) throw new Error('non-admin still sees the admin-only Backup tab')
  if (viewerTabNames.join(',') !== 'Settings,AI & MCP,Tokens,About') {
    throw new Error(`non-admin System tabs are wrong: ${JSON.stringify(viewerTabNames)}`)
  }
  if (viewerSettingsFormCount !== 0) throw new Error('non-admin still sees the instance settings form')
  if (viewerAiSettingsInSettings !== 0) throw new Error('AI & MCP panel is still nested in Settings')
  if (viewerAiTabCount !== 1 || viewerAiSettingsAvailable !== 1 || viewerAiMcpHeadingCount !== 1) {
    throw new Error(`non-admin cannot use dedicated AI & MCP tab: ${viewerAiTabCount}/${viewerAiSettingsAvailable}/${viewerAiMcpHeadingCount}`)
  }
  if (viewerProviderManagerButton !== 0) throw new Error('non-admin can see the provider manager control')
  if (viewerRetentionHeadingCount !== 0) throw new Error('non-admin still sees the Retention and limits section')
  if (viewerSessionTtlFields !== 0) throw new Error('non-admin still sees the Session TTL field')
  if (viewerMaxUploadFields !== 0) throw new Error('non-admin still sees the Max upload field')
  if (usersForbidden !== 403) throw new Error(`GET /api/v2/users returned ${usersForbidden} for a non-admin`)
  if (remainingUsernames.some((username) => username === 'e2e-editor' || username === 'e2e-temp')) {
    throw new Error(`deleted users are still listed: ${JSON.stringify(remainingUsernames)}`)
  }
  if (guestDisabledStatus !== 404) throw new Error(`guest endpoint returned ${guestDisabledStatus} while demo was disabled`)
  if (guestFullStatus !== 403) throw new Error(`guest endpoint returned ${guestFullStatus} when the demo was full`)
  if (guestWithoutTokenStatus !== 422) {
    throw new Error(`guest endpoint returned ${guestWithoutTokenStatus} without a Turnstile token`)
  }
  if (executeOnSubmitCount !== 1) {
    throw new Error(`Turnstile execute ran ${executeOnSubmitCount} times on submit`)
  }
  if (executeOnSubmitWidgetId !== 'e2e-turnstile-guest') {
    throw new Error(`Turnstile execute got widget id ${executeOnSubmitWidgetId}`)
  }
  if (!renderedTurnstileActions.includes('guest') || !renderedTurnstileActions.includes('login')) {
    throw new Error(`expected guest and login widgets, rendered ${JSON.stringify(renderedTurnstileActions)}`)
  }
  if (!demoLandingUrl.includes('mode=demo') || !demoPanelPrimary) {
    throw new Error(`demo landing did not select the demo panel: ${demoLandingUrl} primary=${demoPanelPrimary}`)
  }
  if (!/No labs yet/.test(guestEmpty)) throw new Error(`guest lab list is not empty: ${guestEmpty}`)
  if (guestMe.user?.role !== 'editor' || guestMe.user?.guest !== true || !/^g-[0-9a-f]{16}$/.test(guestMe.user?.username || '')) {
    throw new Error(`guest session shape is wrong: ${JSON.stringify(guestMe.user)}`)
  }
  if (!/start/i.test(startToast)) throw new Error('start job toast missing')
  if (!staleCsrfRecovered) {
    throw new Error(`stale-CSRF two-tab save did not recover: revision ${recoveredRevision}`)
  }
  if (!/Save conflict/i.test(staleRevisionConflict) || !/remote revision \d+/i.test(staleRevisionConflict)) {
    throw new Error(`stale revision did not reach the conflict dialog: ${staleRevisionConflict}`)
  }
  if (/Invalid CSRF token/i.test(staleRevisionConflict)) {
    throw new Error(`CSRF error masked the revision conflict: ${staleRevisionConflict}`)
  }
  if (!/unsaved changes/i.test(expiredDraftWarning)) {
    throw new Error(`session-expiry redirect did not warn about the draft: ${expiredDraftWarning}`)
  }
  if (!expiredDraftKept) throw new Error('cancelling the leave warning discarded the in-memory draft')
  if (expiredSessionNext !== '/labs/lab1') {
    throw new Error(`login recovery did not preserve next: ${expiredSessionNext}`)
  }
  if (!dirtyNavigation.cancelled?.prompted || !/unsaved changes/i.test(dirtyNavigation.cancelMessage || '')
    || dirtyNavigation.cancelled.path !== '/ui/labs/lab1'
    || dirtyNavigation.cancelled.draft !== 'Browser Draft A'
    || dirtyNavigation.cancelled.lab2Gets !== 0) {
    throw new Error(`cancelled dirty lab switch was not preserved: ${JSON.stringify(dirtyNavigation.cancelled)}`)
  }
  if (!dirtyNavigation.accepted?.prompted || dirtyNavigation.accepted.path !== '/ui/labs/lab2'
    || !dirtyNavigation.accepted.loadedB || dirtyNavigation.accepted.name !== 'Other Lab'
    || !dirtyNavigation.accepted.saveState || /unsaved|saving/i.test(dirtyNavigation.accepted.saveState)
    || dirtyNavigation.accepted.putsAfterLoad !== 0
    || !dirtyNavigation.accepted.nodes.some((text) => text.includes('Other Router'))
    || dirtyNavigation.accepted.lastPut?.name !== 'Other Lab Edited'
    || dirtyNavigation.accepted.lastPut?.revision !== 4
    || JSON.stringify(dirtyNavigation.accepted.lastPut?.node_ids) !== JSON.stringify(['7'])
    || JSON.stringify(dirtyNavigation.accepted.lastPut?.node_names) !== JSON.stringify(['Other Router'])) {
    throw new Error(`accepted dirty lab switch sent stale lab1 data: ${JSON.stringify(dirtyNavigation.accepted)}`)
  }
  const host = hostEvidence
  if (!host.hostTypeOptions.includes('host')) throw new Error(`admin picker hidden the host type: ${JSON.stringify(host.hostTypeOptions)}`)
  if (host.hostCount.value !== '1' || !host.hostCount.disabled) throw new Error(`host count was not forced to 1: ${JSON.stringify(host.hostCount)}`)
  if (!host.hostUplinkOptions.includes('br0') || !host.hostUplinkOptions.includes('pnet0')) {
    throw new Error(`host uplink allowlist missing: ${JSON.stringify(host.hostUplinkOptions)}`)
  }
  for (const phrase of ['direct L2', 'NAT', 'DHCP', 'own IP', 'STP/LLDP/LACP', 'host LAN']) {
    if (!host.hostSecurityWarning.includes(phrase)) throw new Error(`host warning missing "${phrase}": ${host.hostSecurityWarning}`)
  }
  if (host.adminHostNodeIcon !== '/images/icons/cloud.png') throw new Error(`host network did not use the cloud icon: ${host.adminHostNodeIcon}`)
  if (!host.adminAddedHost || host.adminAddedHost.type !== 'host' || host.adminAddedHost.uplink !== 'br0') {
    throw new Error(`admin host network was not saved with its binding: ${JSON.stringify(host.adminAddedHost)}`)
  }
  if (host.hostAttachedInterface !== host.adminAddedHost.id) throw new Error(`admin could not attach to the host network: ${host.hostAttachedInterface}`)
  if (host.editorTypeOptions.includes('host')) throw new Error(`editor saw the host type: ${JSON.stringify(host.editorTypeOptions)}`)
  if (host.hostRequestsAfterEditorOpen !== host.hostRequestsBeforeEditor || host.hostNonAdminRequests !== 0) {
    throw new Error(`editor requested the admin-only host status: ${JSON.stringify({
      before: host.hostRequestsBeforeEditor, after: host.hostRequestsAfterEditorOpen, nonAdmin: host.hostNonAdminRequests
    })}`)
  }
  if (!/br0/.test(host.editorReadOnlyBinding) || !host.editorReadOnlyType || host.editorDeleteButtons !== 0) {
    throw new Error(`editor host inspector is not read-only: ${JSON.stringify({
      binding: host.editorReadOnlyBinding, typeDisabled: host.editorReadOnlyType, deleteButtons: host.editorDeleteButtons
    })}`)
  }
  if (host.editorHostUplinkSectionCount !== 1 || !/^host uplink$/i.test(host.editorHostUplinkSummary)
    || host.editorHostResourceSectionCount !== 0) {
    throw new Error(`editor host binding is not in a Host uplink section: ${JSON.stringify({
      summary: host.editorHostUplinkSummary,
      sections: host.editorHostUplinkSectionCount,
      resources: host.editorHostResourceSectionCount
    })}`)
  }
  if (host.editorAttachedInterface !== host.adminAddedHost.id) throw new Error(`editor could not attach to the host network: ${host.editorAttachedInterface}`)
  if (!host.editorSavedHost || host.editorSavedHost.type !== 'host' || host.editorSavedHost.uplink !== 'br0') {
    throw new Error(`editor save lost the host binding: ${JSON.stringify(host.editorSavedHost)}`)
  }
  for (const [label, status, message] of [
    ['add', host.editorAddStatus, host.editorAddMessage],
    ['rebind', host.editorRebindStatus, host.editorRebindMessage],
    ['delete', host.editorDeleteStatus, host.editorDeleteMessage]
  ]) {
    if (status !== 403 || !/administrator/i.test(message)) throw new Error(`editor ${label} was not rejected: ${status}/${message}`)
  }
  if (!/No host uplinks/i.test(host.emptyUplinksError) || !host.emptyUplinksAddDisabled) {
    throw new Error(`empty allowlist did not disable Add: ${host.emptyUplinksError}/${host.emptyUplinksAddDisabled}`)
  }
  if (!/unreachable|agent/i.test(host.unreachableError) || !host.unreachableAddDisabled) {
    throw new Error(`unreachable agent did not disable Add: ${host.unreachableError}/${host.unreachableAddDisabled}`)
  }
  if (!/not an available Linux bridge/i.test(host.startHostError)) throw new Error(`start did not explain the missing host bridge: ${host.startHostError}`)
  if (!/administrator/i.test(host.editorYamlHint) || !host.editorYamlApplyDisabled) throw new Error(`YAML Apply hint/gate missing: ${host.editorYamlHint}`)
  if (!host.editorDuplicateDisabled || host.editorDuplicateHint !== 1) throw new Error('Duplicate hint/gate missing')
  if (!/administrator/i.test(host.editorRestoreHint) || !host.editorRestoreDisabled) throw new Error(`Restore hint/gate missing: ${host.editorRestoreHint}`)
  for (const [label, denied] of [
    ['apply', host.editorApplyDenied], ['duplicate', host.editorDuplicateDenied], ['restore', host.editorRestoreDenied]
  ]) {
    if (denied.status !== 403) throw new Error(`editor ${label} was accepted by the API: ${JSON.stringify(denied)}`)
  }
  if (host.pageErrors.length) throw new Error(`host network page errors: ${host.pageErrors.join('; ')}`)

  const shell = shellAcceptance
  for (const [name, geometry] of Object.entries(shell.desktop.routeGeometry)) {
    if (geometry.header || geometry.statusNodes !== 0 || /system online/i.test(geometry.footerText)) {
      throw new Error(`${name} shell still renders a header or online status: ${JSON.stringify(geometry)}`)
    }
    if (Math.abs(geometry.rail.top) > 1 || Math.abs(geometry.main.top) > 1) {
      throw new Error(`${name} main pane does not begin at the viewport top: ${JSON.stringify(geometry)}`)
    }
    if (!(geometry.card.bottom <= geometry.version.top + 1) || !(geometry.version.bottom <= 1000 + 1)) {
      throw new Error(`${name} account card is not above the visible version: ${JSON.stringify(geometry)}`)
    }
    if (!(geometry.card.left >= geometry.rail.left - 1) || !(geometry.card.right <= geometry.rail.right + 1)
      || !(geometry.version.right <= geometry.rail.right + 1)
      || geometry.scrollWidth > geometry.clientWidth + 1) {
      throw new Error(`${name} shell layout overflows or clips the account/version: ${JSON.stringify(geometry)}`)
    }
  }
  const desktopScroll = shell.desktop.scroll
  if (!(desktopScroll.before.mainScrollHeight > desktopScroll.before.mainClientHeight)
    || !(desktopScroll.after.mainScrollTop > desktopScroll.before.mainScrollTop)
    || desktopScroll.before.windowScrollY !== 0 || desktopScroll.after.windowScrollY !== 0
    || Math.abs(desktopScroll.after.footer.top - desktopScroll.before.footer.top) > 1) {
    throw new Error(`only the main pane should scroll on long pages: ${JSON.stringify(desktopScroll)}`)
  }
  const wideEdge = shell.desktop.wideEdge
  if (!(wideEdge.rail.width > 150) || Math.abs(wideEdge.main.top) > 1
    || !(wideEdge.card.bottom <= wideEdge.version.top + 1)
    || wideEdge.toggleDisplay !== 'none' || wideEdge.brandWordDisplay === 'none'
    || wideEdge.scrollWidth > wideEdge.clientWidth + 1) {
    throw new Error(`1181px full sidebar layout is wrong: ${JSON.stringify(wideEdge)}`)
  }

  for (const [width, evidence] of Object.entries(shell.compact.widths)) {
    const layout = evidence.beforeFocus
    if (!(layout.rail.width <= 61) || layout.brandWordDisplay !== 'none'
      || layout.accountTextDisplay !== 'none' || layout.avatarDisplay === 'none'
      || !(layout.identityTabIndex >= 0)
      || !layout.identityLabel.includes('LongMixedCaseUser') || !layout.identityLabel.includes('user')
      || !layout.identityTitle.includes('LongMixedCaseUser') || !layout.identityTitle.includes('user')
      || JSON.stringify(layout.linkLabels) !== JSON.stringify(['Labs', 'Appliances', 'System'])
      || layout.toggleDisplay !== 'none'
      || layout.railScrollWidth > layout.railClientWidth + 1
      || layout.pageScrollWidth > layout.pageClientWidth + 1
      || !(layout.logout.left >= layout.rail.left - 1)
      || !(layout.logout.right <= layout.rail.right + 1)
      || !(layout.version.left >= layout.rail.left - 1)
      || !(layout.version.right <= layout.rail.right + 1)) {
      throw new Error(`compact rail layout failed at ${width}px: ${JSON.stringify(layout)}`)
    }
    const focus = evidence.focusEvidence
    if (!String(focus.activeClass).includes('account-identity')
      || !focus.activeLabel.includes('LongMixedCaseUser') || !focus.activeLabel.includes('user')
      || !focus.tooltipText.includes('LongMixedCaseUser') || !focus.tooltipText.includes('user')
      || focus.tooltipDisplay === 'none' || !focus.tooltipBox
      || !(focus.tooltipBox.width > 0) || focus.tooltipBox.left < 0
      || focus.tooltipBox.top < 0
      || focus.tooltipBox.right > focus.viewport.width + 1
      || focus.tooltipBox.bottom > focus.viewport.height + 1) {
      throw new Error(`compact identity is not keyboard discoverable at ${width}px: ${JSON.stringify(focus)}`)
    }
  }
  if (shell.compact.logout.focused !== 'Log out' || !shell.compact.logout.landedOnLogin) {
    throw new Error(`compact logout failed: ${JSON.stringify(shell.compact.logout)}`)
  }

  for (const [width, evidence] of Object.entries(shell.mobile.widths)) {
    if (!evidence.closed.toggleVisible || evidence.closed.toggleLabel !== 'Open navigation'
      || evidence.closed.toggleControls !== 'primary-nav' || evidence.closed.expanded !== 'false'
      || evidence.closed.railVisibility !== 'hidden' || evidence.closed.scrim !== 0
      || evidence.tabTargets.some((inside) => inside)) {
      throw new Error(`mobile navigation closed state failed at ${width}px: ${JSON.stringify(evidence)}`)
    }
    if (!evidence.firstLinkFocused || !evidence.escapeFocus || !evidence.scrimFocus || !evidence.routeFocus) {
      throw new Error(`mobile drawer interactions failed at ${width}px: ${JSON.stringify(evidence)}`)
    }
    const opened = evidence.opened
    const widthNumber = Number(width)
    if (Math.abs(opened.rail.top) > 1 || Math.abs(opened.scrim.top) > 1
      || opened.scrim.left > 1 || opened.scrim.right < widthNumber - 1
      || opened.scrim.bottom < (widthNumber === 390 ? 844 : 900) - 1
      || !opened.toggleVisible || !(opened.card.width > 0)
      || opened.usernameDisplay === 'none' || opened.username !== 'admin'
      || !opened.logoutVisible) {
      throw new Error(`mobile drawer layout failed at ${width}px: ${JSON.stringify(opened)}`)
    }
  }
  if (shell.mobile.resizeAcross.drawerOpen || shell.mobile.resizeAcross.scrim !== 0
    || shell.mobile.resizeAcross.toggleDisplay !== 'none' || shell.mobile.resizeAcross.focusedToggle) {
    throw new Error(`resizing across the mobile breakpoint left a stale drawer/scrim/focus: ${JSON.stringify(shell.mobile.resizeAcross)}`)
  }
  const landscape = shell.mobile.landscape
  if (!(landscape.logout.width > 0) || landscape.logout.top < 0
    || landscape.logout.bottom > landscape.viewport.height + 1
    || landscape.version.bottom > landscape.viewport.height + 1
    || landscape.pageScrollWidth > landscape.pageClientWidth + 1) {
    throw new Error(`short landscape drawer footer is unreachable: ${JSON.stringify(landscape)}`)
  }
  const mobileLogout = shell.mobile.logout
  if (Object.values(mobileLogout.loginShell).some((count) => count !== 0)
    || Object.values(mobileLogout.setupShell).some((count) => count !== 0)
    || mobileLogout.protectedNext !== '/system?tab=Settings') {
    throw new Error(`mobile logout or bare shell check failed: ${JSON.stringify(mobileLogout)}`)
  }

  const adminSettings = shell.adminSettings
  if (JSON.stringify(adminSettings.sectionOrder) !== JSON.stringify(['account', 'instance', 'maintenance'])) {
    throw new Error(`admin Settings section order is wrong: ${JSON.stringify(adminSettings.sectionOrder)}`)
  }
  if (!adminSettings.separateAi?.tabVisible || adminSettings.separateAi?.aiInsideSettings) {
    throw new Error(`AI & MCP is not a dedicated System tab: ${JSON.stringify(adminSettings.separateAi)}`)
  }
  if (!adminSettings.fieldsetWidths.length || adminSettings.fieldsetWidths.some((fieldset) => (
    !(fieldset.width > 0) || fieldset.left < fieldset.panelLeft - 1 || fieldset.right > fieldset.panelRight + 1
  ))) {
    throw new Error(`AI settings fieldsets overflow the Settings container: ${JSON.stringify(adminSettings.fieldsetWidths)}`)
  }
  const aiSave = adminSettings.save
  if (!aiSave.tokenCleared || aiSave.secretInDom || aiSave.aiSettingsPuts !== 1
    || aiSave.systemSettingsPuts !== 0 || !aiSave.aiTestRequests.includes('mcp')
    || !aiSave.aiTestRequests.includes('model') || aiSave.systemSettingsPutsAfterTests !== 0) {
    throw new Error(`AI save/test mutated or leaked across forms: ${JSON.stringify(aiSave)}`)
  }
  if (!adminSettings.unsavedSecretCleared.tokenEmpty || adminSettings.unsavedSecretCleared.secretInDom
    || !adminSettings.unsavedSecretCleared.hashCleared) {
    throw new Error(`unsaved AI credentials or fragment survived a tab change: ${JSON.stringify(adminSettings.unsavedSecretCleared)}`)
  }
  const redirectTarget = new URL(adminSettings.redirectUrl)
  if (redirectTarget.pathname !== '/ui/system'
    || redirectTarget.searchParams.get('tab') !== 'AI & MCP'
    || redirectTarget.searchParams.get('from') !== 'bookmark'
    || redirectTarget.hash !== '' || !adminSettings.redirectStable
    || adminSettings.refreshedHeading.hash !== ''
    || adminSettings.refreshedHeading.tab !== 'AI & MCP'
    || adminSettings.refreshedHeading.focusedId !== 'ai-mcp-title'
    || adminSettings.ordinarySettings.hash !== ''
    || adminSettings.ordinarySettings.tab !== 'AI & MCP'
    || adminSettings.ordinarySettings.focusedHeading) {
    throw new Error(`AI & MCP redirect/focus/tab behavior failed: ${JSON.stringify(adminSettings)}`)
  }
  if (!/temporarily unavailable/i.test(adminSettings.failedLoad.alert)
    || !adminSettings.failedLoad.account || !adminSettings.failedLoad.instanceForm
    || !adminSettings.failedLoad.passwordButton || !adminSettings.failedLoad.retryButton) {
    throw new Error(`failed AI load broke Settings usability: ${JSON.stringify(adminSettings.failedLoad)}`)
  }
  if (!/AI assistant is disabled/i.test(adminSettings.disabledMessages)
    || !/MCP is disabled/i.test(adminSettings.disabledMessages)) {
    throw new Error(`disabled AI/MCP messages missing: ${adminSettings.disabledMessages}`)
  }
  const runtime = adminSettings.runtime
  if (!runtime?.panelVisible || runtime.stateBefore !== 'Off' || runtime.checkedBefore
    || !/AI runtime update failed/i.test(runtime.error)
    || runtime.stateAfterError !== 'Off' || runtime.checkedAfterError || !runtime.noUpdateOnError
    || runtime.stateAfterToggle !== 'On' || !runtime.checkedAfterToggle
    || runtime.updates !== 1 || runtime.lastRuntime?.enabled !== true) {
    throw new Error(`AI runtime toggle behavior failed: ${JSON.stringify(runtime)}`)
  }
  const gate = adminSettings.automaticGate
  if (!gate || gate.before.runtime !== 'Off'
    || !/Unavailable/i.test(gate.before.credential) || gate.before.badgeLive
    || !/unavailable while the AI assistant is disabled/i.test(gate.before.automatic)
    || /guest sessions/i.test(gate.before.automatic)
    || /without creating a token/i.test(gate.before.automatic)
    || gate.on.runtime !== 'On'
    || !/Automatic read-only/i.test(gate.on.credential) || !gate.on.badgeLive
    || !/without creating a token/i.test(gate.on.automatic)
    || gate.on.model !== 'draft-e2e-model' || gate.on.key !== 'sk_e2e_draft_guard'
    || gate.after.runtime !== 'Off'
    || !/Unavailable/i.test(gate.after.credential) || gate.after.badgeLive
    || !/unavailable while the AI assistant is disabled/i.test(gate.after.automatic)
    || /guest sessions/i.test(gate.after.automatic)
    || /without creating a token/i.test(gate.after.automatic)
    || gate.after.model !== 'draft-e2e-model' || gate.after.key !== 'sk_e2e_draft_guard') {
    throw new Error(`automatic MCP readiness gate behavior failed: ${JSON.stringify(gate)}`)
  }
  const shortcutUrl = new URL(adminSettings.shortcut.url)
  if (!adminSettings.shortcut.dialogClosed || shortcutUrl.pathname !== '/ui/system'
    || shortcutUrl.searchParams.get('tab') !== 'AI & MCP' || shortcutUrl.hash !== ''
    || adminSettings.shortcut.tabsAfter.tab !== 'AI & MCP' || adminSettings.shortcut.tabsAfter.hash !== '') {
    throw new Error(`generation shortcut to AI & MCP tab failed: ${JSON.stringify(adminSettings.shortcut)}`)
  }
  const editorEvidence = shell.editor
  if (Object.values(editorEvidence.bare).some((value, index) => (
    index === 3 ? value !== 1 : value !== 0
  ))) {
    throw new Error(`editor is not bare: ${JSON.stringify(editorEvidence.bare)}`)
  }
  if (editorEvidence.dialog.path !== '/ui/labs/lab1' || !editorEvidence.dialog.dialogOpen
    || !editorEvidence.dialog.form || editorEvidence.dialog.manageButton
    || !editorEvidence.dialog.dialogClosed || !editorEvidence.dialog.drawerKept) {
    throw new Error(`editor AI settings dialog regressed: ${JSON.stringify(editorEvidence.dialog)}`)
  }
  const editorAssistant = editorEvidence.assistant
  const renderedAssistant = editorAssistant?.rendered
  if (!renderedAssistant || renderedAssistant.headingText !== 'Topology summary'
    || renderedAssistant.strongText !== 'connected'
    || renderedAssistant.inlineCode !== 'Net-1'
    || renderedAssistant.codeBlock !== 'R1 eth0 -> Net-1'
    || renderedAssistant.unorderedCount !== 2 || renderedAssistant.orderedCount !== 2
    || renderedAssistant.linkHref !== 'https://example.test/docs'
    || renderedAssistant.linkRel !== 'noopener noreferrer nofollow'
    || renderedAssistant.scriptCount !== 0 || renderedAssistant.imageCount !== 0
    || renderedAssistant.unsafeLinkCount !== 0
    || !renderedAssistant.assistantText.includes('<script>alert(1)</script>')
    || !renderedAssistant.assistantText.includes('![remote image](https://images.example.test/pic.png)')
    || !renderedAssistant.assistantText.includes('[unsafe](javascript:alert(1))')
    || renderedAssistant.userText !== editorAssistant.expectedUserText
    || renderedAssistant.userMarkupCount !== 0
    || renderedAssistant.noteReason !== 'provider_length'
    || !/output length limit/i.test(renderedAssistant.noteText)
    || !/may be incomplete/i.test(renderedAssistant.noteText)
    || /\bthe answer is complete\b/i.test(renderedAssistant.noteText)
    || renderedAssistant.assistantMessageCount !== 1 || renderedAssistant.userMessageCount !== 1) {
    throw new Error(`assistant Markdown/truncation rendering failed: ${JSON.stringify(renderedAssistant)}`)
  }
  const drawerGeometry = editorAssistant?.drawer
  const geometryFailures = []
  for (const key of ['desktop', 'wide', 'mobile']) {
    const box = drawerGeometry?.[key]
    if (!box || !box.editorPresent || !box.topbarPresent || !(box.width > 0)
      || box.left < -1 || box.right > box.viewport.width + 1
      || box.top < -1 || box.bottom > box.viewport.height + 1
      || box.pageScrollWidth > box.pageClientWidth + 1) {
      geometryFailures.push(`${key}:bounds=${JSON.stringify(box)}`)
      continue
    }
    if (key === 'mobile') {
      if (box.width < box.viewport.width * 0.9
        || box.left > 20 || box.right < box.viewport.width - 20) {
        geometryFailures.push(`${key}:narrow=${JSON.stringify(box)}`)
      }
    } else if (box.width + 0.5 < box.viewport.width / 3) {
      geometryFailures.push(`${key}:one-third=${JSON.stringify(box)}`)
    }
  }
  if (geometryFailures.length) {
    throw new Error(`assistant drawer geometry failed: ${geometryFailures.join('; ')}`)
  }
  const assistantRequests = editorAssistant?.requests || []
  if (assistantRequests.length !== 1
    || assistantRequests[0].action !== 'followup'
    || assistantRequests[0].message !== editorAssistant.expectedUserText) {
    throw new Error(`assistant mock request evidence is wrong: ${JSON.stringify(assistantRequests)}`)
  }
  const viewerSettings = shell.viewerSettings
  if (viewerSettings.access.instanceForm || viewerSettings.access.maintenance
    || !viewerSettings.access.passwordButton || !viewerSettings.access.aiForm
    || viewerSettings.access.providerManagerButton || viewerSettings.access.providerManagerDialog
    || viewerSettings.access.removeProviderButtons !== 0
    || viewerSettings.access.tokenShortcutHref !== '/ui/system?tab=Tokens'
    || !viewerSettings.access.runtimePanel || viewerSettings.access.runtimeState !== 'On'
    || viewerSettings.access.runtimeToggle
    || !/Automatic read-only/i.test(viewerSettings.access.mcpAutomaticStatus)
    || !/without creating a token/i.test(viewerSettings.access.mcpAutomaticStatus)
    || !/Automatic read-only/i.test(viewerSettings.access.mcpCredentialStatus)
    || !/Generate a Lab/.test(viewerSettings.access.manualTokenHint)
    || !/read\+write/i.test(viewerSettings.access.manualTokenHint)
    || !/No API key will be sent/i.test(viewerSettings.access.providerKeylessWarning)
    || !/keyless self-hosted/i.test(viewerSettings.access.providerKeylessWarning)
    || !/authenticated providers will require an API key/i.test(viewerSettings.access.providerKeylessWarning)
    || !viewerSettings.access.mcpTokenInputEmpty
    || !/read\+write/i.test(viewerSettings.access.mcpTokenPlaceholder)
    || !viewerSettings.keylessWarning?.hiddenWithTypedKey
    || !viewerSettings.keylessWarning?.restoredWithoutKey
    || !viewerSettings.keylessWarning?.mcpTestWithoutManualToken
    || viewerSettings.disabled?.state !== 'Off' || viewerSettings.disabled?.toggle
    || !/Ask an administrator/i.test(viewerSettings.disabled?.message || '')
    || JSON.stringify(viewerSettings.access.tabs) !== JSON.stringify(['Settings', 'AI & MCP', 'Tokens', 'About'])
    || viewerSettings.aiSettingsPuts !== 1 || viewerSettings.systemSettingsPuts !== 0) {
    throw new Error(`viewer AI settings access/save is wrong: ${JSON.stringify(viewerSettings)}`)
  }
  const providerSetup = shellAcceptance.aiProviderSetup
  if (!providerSetup || !providerSetup.workflow.managerVisible
    || !providerSetup.workflow.modalFocused
    || !providerSetup.workflow.addFormHiddenInitially
    || providerSetup.workflow.addButtonLabel !== 'Add a Provider'
    || !providerSetup.workflow.addUrlFocusedOnReveal
    || !providerSetup.workflow.cancelFocusReturned
    || !providerSetup.workflow.addDraftCleared
    || !providerSetup.workflow.addUrlFocusedOnEnterReveal
    || !providerSetup.workflow.addFormHiddenAfterAdd
    || providerSetup.workflow.addButtonAfterAdd !== 'Add a Provider'
    || !providerSetup.workflow.keyboardTrap?.modalFocused
    || providerSetup.workflow.keyboardTrap?.shiftTabWrapped?.inside !== true
    || providerSetup.workflow.keyboardTrap?.shiftTabWrapped?.last !== true
    || providerSetup.workflow.keyboardTrap?.tabWrapped?.inside !== true
    || providerSetup.workflow.keyboardTrap?.tabWrapped?.first !== true
    || providerSetup.workflow.keyboardTrap?.escapeRestoredFocus !== true
    || !providerSetup.workflow.configReadOnly
    || providerSetup.workflow.tokenShortcutHref !== '/ui/system?tab=Tokens'
    || !providerSetup.workflow.addDisabledBeforeConfirm
    || !providerSetup.workflow.lanConfirmation.includes('http://192.168.1.29:14444')
    || providerSetup.workflow.addState?.has_lan_confirmation !== true
    || providerSetup.workflow.addState?.confirm_lan_origin !== 'http://192.168.1.29:14444'
    || !/E2E provider/.test(providerSetup.workflow.providerListAfterAdd)
    || !providerSetup.workflow.providerListAfterAdd.includes('http://192.168.1.29:14444/v1')
    || !providerSetup.workflow.focusRestored
    || !/Unencrypted HTTP provider/i.test(providerSetup.workflow.addHttpWarning)
    || !/model provider API keys/i.test(providerSetup.workflow.addHttpWarning)
    || !/lab context/i.test(providerSetup.workflow.addHttpWarning)
    || !/Unencrypted HTTP provider selected/i.test(providerSetup.workflow.selectedHttpWarning)
    || !/model provider API key/i.test(providerSetup.workflow.selectedHttpWarning)
    || !/lab context/i.test(providerSetup.workflow.selectedHttpWarning)
    || providerSetup.workflow.selectedAfterAdd !== 'custom-1'
    || !providerSetup.workflow.loadedOptions.includes('custom-1-model')
    || providerSetup.workflow.selectedModel !== 'custom-1-model'
    || providerSetup.workflow.providerCreates !== 1
    || providerSetup.workflow.lastSave?.provider !== 'custom-1'
    || providerSetup.workflow.lastSave?.endpoint !== 'http://192.168.1.29:14444/v1'
    || providerSetup.workflow.lastSave?.model !== 'custom-1-model'
    || providerSetup.workflow.lastSave?.has_provider_api_key !== true
    || !providerSetup.workflow.keyClearedAfterSave
    || providerSetup.workflow.secretInDom
    || !providerSetup.workflow.modelTestRecorded
    || !providerSetup.manual.manualEnabled
    || !/failed/i.test(providerSetup.manual.discoveryError)
    || providerSetup.manual.savedModel !== 'manual-e2e-model'
    || !providerSetup.stale.keyClearedOnSwitch
    || !providerSetup.stale.staleResponseNotShown
    || providerSetup.stale.staleOptions.some((option) => option.includes('custom-2-model'))
    || !providerSetup.stale.currentRequestKeyless
    || !/Loaded/i.test(providerSetup.stale.message)
    || !providerSetup.removal.removeNeedsConfirm
    || !providerSetup.removal.selectionCleared
    || !providerSetup.removal.keyCleared
    || !providerSetup.removal.warningShown
    || providerSetup.removal.providerDeletes !== 1) {
    throw new Error(`AI provider setup workflow failed: ${JSON.stringify(providerSetup)}`)
  }
  if (acceptanceErrors.length) {
    throw new Error(`shell/AI acceptance page errors: ${acceptanceErrors.join('; ')}`)
  }
  console.log('UI_E2E_OK')
} finally {
  clearTimeout(watchdog)
  await browser?.close()
  try { process.kill(-vite.pid, 'SIGTERM') } catch {}
  mock.close()
}
