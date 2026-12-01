// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setCsrf } from '../src/api'
import {
  DesktopCaptureError,
  HELPER_ORIGIN,
  desktopState,
  discardDesktopLaunch,
  launchDesktopCapture,
  probeDesktopHelper,
  setDesktopServerBase
} from '../src/desktopCapture'

const response = (payload, status = 200) => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => payload,
  text: async () => JSON.stringify(payload)
})

const HANDSHAKE = {
  v: 1,
  launch_id: 'launch-ABC123',
  code_challenge: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ',
  code_challenge_method: 'S256',
  wireshark_installed: true
}
const CREATED = {
  data: {
    id: 'capture-1',
    launch_id: 'launch-ABC123',
    launch_code: 'single-use-launch-code',
    expires_in: 60,
    exchange_path: '/api/v2/capture/desktop/exchange',
    limits: { max_packets: 100000, max_bytes: 16777216, max_seconds: 300, snaplen: 0 }
  }
}

let helperCalls
let apiCalls
let sockets

function routingFetch(overrides = {}) {
  return vi.fn(async (url, options = {}) => {
    const target = String(url)
    if (target.startsWith(HELPER_ORIGIN)) {
      helperCalls.push({ url: target, options, body: JSON.parse(options.body || '{}') })
      const key = target.endsWith('/v1/handshake') ? 'handshake' : 'launch'
      if (overrides[key] instanceof Error) throw overrides[key]
      if (overrides[key]?.status) return response(overrides[key].payload, overrides[key].status)
      return response(key === 'handshake' ? HANDSHAKE : { v: 1, status: 'launched' })
    }
    apiCalls.push({ url: target, options, body: options.body ? JSON.parse(options.body) : null })
    if (overrides.create?.status) return response(overrides.create.payload, overrides.create.status)
    return response(CREATED, 201)
  })
}

const launch = (onProgress = () => {}) => launchDesktopCapture({
  labId: 'lab 1',
  nodeId: 'node/2',
  index: 0,
  options: { capture_filter: 'icmp', max_packets: 20 },
  onProgress
})

