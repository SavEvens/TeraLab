// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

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
import Inspector from '../src/components/Inspector.vue'
import NetworkInspector from '../src/components/NetworkInspector.vue'
import EditorView from '../src/views/EditorView.vue'
import { session } from '../src/stores/session'
import { networkNodeFromLab, nodeFromLab, toPayload } from '../src/topology'

const LAB = {
  name: 'Selection Lab',
  revision: 1,
  node_list: [
    {
      id: '1', name: 'Q1', type: 'qemu', template: 'linux', image: 'base.qcow2', iso: 'seed.iso',
      console: 'vnc', cpu: 1, ram: 512, nic: 'e1000', serial: 1, config: 'hostname Q1',
      left: 100, top: 100,
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '0' }]
    },
    {
      id: '2', name: 'PC1', type: 'vpcs', template: 'vpcs', image: '', iso: '',
      console: 'vnc', cpu: 1, ram: 128, nic: 'e1000', serial: 3, nvram: 512,
      left: 300, top: 100,
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
    },
    {
      id: '3', name: 'Note', type: 'text', image: '', console: 'telnet', cpu: 1, ram: 64,
      config: 'hidden annotation config', left: 100, top: 300, interfaces: []
    },
    {
      id: '4', name: 'Diagram', type: 'picture', image: '/images/diagram.png', console: 'telnet',
      cpu: 1, ram: 64, left: 300, top: 300, interfaces: []
    }
  ],
  network_list: [{
    id: '0', name: 'Net-1', type: 'bridge', left: 200, top: 100,
    attributes: { icon: 'lan.png', visibility: '0' }
  }]
}

const labels = (wrapper) => wrapper.findAll('label').map((label) => label.element.firstChild?.textContent?.trim() || '')
const buttons = (wrapper) => wrapper.findAll('button').map((button) => button.text()).filter(Boolean)

function annotationNode(type = 'text') {
  return {
    id: type === 'text' ? '9' : '10',
    type,
    position: { x: 0, y: 0 },
    data: {
      id: type === 'text' ? '9' : '10',
      name: type === 'text' ? 'Note' : 'Diagram',
      kind: type,
      image: type === 'picture' ? '/images/diagram.png' : '',
      console: 'telnet',
      cpu: 1,
      ram: 64,
      config: 'hidden annotation config',
      nic: 'e1000',
      serial: 2,
      nvram: 512,
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
    }
  }
}

function engineNode(kind, data = {}) {
  return {
    id: '1',
    type: 'lab',
    position: { x: 0, y: 0 },
    data: {
      id: '1',
      name: 'R1',
      kind,
      template: kind,
      image: '',
      iso: '',
      console: 'telnet',
      cpu: 1,
      ram: 512,
      nic: '',
      serial: 0,
      nvram: 0,
      config: 'hostname R1',
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }],
      ...data
    }
  }
}

function networkNode(data = {}) {
  return {
    id: '__network-1',
    type: 'network',
    position: { x: 0, y: 0 },
    data: {
      id: '1', name: 'Net-1', type: 'bridge', icon: 'lan.png', visibility: '0', attachments: 1, ...data
    }
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  flowMocks.selected.value = []
  session.user = { id: 'user1', username: 'admin', role: 'admin' }
  api.lab.mockResolvedValue({ data: LAB })
  api.labNodes.mockResolvedValue({
    data: {
      nodes: [
        { node_id: '1', state: 'running' },
        { node_id: '2', state: 'stopped' },
        { node_id: '3', state: 'running' },
        { node_id: '4', state: 'running' }
      ]
    }
  })
  api.saveLab.mockResolvedValue({ data: { revision: 2 } })
  api.startLab.mockResolvedValue({ data: {} })
  api.stopLab.mockResolvedValue({ data: {} })
  api.wipeLab.mockResolvedValue({ data: {} })
  api.labNodeStart.mockResolvedValue({ data: {} })
  api.labNodeStop.mockResolvedValue({ data: {} })
  api.labNodeWipe.mockResolvedValue({ data: {} })
  api.labNodeConsole.mockResolvedValue({ data: {} })
  api.job.mockResolvedValue({ data: { id: 'job1', state: 'succeeded', progress: 100 } })
  api.snapshots.mockResolvedValue({ data: [] })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.engines.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.host.mockResolvedValue({ data: { host_uplinks: ['br0', 'pnet0'], interfaces: [] } })
  api.health.mockResolvedValue({ status: 'ok', demo: { enabled: false, landing: 'login', templates: [] } })
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
  document.body.innerHTML = ''
})

