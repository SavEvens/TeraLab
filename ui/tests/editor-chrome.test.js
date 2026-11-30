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
      props: [
        'nodes', 'edges', 'connectionMode', 'connectionRadius', 'connectOnClick', 'isValidConnection'
      ],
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
    createSnapshot: vi.fn(),
    restoreSnapshot: vi.fn(),
    deleteSnapshot: vi.fn(),
    templates: vi.fn(),
    images: vi.fn(),
    dockerImages: vi.fn(),
    health: vi.fn()
  },
  setCsrf: vi.fn(),
  ApiError: class ApiError extends Error {
    constructor(status, message, details = {}) {
      super(message)
      this.status = status
      this.details = details
    }
  }
}))

import { api } from '../src/api'
import EditorView from '../src/views/EditorView.vue'
import NetworkInspector from '../src/components/NetworkInspector.vue'
import { session } from '../src/stores/session'

// A legacy graph with no source marker: the drag must not depend on the lab
// format or on a stored YAML source.
const LAB = {
  name: 'Chrome Lab',
  revision: 1,
  node_list: [
    {
      id: '1',
      name: 'R1',
      type: 'vpcs',
      template: 'vpcs',
      left: 100,
      top: 100,
      interfaces: [
        { id: 0, name: 'eth0', type: 'ethernet', network_id: '' },
        { id: 1, name: 'eth1', type: 'ethernet', network_id: '0' }
      ]
    },
    {
      id: '2',
      name: 'R2',
      type: 'vpcs',
      template: 'vpcs',
      left: 320,
      top: 100,
      interfaces: [
        { id: 0, name: 'eth0', type: 'ethernet', network_id: '0' },
        // A third attachment keeps this network visible: two endpoints would
        // collapse it to a direct link and hide the drag target.
        { id: 1, name: 'eth1', type: 'ethernet', network_id: '0' }
      ]
    }
  ],
  // The network sits between the two devices, so the stored spokes cover both
  // directions: R1 -> network and network -> R2.
  network_list: [{ id: '0', name: 'Net-1', type: 'bridge', left: 210, top: 100 }]
}

// A bridge with exactly two interfaces on different devices collapses to one
// direct link. R1 keeps a free port so the network can be expanded again.
const DIRECT_LAB = {
  name: 'Direct Link Lab',
  revision: 1,
  node_list: [
    {
      id: '1',
      name: 'R1',
      type: 'iol',
      template: 'iol',
      left: 100,
      top: 100,
      interfaces: [
        { id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '1' },
        { id: 1, name: 'Ethernet0/1', type: 'ethernet', network_id: '' }
      ]
    },
    {
      id: '2',
      name: 'R2',
      type: 'iol',
      template: 'iol',
      left: 400,
      top: 100,
      interfaces: [{ id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '1' }]
    }
  ],
  network_list: [{
    id: '1',
    name: 'link-1',
    type: 'bridge',
    left: 250,
    top: 100,
    attributes: { icon: 'lan.png', visibility: '0' }
  }]
}

beforeEach(() => {
  vi.resetAllMocks()
  api.lab.mockResolvedValue({ data: LAB })
  api.labNodes.mockResolvedValue({ data: { nodes: [] } })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.health.mockResolvedValue({ status: 'ok', demo: { enabled: false, landing: 'login', templates: [] } })
  session.user = null
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function mountEditorWithRouter() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs/:id', name: 'lab', component: EditorView, props: true },
      { path: '/login', name: 'login', component: { template: '<div class="login-stub">Sign in</div>' } }
    ]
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

  return { wrapper, router }
}

async function mountEditor() {
  return (await mountEditorWithRouter()).wrapper
}

function flowOf(wrapper) {
  return wrapper.findComponent({ name: 'VueFlow' })
}

