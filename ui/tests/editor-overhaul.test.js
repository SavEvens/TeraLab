// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const flowMocks = vi.hoisted(() => ({ selected: null, fitView: vi.fn(), zoomIn: vi.fn(), zoomOut: vi.fn() }))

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
      fitView: flowMocks.fitView,
      zoomIn: flowMocks.zoomIn,
      zoomOut: flowMocks.zoomOut,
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
    labNodeConsole: vi.fn(),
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
    health: vi.fn(),
    aiSettings: vi.fn(),
    aiAssistant: vi.fn(),
    aiContext: vi.fn()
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
import ContextMenu from '../src/components/ContextMenu.vue'
import { session } from '../src/stores/session'
import { consoleState } from '../src/stores/consoles'
import { captureState } from '../src/stores/captures'

const LAB = {
  name: 'Overhaul Lab',
  revision: 3,
  node_list: [
    {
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
        { id: 1, name: 'eth1', type: 'ethernet', network_id: '0' }
      ]
    }
  ],
  network_list: [{ id: '0', name: 'Net-1', type: 'bridge', left: 210, top: 100 }]
}

const YAML_LAB = {
  ...LAB,
  extensions: {
    source: {
      kind: 'yaml',
      name: 'overhaul.yaml',
      sha256: 'abcdef012345',
      revision: 3,
      text: 'schema: 1\nname: Overhaul Lab\n'
    }
  }
}

const COMPOSED_LAB = {
  ...LAB,
  extensions: {
    compose: {
      kind: 'Lab',
      root: 'lab.yaml',
      definition_id: 'composed',
      applied_revision: 3,
      project_revision: 2,
      node_ids: {}
    }
  }
}

const HOST_LAB = {
  ...LAB,
  name: 'Host Lab',
  revision: 4,
  network_list: [{
    id: '0', name: 'WAN', type: 'host', uplink: 'br0', left: 320, top: 100,
    attributes: { icon: 'cloud.png', visibility: '0' }
  }]
}

beforeEach(() => {
  vi.resetAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  flowMocks.selected.value = []
  consoleState.tabs.splice(0, consoleState.tabs.length)
  consoleState.active = null
  captureState.tabs.splice(0, captureState.tabs.length)
  captureState.active = null
  api.lab.mockResolvedValue({ data: LAB })
  api.labNodes.mockResolvedValue({ data: { nodes: [{ node_id: '1', state: 'running' }, { node_id: '2', state: 'stopped' }] } })
  api.saveLab.mockResolvedValue({ data: { revision: 4 } })
  api.startLab.mockResolvedValue({ data: {} })
  api.stopLab.mockResolvedValue({ data: {} })
  api.wipeLab.mockResolvedValue({ data: {} })
  api.labNodeStart.mockResolvedValue({ data: {} })
  api.labNodeStop.mockResolvedValue({ data: {} })
  api.labNodeWipe.mockResolvedValue({ data: {} })
  api.labNodeConsole.mockResolvedValue({ data: { kind: 'telnet', token: 'tok', ws_path: '/ws/console' } })
  api.job.mockResolvedValue({ data: { id: 'job1', state: 'succeeded', progress: 100 } })
  api.snapshots.mockResolvedValue({ data: [] })
  api.createSnapshot.mockResolvedValue({ data: {} })
  api.restoreSnapshot.mockResolvedValue({ data: {} })
  api.deleteSnapshot.mockResolvedValue({ data: {} })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.engines.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.host.mockResolvedValue({ data: { host_uplinks: ['br0', 'pnet0'], interfaces: [] } })
  api.health.mockResolvedValue({ status: 'ok', demo: { enabled: false, landing: 'login', templates: [] } })
  api.aiSettings.mockResolvedValue({ data: { ai_enabled: true, mcp_enabled: true, settings: {}, configured: {} } })
  api.aiAssistant.mockResolvedValue({ data: { answer: 'OK', revision: 3, evidence: [] } })
  api.aiContext.mockResolvedValue({ data: { revision: 3, bytes: 10, context: {} } })
  session.user = { id: 'user1', username: 'admin', role: 'admin' }
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
  consoleState.tabs.splice(0, consoleState.tabs.length)
  consoleState.active = null
  captureState.tabs.splice(0, captureState.tabs.length)
  captureState.active = null
})

async function mountEditorWithRouter() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div class="labs-stub">Labs</div>' } },
      { path: '/labs/:id', name: 'lab', component: EditorView, props: true }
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

function flowOf(wrapper) {
  return wrapper.findComponent({ name: 'VueFlow' })
}

function nodeById(wrapper, id) {
  return flowOf(wrapper).props('nodes').find((node) => String(node.id) === String(id))
}

async function selectNode(wrapper, id = '1') {
  const node = nodeById(wrapper, id)
  flowOf(wrapper).vm.$emit('node-click', { node })
  await flushPromises()
  return node
}

async function openLabMenu(wrapper) {
  await wrapper.get('[data-test="lab-menu"]').trigger('click')
  await flushPromises()
}

async function openViewMenu(wrapper) {
  await wrapper.get('[data-test="view-menu"]').trigger('click')
  await flushPromises()
}

async function clickMenuText(wrapper, text) {
  const item = wrapper.findAll('[role="menuitem"], [role="menuitemcheckbox"], [role="menuitemradio"]')
    .find((candidate) => candidate.text().includes(text))
  if (!item) throw new Error(`menu item not found: ${text}`)
  await item.trigger('click')
  await flushPromises()
}