async function mountEditor() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div />' } },
      { path: '/labs/:id', name: 'editor', component: EditorView, props: true }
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
  return wrapper
}

function flowOf(wrapper) {
  return wrapper.findComponent({ name: 'VueFlow' })
}

function nodeById(wrapper, id) {
  return flowOf(wrapper).props('nodes').find((node) => String(node.id) === String(id))
}

async function selectNode(wrapper, node) {
  flowOf(wrapper).vm.$emit('node-click', { node })
  await flushPromises()
}

describe('Inspector selection-specific filtering', () => {
  it('renders only Name and Delete for a text annotation', () => {
    const wrapper = mount(Inspector, { props: { node: annotationNode('text'), templates: [{ id: 't', name: 'T' }] } })

    expect(labels(wrapper)).toHaveLength(1)
    expect(labels(wrapper)[0]).toMatch(/^Name/)
    expect(buttons(wrapper)).toEqual(['Delete'])
    expect(wrapper.find('details[data-section="annotation"]').exists()).toBe(true)
    expect(wrapper.find('details[data-section="general"]').exists()).toBe(false)
    for (const section of ['resources', 'interfaces', 'console', 'advanced']) {
      expect(wrapper.find(`details[data-section="${section}"]`).exists()).toBe(false)
    }
    const text = wrapper.text()
    for (const hidden of [
      'Apply template', 'Type', 'Image', 'ISO', 'CPU', 'RAM (MiB)', 'Ethernet',
      'Console', 'config', 'NIC driver', 'Serial ports', 'NVRAM',
      'Start node', 'Stop node', 'Wipe node', 'Download config', 'Add link', 'Attach to network'
    ]) {
      expect(text).not.toContain(hidden)
    }
    expect(wrapper.emitted('update')).toBeUndefined()
  })

  it('classifies loaded text and picture objects by kind even when graph type is lab', async () => {
    const text = engineNode('text', { name: 'Loaded note', interfaces: [] })
    text.type = 'lab'
    const textWrapper = mount(Inspector, { props: { node: text } })
    expect(labels(textWrapper)).toHaveLength(1)
    expect(labels(textWrapper)[0]).toMatch(/^Name/)
    expect(textWrapper.text()).not.toContain('RAM (MiB)')
    expect(textWrapper.text()).not.toContain('NIC driver')
    expect(buttons(textWrapper)).toEqual(['Delete'])
    textWrapper.unmount()

    const picture = engineNode('picture', { name: 'Loaded picture', image: '/images/pic.png', interfaces: [] })
    picture.type = 'lab'
    const pictureWrapper = mount(Inspector, { props: { node: picture } })
    expect(labels(pictureWrapper)).toEqual(['Name', 'Image'])
    expect(pictureWrapper.find('select').element.value).toBe('/images/pic.png')
    expect(buttons(pictureWrapper)).toEqual(['Delete'])
    expect(pictureWrapper.text()).not.toContain('Start node')
    expect(pictureWrapper.text()).not.toContain('Console')
    expect(pictureWrapper.text()).not.toContain('Add link')
    pictureWrapper.unmount()
  })

  it('keeps the picture image editing route and only annotation actions', async () => {
    const node = annotationNode('picture')
    const wrapper = mount(Inspector, { props: { node, images: [] } })

    const imageSelect = wrapper.find('select')
    expect(imageSelect.exists()).toBe(true)
    expect(imageSelect.element.value).toBe('/images/diagram.png')
    await imageSelect.setValue('')
    expect(wrapper.emitted('update')).toContainEqual([{ key: 'image', value: '' }])
    await wrapper.find('.inspector-actions button.danger').trigger('click')
    expect(wrapper.emitted('delete')).toEqual([[node]])
  })

  it('preserves qemu supported-engine fields and intentional Type editing', async () => {
    const node = engineNode('qemu', { image: 'base.qcow2', iso: 'seed.iso', nic: 'virtio', serial: 2 })
    const wrapper = mount(Inspector, { props: { node, images: [] } })

    for (const section of ['general', 'resources', 'interfaces', 'console', 'advanced']) {
      expect(wrapper.find(`details[data-section="${section}"]`).exists()).toBe(true)
    }
    const text = wrapper.text()
    for (const label of ['Name', 'Type', 'Image', 'ISO', 'CPU', 'RAM (MiB)', 'Ethernet', 'Console', 'NIC driver', 'Serial ports']) {
      expect(text).toContain(label)
    }
    expect(text).not.toContain('NVRAM (KiB)')
    const typeSelect = wrapper.findAll('label').find((label) => label.text().startsWith('Type')).find('select')
    expect(typeSelect.findAll('option').map((option) => option.element.value))
      .toEqual(['qemu', 'vpcs', 'iol', 'dynamips', 'docker'])
    await typeSelect.setValue('iol')
    expect(wrapper.emitted('update')).toContainEqual([{ key: 'kind', value: 'iol' }])
  })

  it('filters VPCS to supported fields, keeps telnet only, and preserves hidden values', () => {
    const node = engineNode('vpcs', {
      image: '', iso: '', nic: 'e1000', serial: 3, nvram: 512, console: 'vnc', config: 'stored'
    })
    const wrapper = mount(Inspector, { props: { node } })

    expect(wrapper.find('details[data-section="advanced"]').exists()).toBe(false)
    const text = wrapper.text()
    expect(text).toContain('RAM (MiB)')
    expect(text).toContain('Stored config')
    expect(text).toContain('VPCS does not consume a startup config.')
    expect(text).not.toContain('Image')
    expect(text).not.toContain('ISO')
    expect(text).not.toContain('NIC driver')
    expect(text).not.toContain('Serial ports')
    expect(text).not.toContain('NVRAM (KiB)')
    const consoleSelect = wrapper.findAll('label').find((label) => label.text().startsWith('Console')).find('select')
    expect(consoleSelect.findAll('option').map((option) => option.element.value)).toEqual(['telnet', 'vnc'])
    expect(consoleSelect.text()).toContain('vpcs uses telnet')
    expect(consoleSelect.element.value).toBe('vnc')
    expect(node.data).toMatchObject({ nic: 'e1000', serial: 3, nvram: 512, console: 'vnc' })
    expect(wrapper.emitted('update')).toBeUndefined()
  })

  it('shows a legacy VPCS image and ISO so unsupported stored values remain clearable', () => {
    const node = engineNode('vpcs', { image: 'old.qcow2', iso: 'old.iso' })
    const wrapper = mount(Inspector, { props: { node, images: [] } })

    expect(wrapper.findAll('label').some((label) => label.text().startsWith('Image'))).toBe(true)
    const isoLabel = wrapper.findAll('label').find((label) => label.text().startsWith('ISO'))
    expect(isoLabel).toBeTruthy()
    expect(isoLabel.find('select').element.value).toBe('old.iso')
  })

  it('keeps IOL NVRAM and hides Advanced for a normal Dynamips node', () => {
    const iol = mount(Inspector, {
      props: { node: engineNode('iol', { image: 'x.bin', nvram: 512, nic: 'e1000', serial: 2 }) }
    })
    const iolAdvanced = iol.find('details[data-section="advanced"]')
    expect(iolAdvanced.exists()).toBe(true)
    expect(iolAdvanced.text()).toContain('NVRAM (KiB)')
    expect(iolAdvanced.text()).not.toContain('NIC driver')
    expect(iolAdvanced.text()).not.toContain('Serial ports')
    const iolConsole = iol.findAll('label').find((label) => label.text().startsWith('Console')).find('select')
    expect(iolConsole.findAll('option').map((option) => option.element.value)).toEqual(['telnet'])
    iol.unmount()

    const iolStoredVnc = mount(Inspector, {
      props: { node: engineNode('iol', { image: 'x.bin', console: 'vnc' }) }
    })
    const storedConsole = iolStoredVnc.findAll('label').find((label) => label.text().startsWith('Console')).find('select')
    expect(storedConsole.findAll('option').map((option) => option.element.value)).toEqual(['telnet', 'vnc'])
    expect(storedConsole.text()).toContain('iol uses telnet')
    expect(storedConsole.element.value).toBe('vnc')
    iolStoredVnc.unmount()

    // Dynamips NVRAM is parsed inconsistently by the existing .unl reader, so
    // it must not become an editable setting here; normal Dynamips hides
    // Advanced entirely, preserving the stored value.
    const dynamipsNode = engineNode('dynamips', {
      image: 'x.bin', nvram: 512, nic: 'e1000', serial: 2
    })
    const dynamips = mount(Inspector, { props: { node: dynamipsNode } })
    expect(dynamips.find('details[data-section="advanced"]').exists()).toBe(false)
    const dynamipsText = dynamips.text()
    expect(dynamipsText).not.toContain('Advanced')
    expect(dynamipsText).not.toContain('NVRAM (KiB)')
    expect(dynamipsText).not.toContain('NIC driver')
    expect(dynamipsText).not.toContain('Serial ports')
    expect(dynamipsNode.data).toMatchObject({ nvram: 512, serial: 2 })
    expect(dynamips.emitted('update')).toBeUndefined()
    dynamips.unmount()
  })

  it('shows a legacy out-of-range Serial field only when an engine would hide valid serial', async () => {
    for (const kind of ['vpcs', 'iol', 'dynamips']) {
      for (const serial of [0, 8]) {
        const valid = mount(Inspector, {
          props: { node: engineNode(kind, { image: kind === 'vpcs' ? '' : 'x.bin', serial }) }
        })
        expect(valid.findAll('label').some((label) => label.text().startsWith('Serial ports'))).toBe(false)
        valid.unmount()
      }
    }

    for (const [kind, serial] of [['vpcs', -1], ['vpcs', 9], ['iol', 9], ['dynamips', 9], ['dynamips', -1]]) {
      const node = engineNode(kind, {
        image: kind === 'vpcs' ? '' : 'x.bin',
        serial,
        nvram: kind === 'dynamips' ? 512 : 0,
        nic: 'e1000'
      })
      const wrapper = mount(Inspector, { props: { node } })
      const serialLabel = wrapper.findAll('label').find((label) => label.text().startsWith('Serial ports'))
      expect(serialLabel).toBeTruthy()
      const input = serialLabel.find('input')
      expect(input.element.value).toBe(String(serial))
      expect(input.attributes('min')).toBe('0')
      expect(input.attributes('max')).toBe('8')
      const advanced = wrapper.find('details[data-section="advanced"]')
      expect(advanced.exists()).toBe(true)
      expect(advanced.text()).not.toContain('NIC driver')
      if (kind === 'iol') expect(advanced.text()).toContain('NVRAM (KiB)')
      else expect(advanced.text()).not.toContain('NVRAM (KiB)')
      expect(node.data.serial).toBe(serial)
      expect(wrapper.emitted('update')).toBeUndefined()
      await input.setValue('0')
      expect(wrapper.emitted('update')).toContainEqual([{ key: 'serial', value: 0 }])
      wrapper.unmount()
    }
  })

  it('keeps Docker gates and preserves stored VNC and role image visibility', () => {
    const node = engineNode('docker', { template: 'frr', image: '', iso: '', console: 'vnc', nic: 'e1000', serial: 2 })
    const wrapper = mount(Inspector, {
      props: {
        node,
        templates: [{ id: 'frr', name: 'FRR', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } } }],
        dockerImageEditable: false,
        dockerImageSuggestions: false
      }
    })

    expect(wrapper.find('details[data-section="advanced"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="docker-image-value"]').text()).toBe('frrouting/frr:v8.4.1')
    const text = wrapper.text()
    expect(text).not.toContain('ISO')
    expect(text).not.toContain('NIC driver')
    expect(text).not.toContain('Serial ports')
    expect(text).not.toContain('Startup config')
    expect(text).not.toContain('Stored config')
    const consoleSelect = wrapper.findAll('label').find((label) => label.text().startsWith('Console')).find('select')
    expect(consoleSelect.findAll('option').map((option) => option.element.value)).toEqual(['telnet', 'vnc'])
    expect(consoleSelect.text()).toContain('vnc (docker uses telnet)')
    expect(consoleSelect.element.value).toBe('vnc')
  })

  it('shows a stored unknown/legacy kind in Type and keeps it until an intentional change', async () => {
    const node = engineNode('cloud', { template: '', image: '' })
    const wrapper = mount(Inspector, { props: { node, templates: [{ id: 't', name: 'T' }] } })

    expect(wrapper.find('.badge').text()).toBe('cloud')
    const typeSelect = wrapper.findAll('label').find((label) => label.text().startsWith('Type')).find('select')
    expect(typeSelect.element.value).toBe('cloud')
    expect(typeSelect.findAll('option').map((option) => option.element.value))
      .toEqual(['cloud', 'qemu', 'vpcs', 'iol', 'dynamips', 'docker'])
    expect(typeSelect.text()).toContain('cloud (unsupported)')
    expect(wrapper.find('[data-test="unknown-kind-hint"]').text()).toContain('cloud')
    expect(node.data.kind).toBe('cloud')
    expect(wrapper.find('details[data-section="advanced"]').exists()).toBe(true)
    expect(wrapper.find('details[data-section="resources"]').exists()).toBe(true)

    await typeSelect.setValue('qemu')
    expect(wrapper.emitted('update')).toContainEqual([{ key: 'kind', value: 'qemu' }])
  })
})