describe('Editor top bar and inspector', () => {
  it('leads the action group with Undo and Redo', async () => {
    const wrapper = await mountEditor()
    const buttons = wrapper.findAll('.ed-actions button')

    expect(buttons[0].attributes('aria-label')).toBe('Undo')
    expect(buttons[0].attributes('title')).toBe('Undo (Ctrl+Z)')
    expect(buttons[0].text()).toBe('↶')
    expect(buttons[0].element.disabled).toBe(true)
    expect(buttons[1].attributes('aria-label')).toBe('Redo')
    expect(buttons[1].attributes('title')).toBe('Redo (Ctrl+Y)')
    expect(buttons[1].text()).toBe('↷')
    expect(buttons[1].element.disabled).toBe(true)

    const addNodeIndex = buttons.findIndex((button) => button.classes('add-node'))
    expect(addNodeIndex).toBe(2)
    expect(buttons[2].text()).toBe('+ Add node')
    wrapper.unmount()
  })

  it('drops the inspector toggle and keeps the device inspector present', async () => {
    const wrapper = await mountEditor()

    expect(wrapper.find('.ed-topbar button[title="Toggle inspector"]').exists()).toBe(false)
    expect(wrapper.find('.ed-topbar button[aria-label="Toggle inspector"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('▥')

    const device = wrapper.find('.floating-inspector:not(.network-inspector)')
    expect(device.isVisible()).toBe(true)
    expect(device.text()).toContain('Select a node to edit it')
    expect(wrapper.find('.network-inspector').isVisible()).toBe(false)
    wrapper.unmount()
  })
})

describe('Editor drag-to-link routing', () => {
  it('configures a loose connection with the link validator', async () => {
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)

    expect(flow.props('connectionMode')).toBe('loose')
    expect(flow.props('connectionRadius')).toBe(68)
    expect(flow.props('connectOnClick')).toBe(false)

    const isValid = flow.props('isValidConnection')
    expect(isValid({ source: '1', target: '2' })).toBe(true)
    expect(isValid({ source: '2', target: '1' })).toBe(true)
    expect(isValid({ source: '1', target: '__network-0' })).toBe(true)
    expect(isValid({ source: '1', target: '1' })).toBe(false)
    expect(isValid({ source: '__network-0', target: '1' })).toBe(false)
    expect(isValid({ source: '1', target: 'missing' })).toBe(false)
    // Vue Flow validates the persisted edges too. Stored spokes carry an id and
    // may run network -> device; they must survive because they are in the
    // edge list. A connection that merely carries an unknown id does not.
    expect(isValid({ id: 'e-0-1-1', source: '1', target: '__network-0' })).toBe(true)
    expect(isValid({ id: 'e-0-2-0', source: '__network-0', target: '2' })).toBe(true)
    expect(isValid({ id: 'not-a-stored-edge', source: '__network-0', target: '1' })).toBe(false)
    wrapper.unmount()
  })

  it('opens the Add link dialog for two devices', async () => {
    const wrapper = await mountEditor()
    flowOf(wrapper).vm.$emit('connect', { source: '1', target: '2' })
    await flushPromises()

    const modal = wrapper.find('.link-modal')
    expect(modal.exists()).toBe(true)
    expect(modal.find('select[aria-label="Node A"]').element.value).toBe('1')
    expect(modal.find('select[aria-label="Node B"]').element.value).toBe('2')
    expect(modal.find('select[aria-label="Interface A"]').element.value).toBe('0')
    expect(modal.find('select[aria-label="Interface B"]').element.value).toBe('0')
    wrapper.unmount()
  })

  it('opens Attach to network for a device dropped on a network', async () => {
    const wrapper = await mountEditor()
    // No extensions/source marker on this fixture: the YAML entry point stays
    // hidden while the drag still works.
    expect(wrapper.find('.ed-actions .yaml-source-button').exists()).toBe(false)

    flowOf(wrapper).vm.$emit('connect', { source: '1', target: '__network-0' })
    await flushPromises()

    const dialog = wrapper.find('.attach-network-dialog')
    expect(dialog.exists()).toBe(true)
    expect(dialog.find('select[aria-label="Network"]').element.value).toBe('0')
    expect(dialog.find('select[aria-label="Node"]').element.value).toBe('1')
    expect(dialog.find('select[aria-label="Interface"]').element.value).toBe('0')
    expect(wrapper.find('.link-modal:not(.attach-network-dialog)').exists()).toBe(false)
    wrapper.unmount()
  })

  it('opens neither dialog for an empty, self or reverse connection', async () => {
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)

    for (const connection of [
      { source: '1', target: '1' },
      { source: '__network-0', target: '1' },
      { source: '1', target: 'missing' },
      { source: '', target: '' }
    ]) {
      flow.vm.$emit('connect', connection)
      await flushPromises()
      expect(wrapper.find('.link-modal:not(.attach-network-dialog)').exists()).toBe(false)
      expect(wrapper.find('.attach-network-dialog').exists()).toBe(false)
    }
    wrapper.unmount()
  })
})