describe('Editor overhaul: command bar and menus (regression-red on base)', () => {
  it('provides Lab and View menus, one save status and lab revision/source info', async () => {
    api.lab.mockResolvedValue({ data: YAML_LAB })
    const { wrapper } = await mountEditorWithRouter()
    expect(wrapper.find('[data-test="lab-menu"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="view-menu"]').exists()).toBe(true)
    expect(wrapper.findAll('.save-state')).toHaveLength(1)
    expect(wrapper.find('.ed-status').text()).not.toMatch(/saved|unsaved|saving|conflict/i)

    await openLabMenu(wrapper)
    const info = wrapper.get('[data-test="lab-info"]')
    expect(info.text()).toContain('rev 3')
    expect(info.text()).toContain('overhaul.yaml')
    expect(wrapper.find('.yaml-source-button').exists()).toBe(true)
    expect(wrapper.find('[data-test="open-project-apply"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('routes Lab menu save, snapshots and separated wipe through existing confirmation handlers', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await wrapper.find('.lab-name').setValue('Menu Save')
    await openLabMenu(wrapper)
    await clickMenuText(wrapper, 'Save')
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][1].name).toBe('Menu Save')

    await openLabMenu(wrapper)
    await clickMenuText(wrapper, 'Snapshots')
    expect(wrapper.find('.snapshot-modal').exists()).toBe(true)
    await wrapper.find('.snapshot-modal').findAll('button').find((b) => b.text() === 'Close').trigger('click')
    await flushPromises()

    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)
    await openLabMenu(wrapper)
    const menuText = wrapper.get('.editor-menu-panel').text()
    expect(menuText.indexOf('Wipe lab')).toBeGreaterThan(menuText.indexOf('Snapshots'))
    const wipe = wrapper.findAll('[role="menuitem"]').find((item) => item.text().includes('Wipe lab'))
    expect(wipe.classes()).toContain('danger')
    await wipe.trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(api.wipeLab).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('exposes View toggles and table/canvas routing without dirtying or autosaving', async () => {
    vi.useFakeTimers()
    const { wrapper } = await mountEditorWithRouter()
    await openViewMenu(wrapper)
    const text = wrapper.get('.editor-menu-panel').text()
    for (const label of ['Grid', 'Snap', 'Minimap', 'Inspector', 'Presentation']) {
      expect(text).toContain(label)
    }
    expect(wrapper.get('[data-test="view-grid"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="view-snap"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="view-minimap"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="view-inspector"]').attributes('aria-checked')).toBe('false')
    await clickMenuText(wrapper, 'Table')
    expect(wrapper.find('.node-table').exists()).toBe(true)
    await openViewMenu(wrapper)
    await clickMenuText(wrapper, 'Canvas')
    expect(wrapper.find('.node-table').exists()).toBe(false)

    await openViewMenu(wrapper)
    await clickMenuText(wrapper, 'Grid')
    await openViewMenu(wrapper)
    await clickMenuText(wrapper, 'Snap')
    await openViewMenu(wrapper)
    await clickMenuText(wrapper, 'Minimap')
    await flushPromises()
    vi.advanceTimersByTime(1500)
    await flushPromises()

    expect(api.saveLab).not.toHaveBeenCalled()
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    wrapper.unmount()
  })
})

describe('Editor overhaul: inspector, workspace and accessibility (regression-red on base)', () => {
  it('collapses the inspector by default and opens it contextually', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const inspector = wrapper.find('.floating-inspector:not(.network-inspector)')
    if (inspector.exists()) expect(inspector.isVisible()).toBe(false)
    expect(wrapper.find('.right-workspace').isVisible()).toBe(false)

    await selectNode(wrapper, '1')
    expect(wrapper.find('.right-workspace').isVisible()).toBe(true)
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(true)
    wrapper.unmount()
  })

  it('preserves selection, RAM draft, validation and section state across collapse/reopen', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await selectNode(wrapper, '1')
    const ram = wrapper.findAll('.floating-inspector label').find((label) => label.text().includes('RAM (MiB)')).find('input')
    await ram.setValue('0')
    await ram.trigger('change')
    await flushPromises()
    expect(wrapper.find('.floating-inspector .field-error').text()).toMatch(/64 and 131072/)
    const section = wrapper.find('.floating-inspector details[data-section="resources"]')
    expect(section.exists()).toBe(true)
    expect(section.attributes('open')).toBeDefined()
    await section.find('summary').trigger('click')
    if (section.element.open) section.element.open = false
    expect(section.element.open).toBe(false)

    await wrapper.get('.floating-inspector button[aria-label="Collapse inspector"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(false)
    expect(wrapper.find('.ed-status').text()).toContain('R1')

    await openViewMenu(wrapper)
    await clickMenuText(wrapper, 'Inspector')
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(true)
    expect(wrapper.find('.floating-inspector .field-error').text()).toMatch(/64 and 131072/)
    expect(wrapper.findAll('.floating-inspector label').find((label) => label.text().includes('RAM (MiB)')).find('input').element.value).toBe('0')
    expect(wrapper.find('.floating-inspector details[data-section="resources"]').element.open).toBe(false)
    wrapper.unmount()
  })

  it('keeps context menu focus inside, isolates canvas hotkeys, and restores focus on Escape', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const nameInput = wrapper.get('.lab-name')
    nameInput.element.focus()
    const node = nodeById(wrapper, '2')
    flowOf(wrapper).vm.$emit('node-context-menu', {
      node,
      event: { clientX: 120, clientY: 120, preventDefault() {}, target: nameInput.element }
    })
    await flushPromises()
    const menu = wrapper.get('.context-menu')
    expect(menu.element.contains(document.activeElement)).toBe(true)

    const first = menu.findAll('[role="menuitem"]')[0]
    await first.trigger('keydown', { key: 'Delete' })
    await flushPromises()
    expect(flowOf(wrapper).props('nodes').some((item) => item.id === '2')).toBe(true)

    const before = document.activeElement
    await menu.findAll('[role="menuitem"]')[0].trigger('keydown', { key: 'ArrowDown' })
    await flushPromises()
    expect(document.activeElement).not.toBe(before)

    await menu.trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('.context-menu').exists()).toBe(false)
    expect(document.activeElement).toBe(nameInput.element)
    wrapper.unmount()
  })

  it('clamps context menu geometry to the viewport', async () => {
    vi.stubGlobal('innerWidth', 1024)
    vi.stubGlobal('innerHeight', 768)
    const items = [
      { label: 'One', action: () => {} },
      { label: 'Two', action: () => {} }
    ]
    const wrapper = mount(ContextMenu, { props: { x: 1000, y: 740, items }, attachTo: document.body })
    await flushPromises()
    const style = wrapper.get('.context-menu').attributes('style')
    const left = Number(/(?:^|;\s*)left:\s*([-\d.]+)px/.exec(style)?.[1])
    const top = Number(/(?:^|;\s*)top:\s*([-\d.]+)px/.exec(style)?.[1])
    expect(left).toBeLessThanOrEqual(1024 - 200)
    expect(top).toBeLessThanOrEqual(768 - 60)
    wrapper.unmount()
  })
})

