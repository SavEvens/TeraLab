// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.mock('@vue-flow/core', async () => {
  const { ref } = await import('vue')
  return {
    VueFlow: {
      name: 'VueFlow',
      props: ['nodes', 'edges', 'connectionMode', 'connectionRadius', 'connectOnClick', 'isValidConnection'],
      template: '<div class="vflow" />'
    },
    useVueFlow: () => ({
      screenToFlowCoordinate: ({ x, y }) => ({ x, y }),
      fitView: () => {},
      getSelectedNodes: ref([]),
      getViewport: () => ({ x: 0, y: 0, zoom: 1 }),
      setViewport: () => {},
      viewport: ref({ x: 0, y: 0, zoom: 1 })
    })
  }
})

vi.mock('../src/api', () => ({
  api: {
    lab: vi.fn(),
    labNodes: vi.fn(),
    saveLab: vi.fn(),
    snapshots: vi.fn(),
    templates: vi.fn(),
    images: vi.fn(),
    dockerImages: vi.fn(),
    health: vi.fn(),
    createCapture: vi.fn(),
    deleteCapture: vi.fn()
  },
  setCsrf: vi.fn(),
  captureSubprotocol: (token) => `teralab.capture.${token}`,
  consoleSubprotocol: (token) => `teralab.console.${token}`,
  captureWsPath: (path) => path,
  wsUrl: (path) => path,
  ApiError: class ApiError extends Error {
    constructor(status, message, details = {}) {
      super(message)
      this.status = status
      this.details = details
    }
  }
}))

vi.mock('../src/desktopCapture', async (importOriginal) => {
  const actual = await importOriginal()
  return {
    ...actual,
    probeDesktopHelper: vi.fn(async () => {
      actual.desktopState.status = 'ready'
      return { available: true, wiresharkInstalled: true, reason: '', status: 'ready' }
    }),
    launchDesktopCapture: vi.fn(async () => ({ status: 'launched', captureId: 'capture-1' }))
  }
})

import { api } from '../src/api'
import EditorView from '../src/views/EditorView.vue'
import ContextMenu from '../src/components/ContextMenu.vue'
import CaptureStartDialog from '../src/components/CaptureStartDialog.vue'
import CaptureView from '../src/captures/CaptureView.vue'
import ConsoleDock from '../src/components/ConsoleDock.vue'
import { captureFilename, captureState } from '../src/stores/captures'
import { consoleState } from '../src/stores/consoles'
import { launchDesktopCapture } from '../src/desktopCapture'

const LAB = {
  name: 'Capture Lab',
  revision: 1,
  node_list: [
    {
      id: '1', name: 'R1', type: 'iol', template: 'iol', left: 100, top: 100,
      interfaces: [
        { id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '0' },
        { id: 1, name: 'Ethernet0/1', type: 'ethernet', network_id: '' }
      ]
    },
    {
      id: '2', name: 'R2', type: 'iol', template: 'iol', left: 320, top: 100,
      interfaces: [{ id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '0' }]
    }
  ],
  network_list: [{ id: '0', name: 'Net-1', type: 'bridge', left: 210, top: 100 }]
}

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}

class FakeSocket {
  constructor(url, protocols) {
    this.url = url
    this.protocols = protocols
    this.binaryType = ''
    this.readyState = 1
    FakeSocket.instances.push(this)
  }
  close() { this.readyState = 3; this.onclose?.({ code: 1000 }) }
}
FakeSocket.instances = []

