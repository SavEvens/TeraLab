// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// The Vue Flow selection is exposed to tests so bulk actions can be exercised
// with more than one selected node without rendering a real canvas.
const flowMocks = vi.hoisted(() => ({ selected: null }))

vi.mock('@vue-flow/core', async () => {
  const { ref } = await import('vue')
  const selected = ref([])
  flowMocks.selected = selected

  return {
    VueFlow: {
      name: 'VueFlow',
      props: [
        'nodes', 'edges', 'connectionMode', 'connectionRadius', 'connectOnClick', 'isValidConnection'
      ],
      template: '<div class="vflow"><slot /></div>'
    },
    useVueFlow: () => ({
      screenToFlowCoordinate: ({ x, y }) => ({ x, y }),
      fitView: () => {},
      zoomIn: () => {},
      zoomOut: () => {},
      setInteractive: () => {},
      nodesDraggable: ref(true),
      nodesConnectable: ref(true),
      elementsSelectable: ref(true),
      getSelectedNodes: selected,
      getViewport: () => ({ x: 0, y: 0, zoom: 1 }),
      setViewport: () => {},
      viewport: ref({ x: 0, y: 0, zoom: 1 })
    })
  }
})

// The real ControlButton renders a bare button with no accessible name. Render
// the control slots here so the editor's labels can be asserted as markup.
vi.mock('@vue-flow/controls', () => ({
  Controls: {
    name: 'Controls',
    template: '<div class="vue-flow__controls">'
      + '<slot name="control-zoom-in" /><slot name="control-zoom-out" />'
      + '<slot name="control-fit-view" /><slot name="control-interactive" />'
      + '</div>'
  },
  ControlButton: {
    name: 'ControlButton',
    inheritAttrs: false,
    template: '<button class="vue-flow__controls-button" v-bind="$attrs"><slot /></button>'
  }
}))

