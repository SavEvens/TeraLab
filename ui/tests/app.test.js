// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.mock('../src/api', () => ({
  api: {
    health: vi.fn(),
    logout: vi.fn()
  },
  setCsrf: vi.fn(),
  setCsrfRefreshHandler: vi.fn(),
  setUnauthorizedHandler: vi.fn(),
  ApiError: class ApiError extends Error {}
}))

import App from '../src/App.vue'
import { api, setCsrf, setCsrfRefreshHandler, setUnauthorizedHandler } from '../src/api'
import { session } from '../src/stores/session'
import { captureState } from '../src/stores/captures'
import { desktopState } from '../src/desktopCapture'

beforeEach(() => {
  vi.resetAllMocks()
  api.health.mockResolvedValue({ version: '1.6.0-rc1' })
  api.logout.mockResolvedValue({ status: 'success' })
  captureState.tabs.splice(0, captureState.tabs.length)
  captureState.active = null
  session.ready = true
  session.user = { id: 'user1', username: 'admin', role: 'admin' }
  session.csrf = 'csrf-token'
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function mountApp(path) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs/:id', name: 'editor', component: { template: '<div class="editor-stub" />' } },
      { path: '/labs', name: 'labs', component: { template: '<div class="labs-stub" />' } },
      { path: '/login', name: 'login', component: { template: '<div class="login-stub" />' } }
    ]
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(App, {
    global: {
      plugins: [router],
      stubs: {
        ConsoleDock: true,
        ToastHost: true,
        RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' }
      }
    }
  })
  await flushPromises()
  return { wrapper, router }
}

function unauthorizedHandler() {
  return setUnauthorizedHandler.mock.calls.at(-1)?.[0]
}

describe('App session-expiry recovery', () => {
  it('registers the refresh and unauthorized handlers and unregisters them on unmount', async () => {
    const { wrapper } = await mountApp('/labs/lab1')

    expect(setCsrfRefreshHandler).toHaveBeenCalledTimes(1)
    expect(setCsrfRefreshHandler.mock.calls[0][0]).toBeTypeOf('function')
    expect(setUnauthorizedHandler).toHaveBeenCalledTimes(1)
    expect(unauthorizedHandler()).toBeTypeOf('function')

    wrapper.unmount()
    expect(setCsrfRefreshHandler).toHaveBeenLastCalledWith(null)
    expect(setUnauthorizedHandler).toHaveBeenLastCalledWith(null)
  })

  it('redirects an authenticated editor to login with its full path as next', async () => {
    const { wrapper, router } = await mountApp('/labs/lab1?from=bookmark')

    unauthorizedHandler()()
    await flushPromises()

    expect(router.currentRoute.value.name).toBe('login')
    expect(router.currentRoute.value.query.next).toBe('/labs/lab1?from=bookmark')
    expect(session.user).toBe(null)
    expect(session.csrf).toBe('')
    expect(setCsrf).toHaveBeenLastCalledWith('')
    wrapper.unmount()
  })

  it('coalesces simultaneous unauthorized notifications into one redirect', async () => {
    const { wrapper, router } = await mountApp('/labs/lab1')
    const replace = vi.spyOn(router, 'replace')

    unauthorizedHandler()()
    unauthorizedHandler()()
    unauthorizedHandler()()

    expect(replace).toHaveBeenCalledTimes(1)
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('login')
    wrapper.unmount()
  })

  it('does nothing when the current route is already the login entry point', async () => {
    const { wrapper, router } = await mountApp('/login')
    const replace = vi.spyOn(router, 'replace')

    unauthorizedHandler()()
    await flushPromises()

    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('login')
    wrapper.unmount()
  })

  it('closes every browser capture and discards desktop launch state on logout', async () => {
    const socket = { close: vi.fn() }
    const tab = { id: 1, token: 'cap-ABC', subprotocol: 'teralab.capture.cap-ABC', wsPath: '/ws/capture', packets: [{ number: 1 }], exportParts: [new Uint8Array([1])], socket, ended: false }
    captureState.tabs.push(tab)
    captureState.active = 1
    desktopState.status = 'ready'

    const { wrapper, router } = await mountApp('/labs')
    await wrapper.get('button[aria-label="Log out"]').trigger('click')
    await flushPromises()

    expect(api.logout).toHaveBeenCalledTimes(1)
    expect(socket.close).toHaveBeenCalledWith(1000, 'user stop')
    expect(captureState.tabs).toHaveLength(0)
    expect(captureState.active).toBe(null)
    expect(tab.token).toBe('')
    expect(desktopState.status).toBe('idle')
    expect(router.currentRoute.value.name).toBe('login')
    wrapper.unmount()
  })

  it('clears capture state on session-expiry handling', async () => {
    const socket = { close: vi.fn() }
    captureState.tabs.push({ id: 2, token: 'cap-XYZ', subprotocol: '', wsPath: '/ws/capture', packets: [], exportParts: [], socket, ended: false })
    captureState.active = 2
    const { wrapper } = await mountApp('/labs/lab1')

    unauthorizedHandler()()
    await flushPromises()

    expect(socket.close).toHaveBeenCalledWith(1000, 'user stop')
    expect(captureState.tabs).toHaveLength(0)
    wrapper.unmount()
  })
})
