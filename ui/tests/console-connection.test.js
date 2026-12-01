// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'

enableAutoUnmount(afterEach)
const terminalMock = vi.hoisted(() => ({ writes: [], instances: [] }))
const rfbMock = vi.hoisted(() => ({ instances: [] }))

vi.mock('@xterm/xterm', () => ({
  Terminal: class {
    constructor() {
      terminalMock.instances.push(this)
    }
    open() {}
    loadAddon() {}
    writeln(text) { terminalMock.writes.push(text) }
    write() {}
    attachCustomKeyEventHandler() {}
    onData() {}
    getSelection() { return '' }
    paste() {}
    dispose() {}
  }
}))

vi.mock('@xterm/addon-fit', () => ({
  FitAddon: class {
    fit() {}
  }
}))

vi.mock('@novnc/novnc', () => ({
  default: class FakeRFB {
    constructor(target, url, options) {
      this.target = target
      this.url = url
      this.options = options
      this.listeners = {}
      this.disconnected = false
      rfbMock.instances.push(this)
    }
    addEventListener(name, callback) {
      ;(this.listeners[name] ||= []).push(callback)
    }
    dispatch(name, event) {
      for (const callback of this.listeners[name] || []) callback(event)
    }
    disconnect() { this.disconnected = true }
    sendCredentials(payload) { this.credentialsSent = payload }
    clipboardPasteFrom() {}
  }
}))

import TelnetConsole from '../src/consoles/TelnetConsole.vue'
import VncConsole from '../src/consoles/VncConsole.vue'
import * as consoleStore from '../src/stores/consoles'
import { toasts, dismiss } from '../src/stores/toasts'

const { openConsole, refreshConsole, consoleState } = consoleStore

class FakeSocket {
  static CONNECTING = 0
  static OPEN = 1
  static CLOSING = 2
  static CLOSED = 3
  static instances = []

  constructor(url, protocols) {
    this.url = url
    this.protocols = protocols
    this.readyState = FakeSocket.CONNECTING
    FakeSocket.instances.push(this)
  }

  send() {}
  close() { this.readyState = FakeSocket.CLOSED }
}

class ResizeObserverStub {
  observe() {}
  disconnect() {}
}

const TOKEN = 'deadbeef0123456789'
const PROTOCOL = `teralab.console.${TOKEN}`

let logs
let tokenSeq = 0

function capability({ token, kind = 'telnet', ws_path, password = '' } = {}) {
  return {
    data: {
      kind,
      token: token ?? `token${++tokenSeq}`,
      ws_path: ws_path ?? (kind === 'vnc' ? '/ws/vnc?node=2' : '/ws/console?lab=lab1&node=2'),
      expires_in: 300,
      password
    }
  }
}

function jsonResponse(payload) {
  return { ok: true, status: 200, text: async () => JSON.stringify(payload) }
}

function errorResponse(status, message) {
  return { ok: false, status, text: async () => JSON.stringify({ message }) }
}

async function openStoreTab(options = {}) {
  fetch.mockResolvedValueOnce(jsonResponse(capability(options)))
  return openConsole('lab1', { id: options.nodeId || '2', name: 'R2' })
}

function mountTelnet(tab) {
  return mount(TelnetConsole, {
    props: {
      wsPath: tab.wsPath,
      token: tab.token,
      generation: tab.generation,
      reconnect: () => refreshConsole(tab.id)
    }
  })
}

function mountVnc(tab) {
  return mount(VncConsole, {
    props: {
      wsPath: tab.wsPath,
      token: tab.token,
      password: tab.password,
      generation: tab.generation,
      reconnect: () => refreshConsole(tab.id)
    }
  })
}

async function syncCapabilityProps(wrapper, tab) {
  await wrapper.setProps({
    wsPath: tab.wsPath,
    token: tab.token,
    password: tab.password,
    generation: tab.generation
  })
  await nextTick()
}