describe('Editor direct links', () => {
  it('deletes a collapsed direct link by detaching both ends and removing the network', async () => {
    api.lab.mockResolvedValue({ data: DIRECT_LAB })
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)
    const initialEdges = flow.props('edges')

    expect(initialEdges).toHaveLength(1)
    expect(initialEdges[0].data.collapsed).toBe(true)
    const network = flow.props('nodes').find((node) => node.type === 'network')
    expect(network.hidden).toBe(true)

    flow.vm.$emit('edges-change', [{ id: initialEdges[0].id, type: 'remove' }])
    await flushPromises()

    const nodes = flow.props('nodes')
    expect(nodes.filter((node) => node.type === 'network')).toHaveLength(0)
    expect(nodes.filter((node) => node.type === 'lab')
      .flatMap((node) => node.data.interfaces.map((iface) => iface.network_id)))
      .toEqual(['', '', ''])
    expect(flow.props('edges')).toEqual([])
    wrapper.unmount()
  })

  it('shows the network node again when a third interface is attached', async () => {
    api.lab.mockResolvedValue({ data: DIRECT_LAB })
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)

    expect(flow.props('edges')).toHaveLength(1)
    flow.vm.$emit('connect', { source: '1', target: '__network-1' })
    await flushPromises()

    await wrapper.find('.attach-network-dialog select[aria-label="Interface"]').setValue('1')
    await wrapper.findAll('button').find((button) => button.text() === 'Attach interface').trigger('click')
    await flushPromises()

    const network = flow.props('nodes').find((node) => node.type === 'network')
    expect(network.hidden).toBe(false)
    expect(network.data.collapsed).toBe(false)
    expect(network.data.attachments).toBe(3)

    const edges = flow.props('edges')
    expect(edges).toHaveLength(3)
    expect(edges.every((edge) => edge.data.collapsed !== true)).toBe(true)
    expect(edges.filter((edge) => edge.source === '__network-1' || edge.target === '__network-1')).toHaveLength(3)
    wrapper.unmount()
  })

  it('rebuilds when a collapsed network type changes to an imported type', async () => {
    api.lab.mockResolvedValue({ data: DIRECT_LAB })
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)
    expect(flow.props('edges')).toHaveLength(1)

    // Imported types are preserved, not offered as new types, so select the
    // collapsed network through the Table and deliver the inspector update.
    await wrapper.findAll('.ed-bottom button').find((button) => button.text() === 'Table').trigger('click')
    await flushPromises()
    await wrapper.find('.network-table tbody tr').trigger('click')
    await flushPromises()
    wrapper.findComponent(NetworkInspector).vm.$emit('update', { key: 'type', value: 'pnet0' })
    await flushPromises()

    const network = flow.props('nodes').find((node) => node.type === 'network')
    expect(network.hidden).toBe(false)
    expect(network.data.collapsed).toBe(false)
    expect(network.data.type).toBe('pnet0')

    const edges = flow.props('edges')
    expect(edges).toHaveLength(2)
    expect(edges.every((edge) => edge.data.collapsed !== true)).toBe(true)
    expect(edges.map((edge) => edge.data.networkId)).toEqual(['1', '1'])
    expect(edges.filter((edge) => edge.source === '__network-1' || edge.target === '__network-1')).toHaveLength(2)
    wrapper.unmount()
  })

  it('keeps a collapsed network when one direct-link endpoint cannot be resolved', async () => {
    api.lab.mockResolvedValue({ data: DIRECT_LAB })
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)
    const direct = flow.props('edges')[0]
    expect(direct.data.collapsed).toBe(true)

    // Stale endpoint metadata: the target lab id no longer matches any device,
    // while its interface still references the network.
    const target = flow.props('nodes').find((node) => node.id === '2')
    target.data.id = '2-stale'
    flow.vm.$emit('edges-change', [{ id: direct.id, type: 'remove' }])
    await flushPromises()

    const nodes = flow.props('nodes')
    const source = nodes.find((node) => node.id === '1')
    const staleTarget = nodes.find((node) => node.id === '2')
    expect(source.data.interfaces.map((iface) => iface.network_id)).toEqual(['', ''])
    expect(staleTarget.data.interfaces[0].network_id).toBe('1')

    const network = nodes.find((node) => node.type === 'network')
    expect(network).toBeTruthy()
    expect(network.hidden).toBe(false)
    expect(network.data.collapsed).toBe(false)
    expect(network.data.attachments).toBe(1)

    const edges = flow.props('edges')
    expect(edges).toHaveLength(1)
    expect(edges[0].data.collapsed).not.toBe(true)
    expect(edges[0].data.networkId).toBe('1')
    wrapper.unmount()
  })
})