describe('NetworkInspector host uplink selection filtering', () => {
  it('labels the host binding section Host uplink and never device Resources', () => {
    const host = mount(NetworkInspector, {
      props: { node: networkNode({ type: 'host', uplink: 'br0' }), canAdmin: true, uplinks: ['br0', 'pnet0'] }
    })
    expect(host.find('details[data-section="host-uplink"] > summary').text()).toBe('Host uplink')
    expect(host.find('details[data-section="resources"]').exists()).toBe(false)
    expect(host.find('select[aria-label="Host uplink"]').exists()).toBe(true)
    host.unmount()

    const bridge = mount(NetworkInspector, { props: { node: networkNode(), canAdmin: true } })
    expect(bridge.find('details[data-section="host-uplink"]').exists()).toBe(false)
    expect(bridge.text()).not.toContain('Host uplink')
    bridge.unmount()
  })

  it('shows the Host uplink section only for host or imported-admin networks', () => {
    const hostEditor = mount(NetworkInspector, {
      props: { node: networkNode({ type: 'host', uplink: 'br0' }), canAdmin: false }
    })
    expect(hostEditor.find('details[data-section="host-uplink"]').exists()).toBe(true)
    expect(hostEditor.find('[data-test="host-uplink-readonly"]').text()).toContain('br0')
    expect(hostEditor.find('select[aria-label="Host uplink"]').exists()).toBe(false)
    expect(hostEditor.find('.delete-network').exists()).toBe(false)
    expect(hostEditor.find('details[data-section="resources"]').exists()).toBe(false)
    hostEditor.unmount()

    const importedBox = (canAdmin) => mount(NetworkInspector, {
      props: { node: networkNode({ type: 'pnet0' }), canAdmin, uplinks: ['br0'] }
    })
    const importedAdmin = importedBox(true)
    expect(importedAdmin.find('details[data-section="host-uplink"]').exists()).toBe(true)
    expect(importedAdmin.find('select[aria-label="Network type"] option[value="pnet0"]').exists()).toBe(true)
    expect(importedAdmin.find('[data-test="bind-host-uplink"]').exists()).toBe(true)
    importedAdmin.unmount()

    const importedEditor = importedBox(false)
    expect(importedEditor.find('details[data-section="host-uplink"]').exists()).toBe(false)
    expect(importedEditor.find('.network-warning').text()).toContain('isolated bridge')
    importedEditor.unmount()
  })
})

