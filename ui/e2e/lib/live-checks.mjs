// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Orchestration for the live smoke suite: ordered checks, evidence assembly,
// redaction, and the cleanup guarantees.
//
// `ui/e2e/live.mjs` is the thin runner. This module performs no top-level
// execution, so `node:test` can run the whole check sequence against
// `tests/ci/mock-live-server.mjs` without a live host or a browser.

import { randomBytes } from 'node:crypto'
import { existsSync, mkdirSync, statSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { setTimeout as defaultSleep } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import {
  checkAuthMe,
  checkCatalogues,
  checkHealth,
  checkLabStart,
  checkLogin,
  checkSetupClosed,
  checkStandaloneNetwork,
  checkTemplates,
  checkUi,
  checkVersion,
  cleanupLab,
  createLiveClient,
  createLiveLab,
  deleteLab,
  openConsole,
  stopLab
} from './live-api.mjs'
import { createPlaywrightSmoke } from './live-ui.mjs'

/** Repository root, resolved from ui/e2e/lib/live-checks.mjs. */
export const REPOSITORY_ROOT = path.resolve(fileURLToPath(new URL('../../..', import.meta.url)))

/** Normalise and validate TERALAB_LIVE_URL. */
export function normalizeBaseUrl(value = 'http://127.0.0.1') {
  const base = String(value).replace(/\/+$/, '')
  if (!/^https?:\/\//i.test(base)) {
    throw new Error(`TERALAB_LIVE_URL must be http(s): ${base}`)
  }
  return base
}

/** Evidence and browser output must never be written into the repository. */
export function assertOutDirOutsideRepo(outDir, repoRoot = REPOSITORY_ROOT) {
  if (outDir === repoRoot || outDir.startsWith(`${repoRoot}${path.sep}`)) {
    throw new Error(`TERALAB_E2E_OUT must be outside the repository: ${outDir}`)
  }
}

/** Resolve TERALAB_EVIDENCE to a file path (a directory means live-e2e.json). */
export function resolveEvidenceTarget(evidence) {
  let target = path.resolve(evidence)
  if (evidence.endsWith(path.sep) || (existsSync(target) && statSync(target).isDirectory())) {
    target = path.join(target, 'live-e2e.json')
  }
  return target
}

/**
 * Write the evidence JSON with private permissions and announce the path on
 * stderr. Returns the file that was written.
 */
export function writeEvidenceFile(result, evidence) {
  const target = resolveEvidenceTarget(evidence)
  mkdirSync(path.dirname(target), { recursive: true })
  writeFileSync(target, `${JSON.stringify(result, null, 2)}\n`, { mode: 0o600 })
  console.error(`LIVE_E2E_EVIDENCE ${target}`)
  return target
}

/** Ordered pass/fail recorder with redaction handled by the client. */
export function createRecorder(initial = 'environment') {
  const recorder = {
    checks: [],
    pageErrors: [],
    current: initial,
    next(name) {
      recorder.current = name
    },
    pass(detail) {
      recorder.checks.push({
        name: recorder.current,
        pass: true,
        ...(detail === undefined ? {} : { detail })
      })
    }
  }
  return recorder
}

/**
 * Build the live run. `execute()` performs the checks and returns the evidence
 * object; `abort(signal)` performs the same cleanup a SIGTERM/SIGINT would.
 *
 * @param {{
 *   base: string,
 *   adminUser?: string,
 *   password: string,
 *   expectVersion: string,
 *   labPrefix?: string,
 *   chromePath?: string,
 *   runUi?: boolean,
 *   timeouts?: object,
 *   uiTimeouts?: object,
 *   sleep?: (ms: number) => Promise<unknown>,
 *   clock?: () => number,
 *   randomSuffix?: string,
 *   fetchImpl?: typeof fetch
 * }} options
 */
export function createLiveRun({
  base,
  adminUser = 'admin',
  password,
  expectVersion,
  labPrefix,
  chromePath = '/usr/bin/chromium',
  runUi = true,
  timeouts = {},
  uiTimeouts = {},
  sleep = defaultSleep,
  clock = Date.now,
  randomSuffix,
  fetchImpl
}) {
  const client = createLiveClient({ base, adminUser, password, expectVersion, timeouts, fetchImpl })
  const recorder = createRecorder()
  const startedAt = new Date(clock())
  const startedMs = clock()
  const stamp = startedAt.toISOString().replace(/[-:.TZ]/g, '').slice(0, 14)
  const suffix = randomSuffix ?? randomBytes(4).toString('hex')
  const prefix = labPrefix ?? `TeraLab live ${stamp}-${suffix}`

  const cleanup = { attempted: false, stopped: false, deleted: false, purged: false, gone: null }
  let currentLabId = ''
  let failure = null
  let failureDetail = ''
  let cleanupPromise = null
  let aborting = false
  let uiSmoke = null

  async function step(name, fn) {
    recorder.next(name)
    const detail = await fn()
    recorder.pass(detail)
  }

  /**
   * Stop/delete/purge the disposable lab and close the socket and browser.
   * Memoised so the normal `finally` and a SIGTERM/SIGINT handler never run
   * the destructive cleanup twice concurrently.
   */
  async function cleanupAll() {
    if (!cleanupPromise) {
      cleanupPromise = (async () => {
        try {
          await cleanupLab(client, currentLabId, prefix, cleanup)
        } catch (error) {
          cleanup.error = client.safe(error.message)
          cleanup.gone = false
        }
        try { await uiSmoke?.close() } catch {}
        uiSmoke = null
      })()
    }
    return cleanupPromise
  }

  function result() {
    const evidence = {
      tool: 'teralab-live-e2e',
      pass: !failure && recorder.pageErrors.length === 0 && recorder.checks.every((check) => check.pass),
      url: client.base,
      version: client.expectVersion,
      startedAt: startedAt.toISOString(),
      durationMs: clock() - startedMs,
      lab: {
        prefix,
        created: currentLabId !== '',
        removed: currentLabId === '' ? null : cleanup.gone === true
      },
      checks: recorder.checks,
      pageErrors: recorder.pageErrors,
      cleanup
    }
    if (!evidence.pass && failure) {
      evidence.error = client.safe(failureDetail || failure.message).slice(0, 800)
    }
    return evidence
  }

  async function execute() {
    try {
      await step('health', () => checkHealth(client, { now: clock }))
      await step('version', () => checkVersion(client))
      await step('ui', () => checkUi(client))
      await step('setup-closed', () => checkSetupClosed(client))
      await step('login', () => checkLogin(client))
      await step('auth-me', () => checkAuthMe(client))
      await step('templates', () => checkTemplates(client))
      await step('catalogues', () => checkCatalogues(client))

      await step('lab-create', async () => {
        currentLabId = await createLiveLab(client, prefix)
        return { id: currentLabId }
      })
      await step('standalone-network', () => checkStandaloneNetwork(client, currentLabId))
      await step('lab-start', () => checkLabStart(client, currentLabId, { sleep, now: clock }))
      await step('console', () => openConsole(client, currentLabId))
      await step('lab-stop', async () => {
        await stopLab(client, currentLabId)
      })
      await step('lab-delete', async () => {
        const detail = await deleteLab(client, currentLabId, prefix)
        cleanup.stopped = true
        cleanup.deleted = true
        cleanup.purged = true
        cleanup.gone = true
        return detail
      })

      if (runUi) {
        uiSmoke = createPlaywrightSmoke({
          base: client.base,
          adminUser: client.adminUser,
          password: client.password,
          chromePath,
          pageErrors: recorder.pageErrors,
          timeouts: uiTimeouts,
          safe: (text) => client.safe(text),
          settle: sleep
        })
        await step('playwright', () => uiSmoke.run())
      }
    } catch (error) {
      failure = error
      failureDetail = error?.cause?.message ? `${error.message}: ${error.cause.message}` : error.message
      recorder.checks.push({
        name: recorder.current,
        pass: false,
        detail: client.safe(failureDetail).slice(0, 800)
      })
    } finally {
      await cleanupAll()
    }

    if (currentLabId) {
      recorder.checks.push({
        name: 'lab-cleanup',
        pass: cleanup.gone === true,
        detail: cleanup.gone === true
          ? { leftovers: 0 }
          : client.safe(JSON.stringify({
              leftovers: cleanup.leftovers ?? null,
              stop: cleanup.stopError || null,
              delete: cleanup.deleteError || null,
              purge: cleanup.purgeError || null,
              list: cleanup.listError || null
            }))
      })
      if (cleanup.gone !== true && !failure) {
        failure = new Error('cleanup did not remove the disposable lab')
      }
    }

    return result()
  }

  async function abort(signal) {
    if (aborting) return
    aborting = true
    failure = failure || new Error(`aborted by ${signal}`)
    failureDetail = failureDetail || failure.message
    console.error(`LIVE_E2E_ABORTED ${signal}`)
    await cleanupAll().catch(() => {})
  }

  return {
    client,
    recorder,
    prefix,
    cleanup,
    execute,
    abort,
    result,
    cleanupAll,
    get labId() {
      return currentLabId
    },
    get aborted() {
      return aborting
    }
  }
}

/** Convenience: build a run and execute it. */
export async function runLiveChecks(options) {
  return createLiveRun(options).execute()
}
