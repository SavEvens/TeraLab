// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Live smoke for an installed TeraLab host (Apache + API + agent).
//
// It is intentionally read-only towards configuration: it creates one
// disposable VPCS lab with a unique name, exercises the API and console
// paths the UI depends on, visits the main screens in Chromium, and removes
// the lab again in `finally`. Credentials and console tokens never reach
// stdout or the evidence JSON.
//
// This file is only the runner. The checks live in `lib/live-api.mjs`
// (HTTP/WS), `lib/live-ui.mjs` (Playwright), and `lib/live-checks.mjs`
// (orchestration and evidence) so they can be unit-tested against a mock
// server without a host or a browser.
//
// Environment:
//   TERALAB_LIVE_URL        default http://127.0.0.1
//   TERALAB_ADMIN_USER      default admin
//   TERALAB_ADMIN_PASSWORD  or TERALAB_ADMIN_PASSWORD_FILE (required)
//   TERALAB_EXPECT_VERSION  default: repository TERALAB_VERSION
//   TERALAB_E2E_OUT         artifact directory (outside the repository)
//   TERALAB_EVIDENCE        optional evidence JSON path (or directory)
//   TERALAB_CHROME          default /usr/bin/chromium
//
// Exit status is nonzero on any failed check. The JSON result is written to
// TERALAB_EVIDENCE when set and always printed to stdout.

import { mkdirSync } from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { adminPassword, expectedVersion } from './live-utils.mjs'
import {
  assertOutDirOutsideRepo,
  createLiveRun,
  normalizeBaseUrl,
  writeEvidenceFile
} from './lib/live-checks.mjs'

const outDir = path.resolve(process.env.TERALAB_E2E_OUT || path.join(os.tmpdir(), 'teralab-live-e2e'))
const chromePath = process.env.TERALAB_CHROME || '/usr/bin/chromium'
const adminUser = process.env.TERALAB_ADMIN_USER || 'admin'

let base
let password
let expectVersion
try {
  assertOutDirOutsideRepo(outDir)
  base = normalizeBaseUrl(process.env.TERALAB_LIVE_URL || 'http://127.0.0.1')
  password = adminPassword(process.env).password
  expectVersion = expectedVersion(process.env)
} catch (error) {
  console.error(`LIVE_E2E_ENV_ERROR ${error.message}`)
  process.exit(1)
}
mkdirSync(outDir, { recursive: true })

const run = createLiveRun({ base, adminUser, password, expectVersion, chromePath })

// Keep the listeners installed while cleanup runs: a second signal must not
// terminate the process before the disposable lab is gone.
const stop = (signal) => { void run.abort(signal).then(() => process.exit(1)) }
process.on('SIGTERM', () => { stop('SIGTERM') })
process.on('SIGINT', () => { stop('SIGINT') })

const result = await run.execute()

const evidence = process.env.TERALAB_EVIDENCE
if (evidence) writeEvidenceFile(result, evidence)

console.log(JSON.stringify(result, null, 2))
if (!result.pass) {
  console.error(`LIVE_E2E_FAILED ${result.error || 'one or more checks failed'}`)
  process.exitCode = 1
} else {
  console.error('LIVE_E2E_OK')
}