describe('Editor annotation and selection integration', () => {
  it('selects loaded annotations without rendering device fields or exposing engine APIs', async () => {
    const wrapper = await mountEditor()
    const note = nodeById(wrapper, '3')
    await selectNode(wrapper, note)
    const inspector = wrapper.findComponent(Inspector)
    const pane = wrapper.find('.floating-inspector:not(.network-inspector)')

    expect(inspector.props('controls')).toBeNull()
    expect(inspector.props('capturePorts')).toEqual([])
    expect(labels(pane)).toEqual(['Name'])
    expect(buttons(pane)).toEqual(['Delete'])
    expect(pane.text()).not.toContain('Console')
    expect(pane.text()).not.toContain('Start node')
    expect(pane.text()).not.toContain('Add link')
    expect(pane.text()).not.toContain('RAM (MiB)')

    flowOf(wrapper).vm.$emit('node-context-menu', {
      node: note,
      event: { clientX: 120, clientY: 120, preventDefault() {} }
    })
    await flushPromises()
    const menu = wrapper.find('.context-menu').text()
    expect(menu).toContain('Configure')
    expect(menu).toContain('Delete')
    for (const forbidden of ['Open console', 'Start node', 'Stop node', 'Wipe node', 'Add link', 'Attach to network', 'Capture']) {
      expect(menu).not.toContain(forbidden)
    }
    expect(api.labNodeConsole).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps added canvas annotations minimal and preserves picture Image editing', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.ed-palette .add-text').trigger('click')
    await flushPromises()
    const addedText = flowOf(wrapper).props('nodes').find((node) => node.type === 'text')
    await selectNode(wrapper, addedText)
    expect(labels(wrapper.find('.floating-inspector:not(.network-inspector)'))).toEqual(['Name'])

    await wrapper.find('.ed-palette .add-picture').trigger('click')
    await flushPromises()
    const addedPicture = flowOf(wrapper).props('nodes').find((node) => node.type === 'picture')
    await selectNode(wrapper, addedPicture)
    const pane = wrapper.find('.floating-inspector:not(.network-inspector)')
    expect(labels(pane)).toEqual(['Name', 'Image'])
    expect(buttons(pane)).toEqual(['Delete'])
    expect(pane.text()).not.toContain('Type')
    expect(pane.text()).not.toContain('CPU')
    expect(pane.text()).not.toContain('Console')
    wrapper.unmount()
  })

  it('does not dirty or autosave when selection switches between kinds', async () => {
    vi.useFakeTimers()
    try {
      const wrapper = await mountEditor()
      await selectNode(wrapper, nodeById(wrapper, '1'))
      await selectNode(wrapper, nodeById(wrapper, '3'))
      await selectNode(wrapper, nodeById(wrapper, '4'))
      await selectNode(wrapper, nodeById(wrapper, '__network-0'))
      await selectNode(wrapper, nodeById(wrapper, '2'))
      vi.advanceTimersByTime(1500)
      await flushPromises()

      expect(api.saveLab).not.toHaveBeenCalled()
      expect(wrapper.find('.save-state').text()).toMatch(/^saved/i)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps the exact serialized payload when only a visible annotation name is edited', async () => {
    const wrapper = await mountEditor()
    const note = nodeById(wrapper, '3')
    await selectNode(wrapper, note)
    const nameInput = wrapper.find('.floating-inspector:not(.network-inspector) input')
    await nameInput.setValue('Edited Note')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()

    expect(api.saveLab).toHaveBeenCalledTimes(1)
    const sent = api.saveLab.mock.calls[0][1]
    const expectedGraph = LAB.node_list.map(nodeFromLab)
    const occupied = expectedGraph.map((node) => node.id)
    const expectedNetworks = LAB.network_list.map((network, index) => {
      const mapped = networkNodeFromLab(network, index, expectedGraph, occupied)
      occupied.push(mapped.id)
      return mapped
    })
    const editedGraph = expectedGraph.map((node) => (
      node.id === '3' ? { ...node, data: { ...node.data, name: 'Edited Note' } } : node
    ))
    const expected = toPayload(LAB.name, LAB.revision, [...editedGraph, ...expectedNetworks])
    expect(sent).toEqual(expected)
    expect(sent.nodes.find((node) => node.id === '3')).toMatchObject({
      type: 'text',
      name: 'Edited Note',
      cpu: 1,
      ram: 64,
      console: 'telnet',
      config: 'hidden annotation config'
    })
    expect(sent.nodes.find((node) => node.id === '2')).toMatchObject({
      type: 'vpcs',
      nic: 'e1000',
      serial: 3,
      nvram: 512,
      console: 'vnc'
    })
    wrapper.unmount()
  })

  it('keeps manual save and model fields unchanged after hiding fields on a device', async () => {
    const wrapper = await mountEditor()
    const node = nodeById(wrapper, '2')
    await selectNode(wrapper, node)
    const pane = wrapper.find('.floating-inspector:not(.network-inspector)')
    expect(pane.text()).not.toContain('NIC driver')
    expect(pane.text()).not.toContain('Serial ports')
    expect(pane.text()).not.toContain('Image')
    await pane.find('input').setValue('PC1 renamed')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }))
    await flushPromises()
    const sent = api.saveLab.mock.calls[0][1].nodes.find((item) => item.id === '2')
    expect(sent).toMatchObject({
      name: 'PC1 renamed',
      nic: 'e1000',
      serial: 3,
      nvram: 512,
      console: 'vnc'
    })
    wrapper.unmount()
  })
})