vi.mock('../src/api', () => ({
  api: {
    lab: vi.fn(),
    labNodes: vi.fn(),
    saveLab: vi.fn(),
    startLab: vi.fn(),
    stopLab: vi.fn(),
    wipeLab: vi.fn(),
    labNodeStart: vi.fn(),
    labNodeStop: vi.fn(),
    labNodeWipe: vi.fn(),
    job: vi.fn(),
    snapshots: vi.fn(),
    createSnapshot: vi.fn(),
    restoreSnapshot: vi.fn(),
    deleteSnapshot: vi.fn(),
    templates: vi.fn(),
    images: vi.fn(),
    engines: vi.fn(),
    dockerImages: vi.fn(),
    host: vi.fn(),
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

import { api, ApiError } from '../src/api'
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

// An administrator-created uplink: an editor may use it, but may not rebind,
// retype or delete it. The source marker exercises the YAML admin gate.
const HOST_LAB = {
  name: 'Host Lab',
  revision: 4,
  node_list: [{
    id: '1',
    name: 'R1',
    type: 'vpcs',
    template: 'vpcs',
    left: 100,
    top: 100,
    interfaces: [
      { id: 0, name: 'eth0', type: 'ethernet', network_id: '0' },
      { id: 1, name: 'eth1', type: 'ethernet', network_id: '' }
    ]
  }],
  network_list: [{
    id: '0',
    name: 'WAN',
    type: 'host',
    uplink: 'br0',
    left: 320,
    top: 100,
    attributes: { icon: 'cloud.png', visibility: '0' }
  }],
  extensions: {
    source: {
      kind: 'yaml',
      name: 'host-lab.yaml',
      sha256: 'abcdef012345',
      revision: 4,
      text: 'schema: 1\nname: Host Lab\n'
    }
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  flowMocks.selected.value = []
  api.lab.mockResolvedValue({ data: LAB })
  api.labNodes.mockResolvedValue({ data: { nodes: [] } })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.engines.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.host.mockResolvedValue({ data: { host_uplinks: ['br0', 'pnet0'], interfaces: [] } })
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
      { path: '/labs', name: 'labs', component: { template: '<div class="labs-stub">Labs</div>' } },
      { path: '/labs/:id', name: 'lab', component: EditorView, props: true },
      { path: '/login', name: 'login', component: { template: '<div class="login-stub">Sign in</div>' } }
    ]
  })
  await router.push('/labs/lab1')
  await router.isReady()
  const wrapper = mount({ template: '<router-view />' }, {
    attachTo: document.body,
    global: {
      plugins: [router],
      stubs: {
        RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
        Background: true,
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

async function openLabMenu(wrapper) {
  await wrapper.find('[data-test="lab-menu"]').trigger('click')
  await flushPromises()
}

async function openLabMenuAction(wrapper, matcher) {
  await openLabMenu(wrapper)
  const item = typeof matcher === 'string' && !/^[.\[#]/.test(matcher)
    ? wrapper.findAll('.editor-menu-item').find((candidate) => candidate.text().includes(matcher))
    : wrapper.find(matcher)
  if (!item || !item.exists()) throw new Error(`Lab menu item not found: ${matcher}`)
  await item.trigger('click')
  await flushPromises()
}

describe('Editor top bar and inspector', () => {
  it('leads the action group with icon-only Undo and Redo', async () => {
    const wrapper = await mountEditor()
    const buttons = wrapper.findAll('.ed-actions button')

    expect(buttons[0].attributes('aria-label')).toBe('Undo')
    expect(buttons[0].attributes('title')).toBe('Undo (Ctrl+Z)')
    expect(buttons[0].find('svg').exists()).toBe(true)
    expect(buttons[0].text()).toBe('')
    expect(buttons[0].element.disabled).toBe(true)
    expect(buttons[1].attributes('aria-label')).toBe('Redo')
    expect(buttons[1].attributes('title')).toBe('Redo (Ctrl+Y)')
    expect(buttons[1].find('svg').exists()).toBe(true)
    expect(buttons[1].text()).toBe('')
    expect(buttons[1].element.disabled).toBe(true)

    // Add node is a one-click palette action, not a top-bar button.
    expect(buttons.some((button) => button.classes('add-node'))).toBe(false)
    expect(wrapper.find('.ed-palette button.add-node').attributes('aria-label')).toBe('Add node')
    wrapper.unmount()
  })

  it('puts the full lab name on the editable input title', async () => {
    const fullName = 'A deliberately long laboratory name that cannot fit a phone top bar'
    api.lab.mockResolvedValue({ data: { ...LAB, name: fullName } })
    const wrapper = await mountEditor()
    const input = wrapper.get('.lab-name')

    expect(input.element.value).toBe(fullName)
    expect(input.attributes('title')).toBe(fullName)
    wrapper.unmount()
  })

  it('collapses the inspector by default, opens it contextually, and keeps it in the View menu', async () => {
    const wrapper = await mountEditor()

    expect(wrapper.find('.ed-topbar button[title="Toggle inspector"]').exists()).toBe(false)
    expect(wrapper.find('.ed-topbar button[aria-label="Toggle inspector"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('▥')
    expect(wrapper.find('.right-workspace').isVisible()).toBe(false)

    await openLabMenu(wrapper)
    expect(wrapper.find('[data-test="lab-info"]').text()).toContain('rev 1')
    await wrapper.find('[data-test="lab-menu"]').trigger('click')
    await flushPromises()

    const node = await selectFirstNode(wrapper)
    expect(wrapper.find('.right-workspace').isVisible()).toBe(true)
    const device = wrapper.find('.floating-inspector:not(.network-inspector)')
    expect(device.isVisible()).toBe(true)
    expect(device.find('input').element.value).toBe(node.data.name)
    expect(wrapper.find('.network-inspector').isVisible()).toBe(false)
    wrapper.unmount()
  })
})

describe('Editor canvas controls', () => {
  it('gives every control button a non-empty accessible name and title', async () => {
    const wrapper = await mountEditor()
    // Collect before asserting: a failing assertion must not leave a mounted
    // editor with its keyboard/save listeners attached to later tests.
    const controls = wrapper.findAll('.vue-flow__controls-button').map((button) => ({
      ariaLabel: button.attributes('aria-label') || '',
      title: button.attributes('title') || '',
      disabled: button.attributes('disabled'),
      hasIcon: button.find('svg').exists()
    }))
    wrapper.unmount()

    expect(controls).toHaveLength(4)
    expect(controls.map((control) => control.ariaLabel)).toEqual([
      'Zoom in', 'Zoom out', 'Fit view', 'Disable canvas interaction'
    ])
    for (const control of controls) {
      expect(control.ariaLabel.trim()).toBeTruthy()
      expect(control.title.trim()).toBeTruthy()
      expect(control.disabled).toBeUndefined()
      expect(control.hasIcon).toBe(true)
    }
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
    await openLabMenu(wrapper)
    expect(wrapper.find('.yaml-source-button').exists()).toBe(false)
    await wrapper.find('[data-test="lab-menu"]').trigger('click')
    await flushPromises()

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
    await wrapper.find('button.mode-table').trigger('click')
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

describe('Editor cancelled conflict recovery', () => {
  async function triggerAndCancel(wrapper) {
    const rejected = new Error('The lab was modified by another session.')
    rejected.status = 409
    rejected.details = { revision: 7 }
    api.saveLab.mockRejectedValueOnce(rejected)
    await wrapper.find('.lab-name').setValue('Conflict Draft')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(wrapper.get('[role="dialog"]').text()).toContain('remote revision 7')
    await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()
  }

  it('keeps the draft and a Resolve control after Cancel without a second automatic PUT', async () => {
    vi.useFakeTimers()
    try {
      const { wrapper } = await mountEditorWithRouter()
      await triggerAndCancel(wrapper)

      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      expect(wrapper.get('[data-test="conflict-banner"]').text()).toContain('revision 7')
      expect(wrapper.find('.save-state').text()).toMatch(/conflict/i)
      expect(wrapper.find('.save-state').text()).toMatch(/unsaved/i)
      expect(wrapper.find('.lab-name').element.value).toBe('Conflict Draft')

      await wrapper.find('.lab-name').setValue('Conflict Draft Edited')
      await flushPromises()
      vi.advanceTimersByTime(2500)
      await flushPromises()

      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-test="resolve-conflict"]').exists()).toBe(true)
      expect(wrapper.find('.save-state').text()).toMatch(/conflict/i)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('reuses the retained remote revision when Resolve reopens the dialog', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await triggerAndCancel(wrapper)

    await wrapper.get('[data-test="resolve-conflict"]').trigger('click')
    await flushPromises()

    const modal = wrapper.get('[role="dialog"]')
    expect(modal.text()).toContain('Save conflict')
    expect(modal.text()).toContain('remote revision 7')
    expect(wrapper.find('[data-test="conflict-banner"]').exists()).toBe(false)
    expect(api.saveLab).toHaveBeenCalledTimes(1)

    await modal.findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="conflict-banner"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('clears the persistent conflict and re-baselines dirty on Reload remote', async () => {
    vi.useFakeTimers()
    try {
      const { wrapper } = await mountEditorWithRouter()
      api.lab.mockResolvedValueOnce({ data: { ...LAB, revision: 8 } })
      await triggerAndCancel(wrapper)

      await wrapper.get('[data-test="resolve-conflict"]').trigger('click')
      await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Reload remote').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-test="conflict-banner"]').exists()).toBe(false)
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      expect(wrapper.find('.lab-name').element.value).toBe('Chrome Lab')

      vi.advanceTimersByTime(1500)
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('clears the persistent conflict after a successful Overwrite', async () => {
    vi.useFakeTimers()
    try {
      const { wrapper } = await mountEditorWithRouter()
      api.lab.mockResolvedValueOnce({ data: { ...LAB, revision: 8 } })
      await triggerAndCancel(wrapper)
      api.saveLab.mockResolvedValueOnce({ data: { revision: 9 } })

      await wrapper.get('[data-test="resolve-conflict"]').trigger('click')
      await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Overwrite with mine').trigger('click')
      await flushPromises()

      expect(api.saveLab).toHaveBeenCalledTimes(2)
      expect(api.saveLab.mock.calls[1][1].name).toBe('Conflict Draft')
      expect(wrapper.find('[data-test="conflict-banner"]').exists()).toBe(false)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      vi.advanceTimersByTime(1500)
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(2)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('retries on Ctrl+S after Cancel and surfaces the current conflict', async () => {
    const first = new Error('The lab was modified by another session.')
    first.status = 409
    first.details = { revision: 7 }
    const second = new Error('The lab was modified by another session.')
    second.status = 409
    second.details = { revision: 12 }
    api.saveLab.mockRejectedValueOnce(first).mockRejectedValueOnce(second)

    const { wrapper } = await mountEditorWithRouter()
    await wrapper.find('.lab-name').setValue('Stale Draft')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    expect(api.saveLab).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[role="dialog"]').text()).toContain('remote revision 12')
    expect(wrapper.find('.save-state').text()).toMatch(/conflict/i)
    wrapper.unmount()
  })

  it('protects a dirty draft (including a dismissed conflict) from tab close but not a clean editor', async () => {
    const { wrapper } = await mountEditorWithRouter()
    try {
    const clean = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(clean)
    expect(clean.defaultPrevented).toBe(false)

    await wrapper.find('.lab-name').setValue('Close Guard Draft')
    await flushPromises()
    const dirty = new Event('beforeunload', { cancelable: true })
    // jsdom does not implement the legacy returnValue contract; capture the
    // assignment the native guard makes instead of its normalized getter.
    Object.defineProperty(dirty, 'returnValue', { configurable: true, writable: true, value: undefined })
    window.dispatchEvent(dirty)
    expect(dirty.defaultPrevented).toBe(true)
    expect(dirty.returnValue).toBe('')

    const rejected = new Error('The lab was modified by another session.')
    rejected.status = 409
    rejected.details = { revision: 7 }
    api.saveLab.mockRejectedValueOnce(rejected)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()
    const dismissed = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(dismissed)
    expect(dismissed.defaultPrevented).toBe(true)
    } finally {
      wrapper.unmount()
    }

    const afterUnmount = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(afterUnmount)
    expect(afterUnmount.defaultPrevented).toBe(false)
  })
})

describe('Editor canonical dirty baseline', () => {
  it('ignores Vue Flow-only node bookkeeping after load', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      const node = flowOf(wrapper).props('nodes')[0]

      // Fields Vue Flow adds during/after render are not in toPayload(), so
      // they must not mark the lab dirty or start the autosave debounce.
      node.dimensions = { width: 160, height: 80 }
      node.handleBounds = { source: [], target: [] }
      node.selected = true
      await flushPromises()
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(api.saveLab).not.toHaveBeenCalled()
      expect(wrapper.find('.save-state').text()).not.toBe('Unsaved changes')
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('autosaves a persisted node edit after the debounce', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      flowOf(wrapper).props('nodes')[0].data.name = 'Renamed R1'
      await flushPromises()

      vi.advanceTimersByTime(1100)
      await flushPromises()

      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(api.saveLab.mock.calls[0][1].nodes.find((node) => node.id === '1').name).toBe('Renamed R1')
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('stays clean through Vue Flow-only fields after a successful save', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      flowOf(wrapper).props('nodes')[0].data.name = 'Renamed R1'
      await flushPromises()
      vi.advanceTimersByTime(1100)
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)

      flowOf(wrapper).props('nodes')[0].dimensions = { width: 200, height: 90 }
      await flushPromises()
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('autosaves an edit made while a save request is in flight', async () => {
    vi.useFakeTimers()
    try {
      let resolveFirst
      api.saveLab.mockImplementationOnce(() => new Promise((resolve) => { resolveFirst = resolve }))
      api.saveLab.mockResolvedValueOnce({ data: { revision: 3 } })
      const wrapper = await mountEditor()
      await wrapper.find('.lab-name').setValue('First Name')
      await flushPromises()
      vi.advanceTimersByTime(1100)
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)

      flowOf(wrapper).props('nodes')[0].data.name = 'Changed During Save'
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(wrapper.find('.save-state').text()).toBe('Saving…')

      resolveFirst({ data: { revision: 2 } })
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
      vi.advanceTimersByTime(1100)
      await flushPromises()

      expect(api.saveLab).toHaveBeenCalledTimes(2)
      expect(api.saveLab.mock.calls[1][1].name).toBe('First Name')
      expect(api.saveLab.mock.calls[1][1].nodes.find((node) => node.id === '1').name).toBe('Changed During Save')
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps an invalid RAM draft dirty when Vue Flow-only fields change', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      const other = flowOf(wrapper).props('nodes').find((node) => node.id === '2')
      flowOf(wrapper).vm.$emit('node-click', { node: other })
      await flushPromises()
      const ramInput = wrapper.findAll('.floating-inspector label')
        .find((label) => label.text().includes('RAM (MiB)')).find('input')
      await ramInput.setValue('0')
      await ramInput.trigger('change')
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')

      flowOf(wrapper).props('nodes')[1].dimensions = { width: 160, height: 80 }
      await flushPromises()
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(api.saveLab).not.toHaveBeenCalled()
      expect(wrapper.find('.field-error').text()).toMatch(/64 and 131072/)
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })
})

const ADD_TEMPLATE = { id: 'linux', name: 'Linux', kind: 'qemu', defaults: { ram: 512, ethernet: 2 } }

async function addFromTopBar(wrapper, count = 1) {
  await wrapper.find('.ed-palette .add-node').trigger('click')
  await flushPromises()
  wrapper.findComponent({ name: 'TemplatePicker' }).vm.$emit('add', {
    template: ADD_TEMPLATE, count, image: ''
  })
  await flushPromises()
}

const intersects = (a, b, margin = 16) => a.x < b.x + 96 + margin
  && a.x + 96 + margin > b.x
  && a.y < b.y + 86 + margin
  && a.y + 86 + margin > b.y

describe('Editor node placement', () => {
  it('gives three separate top-bar adds distinct, non-overlapping positions', async () => {
    const wrapper = await mountEditor()
    const before = flowOf(wrapper).props('nodes').map((node) => ({ ...node.position }))

    await addFromTopBar(wrapper)
    await addFromTopBar(wrapper)
    await addFromTopBar(wrapper)

    const after = flowOf(wrapper).props('nodes')
    const added = after.slice(before.length)
    expect(added).toHaveLength(3)
    const positions = added.map((node) => node.position)
    expect(new Set(positions.map((position) => `${position.x}:${position.y}`)).size).toBe(3)
    for (const position of positions) {
      for (const existing of before) expect(intersects(position, existing)).toBe(false)
    }
    positions.forEach((position, index) => {
      positions.slice(index + 1).forEach((later) => expect(intersects(position, later)).toBe(false))
    })
    wrapper.unmount()
  })

  it('skips occupied slots for a whole batch and wraps after five columns', async () => {
    const wrapper = await mountEditor()
    await addFromTopBar(wrapper, 7)
    const nodes = flowOf(wrapper).props('nodes')
    const added = nodes.slice(LAB.node_list.length + LAB.network_list.length)
    expect(added).toHaveLength(7)
    expect(added.slice(0, 5).map((node) => node.position.y)).toEqual(Array(5).fill(added[0].position.y))
    expect(added.slice(5).map((node) => node.position.y)).toEqual(Array(2).fill(added[5].position.y))
    const unique = new Set(added.map((node) => `${node.position.x}:${node.position.y}`))
    expect(unique.size).toBe(7)
    wrapper.unmount()
  })

  it('keeps the explicit context-menu base cascade', async () => {
    const wrapper = await mountEditor()
    flowOf(wrapper).vm.$emit('pane-context-menu', { event: { clientX: 700, clientY: 800, preventDefault() {} } })
    await flushPromises()
    await wrapper.findAll('.context-menu .context-item').find((item) => item.text() === 'Add node').trigger('click')
    await flushPromises()
    wrapper.findComponent({ name: 'TemplatePicker' }).vm.$emit('add', {
      template: ADD_TEMPLATE, count: 3, image: ''
    })
    await flushPromises()

    const added = flowOf(wrapper).props('nodes').slice(LAB.node_list.length + LAB.network_list.length)
    expect(added.map((node) => node.position)).toEqual([
      { x: 700, y: 800 }, { x: 910, y: 800 }, { x: 1120, y: 800 }
    ])
    wrapper.unmount()
  })
})

async function selectFirstNode(wrapper) {
  const node = flowOf(wrapper).props('nodes').find((candidate) => candidate.type === 'lab')
  flowOf(wrapper).vm.$emit('node-click', { node })
  await flushPromises()
  return node
}

function inspectorDelete(wrapper) {
  return wrapper.find('.floating-inspector:not(.network-inspector) .row button.danger').trigger('click')
}

describe('Editor node deletion confirmation', () => {
  it('confirms Inspector deletion, names the node, and makes Cancel a true no-op', async () => {
    const wrapper = await mountEditor()
    const node = await selectFirstNode(wrapper)
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    await inspectorDelete(wrapper)
    await flushPromises()

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm.mock.calls[0][0]).toContain('R1')
    expect(confirm.mock.calls[0][0]).toMatch(/interfaces.*detached/i)
    expect(confirm.mock.calls[0][0]).toMatch(/networks.*remain/i)
    expect(confirm.mock.calls[0][0]).toMatch(/stopped and wiped.*saved/i)
    expect(flowOf(wrapper).props('nodes').some((candidate) => candidate.id === node.id)).toBe(true)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('selected R1')
    wrapper.unmount()
  })

  it('accepts Inspector deletion once and keeps the declared network', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)
    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))

    await inspectorDelete(wrapper)
    await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    expect(flowOf(wrapper).props('nodes').some((candidate) => candidate.id === '1')).toBe(false)
    expect(flowOf(wrapper).props('nodes').some((candidate) => candidate.type === 'network')).toBe(true)
    expect(api.saveLab).toHaveBeenCalled()
    for (const call of api.saveLab.mock.calls) {
      expect(call[1].nodes.map((item) => item.id)).not.toContain('1')
      expect(call[1].networks).toHaveLength(1)
    }
    wrapper.unmount()
  })

  it('confirms the context-menu Delete action but not keyboard/multi-delete', async () => {
    const wrapper = await mountEditor()
    const node = await selectFirstNode(wrapper)
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    flowOf(wrapper).vm.$emit('node-context-menu', {
      node, event: { clientX: 100, clientY: 100, preventDefault() {} }
    })
    await flushPromises()
    await wrapper.findAll('.context-menu .context-item').find((item) => item.text() === 'Delete').trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(flowOf(wrapper).props('nodes').some((candidate) => candidate.id === node.id)).toBe(true)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete' }))
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(flowOf(wrapper).props('nodes').some((candidate) => candidate.id === node.id)).toBe(false)
    wrapper.unmount()
  })
})

describe('Editor wipe confirmation', () => {
  async function openNodeWipe(wrapper, node) {
    flowOf(wrapper).vm.$emit('node-context-menu', {
      node, event: { clientX: 100, clientY: 100, preventDefault() {} }
    })
    await flushPromises()
    await wrapper.findAll('.context-menu .context-item').find((item) => item.text() === 'Wipe node').trigger('click')
    await flushPromises()
  }

  const consequence = /stopped.*runtime state and disks.*topology and configuration/i

  it('confirms a lab wipe before any save or API call and makes Cancel a no-op', async () => {
    const wrapper = await mountEditor()
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    await openLabMenuAction(wrapper, 'Wipe lab')
    await flushPromises()

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm.mock.calls[0][0]).toContain('Chrome Lab')
    expect(confirm.mock.calls[0][0]).toMatch(consequence)
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(api.wipeLab).not.toHaveBeenCalled()
    expect(api.labNodes).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('saves before an accepted lab wipe and keeps the job/error/refresh behavior', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    api.wipeLab.mockResolvedValue({ data: {} })
    const wrapper = await mountEditor()
    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))

    await openLabMenuAction(wrapper, 'Wipe lab')
    await flushPromises()

    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.wipeLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.invocationCallOrder[0]).toBeLessThan(api.wipeLab.mock.invocationCallOrder[0])
    expect(api.labNodes).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('confirms a single-node wipe and makes Cancel a complete no-op', async () => {
    const wrapper = await mountEditor()
    const node = flowOf(wrapper).props('nodes')[0]
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    await openNodeWipe(wrapper, node)

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm.mock.calls[0][0]).toContain('R1')
    expect(confirm.mock.calls[0][0]).toMatch(consequence)
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(api.labNodeStart).not.toHaveBeenCalled()
    expect(api.labNodeStop).not.toHaveBeenCalled()
    expect(api.labNodeWipe).not.toHaveBeenCalled()
    expect(api.labNodes).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('wipes only the confirmed node and refreshes its state on Accept', async () => {
    api.labNodeWipe.mockResolvedValue({ data: {} })
    const wrapper = await mountEditor()
    const node = flowOf(wrapper).props('nodes')[0]
    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))

    await openNodeWipe(wrapper, node)

    expect(api.labNodeWipe).toHaveBeenCalledTimes(1)
    expect(api.labNodeWipe).toHaveBeenCalledWith('lab1', '1')
    expect(api.labNodes).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('confirms a bulk wipe with the selected count and makes Cancel a no-op', async () => {
    const wrapper = await mountEditor()
    const nodes = flowOf(wrapper).props('nodes').filter((node) => node.type === 'lab')
    flowMocks.selected.value = nodes
    await flushPromises()
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    await wrapper.get('[data-test="wipe-selected"]').trigger('click')
    await flushPromises()

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm.mock.calls[0][0]).toMatch(/2 selected nodes/)
    expect(confirm.mock.calls[0][0]).toMatch(consequence)
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(api.labNodeStop).not.toHaveBeenCalled()
    expect(api.labNodeWipe).not.toHaveBeenCalled()
    expect(api.labNodes).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('wipes every selected node on bulk Accept', async () => {
    api.labNodeWipe.mockResolvedValue({ data: {} })
    const wrapper = await mountEditor()
    const nodes = flowOf(wrapper).props('nodes').filter((node) => node.type === 'lab')
    flowMocks.selected.value = nodes
    await flushPromises()
    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))

    await wrapper.get('[data-test="wipe-selected"]').trigger('click')
    await flushPromises()

    expect(api.labNodeWipe).toHaveBeenCalledTimes(2)
    expect(api.labNodeWipe.mock.calls.map((call) => call[1])).toEqual(['1', '2'])
    expect(api.labNodes).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })
})

describe('Editor Docker image policy', () => {
  const dockerLab = {
    name: 'Docker Lab',
    revision: 1,
    node_list: [{
      id: '1', name: 'D1', type: 'docker', template: 'frr', left: 100, top: 100, image: '',
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
    }],
    network_list: []
  }
  const dockerTemplates = [{
    id: 'frr', name: 'FRR Router', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } }
  }]

  async function mountDockerEditor() {
    api.lab.mockResolvedValue({ data: dockerLab })
    api.templates.mockResolvedValue({ data: dockerTemplates })
    api.dockerImages.mockResolvedValue({ data: [{ reference: 'alpine:3.20' }] })
    return mountEditor()
  }

  it('shows non-admins a read-only template image and never fetches suggestions', async () => {
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const wrapper = await mountDockerEditor()
    await selectFirstNode(wrapper)

    const inspector = wrapper.find('.floating-inspector:not(.network-inspector)')
    expect(inspector.find('input[list="docker-image-options"]').exists()).toBe(false)
    expect(inspector.find('datalist#docker-image-options').exists()).toBe(false)
    expect(inspector.get('[data-test="docker-image-value"]').text()).toBe('frrouting/frr:v8.4.1')
    expect(inspector.text()).toContain('Custom images require an administrator-created/configured template.')
    expect(api.dockerImages).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps a legacy non-default image visible for non-admins', async () => {
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    api.lab.mockResolvedValue({ data: {
      ...dockerLab,
      node_list: [{ ...dockerLab.node_list[0], image: 'alpine:3.20' }]
    } })
    api.templates.mockResolvedValue({ data: dockerTemplates })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)

    expect(wrapper.get('[data-test="docker-image-value"]').text()).toBe('alpine:3.20')
    expect(api.dockerImages).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps free-text and suggestions for administrators', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    const wrapper = await mountDockerEditor()
    await selectFirstNode(wrapper)

    const input = wrapper.find('.floating-inspector input[list="docker-image-options"]')
    expect(input.exists()).toBe(true)
    expect(input.element.value).toBe('')
    expect(wrapper.findAll('datalist#docker-image-options option').map((option) => option.element.value))
      .toEqual(['alpine:3.20'])
    expect(api.dockerImages).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('surfaces an administrator-only image refusal in the existing error banner', async () => {
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const refused = new ApiError(403, 'Custom Docker images require an administrator.')
    api.saveLab.mockRejectedValue(refused)
    const wrapper = await mountDockerEditor()
    await wrapper.find('.lab-name').setValue('Blocked Image Draft')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    expect(wrapper.get('.error.banner').text()).toContain('Custom Docker images require an administrator.')
    expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
    wrapper.unmount()
  })
})

describe('Editor Table state', () => {
  async function openTable(wrapper) {
    await wrapper.find('button.mode-table').trigger('click')
    await flushPromises()
  }

  it('renders running, stopped and unknown under a State column aligned with Ports', async () => {
    api.labNodes.mockResolvedValue({ data: { nodes: [
      { node_id: '1', state: 'running' },
      { node_id: '2', state: 'stopped' }
    ] } })
    const wrapper = await mountEditor()
    await openTable(wrapper)

    const table = wrapper.find('.device-table')
    const headers = table.findAll('thead th').map((cell) => cell.text())
    expect(headers).toEqual(['Name', 'Type', 'Image', 'Ports', 'State'])
    const rows = table.findAll('tbody tr')
    for (const row of rows) expect(row.findAll('td')).toHaveLength(headers.length)
    expect(rows[0].findAll('td')[3].text()).toBe('2')
    expect(rows[0].findAll('td')[4].text()).toContain('running')
    expect(rows[1].findAll('td')[4].text()).toContain('stopped')
    expect(rows[0].find('[data-node-state]').attributes('data-node-state')).toBe('1')

    // A node with no state entry stays unknown, never inferred as stopped from
    // its canvas icon or readiness.
    await addFromTopBar(wrapper)
    await flushPromises()
    const updated = wrapper.find('.device-table').findAll('tbody tr')
    expect(updated).toHaveLength(3)
    expect(updated[2].findAll('td')).toHaveLength(headers.length)
    expect(updated[2].findAll('td')[4].text()).toContain('unknown')
    wrapper.unmount()
  })

  it('shows unknown for every node when the state request fails and keeps the table usable', async () => {
    api.labNodes.mockRejectedValue(new Error('status unavailable'))
    const wrapper = await mountEditor()
    await openTable(wrapper)

    const table = wrapper.find('.device-table')
    expect(table.findAll('thead th')).toHaveLength(5)
    for (const row of table.findAll('tbody tr')) {
      expect(row.findAll('td')).toHaveLength(5)
      expect(row.findAll('td')[4].text()).toContain('unknown')
    }
    wrapper.unmount()
  })
})

describe('Editor RAM validation', () => {
  const ramInput = (wrapper) => wrapper.findAll('.floating-inspector label')
    .find((label) => label.text().includes('RAM (MiB)')).find('input')

  it('shows an inline error, keeps the draft dirty and never saves an explicit zero', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)

    for (const value of ['0', '1048576']) {
      await ramInput(wrapper).setValue(value)
      await ramInput(wrapper).trigger('change')
      await flushPromises()
      expect(wrapper.find('.field-error').text()).toMatch(/64 and 131072/)
      expect(ramInput(wrapper).attributes('aria-invalid')).toBe('true')
      expect(ramInput(wrapper).element.value).toBe(value)
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
      expect(api.saveLab).not.toHaveBeenCalled()
    }

    await ramInput(wrapper).setValue('64')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][1].nodes.find((node) => node.id === '1').ram).toBe(64)
    wrapper.unmount()
  })

  it('consumes the API 422 envelope (top-level details) into the banner and inline field', async () => {
    const requestId = 'req-a1b2c3d4'
    const rawMessage = 'Node "1" ram must be between 64 and 131072 MiB; 63 is not a valid RAM value (omit ram for the 512 MiB default).'
    const rejected = new ApiError(
      422,
      `${rawMessage} (request ${requestId.slice(0, 8)})`,
      { field: 'ram', node: '1', min: 64, max: 131072, default: 512 },
      requestId,
      rawMessage
    )
    api.saveLab.mockRejectedValue(rejected)
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)

    await ramInput(wrapper).setValue('1024')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    expect(wrapper.find('.error.banner').text()).toMatch(/ram must be between/i)
    expect(wrapper.find('.field-error').text()).toMatch(/ram must be between/i)
    expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
    expect(wrapper.find('.save-state').text()).toMatch(/unsaved/i)
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][1].nodes.find((node) => node.id === '1').ram).toBe(1024)
    wrapper.unmount()
  })

  it('never autosaves an invalid RAM draft as a hidden default when another field changes', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      await selectFirstNode(wrapper)

      await ramInput(wrapper).setValue('0')
      await ramInput(wrapper).trigger('change')
      await flushPromises()
      await wrapper.find('.lab-name').setValue('Renamed While Invalid')
      await flushPromises()
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(api.saveLab).not.toHaveBeenCalled()
      expect(ramInput(wrapper).element.value).toBe('0')
      expect(wrapper.find('.field-error').text()).toMatch(/64 and 131072/)
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('fails closed on manual Ctrl+S while the committed RAM draft is invalid', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)

    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    expect(api.saveLab).not.toHaveBeenCalled()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)
    expect(ramInput(wrapper).element.value).toBe('0')
    expect(wrapper.find('.field-error').text()).toMatch(/64 and 131072/)
    expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
    expect(wrapper.find('.save-state').text()).toMatch(/unsaved/i)
    wrapper.unmount()
  })

  it('does not start the lab while the committed RAM draft is invalid', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)

    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    await wrapper.find('.ed-actions .ed-start-lab').trigger('click')
    await flushPromises()

    expect(api.saveLab).not.toHaveBeenCalled()
    expect(api.startLab).not.toHaveBeenCalled()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)
    expect(wrapper.find('.field-error').text()).toMatch(/64 and 131072/)
    expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
    expect(ramInput(wrapper).element.value).toBe('0')
    wrapper.unmount()
  })

  it('clears the invalid draft when its node is deleted, then saves the deletion', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)
    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)

    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))
    await inspectorDelete(wrapper)
    await flushPromises()
    expect(flowOf(wrapper).props('nodes').some((node) => node.id === '1')).toBe(false)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][1].nodes.map((node) => node.id)).not.toContain('1')
    expect(wrapper.find('.error.banner').exists()).toBe(false)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    wrapper.unmount()
  })

  it('clears a stale node error on selection change and saves an unrelated node', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)
    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)

    const other = flowOf(wrapper).props('nodes').find((node) => node.id === '2')
    flowOf(wrapper).vm.$emit('node-click', { node: other })
    await flushPromises()
    expect(wrapper.find('.error.banner').exists()).toBe(false)
    expect(wrapper.find('.field-error').exists()).toBe(false)
    expect(ramInput(wrapper).element.value).toBe('512')

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][1].nodes.find((node) => node.id === '1').ram).toBe(512)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    wrapper.unmount()
  })

  it('clears the invalid draft after a Type change and allows saving', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)
    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)

    const typeSelect = wrapper.findAll('.floating-inspector label')
      .find((label) => /^Type/.test(label.text())).find('select')
    await typeSelect.setValue('dynamips')
    await flushPromises()
    expect(wrapper.find('.error.banner').exists()).toBe(false)
    expect(wrapper.find('.field-error').exists()).toBe(false)
    expect(ramInput(wrapper).attributes('max')).toBe('8192')
    expect(ramInput(wrapper).element.value).toBe('512')

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    wrapper.unmount()
  })

  it('clears the invalid draft after a template change with default RAM and allows saving', async () => {
    api.templates.mockResolvedValue({ data: [{
      id: 't1', name: 'Template One', kind: 'iol',
      defaults: { ram: 256, cpu: 1, ethernet: 2, console: 'telnet' }
    }] })
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await selectFirstNode(wrapper)
    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)

    const templateSelect = wrapper.findAll('.floating-inspector label')
      .find((label) => label.text().includes('Apply template')).find('select')
    await templateSelect.setValue('t1')
    await flushPromises()
    expect(wrapper.find('.error.banner').exists()).toBe(false)
    expect(wrapper.find('.field-error').exists()).toBe(false)
    expect(ramInput(wrapper).element.value).toBe('256')

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][1].nodes.find((node) => node.id === '1').ram).toBe(256)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    wrapper.unmount()
  })

  it('clears a stale node error on undo and allows saving again', async () => {
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    await addFromTopBar(wrapper)
    await selectFirstNode(wrapper)
    await ramInput(wrapper).setValue('0')
    await ramInput(wrapper).trigger('change')
    await flushPromises()
    expect(wrapper.find('.error.banner').text()).toMatch(/64 and 131072/)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true }))
    await flushPromises()
    expect(wrapper.find('.error.banner').exists()).toBe(false)
    expect(wrapper.find('.field-error').exists()).toBe(false)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    wrapper.unmount()
  })

  it('does not leave a false dirty state when the invalid draft was the only change', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      await selectFirstNode(wrapper)
      await ramInput(wrapper).setValue('0')
      await ramInput(wrapper).trigger('change')
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')

      const other = flowOf(wrapper).props('nodes').find((node) => node.id === '2')
      flowOf(wrapper).vm.$emit('node-click', { node: other })
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      vi.advanceTimersByTime(1500)
      await flushPromises()
      expect(api.saveLab).not.toHaveBeenCalled()
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps the clean baseline when an invalid RAM draft changes message before selection', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      await selectFirstNode(wrapper)
      await ramInput(wrapper).setValue('0')
      await ramInput(wrapper).trigger('change')
      await flushPromises()
      expect(wrapper.find('.field-error').text()).toMatch(/64 and 131072/)

      await ramInput(wrapper).setValue('1.5')
      await ramInput(wrapper).trigger('change')
      await flushPromises()
      expect(wrapper.find('.field-error').text()).toMatch(/whole number/)
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')

      const other = flowOf(wrapper).props('nodes').find((node) => node.id === '2')
      flowOf(wrapper).vm.$emit('node-click', { node: other })
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      vi.advanceTimersByTime(1500)
      await flushPromises()
      expect(api.saveLab).not.toHaveBeenCalled()
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('reschedules autosave after clearing a stale draft when other edits remain', async () => {
    vi.useFakeTimers()
    try {
      api.saveLab.mockResolvedValue({ data: { revision: 2 } })
      const wrapper = await mountEditor()
      await wrapper.find('.lab-name').setValue('Pending Name')
      await selectFirstNode(wrapper)
      await ramInput(wrapper).setValue('0')
      await ramInput(wrapper).trigger('change')
      await flushPromises()

      const other = flowOf(wrapper).props('nodes').find((node) => node.id === '2')
      flowOf(wrapper).vm.$emit('node-click', { node: other })
      await flushPromises()
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(api.saveLab.mock.calls[0][1].name).toBe('Pending Name')
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })
})

