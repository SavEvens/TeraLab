// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { reactive } from 'vue'
import { api } from './api'

// The helper is an explicitly enrolled, unprivileged per-user application on a
// fixed numeric loopback address. There is no custom URI scheme, no polling and
// no redirect: launching is a bounded JSON POST to this one origin.
export const HELPER_ORIGIN = 'http://127.0.0.1:17654'
const HELPER_VERSION = 1
const HELPER_TIMEOUT_MS = 2000
const HINT_TTL_MS = 15000
const CHALLENGE_PATTERN = /^[A-Za-z0-9_-]{43}$/
const ID_PATTERN = /^[A-Za-z0-9._~!#$%&'*+\-^`|]+$/

export const HELPER_GUIDANCE = {
  helper_missing: 'Install and start the TeraLab Capture Helper on this computer. Browser capture and the HTTP API remain available.',
  wireshark_missing: 'The helper is running, but no compatible Wireshark installation was detected. Install Wireshark from wireshark.org or use View in browser.',
  origin_not_enrolled: 'Enroll this TeraLab address in the helper settings. Browser capture and the HTTP API remain available.',
  unsupported_version: 'This helper is too old for this TeraLab version. Update the helper or use View in browser.',
  busy: 'The helper is busy with another launch. Try again shortly or use View in browser.',
  exchange_failed: 'The helper could not authorize this launch. Start a new desktop launch or use View in browser.',
  relay_failed: 'The helper could not start the local Wireshark relay. Use View in browser instead.',
  invalid_launch: 'The desktop launch expired. Start a new one or use View in browser.',
  helper_error: 'Desktop launch is unavailable. Use View in browser or the documented HTTP API.'
}

export class DesktopCaptureError extends Error {
  constructor(code, message) {
    super(message || HELPER_GUIDANCE[code] || HELPER_GUIDANCE.helper_error)
    this.name = 'DesktopCaptureError'
    this.code = code
  }
}

export const desktopState = reactive({
  status: 'idle',
  progress: '',
  hint: '',
  wiresharkInstalled: false
})

let hint = { checkedAt: 0, available: false, wiresharkInstalled: false, reason: '' }
// The handshake hint is memory-only and short-lived. No launch id, challenge,
// code, cookie or capability is written to storage or to a URL.
let pendingLaunch = null
let serverBase = () => (typeof window !== 'undefined' ? window.location.origin : '')

export function setDesktopServerBase(fn) {
  serverBase = typeof fn === 'function' ? fn : () => (typeof window !== 'undefined' ? window.location.origin : '')
}

function safeText(value, max = 256) {
  if (typeof value !== 'string' && typeof value !== 'number') return ''
  return String(value).replace(/[\u0000-\u001f\u007f]/g, ' ').slice(0, max)
}

// Every helper call is a short, cookie-free JSON POST. Cookies, CSRF tokens,
// bearer tokens, the raw stream capability and TShark data never cross this
// boundary; only the handshake/launch fields defined by the helper contract do.
async function helperPost(path, body) {
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), HELPER_TIMEOUT_MS)
  try {
    return await fetch(`${HELPER_ORIGIN}${path}`, {
      method: 'POST',
      credentials: 'omit',
      cache: 'no-store',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ v: HELPER_VERSION, ...body }),
      signal: controller.signal
    })
  } finally {
    clearTimeout(timer)
  }
}

async function helperPayload(response) {
  let payload = null
  try {
    payload = await response.json()
  } catch {
    throw new DesktopCaptureError('helper_error', 'The helper returned a malformed response.')
  }
  if (!response.ok) {
    const code = safeText(payload?.error?.code, 64) || 'helper_error'
    const message = safeText(payload?.error?.message, 256)
    throw new DesktopCaptureError(code, message)
  }
  if (payload?.v !== HELPER_VERSION) {
    throw new DesktopCaptureError('unsupported_version', 'The helper used an unsupported protocol version.')
  }
  return payload
}

async function handshake() {
  let response
  try {
    response = await helperPost('/v1/handshake', {})
  } catch {
    throw new DesktopCaptureError('helper_missing', HELPER_GUIDANCE.helper_missing)
  }
  const payload = await helperPayload(response)
  const launchId = safeText(payload.launch_id, 128)
  const codeChallenge = safeText(payload.code_challenge, 128)
  if (!ID_PATTERN.test(launchId) || !CHALLENGE_PATTERN.test(codeChallenge)
      || payload.code_challenge_method !== 'S256') {
    throw new DesktopCaptureError('unsupported_version', 'The helper returned an invalid PKCE challenge.')
  }
  return { launchId, codeChallenge, wiresharkInstalled: payload.wireshark_installed === true }
}

