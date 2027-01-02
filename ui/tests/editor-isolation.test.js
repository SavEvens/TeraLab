// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// The Vue Flow selection is exposed to tests so the editor can mount without
// rendering a full canvas implementation.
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
import YamlSourcePanel from '../src/components/YamlSourcePanel.vue'
import ProjectWorkspacePanel from '../src/components/ProjectWorkspacePanel.vue'
import { session } from '../src/stores/session'

const LAB_A = {
  name: 'Lab A',
  revision: 1,
  node_list: [
    {
      id: '1',
      name: 'A-Router',
      type: 'vpcs',
      template: 'vpcs',
      left: 100,
      top: 100,
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
    }
  ],
  network_list: []
}

const LAB_B = {
  name: 'Lab B',
  revision: 5,
  node_list: [
    {
      id: '9',
      name: 'B-Router',
      type: 'vpcs',
      template: 'vpcs',
      left: 300,
      top: 200,
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
    }
  ],
  network_list: []
}

const ADD_TEMPLATE = {
  id: 'linux',
  name: 'Linux',
  kind: 'qemu',
  defaults: { ram: 512, ethernet: 1 }
}

function deferred() {
  let resolve
  let reject
  const promise = new Promise((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

beforeEach(() => {
  vi.resetAllMocks()
  flowMocks.selected.value = []
  api.lab.mockImplementation((id) => Promise.resolve({ data: id === 'lab2' ? LAB_B : LAB_A }))
  api.labNodes.mockResolvedValue({ data: { nodes: [] } })
  api.saveLab.mockResolvedValue({ data: { revision: 2 } })
  api.startLab.mockResolvedValue({ data: {} })
  api.stopLab.mockResolvedValue({ data: {} })
  api.wipeLab.mockResolvedValue({ data: {} })
  api.labNodeStart.mockResolvedValue({ data: {} })
  api.labNodeStop.mockResolvedValue({ data: {} })
  api.labNodeWipe.mockResolvedValue({ data: {} })
  api.job.mockResolvedValue({ data: { id: 'job1', state: 'running', progress: 10 } })
  api.snapshots.mockResolvedValue({ data: [] })
  api.createSnapshot.mockResolvedValue({ data: {} })
  api.restoreSnapshot.mockResolvedValue({ data: {} })
  api.deleteSnapshot.mockResolvedValue({ data: {} })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.engines.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.host.mockResolvedValue({ data: { host_uplinks: [], interfaces: [] } })
  api.health.mockResolvedValue({ status: 'ok', demo: { enabled: false, landing: 'login', templates: [] } })
  session.user = null
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

async function mountEditorAt(path = '/labs/lab1') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div class="labs-stub">Labs</div>' } },
      { path: '/labs/:id', name: 'editor', component: EditorView, props: true },
      { path: '/login', name: 'login', component: { template: '<div class="login-stub">Sign in</div>' } }
    ]
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount({ template: '<router-view />' }, {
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

function undoButton(wrapper) {
  return wrapper.findAll('button').find((button) => button.attributes('aria-label') === 'Undo')
}

async function dirtyName(wrapper, value) {
  await wrapper.find('.lab-name').setValue(value)
  await flushPromises()
}

async function addNode(wrapper) {
  await wrapper.find('.add-node').trigger('click')
  await flushPromises()
  wrapper.findComponent({ name: 'TemplatePicker' }).vm.$emit('add', {
    template: ADD_TEMPLATE,
    count: 1,
    image: ''
  })
  await flushPromises()
}

async function keyboardSave() {
  window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
  await flushPromises()
}

async function keyboardUndo() {
  window.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true }))
  await flushPromises()
}

function payloadNodeNames(payload) {
  return (payload.nodes || []).map((node) => node.name)
}

function payloadNodeIds(payload) {
  return (payload.nodes || []).map((node) => String(node.id))
}

describe('HIGH-14 dirty same-record lab route update', () => {
  it('blocks a dirty A→B route update when Cancelled and preserves the A draft', async () => {
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    await dirtyName(wrapper, 'Lab A Draft')
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    try {
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()

      expect(confirm).toHaveBeenCalledTimes(1)
      expect(confirm.mock.calls[0][0]).toMatch(/unsaved changes/i)
      expect(router.currentRoute.value.params.id).toBe('lab1')
      expect(wrapper.find('.lab-name').element.value).toBe('Lab A Draft')
      expect(api.lab).toHaveBeenCalledTimes(1)
      expect(api.lab).toHaveBeenCalledWith('lab1')
      expect(payloadNodeIds({ nodes: flowOf(wrapper).props('nodes').map((node) => ({ id: node.id })) }))
        .toEqual(['1'])
    } finally {
      wrapper.unmount()
    }
  })

  it('loads B after an accepted dirty A→B update and never sends A graph/revision to B', async () => {
    vi.useFakeTimers()
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await dirtyName(wrapper, 'Lab A Draft')
      const confirm = vi.fn().mockReturnValue(true)
      vi.stubGlobal('confirm', confirm)

      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()

      expect(confirm).toHaveBeenCalledTimes(1)
      expect(router.currentRoute.value.params.id).toBe('lab2')
      expect(api.lab.mock.calls.map(([id]) => id)).toEqual(['lab1', 'lab2'])
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')
      expect(flowOf(wrapper).props('nodes').map((node) => node.data.name)).toEqual(['B-Router'])

      // The autosave debounce queued for A must not fire against B.
      vi.advanceTimersByTime(1500)
      await flushPromises()
      expect(api.saveLab).not.toHaveBeenCalled()

      await dirtyName(wrapper, 'Lab B Draft')
      await keyboardSave(wrapper)
      expect(api.saveLab).toHaveBeenCalledTimes(1)
      const [saveId, payload] = api.saveLab.mock.calls[0]
      expect(saveId).toBe('lab2')
      expect(payload.name).toBe('Lab B Draft')
      expect(payload.revision).toBe(5)
      expect(payloadNodeIds(payload)).toEqual(['9'])
      expect(payloadNodeNames(payload)).toEqual(['B-Router'])
      expect(payloadNodeNames(payload)).not.toContain('A-Router')
    } finally {
      wrapper.unmount()
    }
  })

  it('discards a stale in-flight A save response and keeps B revision and baseline intact', async () => {
    const saveA = deferred()
    api.saveLab.mockImplementationOnce(() => saveA.promise)
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await dirtyName(wrapper, 'Lab A Saved Draft')
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(api.saveLab.mock.calls[0][0]).toBe('lab1')
      expect(wrapper.find('.save-state').text()).toBe('Saving…')

      const confirm = vi.fn().mockReturnValue(true)
      vi.stubGlobal('confirm', confirm)
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')

      saveA.resolve({ data: { revision: 9 } })
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      api.saveLab.mockResolvedValueOnce({ data: { revision: 6 } })
      await dirtyName(wrapper, 'Lab B Draft')
      await keyboardSave(wrapper)
      expect(api.saveLab).toHaveBeenCalledTimes(2)
      expect(api.saveLab.mock.calls[1][0]).toBe('lab2')
      expect(api.saveLab.mock.calls[1][1].revision).toBe(5)
      expect(api.saveLab.mock.calls[1][1].name).toBe('Lab B Draft')
      expect(payloadNodeNames(api.saveLab.mock.calls[1][1])).toEqual(['B-Router'])
    } finally {
      wrapper.unmount()
    }
  })

  it('ignores a stale A conflict rejection after switching to B', async () => {
    let rejectA
    api.saveLab.mockImplementationOnce(() => new Promise((resolve, reject) => { rejectA = reject }))
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await dirtyName(wrapper, 'Lab A Conflict Draft')
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)

      const confirm = vi.fn().mockReturnValue(true)
      vi.stubGlobal('confirm', confirm)
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')

      const conflict = new Error('The lab was modified by another session.')
      conflict.status = 409
      conflict.details = { revision: 7 }
      rejectA(conflict)
      await flushPromises()

      expect(wrapper.find('.modal').exists()).toBe(false)
      expect(wrapper.find('[data-test="conflict-banner"]').exists()).toBe(false)
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    } finally {
      wrapper.unmount()
    }
  })

  it('does not clear a newer B save when a stale A save finally settles', async () => {
    const saveA = deferred()
    const saveB = deferred()
    api.saveLab.mockImplementationOnce(() => saveA.promise).mockImplementationOnce(() => saveB.promise)
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await dirtyName(wrapper, 'Lab A Save Draft')
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)

      const confirm = vi.fn().mockReturnValue(true)
      vi.stubGlobal('confirm', confirm)
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')

      await dirtyName(wrapper, 'Lab B Save Draft')
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(2)
      expect(wrapper.find('.save-state').text()).toBe('Saving…')

      saveA.resolve({ data: { revision: 9 } })
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toBe('Saving…')
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B Save Draft')

      saveB.resolve({ data: { revision: 6 } })
      await flushPromises()
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B Save Draft')
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
    } finally {
      wrapper.unmount()
    }
  })

  it('does not start a stale A run action after switching to B', async () => {
    const saveA = deferred()
    api.saveLab.mockImplementationOnce(() => saveA.promise)
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await wrapper.findAll('button').find((button) => button.text().includes('Start lab')).trigger('click')
      await flushPromises()
      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(api.saveLab.mock.calls[0][0]).toBe('lab1')

      const confirm = vi.fn().mockReturnValue(true)
      vi.stubGlobal('confirm', confirm)
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')

      saveA.resolve({ data: { revision: 2 } })
      await flushPromises()
      expect(api.startLab).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })

  it('cancels A autosave and job polling timers when switching to B', async () => {
    vi.useFakeTimers()
    api.startLab.mockResolvedValue({ job_id: 'job1' })
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await wrapper.findAll('button').find((button) => button.text().includes('Start lab')).trigger('click')
      await flushPromises()
      expect(api.startLab).toHaveBeenCalledWith('lab1')
      vi.advanceTimersByTime(500)
      await flushPromises()
      expect(api.job).toHaveBeenCalledTimes(1)
      expect(api.job).toHaveBeenCalledWith('job1')

      const confirm = vi.fn()
      vi.stubGlobal('confirm', confirm)
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(confirm).not.toHaveBeenCalled()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')

      vi.advanceTimersByTime(2000)
      await flushPromises()
      expect(api.job).toHaveBeenCalledTimes(1)
    } finally {
      wrapper.unmount()
    }
  })
})