describe('Editor overhaul: canvas controls, palette, inspector actions (regression-red on base)', () => {
  it('renders a left object palette with one-click text/picture and accessible tooltips', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const palette = wrapper.find('.ed-palette')
    expect(palette.exists()).toBe(true)
    expect(palette.attributes('aria-label')).toBeTruthy()
    for (const action of ['add-node', 'add-link', 'add-network', 'add-text', 'add-picture']) {
      const button = palette.find(`button.${action}`)
      expect(button.exists()).toBe(true)
      expect(button.attributes('aria-label')).toBeTruthy()
      expect(button.attributes('title')).toBeTruthy()
      expect(button.find('svg').exists()).toBe(true)
    }
    await palette.find('button.add-text').trigger('click')
    await flushPromises()
    expect(flowOf(wrapper).props('nodes').some((node) => node.type === 'text')).toBe(true)
    wrapper.unmount()
  })

  it('unifies viewport zoom, percentage, fit and interaction lock in an accessible group', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const group = wrapper.find('.viewport-controls')
    expect(group.exists()).toBe(true)
    expect(group.attributes('role')).toBe('toolbar')
    const buttons = group.findAll('.vue-flow__controls-button')
    expect(buttons.map((button) => button.attributes('aria-label'))).toEqual([
      'Zoom in', 'Zoom out', 'Fit view', 'Disable canvas interaction'
    ])
    expect(group.text()).toContain('100%')
    await buttons[2].trigger('click')
    expect(flowMocks.fitView).toHaveBeenCalledWith(expect.objectContaining({ padding: 0.15 }))
    wrapper.unmount()
  })

  it('offers inspector runtime actions through the editor handlers', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await selectNode(wrapper, '2')
    const inspector = wrapper.find('.floating-inspector:not(.network-inspector)')
    const start = inspector.findAll('button').find((button) => button.text() === 'Start node')
    expect(start).toBeTruthy()
    await start.trigger('click')
    await flushPromises()
    expect(api.labNodeStart).toHaveBeenCalledWith('lab1', '2')
    wrapper.unmount()
  })
})