beforeEach(() => {
  vi.clearAllMocks()
  captureState.tabs.splice(0, captureState.tabs.length)
  captureState.active = null
  consoleState.tabs.splice(0, consoleState.tabs.length)
  consoleState.active = null
  FakeSocket.instances.length = 0
  vi.stubGlobal('WebSocket', FakeSocket)
  vi.stubGlobal('ResizeObserver', ResizeObserverStub)
  vi.stubGlobal('matchMedia', () => ({
    matches: false,
    addEventListener() {},
    removeEventListener() {},
    addListener() {},
    removeListener() {}
  }))
  api.lab.mockResolvedValue({ data: LAB })
  api.labNodes.mockResolvedValue({ data: { nodes: [{ node_id: '1', state: 'running' }, { node_id: '2', state: 'stopped' }] } })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.health.mockResolvedValue({ status: 'ok', demo: { templates: [] } })
  api.createCapture.mockResolvedValue({
    data: {
      id: 'capture-1', token: 'cap-_ABC123', ws_path: '/ws/capture', format: 'pcapng',
      limits: { max_packets: 100000, max_bytes: 16777216, max_seconds: 300, snaplen: 0 }
    }
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function mountEditor() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/labs/:id', name: 'lab', component: EditorView, props: true }]
  })
  await router.push('/labs/lab1')
  await router.isReady()
  const wrapper = mount({ template: '<router-view />' }, {
    global: {
      plugins: [router],
      stubs: {
        RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
        Background: true,
        Controls: true,
        MiniMap: true
      }
    }
  })
  await flushPromises()
  return wrapper
}

async function openMenu(wrapper, nodeId) {
  const flowNodes = wrapper.findComponent({ name: 'VueFlow' }).props('nodes')
  const node = flowNodes.find((item) => item.data.id === nodeId)
  wrapper.findComponent({ name: 'VueFlow' }).vm.$emit('node-context-menu', {
    event: { clientX: 100, clientY: 100, preventDefault() {} },
    node
  })
  await flushPromises()
  return wrapper.findComponent(ContextMenu)
}

describe('Capture context menu', () => {
  it('offers one child per canonical interface with port labels and disables disconnected ports', async () => {
    const wrapper = await mountEditor()
    const menu = await openMenu(wrapper, '1')
    const capture = menu.props('items').find((item) => item.label === 'Capture')

    expect(capture.children.map((child) => child.label)).toEqual(['e0/0', 'e0/1'])
    expect(capture.children.map((child) => child.disabled)).toEqual([false, true])
    expect(capture.children[1].hint).toBe('not connected')
    expect(menu.findAll('.context-submenu .context-item')).toHaveLength(2)
    expect(menu.findAll('.context-submenu .context-item').map((child) => child.attributes('data-interface-index')))
      .toEqual(['0', '1'])
    expect(menu.findAll('.context-submenu .context-item')[1].attributes('aria-disabled')).toBe('true')
    wrapper.unmount()
  })

  it('hides Capture for a stopped node and starts through the canonical stored index', async () => {
    const wrapper = await mountEditor()
    const stopped = await openMenu(wrapper, '2')
    expect(stopped.props('items').some((item) => item.label === 'Capture')).toBe(false)

    const menu = await openMenu(wrapper, '1')
    await menu.findAll('.context-submenu .context-item')[1].trigger('click')
    await flushPromises()
    // A disabled child never opens the dialog.
    expect(wrapper.findComponent(CaptureStartDialog).exists()).toBe(false)

    await openMenu(wrapper, '1')
    await wrapper.findAll('.context-submenu .context-item')[0].trigger('click')
    await flushPromises()
    expect(wrapper.findComponent(CaptureStartDialog).props('index')).toBe(0)
    expect(wrapper.findComponent(CaptureStartDialog).props('label')).toBe('e0/0')

    await wrapper.get('[data-test="capture-view-browser"]').trigger('click')
    await flushPromises()

    expect(api.createCapture).toHaveBeenCalledTimes(1)
    const [labId, nodeId, index, options] = api.createCapture.mock.calls[0]
    expect([labId, nodeId, index]).toEqual(['lab1', '1', 0])
    expect(options).toEqual({
      capture_filter: '', snaplen: 0, max_packets: 100000, max_bytes: 16777216, max_seconds: 300
    })
    expect(JSON.stringify(api.createCapture.mock.calls[0])).not.toMatch(/Ethernet0\/0|tap0|ifname/)
    expect(FakeSocket.instances[0].protocols).toEqual(['teralab.capture.cap-_ABC123'])
    expect(captureState.tabs).toHaveLength(1)
    wrapper.unmount()
  })

  it('opens the submenu left at the viewport edge and supports keyboard focus', async () => {
    const items = [{ label: 'Capture', children: [{ label: 'e0/0', action: vi.fn() }, { label: 'e0/1', disabled: true }] }]
    const edge = mount(ContextMenu, { props: { x: 1000, y: 50, items } })
    expect(edge.classes()).toContain('open-left')

    const parent = edge.find('.has-children')
    await parent.trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(parent.attributes('aria-expanded')).toBe('true')
    expect(parent.classes()).toContain('submenu-open')
    expect(edge.find('.context-submenu').isVisible()).toBe(true)

    const child = edge.findAll('.context-submenu .context-item')[0]
    await child.trigger('keydown', { key: 'Enter' })
    expect(items[0].children[0].action).toHaveBeenCalledTimes(1)

    const middle = mount(ContextMenu, { props: { x: 40, y: 50, items } })
    expect(middle.classes()).not.toContain('open-left')
  })
})

describe('Capture start dialog', () => {
  it('validates all negotiated bounds and keeps both delivery actions distinct', async () => {
    const wrapper = mount(CaptureStartDialog, {
      props: { labId: 'lab1', node: { data: { id: '1', name: 'R1' } }, index: 0, label: 'e0/0' }
    })
    await flushPromises()

    expect(wrapper.get('[data-test="capture-view-browser"]').attributes('disabled')).toBeUndefined()
    expect(wrapper.get('[data-test="capture-open-desktop"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('input[aria-label="Snap length"]').setValue('63')
    expect(wrapper.get('[data-test="capture-validation"]').text()).toMatch(/64 and 262144/)
    expect(wrapper.get('[data-test="capture-view-browser"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-test="capture-open-desktop"]').attributes('disabled')).toBeDefined()

    await wrapper.get('input[aria-label="Snap length"]').setValue('0')
    await wrapper.get('input[aria-label="Max packets"]').setValue('100001')
    expect(wrapper.get('[data-test="capture-validation"]').text()).toMatch(/1 and 100000/)
    await wrapper.get('input[aria-label="Max packets"]').setValue('20')
    await wrapper.get('input[aria-label="Max bytes in MiB"]').setValue('65')
    expect(wrapper.get('[data-test="capture-validation"]').text()).toMatch(/1 and 64 MiB/)
    await wrapper.get('input[aria-label="Max bytes in MiB"]').setValue('2')
    await wrapper.get('input[aria-label="Max seconds"]').setValue('3601')
    expect(wrapper.get('[data-test="capture-validation"]').text()).toMatch(/1 and 3600/)
    await wrapper.get('input[aria-label="Max seconds"]').setValue('60')

    await wrapper.get('[data-test="capture-view-browser"]').trigger('click')
    expect(wrapper.emitted('start')[0][0]).toEqual({
      capture_filter: '', snaplen: 0, max_packets: 20, max_bytes: 2097152, max_seconds: 60
    })

    await wrapper.get('[data-test="capture-open-desktop"]').trigger('click')
    await flushPromises()
    expect(launchDesktopCapture).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('close')).toBeTruthy()
    expect(api.createCapture).not.toHaveBeenCalled()
  })
})

function tab(overrides = {}) {
  return {
    id: 99,
    state: 'live',
    error: '',
    endReason: '',
    totalPackets: 3,
    captured: 3,
    displayed: 3,
    dropped: 0,
    bytes: 180,
    selected: 1,
    exportBytes: 96,
    socket: { readyState: 3 },
    packets: [{
      number: 1,
      timestamp: '12:00:00',
      length: 60,
      summary: {
        source: '192.0.2.1',
        destination: '192.0.2.2',
        protocol: 'ICMP',
        info: '<img src=x onerror=alert(1)>'
      },
      tree: [{ field: 'ip.src', label: '<script>alert(1)</script>', children: [{ field: 'ip.ttl', label: '64' }] }],
      hex: '4500003c'
    }],
    ...overrides
  }
}

describe('Capture analyzer view', () => {
  it('renders TShark strings as text, details and validated hex, and the retained-count notice', async () => {
    const wrapper = mount(CaptureView, { props: { tab: tab() } })
    await flushPromises()

    expect(wrapper.get('[data-test="capture-retained"]').text()).toBe('showing last 1 of 3')
    expect(wrapper.findAll('.capture-row')).toHaveLength(1)
    expect(wrapper.findAll('.capture-row td')[1].text()).toBe('12:00:00')
    expect(wrapper.find('.capture-details').exists()).toBe(true)
    expect(wrapper.get('[data-test="capture-rows"]').text()).toContain('<img src=x onerror=alert(1)>')
    expect(wrapper.find('.capture-list img').exists()).toBe(false)
    expect(wrapper.find('.capture-list script').exists()).toBe(false)
    expect(wrapper.find('.packet-tree').text()).toContain('<script>alert(1)</script>')
    expect(wrapper.find('.hex-bytes').text()).toBe('45 00 00 3C')
    expect(wrapper.find('.hex-offset').text()).toBe('00000000')
  })

  it('renders an epoch-millisecond packet time as local date/time text', async () => {
    // Local components keep the expected string valid in UTC and elsewhere.
    const epoch = new Date(2026, 11, 4, 21, 41, 41, 54).getTime()
    const record = tab({ packets: [{ ...tab().packets[0], timestamp: String(epoch) }] })
    const wrapper = mount(CaptureView, { props: { tab: record } })
    await flushPromises()

    expect(wrapper.findAll('.capture-row td')[1].text()).toBe('2026-12-04 21:41:41.054')
    expect(wrapper.find('.capture-list script').exists()).toBe(false)
  })

  it('labels an abnormal end and shows the counters', async () => {
    const wrapper = mount(CaptureView, {
      props: { tab: tab({ state: 'partial', endReason: 'disconnect', error: 'Capture disconnected before a clean end event. Start a new capture to continue.' }) }
    })
    await flushPromises()
    expect(wrapper.get('[data-test="capture-status"]').text()).toBe('partial')
    expect(wrapper.get('[data-test="capture-end"]').text()).toBe('ended: disconnect')
    expect(wrapper.get('[data-test="capture-error"]').text()).toMatch(/new capture/i)
    expect(wrapper.text()).toContain('captured')
  })

  it('sanitizes the pcapng download filename', () => {
    const name = captureFilename({ labName: '../labs/secret', nodeName: 'R1:evil', label: 'e0/0' }, new Date('2026-12-01T12:34:56.000Z'))
    expect(name).toBe('labs-secret-R1-evil-e0-0-2026-12-01T12-34-56-000Z.pcapng')
    expect(name).not.toMatch(/[\\/:*?"<>|]/)
  })
})

describe('Shared dock', () => {
  it('shows capture tabs in the same dock as consoles', async () => {
    const record = tab({ id: 7, name: 'R1 · e0/0' })
    captureState.tabs.push(record)
    captureState.active = 7
    const wrapper = mount(ConsoleDock)
    await flushPromises()

    expect(wrapper.find('.console-dock').exists()).toBe(true)
    const tabs = wrapper.findAll('.tabs [role="tab"]')
    expect(tabs).toHaveLength(1)
    expect(tabs[0].text()).toContain('R1 · e0/0')
    expect(tabs[0].classes()).toContain('capture')
    expect(tabs[0].classes()).toContain('capture-tab')
    expect(tabs[0].attributes('data-capture')).toBe('active')
    expect(wrapper.find('.console-pane[data-capture="active"]').exists()).toBe(true)
    expect(wrapper.findComponent(CaptureView).exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps a live capture and a newly opened console as separate tabs and panes', async () => {
    const record = tab({ id: 7, name: 'R1 · e0/0' })
    captureState.tabs.push(record)
    captureState.active = 7
    const consoleTab = {
      id: 42, labId: 'lab1', nodeId: '2', name: 'R2', kind: 'telnet',
      token: 'mock-console-token', wsPath: '/ws/console', password: '',
      generation: 1, refreshing: false, refreshError: ''
    }
    consoleState.tabs.push(consoleTab)
    consoleState.active = 42

    const wrapper = mount(ConsoleDock)
    await flushPromises()

    const tabs = wrapper.findAll('.tabs [role="tab"]')
    expect(tabs).toHaveLength(2)
    expect(tabs.map((item) => item.text()).some((text) => text.includes('R1 · e0/0'))).toBe(true)
    expect(tabs.map((item) => item.text()).some((text) => text.includes('R2'))).toBe(true)
    expect(consoleState.tabs.some((item) => item.id === 42 && item.name === 'R2')).toBe(true)
    expect(captureState.tabs.some((item) => item.id === 7 && item.name === 'R1 · e0/0')).toBe(true)

    // Opening the console activates only its pane; the capture tab, rows and
    // results stay mounted in capture state and in the dock.
    expect(tabs[0].attributes('aria-selected')).toBe('true')
    expect(tabs[1].attributes('aria-selected')).toBe('false')
    expect(captureState.active).toBe(7)
    const panes = wrapper.findAll('.console-pane')
    expect(panes).toHaveLength(2)
    expect(panes[0].element.style.display).not.toBe('none')
    expect(panes[1].element.style.display).toBe('none')
    expect(panes[1].attributes('data-capture')).toBe('inactive')
    expect(wrapper.findAll('[data-test="capture-rows"] tr')).toHaveLength(1)
    expect(wrapper.get('[data-test="capture-retained"]').text()).toBe('showing last 1 of 3')

    await tabs[1].trigger('click')
    await flushPromises()

    expect(captureState.active).toBe(7)
    expect(api.createCapture).not.toHaveBeenCalled()
    expect(wrapper.findAll('.console-pane')[0].element.style.display).toBe('none')
    expect(wrapper.findAll('.console-pane')[1].element.style.display).not.toBe('none')
    expect(wrapper.find('.console-pane[data-capture="active"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-test="capture-rows"] tr')).toHaveLength(1)
    wrapper.unmount()
  })
})