describe('MED-16 guarded async lab loads', () => {
  it('applies only the latest load when overlapping A→B responses arrive out of order', async () => {
    const loadA = deferred()
    const loadB = deferred()
    api.lab.mockImplementation((id) => (id === 'lab1' ? loadA.promise : loadB.promise))
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      expect(api.lab).toHaveBeenCalledWith('lab1')
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(api.lab.mock.calls.map(([id]) => id)).toEqual(['lab1', 'lab2'])

      loadB.resolve({ data: LAB_B })
      await flushPromises()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')
      await dirtyName(wrapper, 'Lab B Draft')
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')

      loadA.resolve({ data: LAB_A })
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Lab B Draft')
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
      expect(flowOf(wrapper).props('nodes').map((node) => node.data.name)).toEqual(['B-Router'])

      await keyboardSave(wrapper)
      expect(api.saveLab).toHaveBeenCalledTimes(1)
      expect(api.saveLab.mock.calls[0][0]).toBe('lab2')
      expect(api.saveLab.mock.calls[0][1].revision).toBe(5)
      expect(payloadNodeNames(api.saveLab.mock.calls[0][1])).toEqual(['B-Router'])
    } finally {
      wrapper.unmount()
    }
  })

  it('ignores a stale A failure after B is already loaded and dirty', async () => {
    const loadA = deferred()
    const loadB = deferred()
    api.lab.mockImplementation((id) => (id === 'lab1' ? loadA.promise : loadB.promise))
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      loadB.resolve({ data: LAB_B })
      await flushPromises()
      await dirtyName(wrapper, 'Lab B Draft')

      loadA.reject(new ApiError(500, 'A failed late'))
      await flushPromises()

      expect(wrapper.find('.editor-failed').exists()).toBe(false)
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B Draft')
      expect(wrapper.find('.save-state').text()).toBe('Unsaved changes')
      expect(flowOf(wrapper).props('nodes').map((node) => node.data.name)).toEqual(['B-Router'])
    } finally {
      wrapper.unmount()
    }
  })

  it('keeps B failed when B rejects before a late A success', async () => {
    const loadA = deferred()
    const loadB = deferred()
    api.lab.mockImplementation((id) => (id === 'lab1' ? loadA.promise : loadB.promise))
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      loadB.reject(new ApiError(500, 'B failed'))
      await flushPromises()
      expect(wrapper.find('.editor-failed').exists()).toBe(true)
      expect(wrapper.find('.editor-failed').text()).toContain('B failed')

      loadA.resolve({ data: LAB_A })
      await flushPromises()

      expect(wrapper.find('.editor-failed').exists()).toBe(true)
      expect(wrapper.find('.editor-failed').text()).toContain('B failed')
      expect(wrapper.find('.ed-topbar').exists()).toBe(false)
      expect(wrapper.find('.editor').attributes('data-load-state')).toBe('failed')

      api.lab.mockResolvedValueOnce({ data: LAB_B })
      await wrapper.find('.editor-retry').trigger('click')
      await flushPromises()
      expect(wrapper.find('.editor-failed').exists()).toBe(false)
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')
      expect(api.lab.mock.calls.at(-1)[0]).toBe('lab2')
    } finally {
      wrapper.unmount()
    }
  })

  it('ignores late node status from the previous lab after B is ready', async () => {
    const statusA = deferred()
    api.labNodes.mockImplementation((id) => (id === 'lab1'
      ? statusA.promise
      : Promise.resolve({ data: { nodes: [{ node_id: '9', state: 'running' }] } })))
    const { wrapper, router } = await mountEditorAt('/labs/lab1')
    try {
      expect(api.labNodes).toHaveBeenCalledWith('lab1')
      await router.push({ name: 'editor', params: { id: 'lab2' } })
      await flushPromises()
      expect(wrapper.find('.lab-name').element.value).toBe('Lab B')
      expect(api.labNodes).toHaveBeenCalledWith('lab2')

      statusA.resolve({ data: { nodes: [{ node_id: '1', state: 'stopped' }] } })
      await flushPromises()

      await wrapper.find('button.mode-table').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-node-state="9"]').text()).toContain('running')
    } finally {
      wrapper.unmount()
    }
  })
})

