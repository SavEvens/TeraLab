// @vitest-environment node
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { performance } from 'node:perf_hooks'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { startMockServer } from '../e2e/mock-server.mjs'

let mock
let baseUrl

async function postJson(path, payload, withSession = false) {
  const headers = { 'Content-Type': 'application/json' }
  if (withSession) headers.Cookie = 'teralab_session=admin'
  const started = performance.now()
  const response = await fetch(`${baseUrl}${path}`, {
    method: 'POST',
    headers,
    body: JSON.stringify(payload)
  })
  const body = await response.json()
  return { status: response.status, body, elapsed: performance.now() - started }
}

function discoverModels() {
  return postJson('/api/v2/ai/models', { provider: 'local' }, true)
}

beforeEach(async () => {
  mock = await startMockServer(0)
  baseUrl = `http://127.0.0.1:${mock.server.address().port}`
})

afterEach(async () => {
  if (!mock) return
  const closed = new Promise((resolve) => mock.server.once('close', resolve))
  mock.close()
  await closed
  mock = null
})

describe('mock model discovery latency scenario', () => {
  it('uses a fixed trusted slow delay selected by an explicit scenario', async () => {
    const control = await postJson('/__ai', { discover_delay_scenario: 'slow' })
    expect(control.status).toBe(200)
    expect(control.body.discover_delay_scenario).toBe('slow')
    expect(control.body).not.toHaveProperty('discover_delay_ms')

    const slow = await discoverModels()
    expect(slow.status).toBe(200)
    expect(slow.body.status).toBe('success')
    expect(Array.isArray(slow.body.data.models)).toBe(true)
    expect(slow.elapsed).toBeGreaterThanOrEqual(700)
    expect(slow.elapsed).toBeLessThan(3000)

    const cleared = await postJson('/__ai', { discover_delay_scenario: 'none' })
    expect(cleared.body.discover_delay_scenario).toBe('none')
    const fast = await discoverModels()
    expect(fast.status).toBe(200)
    expect(fast.elapsed).toBeLessThan(500)
  })

  it('ignores malformed scenario and legacy numeric duration values without waiting', async () => {
    const malformed = await postJson('/__ai', {
      discover_delay_scenario: 'not-a-scenario',
      discover_delay_ms: 100
    })
    expect(malformed.status).toBe(200)
    expect(malformed.body.discover_delay_scenario).toBe('none')
    expect(malformed.body).not.toHaveProperty('discover_delay_ms')

    const immediate = await discoverModels()
    expect(immediate.status).toBe(200)
    expect(immediate.elapsed).toBeLessThan(500)

    await postJson('/__ai', { discover_delay_scenario: { ms: 5000 } })
    const objectScenario = await discoverModels()
    expect(objectScenario.status).toBe(200)
    expect(objectScenario.elapsed).toBeLessThan(500)

    await postJson('/__ai', { discover_delay_scenario: 'slow' })
    const reset = await postJson('/__ai', { reset_users: true })
    expect(reset.body.discover_delay_scenario).toBe('none')
    const afterReset = await discoverModels()
    expect(afterReset.status).toBe(200)
    expect(afterReset.elapsed).toBeLessThan(500)
  })
})