describe('Editor draft navigation guard', () => {
  async function saveWithKeyboard() {
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
  }

  it('warns before discarding a dirty draft and keeps it when cancelled', async () => {
    const { wrapper, router } = await mountEditorWithRouter()
    await wrapper.find('.lab-name').setValue('Draft Lab')
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    await router.push({ name: 'login', query: { next: '/labs/lab1' } })

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm.mock.calls[0][0]).toMatch(/unsaved changes/i)
    expect(router.currentRoute.value.name).toBe('lab')
    expect(wrapper.find('.lab-name').element.value).toBe('Draft Lab')

    confirm.mockReturnValue(true)
    await router.push({ name: 'login', query: { next: '/labs/lab1' } })

    expect(router.currentRoute.value.name).toBe('login')
    expect(router.currentRoute.value.query.next).toBe('/labs/lab1')
    wrapper.unmount()
  })

  it('does not prompt for a clean editor', async () => {
    const { wrapper, router } = await mountEditorWithRouter()
    const confirm = vi.fn()
    vi.stubGlobal('confirm', confirm)

    await router.push({ name: 'login' })

    expect(confirm).not.toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('login')
    wrapper.unmount()
  })

  it('does not prompt after a successful save', async () => {
    const { wrapper, router } = await mountEditorWithRouter()
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    await wrapper.find('.lab-name').setValue('Saved Lab')
    await saveWithKeyboard()

    expect(wrapper.find('.save-state').text()).toMatch(/saved/i)
    const confirm = vi.fn()
    vi.stubGlobal('confirm', confirm)
    await router.push({ name: 'login' })

    expect(confirm).not.toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('login')
    wrapper.unmount()
  })
})

describe('Editor stale revision conflict', () => {
  it('opens the conflict modal with the remote revision and does not overwrite', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const conflict = new Error('The lab was modified by another session.')
    conflict.status = 409
    conflict.details = { revision: 7 }
    api.saveLab.mockRejectedValue(conflict)

    await wrapper.find('.lab-name').setValue('Stale Draft')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    const modal = wrapper.find('.modal')
    expect(modal.exists()).toBe(true)
    expect(modal.text()).toContain('Save conflict')
    expect(modal.text()).toContain('remote revision 7')
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(wrapper.find('.lab-name').element.value).toBe('Stale Draft')
    wrapper.unmount()
  })
})