describe('HIGH-13 history invalidation on graph replacement', () => {
  it('clears undo history after conflict reload and blocks stale keyboard undo/autosave', async () => {
    vi.useFakeTimers()
    const conflict = new Error('The lab was modified by another session.')
    conflict.status = 409
    conflict.details = { revision: 7 }
    api.saveLab.mockRejectedValueOnce(conflict)
    const { wrapper } = await mountEditorAt('/labs/lab1')
    try {
      await addNode(wrapper)
      expect(undoButton(wrapper).element.disabled).toBe(false)
      await keyboardSave(wrapper)
      expect(wrapper.get('[role="dialog"]').text()).toContain('remote revision 7')

      api.lab.mockResolvedValueOnce({
        data: { ...LAB_A, name: 'Reloaded Lab', revision: 8, node_list: [{ ...LAB_A.node_list[0], id: '40', name: 'Reloaded Node' }] }
      })
      await wrapper.get('[role="dialog"]').findAll('button')
        .find((button) => button.text() === 'Reload remote').trigger('click')
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Reloaded Lab')
      expect(undoButton(wrapper).element.disabled).toBe(true)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      await keyboardUndo(wrapper)
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Reloaded Lab')
      expect(flowOf(wrapper).props('nodes').map((node) => node.data.name)).toEqual(['Reloaded Node'])
      expect(api.saveLab).toHaveBeenCalledTimes(1)
    } finally {
      wrapper.unmount()
    }
  })

  it('clears undo history after snapshot restore and blocks stale keyboard undo/autosave', async () => {
    vi.useFakeTimers()
    api.snapshots.mockResolvedValue({
      data: [{ id: 'snap1', name: 'Checkpoint', revision: 1, created_at: 0 }]
    })
    const { wrapper } = await mountEditorAt('/labs/lab1')
    try {
      await addNode(wrapper)
      expect(undoButton(wrapper).element.disabled).toBe(false)
      vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))

      await wrapper.find('[data-test="lab-menu"]').trigger('click')
      await flushPromises()
      await wrapper.findAll('.editor-menu-item').find((button) => button.text().includes('Snapshots')).trigger('click')
      await flushPromises()
      api.lab.mockResolvedValueOnce({
        data: { ...LAB_A, name: 'Restored Lab', revision: 3, node_list: [{ ...LAB_A.node_list[0], id: '41', name: 'Restored Node' }] }
      })
      await wrapper.get('[data-test="restore-snapshot"]').trigger('click')
      await flushPromises()
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Restored Lab')
      expect(undoButton(wrapper).element.disabled).toBe(true)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      await keyboardUndo(wrapper)
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Restored Lab')
      expect(flowOf(wrapper).props('nodes').map((node) => node.data.name)).toEqual(['Restored Node'])
      expect(api.saveLab).toHaveBeenCalledTimes(1)
    } finally {
      wrapper.unmount()
    }
  })

  it.each([
    ['YAML apply', YamlSourcePanel],
    ['project workspace apply', ProjectWorkspacePanel]
  ])('clears undo history after %s and blocks stale keyboard undo/autosave', async (label, component) => {
    vi.useFakeTimers()
    const { wrapper } = await mountEditorAt('/labs/lab1')
    try {
      await addNode(wrapper)
      expect(undoButton(wrapper).element.disabled).toBe(false)
      api.lab.mockResolvedValueOnce({
        data: { ...LAB_A, name: 'Applied Lab', revision: 6, node_list: [{ ...LAB_A.node_list[0], id: '42', name: 'Applied Node' }] }
      })
      wrapper.findComponent(component).vm.$emit('applied')
      await flushPromises()
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Applied Lab')
      expect(undoButton(wrapper).element.disabled).toBe(true)
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)

      await keyboardUndo(wrapper)
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(wrapper.find('.lab-name').element.value).toBe('Applied Lab')
      expect(flowOf(wrapper).props('nodes').map((node) => node.data.name)).toEqual(['Applied Node'])
      expect(api.saveLab).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })
})