function setProgress(progress, hint = '') {
  desktopState.progress = progress
  desktopState.hint = hint
}

export function desktopAvailability() {
  return {
    available: hint.available,
    wiresharkInstalled: hint.wiresharkInstalled,
    reason: hint.reason,
    status: desktopState.status
  }
}

// Called once when the dialog opens, never on a timer. A click always performs
// a fresh handshake so a stale launch id is never reused.
export async function probeDesktopHelper({ force = false } = {}) {
  const now = Date.now()
  if (!force && hint.checkedAt && now - hint.checkedAt < HINT_TTL_MS) return desktopAvailability()
  setProgress('detecting')
  try {
    const result = await handshake()
    hint = {
      checkedAt: now,
      available: true,
      wiresharkInstalled: result.wiresharkInstalled,
      reason: result.wiresharkInstalled ? '' : 'wireshark_missing'
    }
    pendingLaunch = {
      launchId: result.launchId,
      codeChallenge: result.codeChallenge,
      createdAt: now
    }
  } catch (error) {
    const code = error instanceof DesktopCaptureError ? error.code : 'helper_error'
    hint = {
      checkedAt: now,
      available: code === 'wireshark_missing',
      wiresharkInstalled: false,
      reason: code
    }
    pendingLaunch = null
  }
  desktopState.status = hint.wiresharkInstalled ? 'ready' : (hint.reason || 'unavailable')
  desktopState.hint = HELPER_GUIDANCE[hint.reason] || ''
  desktopState.progress = ''
  return desktopAvailability()
}

export async function launchDesktopCapture({ labId, nodeId, index, options = {}, onProgress = () => {} }) {
  const report = (progress, message = '') => {
    setProgress(progress, message)
    try { onProgress(progress, message) } catch {}
  }
  report('detecting', 'Checking the local helper and Wireshark installation…')
  let launchCode = ''
  try {
    // A fresh handshake means a fresh launch id and PKCE verifier on every
    // explicit desktop action, independent of the dialog's availability hint.
    const challenge = await handshake()
    if (!challenge.wiresharkInstalled) {
      throw new DesktopCaptureError('wireshark_missing', HELPER_GUIDANCE.wireshark_missing)
    }
    pendingLaunch = {
      launchId: challenge.launchId,
      codeChallenge: challenge.codeChallenge,
      createdAt: Date.now()
    }

    report('authorizing', 'Authorizing this capture with your TeraLab session…')
    const created = await api.createCapture(labId, nodeId, index, options, {
      delivery: 'desktop',
      launch_id: challenge.launchId,
      code_challenge: challenge.codeChallenge,
      code_challenge_method: 'S256'
    })
    const data = created?.data || {}
    launchCode = safeText(data.launch_code, 512)
    if (!launchCode || safeText(data.launch_id, 128) !== challenge.launchId) {
      throw new DesktopCaptureError('invalid_launch', HELPER_GUIDANCE.invalid_launch)
    }

    report('launching', 'Handing the code to the helper and starting Wireshark…')
    // The helper requires the public S256 challenge from its own handshake to
    // bind this launch to the pending verifier. No cookie, CSRF, bearer token,
    // raw stream capability or verifier crosses this boundary, and the method
    // is already fixed by the helper handshake (S256), so it is not repeated.
    const response = await helperPost('/v1/launch', {
      launch_id: challenge.launchId,
      launch_code: launchCode,
      code_challenge: challenge.codeChallenge,
      server_base: String(serverBase() || '')
    })
    await helperPayload(response)
    report('launched', 'Wireshark launched. Close it to stop the capture.')
    return { status: 'launched', captureId: safeText(data.id, 64) }
  } catch (error) {
    const code = error instanceof DesktopCaptureError ? error.code : 'helper_error'
    const message = HELPER_GUIDANCE[code] || error?.message || HELPER_GUIDANCE.helper_error
    desktopState.status = 'fallback'
    report('fallback', message)
    throw error instanceof DesktopCaptureError ? error : new DesktopCaptureError(code, message)
  } finally {
    launchCode = ''
    pendingLaunch = null
  }
}

// Session expiry and logout forget not-yet-submitted launch material. An
// already launched desktop capture follows the helper's own socket lifecycle.
export function discardDesktopLaunch() {
  pendingLaunch = null
  hint = { checkedAt: 0, available: false, wiresharkInstalled: false, reason: '' }
  desktopState.status = 'idle'
  desktopState.progress = ''
  desktopState.hint = ''
  desktopState.wiresharkInstalled = false
}