beforeEach(() => {
  helperCalls = []
  apiCalls = []
  sockets = []
  setCsrf('session-csrf')
  setDesktopServerBase(() => 'https://teralab.example')
  discardDesktopLaunch()
  vi.stubGlobal('WebSocket', class FakeWebSocket {
    constructor(...args) { sockets.push(args) }
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
  setCsrf('')
  discardDesktopLaunch()
})

describe('loopback helper client', () => {
  it('reports an absent helper without creating a capture or opening a socket', async () => {
    vi.stubGlobal('fetch', routingFetch({ handshake: new TypeError('connection refused') }))

    await expect(launch()).rejects.toMatchObject({ code: 'helper_missing' })

    expect(apiCalls).toHaveLength(0)
    expect(sockets).toHaveLength(0)
    expect(desktopState.status).toBe('fallback')
    expect(desktopState.hint).toMatch(/Install and start/i)
  })

  it('rejects an unsupported helper protocol version before sending launch material', async () => {
    vi.stubGlobal('fetch', routingFetch({ handshake: { payload: { v: 2, launch_id: 'x' }, status: 200 } }))

    await expect(launch()).rejects.toMatchObject({ code: 'unsupported_version' })
    expect(helperCalls).toHaveLength(1)
    expect(apiCalls).toHaveLength(0)
  })

  it('keeps the desktop option disabled with separate guidance when Wireshark is absent', async () => {
    vi.stubGlobal('fetch', routingFetch({
      handshake: { payload: { ...HANDSHAKE, wireshark_installed: false }, status: 200 }
    }))

    const availability = await probeDesktopHelper()
    expect(availability.available).toBe(true)
    expect(availability.wiresharkInstalled).toBe(false)
    expect(desktopState.status).toBe('wireshark_missing')
    expect(desktopState.hint).toMatch(/Install Wireshark|wireshark\.org/i)

    await expect(launch()).rejects.toMatchObject({ code: 'wireshark_missing' })
    expect(apiCalls).toHaveLength(0)
    expect(sockets).toHaveLength(0)
  })

  it('keeps browser capture usable when the helper refuses this Origin or network', async () => {
    vi.stubGlobal('fetch', routingFetch({
      handshake: { payload: { v: 1, error: { code: 'origin_not_enrolled', message: 'Unknown origin' } }, status: 403 }
    }))

    await expect(launch()).rejects.toMatchObject({ code: 'origin_not_enrolled' })
    expect(apiCalls).toHaveLength(0)
    expect(sockets).toHaveLength(0)
    expect(desktopState.hint).toMatch(/Enroll this TeraLab address/i)
  })

  it('uses two separate deliveries: desktop creation plus a challenge-bound helper handoff', async () => {
    vi.stubGlobal('fetch', routingFetch())
    const open = vi.spyOn(window, 'open')

    const result = await launch()

    expect(result).toEqual({ status: 'launched', captureId: 'capture-1' })
    expect(apiCalls).toHaveLength(1)
    expect(apiCalls[0].url).toBe('/api/v2/labs/lab%201/nodes/node%2F2/interfaces/0/captures')
    expect(apiCalls[0].body).toEqual({
      capture_filter: 'icmp',
      max_packets: 20,
      delivery: 'desktop',
      launch_id: 'launch-ABC123',
      code_challenge: HANDSHAKE.code_challenge,
      code_challenge_method: 'S256'
    })
    expect(helperCalls.map((call) => call.url)).toEqual([
      `${HELPER_ORIGIN}/v1/handshake`,
      `${HELPER_ORIGIN}/v1/launch`
    ])
    expect(helperCalls[1].body).toEqual({
      v: 1,
      launch_id: 'launch-ABC123',
      launch_code: 'single-use-launch-code',
      code_challenge: HANDSHAKE.code_challenge,
      server_base: 'https://teralab.example'
    })
    // The helper fixes S256 at handshake; the method is not part of the launch body.
    expect(helperCalls[1].body).not.toHaveProperty('code_challenge_method')
    expect(sockets).toHaveLength(0)
    expect(open).not.toHaveBeenCalled()
    expect(window.location.href).not.toContain('capture:')
  })

  it('never sends cookies, CSRF, bearer tokens or raw capabilities to the helper', async () => {
    vi.stubGlobal('fetch', routingFetch({
      create: { payload: { ...CREATED, data: { ...CREATED.data, token: 'raw-stream-capability' } }, status: 201 }
    }))

    await launch()

    for (const call of helperCalls) {
      expect(call.options.credentials).toBe('omit')
      expect(call.options.headers['Content-Type']).toBe('application/json')
      expect(JSON.stringify(call.options)).not.toMatch(/session-csrf|Bearer|raw-stream-capability|teralab_session|code_verifier/)
      expect(call.body).not.toHaveProperty('token')
      expect(call.body).not.toHaveProperty('code_verifier')
      expect(call.body).not.toHaveProperty('code_challenge_method')
    }
    // The public challenge comes from the helper's own handshake; the private
    // verifier stays inside the helper and is never sent by the browser.
    expect(helperCalls[0].body).toEqual({ v: 1 })
    expect(helperCalls[1].body.code_challenge).toBe(HANDSHAKE.code_challenge)
    // Only the authenticated creation request may carry the CSRF token.
    expect(apiCalls[0].options.headers['X-CSRF-Token']).toBe('session-csrf')
  })

  it('reports detecting/authorizing/launching progress and a fallback on launch failure', async () => {
    const progress = []
    vi.stubGlobal('fetch', routingFetch({
      launch: { payload: { v: 1, error: { code: 'relay_failed', message: 'relay failed' } }, status: 500 }
    }))

    await expect(launch((step) => progress.push(step))).rejects.toMatchObject({ code: 'relay_failed' })
    expect(progress).toEqual(['detecting', 'authorizing', 'launching', 'fallback'])
    expect(desktopState.status).toBe('fallback')
    expect(desktopState.hint).toMatch(/relay/i)

    const success = []
    vi.stubGlobal('fetch', routingFetch())
    await launch((step) => success.push(step))
    expect(success).toEqual(['detecting', 'authorizing', 'launching', 'launched'])
  })

  it('uses a fresh handshake after logout discards a pending launch', async () => {
    const fetchMock = routingFetch()
    vi.stubGlobal('fetch', fetchMock)

    await probeDesktopHelper()
    discardDesktopLaunch()
    const availability = await probeDesktopHelper()

    expect(availability.available).toBe(true)
    expect(desktopState.status).toBe('ready')
    const handshakes = helperCalls.filter((call) => call.url.endsWith('/v1/handshake'))
    expect(handshakes).toHaveLength(2)
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })

  it('surfaces a malformed challenge as an explicit protocol error', async () => {
    vi.stubGlobal('fetch', routingFetch({
      handshake: { payload: { ...HANDSHAKE, code_challenge: 'short' }, status: 200 }
    }))

    await expect(launch()).rejects.toBeInstanceOf(DesktopCaptureError)
    await expect(probeDesktopHelper()).resolves.toMatchObject({ available: false, reason: 'unsupported_version' })
  })
})
