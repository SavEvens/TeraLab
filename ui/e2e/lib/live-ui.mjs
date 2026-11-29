// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Browser half of the live smoke suite.
//
// The Playwright check is exported as a handle so the orchestrator can close
// the browser on a signal as well as on the normal path. No top-level
// execution: importing this module never launches Chromium.

import { existsSync } from 'node:fs'
import { setTimeout as defaultSleep } from 'node:timers/promises'
import { chromium } from 'playwright-core'

/** Default browser budgets for the live host. */
export const DEFAULT_UI_TIMEOUTS = Object.freeze({
  navigation: 20000,
  redirect: 15000,
  settleMs: 500
})

/**
 * Create a lazily launched Playwright smoke.
 *
 * @param {{
 *   base: string,
 *   adminUser: string,
 *   password: string,
 *   chromePath?: string,
 *   pageErrors?: string[],
 *   viewport?: { width: number, height: number },
 *   timeouts?: Partial<typeof DEFAULT_UI_TIMEOUTS>,
 *   safe?: (text: string) => string,
 *   settle?: (ms: number) => Promise<unknown>
 * }} options
 */
export function createPlaywrightSmoke({
  base,
  adminUser,
  password,
  chromePath = '/usr/bin/chromium',
  pageErrors = [],
  viewport = { width: 1440, height: 1000 },
  timeouts = {},
  safe = (text) => String(text),
  settle = defaultSleep
}) {
  const limits = { ...DEFAULT_UI_TIMEOUTS, ...timeouts }
  let browser = null
  let closed = false

  return {
    get browser() {
      return browser
    },
    get closed() {
      return closed
    },

    /** Close the browser once; safe to call from a signal handler. */
    async close() {
      if (closed) return
      closed = true
      try { await browser?.close() } catch {}
      browser = null
    },

    /**
     * Log in and visit the screens the operator depends on. Throws on the
     * first missing element, unexpected redirect, or captured page error.
     */
    async run() {
      if (closed) throw new Error('playwright smoke is already closed')
      if (!existsSync(chromePath)) {
        throw new Error(`Chromium not found at ${chromePath} (set TERALAB_CHROME)`)
      }
      browser = await chromium.launch({
        executablePath: chromePath,
        headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage']
      })
      const page = await browser.newPage({ viewport })
      page.on('pageerror', (error) => pageErrors.push(safe(error.message)))
      page.on('response', (response) => {
        if (response.status() >= 500 && response.url().includes('/api/v2/')) {
          pageErrors.push(safe(`HTTP ${response.status()} ${response.url()}`))
        }
      })

      await page.goto(`${base}/ui/login`, { waitUntil: 'domcontentloaded' })
      await page.getByLabel('Username').fill(adminUser)
      await page.getByLabel('Password').fill(password)
      await page.getByRole('button', { name: 'Sign in' }).click()
      await page.waitForURL('**/ui/labs', { timeout: limits.navigation })
      await page.locator('.labs').waitFor({ timeout: limits.navigation })

      await page.getByRole('link', { name: 'Appliances' }).click()
      await page.waitForURL('**/ui/appliances', { timeout: limits.redirect })
      await page.getByRole('tab', { name: 'Templates' }).click()
      await page.waitForURL(/\/ui\/appliances\?tab=templates$/, { timeout: limits.redirect })
      await page.waitForFunction(
        () => document.querySelectorAll('.palette li').length > 40,
        null,
        { timeout: limits.navigation }
      )

      await page.getByRole('link', { name: 'System' }).click()
      await page.waitForURL('**/ui/system', { timeout: limits.redirect })
      await page.getByRole('tab', { name: 'About' }).click()
      await page.locator('.system-about').waitFor({ state: 'visible', timeout: limits.redirect })

      // Give late uncaught errors a chance to surface before judging the pages.
      await settle(limits.settleMs)
      if (pageErrors.length) throw new Error(`page errors: ${pageErrors.join('; ')}`)
      return { pages: ['/ui/labs', '/ui/appliances?tab=templates', '/ui/system?tab=About'] }
    }
  }
}