beforeEach(() => {
  FakeSocket.instances = []
  terminalMock.writes = []
  terminalMock.instances = []
  rfbMock.instances = []
  tokenSeq = 0
  consoleState.tabs.splice(0, consoleState.tabs.length)
  consoleState.active = null
  for (const toast of [...toasts]) dismiss(toast.id)
  logs = []
  for (const level of ['log', 'info', 'warn', 'error', 'debug']) {
    vi.spyOn(console, level).mockImplementation((...args) => {
      logs.push(args.map((value) => String(value)).join(' '))
    })
  }
  vi.stubGlobal('WebSocket', FakeSocket)
  vi.stubGlobal('ResizeObserver', ResizeObserverStub)
  vi.stubGlobal('fetch', vi.fn(async () => jsonResponse(capability())))
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('telnet console connection', () => {
  it('sends the token as a WebSocket subprotocol and never in the URL', () => {
    const wrapper = mount(TelnetConsole, {
      props: { wsPath: '/ws/console?lab=lab1&node=2', token: TOKEN }
    })

    expect(FakeSocket.instances).toHaveLength(1)
    const socket = FakeSocket.instances[0]
    expect(socket.protocols).toEqual([PROTOCOL])
    expect(socket.url).toContain('/ws/console?lab=lab1&node=2')
    expect(socket.url).not.toContain(TOKEN)
    expect(socket.url).not.toMatch(/[?&]token=/i)
    expect(wrapper.html()).not.toContain(TOKEN)
    expect(document.body.innerHTML).not.toContain(TOKEN)
    expect(logs.join('\n')).not.toContain(TOKEN)
  })

  it('stops the automatic loop on a rejected handshake and points at Reconnect', async () => {
    vi.useFakeTimers()
    const wrapper = mount(TelnetConsole, {
      props: { wsPath: '/ws/console', token: TOKEN }
    })

    FakeSocket.instances[0].onclose()
    await nextTick()

    expect(wrapper.find('.console-status').text()).toBe('handshake rejected')
    expect(toasts.some((toast) => toast.kind === 'error'
      && /expired or the origin/.test(toast.message)
      && /Reconnect for a new token/.test(toast.message))).toBe(true)
    expect(terminalMock.writes.join('\n')).toContain('Reconnect for a new token')
    expect(terminalMock.writes.join('\n')).not.toMatch(/close and reopen/i)
    expect(wrapper.html()).not.toContain(TOKEN)

    // No scheduled retry may fire with the rejected capability.
    vi.advanceTimersByTime(30000)
    expect(FakeSocket.instances).toHaveLength(1)
  })

  it('does not connect with a URL token when the capability is missing', async () => {
    const wrapper = mount(TelnetConsole, {
      props: { wsPath: '/ws/console?token=legacy', token: '' }
    })
    await nextTick()

    expect(FakeSocket.instances).toHaveLength(0)
    expect(wrapper.find('.console-status').text()).toBe('token unavailable')
    expect(toasts.some((toast) => /Console token unavailable/.test(toast.message))).toBe(true)
  })

  it('requests a fresh capability on manual Reconnect and uses the new subprotocol', async () => {
    const tab = await openStoreTab({ token: 'firsttoken' })
    const wrapper = mountTelnet(tab)
    expect(FakeSocket.instances[0].protocols).toEqual(['teralab.console.firsttoken'])

    fetch.mockResolvedValueOnce(jsonResponse(capability({ token: 'secondtoken' })))
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await syncCapabilityProps(wrapper, tab)

    expect(fetch).toHaveBeenCalledTimes(2)
    expect(tab.generation).toBe(2)
    expect(tab.token).toBe('secondtoken')
    expect(FakeSocket.instances).toHaveLength(2)
    expect(FakeSocket.instances[0].readyState).toBe(FakeSocket.CLOSED)
    expect(FakeSocket.instances[1].protocols).toEqual(['teralab.console.secondtoken'])
    expect(wrapper.html()).not.toContain('secondtoken')
    expect(document.body.innerHTML).not.toContain('secondtoken')
    expect(logs.join('\n')).not.toContain('secondtoken')
  })

  it('disables and relabels Reconnect while one refresh is in flight', async () => {
    const tab = await openStoreTab({ token: 'firsttoken' })
    const wrapper = mountTelnet(tab)
    let release
    fetch.mockImplementationOnce(() => new Promise((resolve) => { release = resolve }))

    await wrapper.get('button').trigger('click')
    await nextTick()
    expect(wrapper.get('button').attributes('disabled')).toBeDefined()
    expect(wrapper.get('button').text()).toBe('Reconnecting...')

    // A second click while the request is pending must not allocate a token.
    await wrapper.get('button').trigger('click')
    expect(fetch).toHaveBeenCalledTimes(2)

    release(jsonResponse(capability({ token: 'secondtoken' })))
    await flushPromises()
    await syncCapabilityProps(wrapper, tab)
    expect(tab.generation).toBe(2)
    expect(wrapper.get('button').attributes('disabled')).toBeUndefined()
    expect(wrapper.get('button').text()).toBe('Reconnect')
    expect(FakeSocket.instances).toHaveLength(2)
  })

  it('leaves a recoverable disconnected tab when the capability request fails', async () => {
    const tab = await openStoreTab({ token: 'firsttoken' })
    const wrapper = mountTelnet(tab)
    const original = FakeSocket.instances[0]

    fetch.mockResolvedValueOnce(errorResponse(409, 'Node is not running; start the lab before opening the console.'))
    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(fetch).toHaveBeenCalledTimes(2)
    expect(FakeSocket.instances).toHaveLength(1)
    expect(original.readyState).toBe(FakeSocket.CLOSED)
    expect(wrapper.find('.console-status').text()).toBe('reconnect failed')
    expect(wrapper.get('button').attributes('disabled')).toBeUndefined()
    expect(toasts.some((toast) => /reconnect failed/i.test(toast.message))).toBe(true)
    expect(tab.token).toBe('firsttoken')
    expect(tab.generation).toBe(1)

    fetch.mockResolvedValueOnce(jsonResponse(capability({ token: 'secondtoken' })))
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await syncCapabilityProps(wrapper, tab)

    expect(FakeSocket.instances).toHaveLength(2)
    expect(FakeSocket.instances[1].protocols).toEqual(['teralab.console.secondtoken'])
  })

  it('reuses the current capability on unexpected-close backoff without allocating', () => {
    vi.useFakeTimers()
    return openStoreTab({ token: 'firsttoken' }).then((tab) => {
      const wrapper = mountTelnet(tab)
      const first = FakeSocket.instances[0]
      first.onopen()
      first.onclose()

      expect(fetch).toHaveBeenCalledTimes(1)
      vi.advanceTimersByTime(1100)

      expect(FakeSocket.instances).toHaveLength(2)
      expect(FakeSocket.instances[1].protocols).toEqual(['teralab.console.firsttoken'])
      expect(fetch).toHaveBeenCalledTimes(1)
      expect(tab.generation).toBe(1)
      return wrapper
    })
  })

  it('does not reconnect after an intentional close', async () => {
    const tab = await openStoreTab({ token: 'firsttoken' })
    const wrapper = mountTelnet(tab)
    const socket = FakeSocket.instances[0]
    socket.onopen()

    wrapper.unmount()
    vi.useFakeTimers()
    vi.advanceTimersByTime(30000)

    expect(FakeSocket.instances).toHaveLength(1)
    expect(socket.readyState).toBe(FakeSocket.CLOSED)
  })
})

describe('vnc console connection', () => {
  it('passes the token as the noVNC wsProtocols option and keeps the URL clean', async () => {
    const wrapper = mount(VncConsole, {
      props: { wsPath: '/ws/vnc?node=2', token: TOKEN, password: 's3cret' }
    })
    await flushPromises()

    expect(rfbMock.instances).toHaveLength(1)
    const rfb = rfbMock.instances[0]
    expect(rfb.options.wsProtocols).toEqual([PROTOCOL])
    expect(rfb.options.credentials).toEqual({ password: 's3cret' })
    expect(rfb.url).toContain('/ws/vnc?node=2')
    expect(rfb.url).not.toContain(TOKEN)
    expect(rfb.url).not.toMatch(/[?&]token=/i)
    expect(wrapper.html()).not.toContain(TOKEN)
    expect(document.body.innerHTML).not.toContain(TOKEN)
    expect(logs.join('\n')).not.toContain(TOKEN)
  })

  it('refreshes the VNC capability and password on manual Reconnect', async () => {
    const tab = await openStoreTab({ token: 'firsttoken', kind: 'vnc', password: 'oldpassword' })
    const wrapper = mountVnc(tab)
    await flushPromises()
    expect(rfbMock.instances).toHaveLength(1)
    expect(rfbMock.instances[0].options).toEqual({
      credentials: { password: 'oldpassword' },
      wsProtocols: ['teralab.console.firsttoken']
    })

    fetch.mockResolvedValueOnce(jsonResponse(capability({
      token: 'secondtoken',
      kind: 'vnc',
      password: 'newpassword'
    })))
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await syncCapabilityProps(wrapper, tab)
    await flushPromises()

    expect(tab.generation).toBe(2)
    expect(rfbMock.instances).toHaveLength(2)
    expect(rfbMock.instances[0].disconnected).toBe(true)
    const fresh = rfbMock.instances[1]
    expect(fresh.options).toEqual({
      credentials: { password: 'newpassword' },
      wsProtocols: ['teralab.console.secondtoken']
    })
    expect(fresh.url).not.toContain('secondtoken')
    expect(wrapper.html()).not.toContain('secondtoken')
    expect(logs.join('\n')).not.toContain('secondtoken')
  })

  it('closes the old RFB session when a manual refresh fails and never reuses it', async () => {
    const tab = await openStoreTab({ token: 'firsttoken', kind: 'vnc', password: 'oldpassword' })
    const wrapper = mountVnc(tab)
    await flushPromises()
    expect(rfbMock.instances).toHaveLength(1)
    const original = rfbMock.instances[0]
    original.dispatch('connect')
    await nextTick()
    expect(wrapper.find('.console-status').text()).toBe('connected')

    fetch.mockResolvedValueOnce(errorResponse(409, 'Node is not running; start the lab before opening the console.'))
    await wrapper.get('button').trigger('click')
    await flushPromises()

    // The failed refresh must leave no live session on the old capability.
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(rfbMock.instances).toHaveLength(1)
    expect(original.disconnected).toBe(true)
    expect(rfbMock.instances.filter((instance) => !instance.disconnected)).toHaveLength(0)
    expect(wrapper.find('.console-status').text()).toBe('reconnect failed')
    expect(wrapper.find('.vnc-wrap .error').text()).toContain('Reconnect failed')
    expect(wrapper.get('button').attributes('disabled')).toBeUndefined()
    expect(wrapper.get('button').text()).toBe('Reconnect')
    expect(tab.token).toBe('firsttoken')
    expect(tab.generation).toBe(1)

    fetch.mockResolvedValueOnce(jsonResponse(capability({
      token: 'secondtoken',
      kind: 'vnc',
      password: 'newpassword'
    })))
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await syncCapabilityProps(wrapper, tab)
    await flushPromises()

    expect(tab.generation).toBe(2)
    expect(rfbMock.instances).toHaveLength(2)
    const active = rfbMock.instances.filter((instance) => !instance.disconnected)
    expect(active).toHaveLength(1)
    expect(active[0].options).toEqual({
      credentials: { password: 'newpassword' },
      wsProtocols: ['teralab.console.secondtoken']
    })
    expect(active[0].url).not.toContain('secondtoken')
    expect(wrapper.html()).not.toContain('secondtoken')
    expect(logs.join('\n')).not.toContain('secondtoken')
  })

  it('reports a rejected VNC handshake without retrying an expired token', async () => {
    const wrapper = mount(VncConsole, {
      props: { wsPath: '/ws/vnc', token: TOKEN }
    })
    await flushPromises()
    vi.useFakeTimers()

    rfbMock.instances[0].dispatch('disconnect', { detail: { clean: false } })
    await nextTick()

    expect(wrapper.find('.console-status').text()).toBe('handshake rejected')
    const error = wrapper.find('.vnc-wrap .error')
    expect(error.exists()).toBe(true)
    expect(error.text()).toContain('VNC handshake rejected')
    expect(error.text()).toContain('Reconnect for a new token')
    expect(error.text()).not.toMatch(/close and reopen/i)
    expect(toasts.some((toast) => /VNC handshake rejected/.test(toast.message))).toBe(true)
    expect(wrapper.html()).not.toContain(TOKEN)

    // No scheduled retry may fire with the rejected capability.
    vi.advanceTimersByTime(30000)
    expect(rfbMock.instances).toHaveLength(1)
  })

  it('does not create a VNC session without a valid capability', async () => {
    const wrapper = mount(VncConsole, {
      props: { wsPath: '/ws/vnc?token=legacy', token: '' }
    })
    await flushPromises()

    expect(rfbMock.instances).toHaveLength(0)
    expect(wrapper.find('.console-status').text()).toBe('token unavailable')
    expect(wrapper.find('.vnc-wrap .error').text()).toContain('Console token unavailable')
  })
})

describe('console dock refresh wiring', () => {
  // Imported lazily so a parent revision without refreshConsole still runs the
  // connection regressions above instead of failing at module link time.
  let ConsoleDock
  beforeAll(async () => {
    ;({ default: ConsoleDock } = await import('../src/components/ConsoleDock.vue'))
  })

  it('activates an existing connected tab without allocating a token or resetting it', async () => {
    fetch.mockResolvedValueOnce(jsonResponse(capability({
      token: 'token-one',
      ws_path: '/ws/console?lab=lab1&node=1'
    })))
    const first = await openConsole('lab1', { id: '1', name: 'R1' })
    fetch.mockResolvedValueOnce(jsonResponse(capability({
      token: 'token-two',
      ws_path: '/ws/console?lab=lab2&node=2'
    })))
    const second = await openConsole('lab2', { id: '2', name: 'R2' })

    const wrapper = mount(ConsoleDock)
    await flushPromises()
    expect(FakeSocket.instances).toHaveLength(2)
    expect(terminalMock.instances).toHaveLength(2)
    const writesBefore = terminalMock.writes.length

    fetch.mockClear()
    const tabs = wrapper.findAll('.tabs [role="tab"]')
    await tabs[1].trigger('click')
    await tabs[0].trigger('click')
    await nextTick()

    expect(fetch).not.toHaveBeenCalled()
    expect(FakeSocket.instances).toHaveLength(2)
    expect(terminalMock.instances).toHaveLength(2)
    expect(terminalMock.writes.length).toBe(writesBefore)
    expect(consoleState.active).toBe(first.id)
    expect(consoleState.tabs.map((tab) => tab.generation)).toEqual([1, 1])
    expect(second.generation).toBe(1)
  })

  it('routes the visible Reconnect button through the store and reconnects once', async () => {
    fetch.mockResolvedValueOnce(jsonResponse(capability({ token: 'firsttoken' })))
    const tab = await openConsole('lab1', { id: '1', name: 'R1' })
    const wrapper = mount(ConsoleDock)
    await flushPromises()
    expect(FakeSocket.instances).toHaveLength(1)

    fetch.mockResolvedValueOnce(jsonResponse(capability({ token: 'secondtoken' })))
    await wrapper.get('.terminal-wrap button').trigger('click')
    await flushPromises()
    await nextTick()

    expect(fetch).toHaveBeenCalledTimes(2)
    expect(tab.generation).toBe(2)
    expect(FakeSocket.instances).toHaveLength(2)
    expect(FakeSocket.instances[1].protocols).toEqual(['teralab.console.secondtoken'])
    expect(wrapper.get('.terminal-wrap .console-status').text()).not.toBe('reconnect failed')
  })

  it('renders a different console kind from the refreshed response', async () => {
    fetch.mockResolvedValueOnce(jsonResponse(capability({ token: 'firsttoken' })))
    const tab = await openConsole('lab1', { id: '1', name: 'R1' })
    const wrapper = mount(ConsoleDock)
    await flushPromises()
    expect(wrapper.find('.terminal-wrap').exists()).toBe(true)
    expect(wrapper.find('.vnc-wrap').exists()).toBe(false)

    fetch.mockResolvedValueOnce(jsonResponse(capability({
      token: 'fresh-vnc',
      kind: 'vnc',
      ws_path: '/ws/vnc?node=1',
      password: 'fresh-password'
    })))
    await refreshConsole(tab.id)
    await flushPromises()
    await nextTick()

    expect(wrapper.find('.terminal-wrap').exists()).toBe(false)
    expect(wrapper.find('.vnc-wrap').exists()).toBe(true)
    const fresh = rfbMock.instances.at(-1)
    expect(fresh.options).toEqual({
      credentials: { password: 'fresh-password' },
      wsProtocols: ['teralab.console.fresh-vnc']
    })
    expect(fresh.url).not.toContain('fresh-vnc')
    expect(document.body.innerHTML).not.toContain('fresh-vnc')
  })
})