describe('Editor overhaul: responsive and coordinated panels', () => {
  it('keeps selection actions outside the old mobile-hidden bottom bar', async () => {
    const { wrapper } = await mountEditorWithRouter()
    expect(wrapper.find('.ed-bottom').exists()).toBe(false)
    expect(wrapper.find('[data-test="selection-actions"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="duplicate-selection"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="wipe-selected"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('coordinates Inspector and AI tabs without losing state across switches', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await selectNode(wrapper, '1')
    await wrapper.get('[data-test="open-assistant"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(true)
    expect(wrapper.find('[data-test="right-tab-inspector"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="right-tab-ai"]').exists()).toBe(true)

    await wrapper.get('[data-test="assistant-action-explain_topology"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="assistant-messages"]').text()).toContain('OK')

    await wrapper.get('[data-test="right-tab-inspector"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(true)
    await wrapper.get('[data-test="right-tab-ai"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="assistant-messages"]').text()).toContain('OK')
    wrapper.unmount()
  })
})



describe('Editor overhaul: menus, context menus and coordinated workspace details', () => {
  it('moves focus into toolbar menus, navigates with arrows and restores trigger focus on Escape', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const trigger = wrapper.get('[data-test="view-menu"]')
    trigger.element.focus()
    await trigger.trigger('keydown', { key: 'ArrowDown' })
    await flushPromises()
    expect(wrapper.find('.editor-menu-panel').exists()).toBe(true)
    const panel = wrapper.get('.editor-menu-panel')
    expect(panel.element.contains(document.activeElement)).toBe(true)
    const first = document.activeElement
    first.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
    await flushPromises()
    expect(document.activeElement).not.toBe(first)
    document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()
    expect(wrapper.find('.editor-menu-panel').exists()).toBe(false)
    expect(document.activeElement).toBe(trigger.element)
    wrapper.unmount()
  })

  it('keeps display-only chrome changes clean and never schedules an autosave', async () => {
    vi.useFakeTimers()
    try {
      const { wrapper } = await mountEditorWithRouter()
      await openViewMenu(wrapper)
      await clickMenuText(wrapper, 'Grid')
      await openViewMenu(wrapper)
      await clickMenuText(wrapper, 'Snap')
      await openViewMenu(wrapper)
      await clickMenuText(wrapper, 'Minimap')
      await openViewMenu(wrapper)
      await clickMenuText(wrapper, 'Table')
      await wrapper.get('[data-test="open-assistant"]').trigger('click')
      await flushPromises()
      expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(true)
      await wrapper.get('[data-test="open-assistant"]').trigger('click')
      await flushPromises()
      // Re-open View menu and enter/exit presentation.
      await openViewMenu(wrapper)
      await clickMenuText(wrapper, 'Presentation')
      expect(wrapper.find('.presentation-exit').exists()).toBe(true)
      await wrapper.get('.presentation-exit').trigger('click')
      vi.advanceTimersByTime(1500)
      await flushPromises()
      expect(api.saveLab).not.toHaveBeenCalled()
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      expect(wrapper.find('.editor').classes()).not.toContain('presentation')
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps YAML, project source and apply entries format-aware and guest-gated', async () => {
    api.lab.mockResolvedValue({ data: YAML_LAB })
    const yaml = await mountEditorWithRouter()
    await openLabMenu(yaml.wrapper)
    expect(yaml.wrapper.get('[data-test="lab-info"]').text()).toContain('YAML source')
    expect(yaml.wrapper.find('.yaml-source-button').exists()).toBe(true)
    expect(yaml.wrapper.find('[data-test="open-project-workspace"]').exists()).toBe(false)
    expect(yaml.wrapper.find('[data-test="open-project-apply"]').exists()).toBe(true)
    await yaml.wrapper.find('[data-test="lab-menu"]').trigger('click')
    await flushPromises()
    yaml.wrapper.unmount()

    api.lab.mockResolvedValue({ data: COMPOSED_LAB })
    const composed = await mountEditorWithRouter()
    await openLabMenu(composed.wrapper)
    expect(composed.wrapper.get('[data-test="lab-info"]').text()).toContain('Project source')
    expect(composed.wrapper.find('.yaml-source-button').exists()).toBe(false)
    expect(composed.wrapper.find('[data-test="open-project-workspace"]').exists()).toBe(true)
    composed.wrapper.unmount()

    session.user = { id: 'guest1', username: 'g-0123456789abcdef', role: 'editor', guest: true }
    api.lab.mockResolvedValue({ data: YAML_LAB })
    const guest = await mountEditorWithRouter()
    await openLabMenu(guest.wrapper)
    expect(guest.wrapper.find('[data-test="open-project-apply"]').exists()).toBe(false)
    expect(guest.wrapper.find('.yaml-source-button').exists()).toBe(true)
    guest.wrapper.unmount()
  })

  it('groups context actions with icons, danger styling, capture submenu and anchored annotations', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const flow = flowOf(wrapper)
    flow.vm.$emit('pane-context-menu', { event: { clientX: 300, clientY: 260, preventDefault() {} } })
    await flushPromises()
    let menu = wrapper.get('.context-menu')
    const paneLabels = menu.findAll('[data-item-index]').map((item) => item.text())
    for (const label of ['Add node', 'Add link', 'Add network', 'Add text', 'Add picture', 'Paste', 'Fit view', 'Presentation mode']) {
      expect(menu.text()).toContain(label)
    }
    expect(paneLabels.length).toBeGreaterThanOrEqual(8)
    expect(menu.findAll('[data-item-index] > svg').length).toBeGreaterThanOrEqual(8)
    expect(menu.findAll('.context-separator').length).toBeGreaterThanOrEqual(1)
    await menu.findAll('[data-item-index]').find((item) => item.text().includes('Add text')).trigger('click')
    await flushPromises()
    expect(flow.props('nodes').some((node) => node.type === 'text' && node.position.x === 300 && node.position.y === 260)).toBe(true)

    flow.vm.$emit('pane-context-menu', { event: { clientX: 320, clientY: 280, preventDefault() {} } })
    await flushPromises()
    menu = wrapper.get('.context-menu')
    await menu.findAll('[data-item-index]').find((item) => item.text().includes('Add picture')).trigger('click')
    await flushPromises()
    expect(flow.props('nodes').some((node) => node.type === 'picture' && node.position.x === 320 && node.position.y === 280)).toBe(true)

    const running = nodeById(wrapper, '1')
    flow.vm.$emit('node-context-menu', { node: running, event: { clientX: 120, clientY: 120, preventDefault() {} } })
    await flushPromises()
    menu = wrapper.get('.context-menu')
    expect(menu.text()).toContain('Open console')
    expect(menu.text()).toContain('Stop node')
    expect(menu.find('.context-item.has-children').text()).toContain('Capture')
    expect(menu.findAll('.context-submenu .context-item').map((child) => child.attributes('data-interface-index'))).toEqual(['0', '1'])
    const danger = menu.findAll('.context-item.danger')
    expect(danger.some((item) => item.text().includes('Delete'))).toBe(true)
    expect(menu.text()).toContain('Duplicate')
    wrapper.unmount()
  })


  it('preserves link rename/delete and host network context-menu gates', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const flow = flowOf(wrapper)
    const edge = flow.props('edges')[0]
    expect(edge).toBeTruthy()
    flow.vm.$emit('edge-context-menu', {
      edge,
      event: { clientX: 200, clientY: 200, preventDefault() {} }
    })
    await flushPromises()
    let menu = wrapper.get('.context-menu')
    expect(menu.text()).toContain('Rename network')
    expect(menu.text()).toContain('Delete link')
    expect(menu.findAll('.context-item.danger').some((item) => item.text().includes('Delete link'))).toBe(true)
    const prompt = vi.fn().mockReturnValue('renamed-link')
    vi.stubGlobal('prompt', prompt)
    await menu.findAll('[data-item-index]').find((item) => item.text().includes('Rename network')).trigger('click')
    await flushPromises()
    expect(prompt).toHaveBeenCalledWith('Network name', 'Net-1')
    expect(nodeById(wrapper, '__network-0').data.name).toBe('renamed-link')

    const edgesBefore = flow.props('edges').length
    flow.vm.$emit('edge-context-menu', {
      edge: flow.props('edges')[0],
      event: { clientX: 220, clientY: 220, preventDefault() {} }
    })
    await flushPromises()
    menu = wrapper.get('.context-menu')
    await menu.findAll('[data-item-index]').find((item) => item.text().includes('Delete link')).trigger('click')
    await flushPromises()
    expect(flow.props('edges').length).toBe(edgesBefore - 1)
    wrapper.unmount()

    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    api.lab.mockResolvedValue({ data: HOST_LAB })
    const host = await mountEditorWithRouter()
    const network = flowOf(host.wrapper).props('nodes').find((node) => node.type === 'network')
    flowOf(host.wrapper).vm.$emit('node-context-menu', {
      node: network,
      event: { clientX: 160, clientY: 160, preventDefault() {} }
    })
    await flushPromises()
    const hostMenu = host.wrapper.get('.context-menu')
    const deleteItem = hostMenu.findAll('.context-item').find((item) => item.text().includes('Delete network'))
    expect(deleteItem.text()).toContain('admin only')
    expect(deleteItem.attributes('aria-disabled')).toBe('true')
    expect(deleteItem.classes()).toContain('danger')
    expect(hostMenu.text()).toContain('Attach node…')
    expect(hostMenu.text()).toContain('Edit network')
    host.wrapper.unmount()
  })

  it('coordinates inspector, AI and console state across tab switches', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await selectNode(wrapper, '1')
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(true)
    await wrapper.get('[data-test="open-assistant"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="right-tab-ai"]').attributes('aria-selected')).toBe('true')
    await wrapper.get('[data-test="assistant-action-explain_topology"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="assistant-messages"]').text()).toContain('OK')

    consoleState.tabs.push({
      id: 91, labId: 'lab1', nodeId: '1', name: 'R1', kind: 'telnet',
      token: 'tok', wsPath: '/ws/console', password: '', generation: 1,
      refreshing: false, refreshError: ''
    })
    consoleState.active = 91
    await flushPromises()
    expect(wrapper.find('.editor').classes()).toContain('has-console')
    expect(wrapper.find('.right-workspace').isVisible()).toBe(true)

    await wrapper.get('[data-test="right-tab-inspector"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(true)
    expect(wrapper.find('#right-panel-ai').isVisible()).toBe(false)
    await wrapper.get('[data-test="right-tab-ai"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="assistant-messages"]').text()).toContain('OK')

    await wrapper.get('.right-close').trigger('click')
    await flushPromises()
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(false)
    expect(wrapper.find('.floating-inspector:not(.network-inspector)').isVisible()).toBe(true)
    wrapper.unmount()
  })

  it('shows a retained conflict in the single save indicator without duplicating status', async () => {
    const rejected = new ApiError(409, 'The lab was modified by another session.', { revision: 7 })
    api.saveLab.mockRejectedValueOnce(rejected)
    const { wrapper } = await mountEditorWithRouter()
    await wrapper.find('.lab-name').setValue('Conflict title')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()
    expect(wrapper.find('.save-state').text()).toMatch(/conflict/i)
    expect(wrapper.find('.save-state').text()).toMatch(/unsaved/i)
    expect(wrapper.find('.ed-status').text()).not.toMatch(/saved|unsaved|saving|conflict/i)
    expect(wrapper.get('[data-test="conflict-banner"]').text()).toContain('revision 7')
    wrapper.unmount()
  })

  it('opens the network inspector contextually from the table', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await wrapper.find('button.mode-table').trigger('click')
    await flushPromises()
    await wrapper.find('.network-table tbody tr').trigger('click')
    await flushPromises()
    const inspector = wrapper.find('.network-inspector')
    expect(inspector.isVisible()).toBe(true)
    expect(inspector.find('details[data-section="general"]').exists()).toBe(true)
    expect(inspector.find('details[data-section="interfaces"]').exists()).toBe(true)
    expect(wrapper.find('.ed-status').text()).toContain('Net-1')
    wrapper.unmount()
  })

  it('handles empty and long lab titles without losing the full value', async () => {
    api.lab.mockResolvedValue({ data: { ...LAB, name: '' } })
    const empty = await mountEditorWithRouter()
    expect(empty.wrapper.get('.lab-name').element.value).toBe('')
    expect(empty.wrapper.get('.lab-name').attributes('title')).toBe('')
    empty.wrapper.unmount()

    const longName = 'A deliberately long laboratory name that still has to remain editable and visible across every workspace breakpoint without clipping its value'
    api.lab.mockResolvedValue({ data: { ...LAB, name: longName } })
    const long = await mountEditorWithRouter()
    expect(long.wrapper.get('.lab-name').element.value).toBe(longName)
    expect(long.wrapper.get('.lab-name').attributes('title')).toBe(longName)
    await openLabMenu(long.wrapper)
    expect(long.wrapper.get('[data-test="lab-info"]').attributes('title')).toContain(longName)
    long.wrapper.unmount()
  })



  it('retains viewport controls and a usable exit in presentation mode, including Escape', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await openViewMenu(wrapper)
    await clickMenuText(wrapper, 'Presentation')
    await flushPromises()
    expect(wrapper.get('.editor').classes()).toContain('presentation')
    expect(wrapper.find('.ed-topbar').exists()).toBe(false)
    expect(wrapper.find('.ed-palette').exists()).toBe(false)
    expect(wrapper.find('.presentation-exit').isVisible()).toBe(true)
    expect(wrapper.find('.viewport-controls').isVisible()).toBe(true)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(wrapper.get('.editor').classes()).not.toContain('presentation')
    expect(wrapper.find('.ed-topbar').exists()).toBe(true)
    wrapper.unmount()
  })

  it('gives palette dialogs initial focus and closes them with Escape', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await wrapper.get('.ed-palette .add-link').trigger('click')
    await flushPromises()
    expect(wrapper.get('.link-modal').element.contains(document.activeElement)).toBe(true)
    await wrapper.get('.link-modal').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('.link-modal').exists()).toBe(false)

    await wrapper.get('.ed-palette .add-network').trigger('click')
    await flushPromises()
    expect(wrapper.get('.network-picker').element.contains(document.activeElement)).toBe(true)
    await wrapper.get('.network-picker').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('.network-picker').exists()).toBe(false)
    wrapper.unmount()
  })


  it('routes inspector link/attach actions and status paste through existing handlers', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await selectNode(wrapper, '1')
    const inspector = wrapper.find('.floating-inspector:not(.network-inspector)')
    await inspector.get('.inspector-add-link').trigger('click')
    await flushPromises()
    expect(wrapper.find('.link-modal').exists()).toBe(true)
    expect(wrapper.get('.link-modal select[aria-label="Node A"]').element.value).toBe('1')
    await wrapper.find('.link-modal').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()

    await inspector.get('.inspector-attach-network').trigger('click')
    await flushPromises()
    expect(wrapper.find('.attach-network-dialog').exists()).toBe(true)
    expect(wrapper.get('.attach-network-dialog select[aria-label="Node"]').element.value).toBe('1')
    await wrapper.find('.attach-network-dialog').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()

    const before = flowOf(wrapper).props('nodes').length
    expect(wrapper.get('[data-test="paste-selection"]').element.disabled).toBe(true)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'c', ctrlKey: true }))
    await flushPromises()
    expect(wrapper.get('[data-test="paste-selection"]').element.disabled).toBe(false)
    await wrapper.get('[data-test="paste-selection"]').trigger('click')
    await flushPromises()
    expect(flowOf(wrapper).props('nodes').length).toBe(before + 1)

    await wrapper.find('button.mode-table').trigger('click')
    await flushPromises()
    await wrapper.find('.network-table tbody tr').trigger('click')
    await flushPromises()
    await wrapper.find('.network-inspector .network-attach-node').trigger('click')
    await flushPromises()
    expect(wrapper.find('.attach-network-dialog').exists()).toBe(true)
    wrapper.unmount()
  })

  it('moves the object palette to the bottom on narrow layouts and keeps touch targets reachable', async () => {
    const { readFileSync } = await import('node:fs')
    const { resolve } = await import('node:path')
    const css = readFileSync(resolve(process.cwd(), 'src/style.css'), 'utf8')
    expect(css).not.toMatch(/\.ed-bottom\s*\{\s*display:\s*none/)
    const mobile = css.slice(css.indexOf('@media (max-width: 820px)', css.indexOf('editor workspace overhaul')))
    expect(mobile).toContain('.editor .ed-palette')
    expect(mobile).toContain('order: 3')
    expect(css).toContain('min-height: 44px')
    expect(css).toContain('.editor.has-console { height: calc(100dvh - var(--console-h)); }')
    const aiRuleStart = css.indexOf('.editor .right-workspace.ai-active {')
    expect(aiRuleStart).toBeGreaterThan(-1)
    const aiRule = css.slice(aiRuleStart, css.indexOf('}', aiRuleStart))
    expect(aiRule).toContain('flex-basis: max(392px, calc(100vw / 3 + 2px))')
    expect(aiRule).toContain('width: max(392px, calc(100vw / 3 + 2px))')
    expect(aiRule).toContain('max-width: calc(100vw - 24px)')
  })
})


