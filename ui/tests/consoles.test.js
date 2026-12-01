// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as consoleStore from '../src/stores/consoles'

const {
  openConsole,
  closeConsole,
  activateConsole,
  refreshConsole,
  consoleState
} = consoleStore

function consoleResponse(data = {}) {
  return {
    ok: true,
    status: 200,
    text: async () => JSON.stringify({
      data: {
        kind: 'telnet',
        token: 'lab-token',
        ws_path: '/ws/console?token=lab-token&lab=lab1&node=2',
        expires_in: 300,
        password: '',
        ...data
      }
    })
  }
}

function errorResponse(status, message) {
  return {
    ok: false,
    status,
    text: async () => JSON.stringify({ message })
  }
}

beforeEach(() => {
  consoleState.tabs.splice(0, consoleState.tabs.length)
  consoleState.active = null
  vi.stubGlobal('fetch', vi.fn(async () => consoleResponse()))
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('console store', () => {
  it('opens a console through the lab-scoped node endpoint', async () => {
    const tab = await openConsole('lab 1', { id: 'node/2', name: 'R2' })

    expect(fetch).toHaveBeenCalledTimes(1)
    const [url, options] = fetch.mock.calls[0]
    expect(url).toBe('/api/v2/labs/lab%201/nodes/node%2F2/console')
    expect(url).not.toContain('lab 1-node/2')
    expect(options.method).toBe('POST')
    expect(options.body).toBeUndefined()

    expect(tab).toMatchObject({
      labId: 'lab 1',
      nodeId: 'node/2',
      name: 'R2',
      kind: 'telnet',
      token: 'lab-token',
      password: '',
      generation: 1,
      refreshing: false,
      refreshError: ''
    })
    // The capability is kept out of the path that becomes the WebSocket URL.
    expect(tab.wsPath).toBe('/ws/console?lab=lab1&node=2')
    expect(tab.wsPath).not.toContain('lab-token')
    expect(consoleState.tabs).toEqual([tab])
    expect(consoleState.active).toBe(tab.id)
  })

  it('ignores a legacy token in ws_path', async () => {
    const tab = await openConsole('lab1', { id: '1', name: 'R1' }, undefined)

    expect(tab.token).toBe('lab-token')
    expect(tab.wsPath).toBe('/ws/console?lab=lab1&node=2')
  })

  it('keeps a clean ws_path unchanged and accepts a token-only legacy path', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => consoleResponse({ ws_path: '/ws/console' })))
    const clean = await openConsole('lab1', { id: '1' })
    expect(clean.wsPath).toBe('/ws/console')

    vi.stubGlobal('fetch', vi.fn(async () => consoleResponse({ ws_path: '/ws/console?token=lab-token' })))
    const legacy = await openConsole('lab2', { id: '2' })
    expect(legacy.wsPath).toBe('/ws/console')
    expect(legacy.token).toBe('lab-token')
  })

  it('reuses the tab for the same lab and node and keeps close/activate behaviour', async () => {
    const first = await openConsole('lab1', { id: '1', name: 'R1' })
    const second = await openConsole('lab1', { id: '1' }, 'Renamed')

    expect(second.id).toBe(first.id)
    expect(consoleState.tabs).toHaveLength(1)
    expect(consoleState.active).toBe(first.id)

    closeConsole(first.id)
    expect(consoleState.tabs).toHaveLength(0)
    expect(consoleState.active).toBe(null)

    const third = await openConsole('lab1', { id: '2', name: 'R2' })
    const fourth = await openConsole('lab1', { id: '3', name: 'R3' })
    activateConsole(third.id)
    expect(consoleState.active).toBe(third.id)
    expect(fourth.id).not.toBe(third.id)
  })

  it('reuses an existing tab before requesting another capability', async () => {
    const first = await openConsole('lab1', { id: '1', name: 'R1' })
    expect(fetch).toHaveBeenCalledTimes(1)

    fetch.mockClear()
    const second = await openConsole('lab1', { id: '1' }, 'Renamed')

    // Activating an existing console must not allocate and discard another
    // pending capability: the agent allows only five per node.
    expect(fetch).not.toHaveBeenCalled()
    expect(second).toEqual(first)
    expect(second.token).toBe('lab-token')
    expect(second.generation).toBe(1)
    expect(consoleState.active).toBe(first.id)
  })

  it('refreshes every connection field and increments the generation', async () => {
    const tab = await openConsole('lab1', { id: '2', name: 'R2' })
    expect(tab.generation).toBe(1)

    fetch.mockResolvedValueOnce(consoleResponse({
      kind: 'vnc',
      token: 'fresh-token',
      ws_path: '/ws/vnc?token=fresh-token&lab=lab1&node=2',
      password: 'vnc-password'
    }))
    fetch.mockClear()

    const refreshed = await refreshConsole(tab.id)

    expect(fetch).toHaveBeenCalledTimes(1)
    expect(fetch.mock.calls[0][0]).toBe('/api/v2/labs/lab1/nodes/2/console')
    expect(refreshed).toEqual(tab)
    expect(tab).toMatchObject({
      labId: 'lab1',
      nodeId: '2',
      name: 'R2',
      kind: 'vnc',
      token: 'fresh-token',
      password: 'vnc-password',
      generation: 2,
      refreshing: false,
      refreshError: ''
    })
    expect(tab.wsPath).toBe('/ws/vnc?lab=lab1&node=2')
    expect(tab.wsPath).not.toContain('fresh-token')
  })

  it('coalesces concurrent refreshes into one capability request and generation', async () => {
    const tab = await openConsole('lab1', { id: '2', name: 'R2' })
    let release
    fetch.mockImplementationOnce(() => new Promise((resolve) => { release = resolve }))
    fetch.mockClear()

    const first = refreshConsole(tab.id)
    const second = refreshConsole(tab.id)

    expect(second).toBe(first)
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(tab.refreshing).toBe(true)

    release(consoleResponse({ token: 'refreshed-token', ws_path: '/ws/console?lab=lab1&node=2' }))
    await Promise.all([first, second])

    expect(tab.token).toBe('refreshed-token')
    expect(tab.generation).toBe(2)
    expect(tab.refreshing).toBe(false)
    expect(fetch).toHaveBeenCalledTimes(1)
  })

  it('keeps a recoverable error state when the capability request fails', async () => {
    const tab = await openConsole('lab1', { id: '2', name: 'R2' })
    fetch.mockResolvedValueOnce(errorResponse(409, 'Node is not running; start the lab before opening the console.'))
    fetch.mockClear()

    await expect(refreshConsole(tab.id)).rejects.toThrow(/start the lab/)
    expect(tab.token).toBe('lab-token')
    expect(tab.generation).toBe(1)
    expect(tab.refreshing).toBe(false)
    expect(tab.refreshError).toMatch(/start the lab/)

    fetch.mockResolvedValueOnce(consoleResponse({ token: 'retry-token', ws_path: '/ws/console?lab=lab1&node=2' }))
    await refreshConsole(tab.id)

    expect(tab.token).toBe('retry-token')
    expect(tab.generation).toBe(2)
    expect(tab.refreshError).toBe('')
  })

  it('rejects a refresh for a tab that is already closed', async () => {
    const tab = await openConsole('lab1', { id: '2', name: 'R2' })
    closeConsole(tab.id)
    fetch.mockClear()

    await expect(refreshConsole(tab.id)).rejects.toThrow(/closed/i)
    expect(fetch).not.toHaveBeenCalled()
    expect(consoleState.tabs).toHaveLength(0)
  })
})