describe('Editor load states', () => {
  it('routes a missing lab to Labs without leaving an editable shell behind', async () => {
    api.lab.mockRejectedValue(new ApiError(404, 'Lab not found.'))
    const { wrapper, router } = await mountEditorWithRouter()

    expect(router.currentRoute.value.name).toBe('labs')
    expect(wrapper.find('.editor').exists()).toBe(false)
    expect(wrapper.find('.ed-topbar').exists()).toBe(false)
    expect(wrapper.find('.floating-inspector').exists()).toBe(false)
    expect(api.templates).not.toHaveBeenCalled()
    expect(api.images).not.toHaveBeenCalled()
    expect(api.saveLab).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('blocks editing and retries the whole load after a transient failure', async () => {
    api.lab.mockRejectedValueOnce(new ApiError(500, 'Server error'))
    const { wrapper } = await mountEditorWithRouter()

    expect(wrapper.find('.editor-failed').exists()).toBe(true)
    expect(wrapper.find('.editor-failed').text()).toContain('Could not load this lab')
    expect(wrapper.find('.ed-topbar').exists()).toBe(false)
    expect(wrapper.find('.add-node').exists()).toBe(false)
    expect(wrapper.find('.floating-inspector').exists()).toBe(false)
    expect(wrapper.find('.context-menu').exists()).toBe(false)
    expect(wrapper.find('.editor-failed a[href="/labs"]').text()).toContain('Back to Labs')

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete' }))
    await flushPromises()
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(api.templates).not.toHaveBeenCalled()

    api.lab.mockResolvedValueOnce({ data: LAB })
    api.templates.mockResolvedValue({ data: [{ id: 'linux', name: 'Linux', kind: 'qemu' }] })
    await wrapper.find('.editor-retry').trigger('click')
    await flushPromises()

    expect(wrapper.find('.editor-failed').exists()).toBe(false)
    expect(wrapper.find('.ed-topbar').exists()).toBe(true)
    expect(wrapper.find('.lab-name').element.value).toBe('Chrome Lab')
    expect(api.lab).toHaveBeenCalledTimes(2)
    expect(api.templates).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('loads templates and opens a populated Add node picker on a real lab', async () => {
    api.templates.mockResolvedValue({ data: [{ id: 'linux', name: 'Linux', kind: 'qemu' }] })
    api.images.mockResolvedValue({ data: [{ id: 'img1', name: 'Base', reference: 'base.qcow2', template: 'linux' }] })
    const wrapper = await mountEditor()

    expect(api.templates).toHaveBeenCalledTimes(1)
    expect(api.images).toHaveBeenCalledTimes(1)
    await wrapper.find('.add-node').trigger('click')
    await flushPromises()

    const picker = wrapper.find('.template-picker')
    expect(picker.exists()).toBe(true)
    expect(picker.find('[data-group="ready"]').text()).toContain('Linux')
    wrapper.unmount()
  })

  it('shows VPCS as ready in the Add node picker when the engine report says it is installed', async () => {
    api.templates.mockResolvedValue({ data: [
      { id: 'linux', name: 'Linux', kind: 'qemu' },
      { id: 'vpcs', name: 'VPCS', kind: 'vpcs' }
    ] })
    api.images.mockResolvedValue({ data: [] })
    api.engines.mockResolvedValue({ data: [
      { name: 'qemu', available: false },
      { name: 'vpcs', available: true }
    ] })
    const wrapper = await mountEditor()

    expect(api.engines).toHaveBeenCalledTimes(1)
    await wrapper.find('.add-node').trigger('click')
    await flushPromises()

    const picker = wrapper.find('.template-picker')
    expect(picker.find('[data-group="ready"]').text()).toContain('VPCS')
    expect(picker.find('[data-group="needs-image"]').text()).not.toContain('VPCS')
    wrapper.unmount()
  })

  it('keeps VPCS in Needs an image when the engine report says it is not installed', async () => {
    api.templates.mockResolvedValue({ data: [{ id: 'vpcs', name: 'VPCS', kind: 'vpcs' }] })
    api.images.mockResolvedValue({ data: [] })
    api.engines.mockResolvedValue({ data: [{ name: 'vpcs', available: false }] })
    const wrapper = await mountEditor()

    await wrapper.find('.add-node').trigger('click')
    await flushPromises()

    const picker = wrapper.find('.template-picker')
    expect(picker.find('[data-group="ready"]').exists()).toBe(false)
    expect(picker.find('[data-group="needs-image"]').text()).toContain('VPCS')
    wrapper.unmount()
  })

  it('keeps the old picker grouping when the engine report request fails', async () => {
    api.templates.mockResolvedValue({ data: [{ id: 'vpcs', name: 'VPCS', kind: 'vpcs' }] })
    api.images.mockResolvedValue({ data: [] })
    api.engines.mockRejectedValue(new Error('agent down'))
    const wrapper = await mountEditor()

    expect(api.engines).toHaveBeenCalledTimes(1)
    await wrapper.find('.add-node').trigger('click')
    await flushPromises()

    const picker = wrapper.find('.template-picker')
    expect(picker.exists()).toBe(true)
    expect(picker.find('[data-group="ready"]').exists()).toBe(false)
    expect(picker.find('[data-group="needs-image"]').text()).toContain('VPCS')
    expect(picker.text()).not.toContain('binary is not installed')
    wrapper.unmount()
  })

  it('closes the Add node picker exactly once from its focused search input', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.add-node').trigger('click')
    await flushPromises()
    const search = wrapper.find('.template-picker input[aria-label="Filter templates"]')
    expect(search.exists()).toBe(true)

    await search.trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('.template-picker').exists()).toBe(false)
    expect(wrapper.find('.ed-topbar').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('Editor host network policy', () => {
  async function saveEditor(wrapper) {
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
  }

  async function showTable(wrapper) {
    await wrapper.find('button.mode-table').trigger('click')
    await flushPromises()
  }

  it('lets an administrator add a host network and save its binding', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.saveLab.mockResolvedValue({ data: { revision: 2 } })
    const wrapper = await mountEditor()
    expect(api.host).toHaveBeenCalledTimes(1)

    await wrapper.find('.ed-palette .add-network').trigger('click')
    await flushPromises()
    const picker = wrapper.find('.network-picker')
    await picker.find('input[aria-label="Network name"]').setValue('WAN')
    await picker.find('select[aria-label="Network type"]').setValue('host')
    await flushPromises()
    expect(picker.find('input[aria-label="Network count"]').element.disabled).toBe(true)
    await picker.find('select[aria-label="Host uplink"]').setValue('pnet0')
    await picker.find('.add-network-confirm').trigger('click')
    await flushPromises()

    const network = flowOf(wrapper).props('nodes')
      .find((node) => node.type === 'network' && node.data.name === 'WAN')
    expect(network.data).toMatchObject({ type: 'host', uplink: 'pnet0', icon: 'cloud.png' })
    await saveEditor(wrapper)
    const payload = api.saveLab.mock.calls.at(-1)[1]
    expect(payload.networks).toHaveLength(2)
    const savedHost = payload.networks.find((network) => network.name === 'WAN')
    expect(savedHost).toMatchObject({ name: 'WAN', type: 'host', uplink: 'pnet0' })
    expect(Object.hasOwn(savedHost, 'bridge')).toBe(false)
    expect(Object.hasOwn(payload.networks.find((network) => network.name === 'Net-1'), 'uplink')).toBe(false)
    wrapper.unmount()
  })

  it('lets an editor see, attach to, rename and save an unchanged host network', async () => {
    api.lab.mockResolvedValue({ data: HOST_LAB })
    api.saveLab.mockResolvedValue({ data: { revision: 5 } })
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)

    expect(api.host).not.toHaveBeenCalled()
    expect(flow.props('nodes').find((node) => node.type === 'network').data.uplink).toBe('br0')
    await wrapper.find('.ed-palette .add-network').trigger('click')
    await flushPromises()
    const types = wrapper.find('.network-picker select[aria-label="Network type"]')
      .findAll('option').map((option) => option.element.value)
    expect(types).toEqual(['bridge', 'ovs'])
    await wrapper.find('.network-picker .ghost').trigger('click')
    await flushPromises()

    flow.vm.$emit('connect', { source: '1', target: '__network-0' })
    await flushPromises()
    await wrapper.find('.attach-network-dialog select[aria-label="Interface"]').setValue('1')
    await wrapper.findAll('button').find((button) => button.text() === 'Attach interface').trigger('click')
    await flushPromises()

    await showTable(wrapper)
    await wrapper.find('.network-table tbody tr').trigger('click')
    await flushPromises()
    const inspector = wrapper.findComponent(NetworkInspector)
    expect(inspector.find('[data-test="host-uplink-readonly"]').text()).toContain('br0')
    expect(inspector.find('select[aria-label="Host uplink"]').exists()).toBe(false)
    expect(inspector.find('.delete-network').exists()).toBe(false)
    inspector.vm.$emit('update', { key: 'name', value: 'WAN-renamed' })
    await flushPromises()

    await saveEditor(wrapper)
    const payload = api.saveLab.mock.calls.at(-1)[1]
    expect(payload.networks).toHaveLength(1)
    expect(payload.networks[0]).toMatchObject({ name: 'WAN-renamed', type: 'host', uplink: 'br0' })
    expect(payload.nodes[0].interfaces.map((iface) => iface.network_id)).toEqual(['0', '0'])
    wrapper.unmount()
  })

  it('blocks editor add, rebind, retype and delete and surfaces the 403', async () => {
    api.lab.mockResolvedValue({ data: HOST_LAB })
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const wrapper = await mountEditor()
    const flow = flowOf(wrapper)
    const networkCount = () => flow.props('nodes').filter((node) => node.type === 'network').length
    const network = () => flow.props('nodes').find((node) => node.type === 'network')

    const editor = wrapper.findComponent(EditorView)
    editor.vm.addNetworks({ name: 'Second', count: 1, type: 'host', uplink: 'br0' })
    await flushPromises()
    expect(networkCount()).toBe(1)

    await showTable(wrapper)
    await wrapper.find('.network-table tbody tr').trigger('click')
    await flushPromises()
    editor.vm.updateNetwork({ key: 'uplink', value: 'pnet0' })
    editor.vm.updateNetwork({ key: 'type', value: 'bridge' })
    await flushPromises()
    expect(network().data).toMatchObject({ type: 'host', uplink: 'br0' })

    editor.vm.deleteNetwork(network())
    await flushPromises()
    expect(networkCount()).toBe(1)

    api.saveLab.mockRejectedValue(new ApiError(403, 'Only an administrator may add or change a host network.'))
    await wrapper.find('.lab-name').setValue('Editor Draft')
    await saveEditor(wrapper)
    expect(wrapper.find('.banner.error').text()).toContain('Only an administrator may add or change a host network.')
    wrapper.unmount()
  })

  it('hints YAML, Duplicate and snapshot Restore for editors but not admins', async () => {
    api.lab.mockResolvedValue({ data: HOST_LAB })
    api.snapshots.mockResolvedValue({ data: [{ id: 'snap1', name: 'S1', revision: 4, created_at: 0 }] })
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const wrapper = await mountEditor()

    await openLabMenuAction(wrapper, '.yaml-source-button')
    expect(wrapper.find('.yaml-host-hint').text()).toContain('requires an administrator')
    expect(wrapper.find('.yaml-apply').element.disabled).toBe(true)
    await wrapper.find('.yaml-panel').findAll('button').find((button) => button.text() === 'Close').trigger('click')
    await flushPromises()

    const duplicate = wrapper.find('[data-test="duplicate-selection"]')
    expect(duplicate.element.disabled).toBe(true)
    expect(wrapper.find('[data-test="duplicate-host-hint"]').exists()).toBe(true)

    await openLabMenuAction(wrapper, 'Snapshots')
    await flushPromises()
    expect(wrapper.find('[data-test="restore-host-hint"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="restore-snapshot"]').element.disabled).toBe(true)
    wrapper.unmount()

    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    const admin = await mountEditor()
    await openLabMenuAction(admin, '.yaml-source-button')
    expect(admin.find('.yaml-host-hint').exists()).toBe(false)
    expect(admin.find('[data-test="duplicate-selection"]').element.disabled).toBe(false)
    expect(admin.find('[data-test="duplicate-host-hint"]').exists()).toBe(false)
    await openLabMenuAction(admin, 'Snapshots')
    await flushPromises()
    expect(admin.find('[data-test="restore-snapshot"]').element.disabled).toBe(false)
    admin.unmount()
  })
})