function correctionKeydown(target, key, options = {}) {
  const event = new KeyboardEvent('keydown', {
    key, bubbles: true, cancelable: true, ...options
  })
  target.dispatchEvent(event)
  return event
}

describe('Editor correction regressions', () => {
  it('keeps status action controls visible alongside the console dock (CSS regression)', async () => {
    const { readFileSync } = await import('node:fs')
    const { resolve } = await import('node:path')
    const css = readFileSync(resolve(process.cwd(), 'src/style.css'), 'utf8')
    expect(css).not.toMatch(/\.editor\.has-console\s+\.ed-status\s*\{[^}]*display:\s*none/)
    expect(css).toMatch(/\.editor\s+\.ed-status\s*\{[^}]*display:\s*flex/)
  })

  it('keeps the AI toolbar ARIA state and toggle aligned with the visible AI tab and preserves hidden state', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const aiButton = wrapper.get('[data-test="open-assistant"]')
    expect(aiButton.attributes('aria-expanded')).toBe('false')
    await aiButton.trigger('click')
    await flushPromises()
    expect(aiButton.attributes('aria-expanded')).toBe('true')
    await wrapper.get('[data-test="assistant-action-explain_topology"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="assistant-messages"]').text()).toContain('OK')
    const settingsCalls = api.aiSettings.mock.calls.length

    await selectNode(wrapper, '1')
    expect(wrapper.get('#right-panel-ai').isVisible()).toBe(false)
    expect(aiButton.attributes('aria-expanded')).toBe('false')

    await aiButton.trigger('click')
    await flushPromises()
    expect(aiButton.attributes('aria-expanded')).toBe('true')
    expect(wrapper.get('#right-panel-ai').isVisible()).toBe(true)
    expect(wrapper.get('[data-test="assistant-messages"]').text()).toContain('OK')
    expect(wrapper.get('[data-test="right-tab-ai"]').attributes('aria-selected')).toBe('true')
    expect(api.aiSettings.mock.calls.length).toBe(settingsCalls)

    await aiButton.trigger('click')
    await flushPromises()
    expect(aiButton.attributes('aria-expanded')).toBe('false')
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(false)
    wrapper.unmount()
  })

  it('scopes shortcut suppression to open menus and modal dialogs while preserving field shortcuts', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const trigger = wrapper.get('[data-test="lab-menu"]').element
    trigger.focus()
    const closedSave = correctionKeydown(trigger, 's', { ctrlKey: true })
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(closedSave.defaultPrevented).toBe(true)

    // Undo shortcut also survives on a focused closed menu trigger.
    await wrapper.find('.ed-palette .add-node').trigger('click')
    await flushPromises()
    wrapper.findComponent({ name: 'TemplatePicker' }).vm.$emit('add', {
      template: { id: 'linux', name: 'Linux', kind: 'qemu', defaults: { ram: 512, ethernet: 2 } },
      count: 1,
      image: ''
    })
    await flushPromises()
    const beforeUndo = flowOf(wrapper).props('nodes').length
    trigger.focus()
    correctionKeydown(trigger, 'z', { ctrlKey: true })
    await flushPromises()
    expect(flowOf(wrapper).props('nodes').length).toBe(beforeUndo - 1)

    // An open menu still isolates its own key events from canvas shortcuts.
    await wrapper.get('[data-test="lab-menu"]').trigger('click')
    await flushPromises()
    const menuSave = wrapper.get('[data-test="lab-save"]')
    api.saveLab.mockClear()
    correctionKeydown(menuSave.element, 's', { ctrlKey: true })
    await flushPromises()
    expect(api.saveLab).not.toHaveBeenCalled()
    await wrapper.get('.editor-menu-panel').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('.editor-menu-panel').exists()).toBe(false)

    // Non-modal AI controls are not a blanket suppression zone.
    await wrapper.get('[data-test="open-assistant"]').trigger('click')
    await flushPromises()
    const aiControl = wrapper.get('[data-test="assistant-open-settings"]')
    aiControl.element.focus()
    api.saveLab.mockClear()
    const aiControlEvent = correctionKeydown(aiControl.element, 's', { ctrlKey: true })
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(aiControlEvent.defaultPrevented).toBe(true)

    // Editable fields keep native shortcuts (no save, no preventDefault).
    api.saveLab.mockClear()
    const textarea = wrapper.get('textarea[aria-label="Follow-up question"]').element
    const editableEvent = correctionKeydown(textarea, 's', { ctrlKey: true })
    await flushPromises()
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(editableEvent.defaultPrevented).toBe(false)
    wrapper.unmount()
  })

  it('implements keyboard tablist navigation, activation, a separate close control and focus handoff', async () => {
    const { wrapper } = await mountEditorWithRouter()
    await selectNode(wrapper, '1')
    const tabs = wrapper.findAll('.right-tabs [role="tab"]')
    expect(tabs).toHaveLength(2)
    expect(wrapper.find('.right-tabs .right-close').exists()).toBe(false)
    expect(wrapper.find('.right-workspace-head > .right-close').exists()).toBe(true)
    const inspectorTab = wrapper.get('[data-test="right-tab-inspector"]')
    const aiTab = wrapper.get('[data-test="right-tab-ai"]')
    expect(inspectorTab.attributes('aria-selected')).toBe('true')
    expect(inspectorTab.attributes('tabindex')).toBe('0')
    expect(aiTab.attributes('tabindex')).toBe('-1')
    expect(inspectorTab.attributes('aria-controls')).toBe('right-panel-inspector')
    expect(aiTab.attributes('aria-controls')).toBe('right-panel-ai')

    inspectorTab.element.focus()
    await inspectorTab.trigger('keydown', { key: 'End' })
    await flushPromises()
    expect(aiTab.attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(aiTab.element)
    expect(wrapper.get('#right-panel-ai').isVisible()).toBe(true)

    await aiTab.trigger('keydown', { key: 'ArrowLeft' })
    await flushPromises()
    expect(inspectorTab.attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(inspectorTab.element)

    await inspectorTab.trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(aiTab.attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(aiTab.element)

    await aiTab.trigger('keydown', { key: 'Home' })
    await flushPromises()
    expect(inspectorTab.attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(inspectorTab.element)

    // Closing the active panel hands focus to the remaining tab.
    const close = wrapper.get('.right-workspace-head .right-close')
    close.element.focus()
    await close.trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="right-tab-ai"]').attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(wrapper.get('[data-test="right-tab-ai"]').element)

    // Even when the Inspector panel is closed, keyboard navigation reopens it.
    await wrapper.get('[data-test="right-tab-ai"]').trigger('keydown', { key: 'ArrowLeft' })
    await flushPromises()
    expect(wrapper.get('[data-test="right-tab-inspector"]').attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(wrapper.get('[data-test="right-tab-inspector"]').element)

    await wrapper.get('.right-workspace-head .right-close').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="right-tab-ai"]').attributes('aria-selected')).toBe('true')
    await wrapper.get('.right-workspace-head .right-close').trigger('click')
    await flushPromises()
    expect(wrapper.find('.right-workspace').isVisible()).toBe(false)
    expect(document.activeElement).toBe(wrapper.get('[data-test="open-assistant"]').element)
    wrapper.unmount()
  })

  it('exposes lab information as a selectable keyboard menu action with a details dialog and Escape focus return', async () => {
    api.lab.mockResolvedValue({ data: COMPOSED_LAB })
    const { wrapper } = await mountEditorWithRouter()
    const trigger = wrapper.get('[data-test="lab-menu"]')
    trigger.element.focus()
    await trigger.trigger('keydown', { key: 'ArrowDown' })
    await flushPromises()
    expect(wrapper.find('.editor-menu-panel').exists()).toBe(true)
    expect(wrapper.find('.editor-menu-panel > [role="note"]').exists()).toBe(false)
    const info = wrapper.get('[data-test="lab-info"]')
    expect(info.element.tagName).toBe('BUTTON')
    expect(info.attributes('role')).toBe('menuitem')
    expect(info.text()).toContain('Lab information')
    expect(info.text()).toContain('rev 3')
    expect(info.text()).toContain('Project source')
    expect(info.text()).toContain('Composed YAML project')

    for (let step = 0; step < 12 && document.activeElement !== info.element; step += 1) {
      correctionKeydown(document.activeElement, 'ArrowDown')
      await flushPromises()
    }
    expect(document.activeElement).toBe(info.element)
    await info.trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[data-test="lab-info-dialog"]')
    expect(dialog.attributes('role')).toBe('dialog')
    expect(dialog.text()).toContain('revision 3')
    expect(dialog.text()).toContain('Project source')
    expect(dialog.text()).toContain('Composed YAML project')
    expect(dialog.element.contains(document.activeElement)).toBe(true)
    await dialog.trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('[data-test="lab-info-dialog"]').exists()).toBe(false)
    expect(document.activeElement).toBe(trigger.element)
    wrapper.unmount()
  })

  it('keeps context-menu focus on the parent when a keyboard-opened submenu has no enabled children', async () => {
    const items = [{
      label: 'Capture',
      icon: 'capture',
      children: [
        { label: 'e0/0', hint: 'not connected', disabled: true },
        { label: 'e0/1', hint: 'not connected', disabled: true }
      ]
    }]
    const wrapper = mount(ContextMenu, {
      props: { x: 40, y: 40, items },
      attachTo: document.body
    })
    await flushPromises()
    const parent = wrapper.get('.context-item.has-children')
    expect(document.activeElement).toBe(parent.element)
    await parent.trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(parent.attributes('aria-expanded')).toBe('true')
    expect(parent.classes()).toContain('submenu-open')
    expect(document.activeElement).toBe(parent.element)
    const children = wrapper.findAll('.context-submenu .context-item')
    expect(children).toHaveLength(2)
    expect(children.every((child) => child.attributes('aria-disabled') === 'true')).toBe(true)
    expect(children.every((child) => child.text().includes('not connected'))).toBe(true)
    wrapper.unmount()
  })

  it('preserves the retained conflict flow without clearing it on a successful retry save', async () => {
    const rejected = new ApiError(409, 'The lab was modified by another session.', { revision: 7 })
    api.saveLab.mockRejectedValueOnce(rejected)
    const { wrapper } = await mountEditorWithRouter()
    await wrapper.find('.lab-name').setValue('Retry conflict')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    await flushPromises()
    expect(wrapper.find('.save-state').text()).toMatch(/conflict/i)
    expect(wrapper.get('[data-test="conflict-banner"]').exists()).toBe(true)

    api.saveLab.mockResolvedValueOnce({ data: { revision: 8 } })
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    expect(api.saveLab).toHaveBeenCalledTimes(2)
    expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    expect(wrapper.get('[data-test="conflict-banner"]').exists()).toBe(true)
    wrapper.unmount()
  })
  it('keeps hidden AI conversations on Escape from Inspector or canvas and closes visible AI with focus restoration', async () => {
    const { wrapper } = await mountEditorWithRouter()
    const aiButton = wrapper.get('[data-test="open-assistant"]')
    await aiButton.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="assistant-action-explain_topology"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="assistant-messages"]').text()).toContain('OK')
    const settingsCalls = api.aiSettings.mock.calls.length

    await selectNode(wrapper, '1')
    const inspectorInput = wrapper.get('.floating-inspector:not(.network-inspector) input')
    inspectorInput.element.focus()
    correctionKeydown(inspectorInput.element, 'Escape')
    await flushPromises()
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(true)
    expect(wrapper.get('#right-panel-ai').isVisible()).toBe(false)
    expect(document.activeElement).toBe(inspectorInput.element)
    expect(api.aiSettings.mock.calls.length).toBe(settingsCalls)

    // A bubbling canvas Escape while AI is hidden must not dismiss or refocus.
    correctionKeydown(wrapper.get('.canvas').element, 'Escape')
    await flushPromises()
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(true)
    expect(wrapper.get('#right-panel-ai').isVisible()).toBe(false)
    expect(document.activeElement).toBe(inspectorInput.element)

    // Reveal the preserved session, then close it from the visible AI panel.
    await aiButton.trigger('click')
    await flushPromises()
    expect(aiButton.attributes('aria-expanded')).toBe('true')
    expect(wrapper.get('#right-panel-ai').isVisible()).toBe(true)
    expect(wrapper.get('[data-test="assistant-messages"]').text()).toContain('OK')
    const followup = wrapper.get('textarea[aria-label="Follow-up question"]')
    followup.element.focus()
    correctionKeydown(followup.element, 'Escape')
    await flushPromises()
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(false)
    expect(aiButton.attributes('aria-expanded')).toBe('false')
    expect(document.activeElement).toBe(wrapper.get('[data-test="right-tab-inspector"]').element)
    wrapper.unmount()

    // Visible Escape when AI is the only panel restores focus to its toolbar trigger.
    const second = await mountEditorWithRouter()
    try {
      const secondButton = second.wrapper.get('[data-test="open-assistant"]')
      await secondButton.trigger('click')
      await flushPromises()
      const secondFollowup = second.wrapper.get('textarea[aria-label="Follow-up question"]')
      secondFollowup.element.focus()
      correctionKeydown(secondFollowup.element, 'Escape')
      await flushPromises()
      expect(second.wrapper.find('#ai-assistant-drawer').exists()).toBe(false)
      expect(secondButton.attributes('aria-expanded')).toBe('false')
      expect(document.activeElement).toBe(secondButton.element)
    } finally {
      second.wrapper.unmount()
    }
  })

})
