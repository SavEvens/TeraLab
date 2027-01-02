// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import AddLinkDialog from '../src/components/AddLinkDialog.vue'
import AttachNetworkDialog from '../src/components/AttachNetworkDialog.vue'
import Inspector from '../src/components/Inspector.vue'
import LabNode from '../src/components/LabNode.vue'
import NetworkInspector from '../src/components/NetworkInspector.vue'
import NetworkNode from '../src/components/NetworkNode.vue'
import NetworkPicker from '../src/components/NetworkPicker.vue'
import PictureNode from '../src/components/PictureNode.vue'
import TemplatePicker from '../src/components/TemplatePicker.vue'
import ToastHost from '../src/components/ToastHost.vue'
import LabsView from '../src/views/LabsView.vue'
import ImagesView from '../src/views/ImagesView.vue'
import SystemView from '../src/views/SystemView.vue'
import TemplatesView from '../src/views/TemplatesView.vue'
import PasswordChangeDialog from '../src/components/PasswordChangeDialog.vue'
import { api, uploadImageWithProgress } from '../src/api'
import { session } from '../src/stores/session'
import { notify, toasts, dismiss } from '../src/stores/toasts'

vi.mock('../src/api', () => ({
  api: {
    labs: vi.fn(),
    trash: vi.fn(),
    images: vi.fn(),
    templates: vi.fn(),
    template: vi.fn(),
    saveTemplate: vi.fn(),
    deleteTemplate: vi.fn(),
    exportTemplate: vi.fn(),
    importTemplate: vi.fn(),
    duplicateTemplate: vi.fn(),
    importLegacyImages: vi.fn(),
    deleteImage: vi.fn(),
    renameImage: vi.fn(),
    setImageReference: vi.fn(),
    mapImageTemplate: vi.fn(),
    host: vi.fn(),
    health: vi.fn(),
    settings: vi.fn(),
    saveSettings: vi.fn(),
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    demoStatus: vi.fn(),
    demoSweep: vi.fn(),
    maintenance: vi.fn(),
    logs: vi.fn(),
    tokens: vi.fn(),
    createToken: vi.fn(),
    revokeToken: vi.fn(),
    users: vi.fn(),
    createUser: vi.fn(),
    updateUser: vi.fn(),
    resetUserPassword: vi.fn(),
    revokeUserSessions: vi.fn(),
    deleteUser: vi.fn(),
    changePassword: vi.fn(),
    version: vi.fn()
  },
  uploadImageWithProgress: vi.fn(),
  setCsrf: vi.fn(),
  ApiError: class ApiError extends Error {}
}))

beforeEach(() => {
  vi.resetAllMocks()
  api.labs.mockResolvedValue({ data: [] })
  api.trash.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.templates.mockResolvedValue({ data: [{ id: 'csr1000v', name: 'CSR1000V', kind: 'qemu' }] })
  api.aiSettings.mockResolvedValue({ data: aiSettingsFixture() })
  api.saveAiSettings.mockResolvedValue({ data: aiSettingsFixture() })
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'mcp', message: 'MCP connection succeeded.' } })
  session.user = null
})

const labNode = (id, name, kind, ports, networks = []) => ({
  id: String(id),
  type: 'lab',
  position: { x: 0, y: 0 },
  data: {
    id: String(id),
    name,
    kind,
    interfaces: Array.from({ length: ports }, (_, index) => ({
      id: index,
      name: kind === 'iol' ? `Ethernet0/${index}` : `eth${index}`,
      type: 'ethernet',
      network_id: networks[index] || ''
    }))
  }
})

describe('TemplatePicker', () => {
  const templates = [
    { id: 'linux', name: 'Linux', kind: 'qemu' },
    { id: 'iol', name: 'Cisco IOL', kind: 'iol' },
    { id: 'vpcs', name: 'VPCS', kind: 'vpcs' }
  ]
  const images = [{ id: 'img1', name: 'Base image', reference: 'base.qcow2', template: 'linux' }]

  it('groups templates by image mapping and emits add', async () => {
    const wrapper = mount(TemplatePicker, { props: { templates, images } })
    const ready = wrapper.find('[data-group="ready"]')
    const needsImage = wrapper.find('[data-group="needs-image"]')
    expect(ready.text()).toContain('Linux')
    expect(ready.text()).toContain('Base image')
    expect(ready.text()).not.toContain('base.qcow2')
    expect(ready.text()).not.toContain('VPCS')
    expect(needsImage.text()).toContain('VPCS')
    expect(needsImage.text()).toContain('Cisco IOL')

    const vpcs = wrapper.findAll('[data-group="needs-image"] li').find((item) => item.text().includes('VPCS'))
    await vpcs.find('button').trigger('click')
    expect(wrapper.emitted('add')[0][0].template.id).toBe('vpcs')
    expect(wrapper.emitted('add')[0][0].count).toBe(1)
    expect(wrapper.emitted('add')[0][0].image).toBe('')
  })

  it('carries the mapped image reference in the add payload', async () => {
    const wrapper = mount(TemplatePicker, { props: { templates, images } })
    const linux = wrapper.findAll('[data-group="ready"] li').find((item) => item.text().includes('Linux'))
    await linux.find('button').trigger('click')
    expect(wrapper.emitted('add')[0][0]).toMatchObject({ image: 'base.qcow2', count: 1 })
  })

  it('assigns the first mapped image by name when several are mapped', async () => {
    const mapped = [
      { id: 'img2', name: 'Zulu image', reference: 'zeta.qcow2', template: 'linux' },
      { id: 'img1', name: 'Alpha image', reference: 'alpha.qcow2', template: 'linux' }
    ]
    const wrapper = mount(TemplatePicker, { props: { templates, images: mapped } })
    const ready = wrapper.find('[data-group="ready"]')
    expect(ready.text()).toContain('Zulu image')
    expect(ready.text()).toContain('Alpha image')
    const linux = wrapper.findAll('[data-group="ready"] li').find((item) => item.text().includes('Linux'))
    await linux.find('button').trigger('click')
    expect(wrapper.emitted('add')[0][0].image).toBe('alpha.qcow2')
    expect(wrapper.emitted('add')[0][0].image).not.toBe('zeta.qcow2')
  })

  it('clamps the count to 1-20 and forwards it', async () => {
    const wrapper = mount(TemplatePicker, { props: { templates, images } })
    const count = wrapper.find('input[type="number"]')
    const linux = () => wrapper.findAll('[data-group="ready"] li').find((item) => item.text().includes('Linux'))

    await count.setValue('25')
    await linux().find('button').trigger('click')
    expect(wrapper.emitted('add').at(-1)[0].template.id).toBe('linux')
    expect(wrapper.emitted('add').at(-1)[0].count).toBe(20)
    expect(wrapper.emitted('add').at(-1)[0].image).toBe('base.qcow2')

    await count.setValue('0')
    await linux().find('button').trigger('click')
    expect(wrapper.emitted('add').at(-1)[0].count).toBe(1)
  })

  it('treats docker templates as ready and carries the container image', async () => {
    const dockerTemplates = [
      { id: 'frr', name: 'FRR Router', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } } },
      { id: 'busybox', name: 'Busybox docker', kind: 'docker' }
    ]
    const wrapper = mount(TemplatePicker, { props: { templates: [...templates, ...dockerTemplates], images } })
    const ready = wrapper.find('[data-group="ready"]')
    const needsImage = wrapper.find('[data-group="needs-image"]')

    expect(ready.text()).toContain('FRR Router')
    expect(ready.text()).toContain('docker · frrouting/frr:v8.4.1')
    expect(ready.text()).toContain('docker · no default image')
    expect(ready.text()).toContain('container image')
    expect(needsImage.text()).not.toContain('FRR Router')
    expect(needsImage.text()).not.toContain('Busybox')

    const add = async (name) => {
      const tile = wrapper.findAll('[data-group="ready"] li').find((item) => item.text().includes(name))
      await tile.find('button').trigger('click')
      return wrapper.emitted('add').at(-1)[0]
    }
    expect(await add('FRR Router')).toMatchObject({ image: 'frrouting/frr:v8.4.1', count: 1 })
    expect((await add('Busybox')).image).toBe('')
  })

  it('filters across both groups', async () => {
    const wrapper = mount(TemplatePicker, { props: { templates, images } })
    await wrapper.find('input').setValue('vpcs')
    expect(wrapper.findAll('.template-grid li')).toHaveLength(1)
    expect(wrapper.find('[data-group="needs-image"]').text()).toContain('VPCS')
    expect(wrapper.find('[data-group="ready"]').exists()).toBe(false)
  })

  it('renders only plain basename icons and falls back for traversal or URLs', () => {
    const iconTemplates = [
      { id: 'traversal', name: 'Traversal', kind: 'qemu', icon: '../../about.php' },
      { id: 'backslash', name: 'Backslash', kind: 'qemu', icon: '..\\..\\about.php' },
      { id: 'external', name: 'External', kind: 'qemu', icon: 'https://evil.test/track.png' },
      { id: 'plain', name: 'Plain', kind: 'qemu', icon: 'Router.png' }
    ]
    const wrapper = mount(TemplatePicker, { props: { templates: iconTemplates, images: [] } })
    const tile = (name) => wrapper.findAll('.template-grid li').find((item) => item.text().includes(name))

    for (const name of ['Traversal', 'Backslash', 'External']) {
      expect(tile(name).find('img').exists()).toBe(false)
      expect(tile(name).find('.template-dot').exists()).toBe(true)
    }
    expect(tile('Plain').find('img').attributes('src')).toBe('/images/icons/Router.png')
    expect(wrapper.html()).not.toContain('about.php')
    expect(wrapper.html()).not.toContain('evil.test')
  })
})

describe('LabNode and PictureNode media', () => {
  const mountNode = (icon) => mount(LabNode, {
    props: { data: { id: '1', name: 'R1', kind: 'qemu', state: 'stopped', icon, interfaces: [{ id: 0 }] } },
    global: { stubs: { Handle: true } }
  })
  const mountPicture = (image) => mount(PictureNode, { props: { data: { name: 'Picture', image } } })

  it('renders a plain lab-node icon and falls back for traversal or a URL', () => {
    expect(mountNode('Router.png').find('.node-icon img').attributes('src')).toBe('/images/icons/Router.png')

    for (const icon of ['../../about.php', 'https://evil.test/track.png', '..\\..\\about.php']) {
      const wrapper = mountNode(icon)
      expect(wrapper.find('.node-icon img').exists()).toBe(false)
      expect(wrapper.find('.node-icon svg').exists()).toBe(true)
      expect(wrapper.html()).not.toContain('about.php')
      expect(wrapper.html()).not.toContain('evil.test')
    }
  })

  it('never sets an unsafe picture value as an image source', () => {
    for (const image of ['javascript:alert(1)', 'https://evil.test/track.png', '//evil.test/x.png', '/api/v2/users', '/images/../api/v2/users', '/images/evil.phtml', '/images/EVIL.PHAR']) {
      const wrapper = mountPicture(image)
      expect(wrapper.find('img').exists()).toBe(false)
      expect(wrapper.text()).toBe('Picture')
      expect(wrapper.html()).not.toContain('evil.test')
    }
  })

  it('renders a same-origin static picture and a small base64 data URI', () => {
    const staticPicture = mountPicture('/images/logo.png')
    expect(staticPicture.find('img').attributes('src')).toBe('/images/logo.png')

    const dataUri = 'data:image/png;base64,iVBORw0KGgo='
    expect(mountPicture(dataUri).find('img').attributes('src')).toBe(dataUri)
    expect(mountPicture('').find('img').exists()).toBe(false)
  })

  it('renders the link drag badge inside the icon with an inline SVG', () => {
    const HandleSlotStub = {
      name: 'Handle',
      props: ['id', 'type', 'position', 'title'],
      template: '<div :data-id="id" :title="title"><slot /></div>'
    }
    const wrapper = mount(LabNode, {
      props: { data: { id: '1', name: 'R1', kind: 'qemu', state: 'stopped', icon: '', interfaces: [{ id: 0 }] } },
      global: { stubs: { Handle: HandleSlotStub } }
    })

    const badge = wrapper.find('.node-icon .link-handle')
    expect(badge.exists()).toBe(true)
    expect(badge.attributes('data-id')).toBe('link-s')
    expect(badge.attributes('title')).toBe('Drag to another node to create a link')
    expect(badge.find('svg').exists()).toBe(true)
    // The badge is drawn, not typed: no Nerd Font codepoint reaches the DOM.
    expect(wrapper.text()).not.toContain('\u{f0200}')
    expect(wrapper.html()).not.toContain('\u{f0200}')
    // Spoke edges still address their own handles.
    expect(wrapper.find('[data-id="node-t"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="node-s"]').exists()).toBe(true)
  })
})

describe('NetworkNode media', () => {
  const mountNetwork = (data = {}) => mount(NetworkNode, {
    props: {
      data: { id: '3', name: 'lan-a', type: 'bridge', icon: 'lan.png', attachments: 2, ...data }
    },
    global: { stubs: { Handle: true } }
  })

  it('renders LAN and cloud icons from the shared icon set', () => {
    expect(mountNetwork().find('.node-icon img').attributes('src')).toBe('/images/icons/lan.png')
    expect(mountNetwork({ type: 'cloud', icon: 'cloud.png' }).find('.node-icon img').attributes('src'))
      .toBe('/images/icons/cloud.png')
  })

  it('shows the network name and attachment badge', () => {
    const wrapper = mountNetwork()
    expect(wrapper.find('.node-label').text()).toBe('lan-a')
    expect(wrapper.find('.network-badge').text()).toBe('2')
  })

  it('falls back for traversal or a URL without emitting an icon URL', () => {
    for (const icon of ['../../about.php', 'https://evil.test/track.png', '..\\..\\about.php']) {
      const wrapper = mountNetwork({ icon })
      expect(wrapper.find('.node-icon img').exists()).toBe(false)
      expect(wrapper.find('.node-icon svg').exists()).toBe(true)
      expect(wrapper.html()).not.toContain('about.php')
      expect(wrapper.html()).not.toContain('evil.test')
    }
  })
})

describe('NetworkPicker', () => {
  const mountPicker = () => mount(NetworkPicker)

  it('emits the optional name, count and type', async () => {
    const wrapper = mountPicker()
    await wrapper.find('input[aria-label="Network name"]').setValue('lan-a')
    await wrapper.find('input[aria-label="Network count"]').setValue('3')
    await wrapper.find('select[aria-label="Network type"]').setValue('ovs')

    expect(wrapper.find('.network-warning').text()).toContain('isolated Linux bridge')

    await wrapper.find('.add-network-confirm').trigger('click')
    expect(wrapper.emitted('add')[0][0]).toEqual({ name: 'lan-a', count: 3, type: 'ovs' })
  })

  it('supports an empty name for generated network names', async () => {
    const wrapper = mountPicker()
    await wrapper.find('.add-network-confirm').trigger('click')

    expect(wrapper.emitted('add')[0][0]).toEqual({ name: '', count: 1, type: 'bridge' })
  })

  it('passes a count beyond the former 64-network cap through unclamped and without a warning', async () => {
    const wrapper = mountPicker()
    await wrapper.find('input[aria-label="Network count"]').setValue('200')

    expect(wrapper.find('.network-count-warning').exists()).toBe(false)
    expect(wrapper.find('.add-network-confirm').element.disabled).toBe(false)
    expect(wrapper.find('input[aria-label="Network name"]').element.disabled).toBe(false)

    await wrapper.find('.add-network-confirm').trigger('click')
    expect(wrapper.emitted('add')[0][0]).toEqual({ name: '', count: 200, type: 'bridge' })
  })

  it('does not offer imported network types', () => {
    const wrapper = mountPicker()
    const types = wrapper.find('select[aria-label="Network type"]').findAll('option').map((option) => option.element.value)

    expect(types).toEqual(['bridge', 'ovs'])
  })

  it('never offers a host network or requests host status for a non-admin', async () => {
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const wrapper = mountPicker()
    const types = wrapper.find('select[aria-label="Network type"]').findAll('option').map((option) => option.element.value)

    expect(types).toEqual(['bridge', 'ovs'])
    expect(api.host).not.toHaveBeenCalled()
    await wrapper.find('.add-network-confirm').trigger('click')
    expect(wrapper.emitted('add')[0][0]).toEqual({ name: '', count: 1, type: 'bridge' })
  })

  it('offers host networks to admins with allowlisted uplinks and forces one', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockResolvedValue({
      data: { host_uplinks: ['br0', 'pnet0'], interfaces: [{ name: 'br0', uplink: true }, { name: 'eth0', uplink: false }] }
    })
    const wrapper = mountPicker()
    await flushPromises()

    const select = wrapper.find('select[aria-label="Network type"]')
    expect(select.findAll('option').map((option) => option.element.value)).toEqual(['bridge', 'ovs', 'host'])
    await select.setValue('host')
    await flushPromises()

    const count = wrapper.find('input[aria-label="Network count"]')
    expect(count.element.value).toBe('1')
    expect(count.element.disabled).toBe(true)
    expect(wrapper.find('select[aria-label="Host uplink"]').findAll('option').map((option) => option.element.value))
      .toEqual(['br0', 'pnet0'])
    const warning = wrapper.find('.host-security-warning').text()
    for (const phrase of ['direct L2', 'NAT', 'DHCP', 'own IP', 'STP/LLDP/LACP', 'host LAN']) {
      expect(warning).toContain(phrase)
    }
    await wrapper.find('.add-network-confirm').trigger('click')
    expect(wrapper.emitted('add')[0][0]).toEqual({ name: '', count: 1, type: 'host', uplink: 'br0' })
  })

  it('disables Add with an inline error when no uplinks are configured', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockResolvedValue({ data: { host_uplinks: [], interfaces: [] } })
    const wrapper = mountPicker()
    await flushPromises()
    await wrapper.find('select[aria-label="Network type"]').setValue('host')

    expect(wrapper.find('.host-picker-error').attributes('role')).toBe('alert')
    expect(wrapper.find('.host-picker-error').text()).toContain('No host uplinks')
    expect(wrapper.find('.add-network-confirm').element.disabled).toBe(true)
    expect(wrapper.emitted('add')).toBeUndefined()
  })

  it('disables Add with an inline error when the agent is unreachable', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockRejectedValue(new Error('agent unreachable'))
    const wrapper = mountPicker()
    await flushPromises()
    await wrapper.find('select[aria-label="Network type"]').setValue('host')

    expect(wrapper.find('.host-picker-error').text()).toMatch(/agent|unavailable/i)
    expect(wrapper.find('.add-network-confirm').element.disabled).toBe(true)
  })

  it('derives host uplinks from interfaces flagged as uplinks', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockResolvedValue({
      data: { interfaces: [{ name: 'br0', uplink: true, bridge: true }, { name: 'eth0', uplink: false }] }
    })
    const wrapper = mountPicker()
    await flushPromises()
    await wrapper.find('select[aria-label="Network type"]').setValue('host')

    expect(wrapper.find('select[aria-label="Host uplink"]').findAll('option').map((option) => option.element.value))
      .toEqual(['br0'])
  })
})

describe('AttachNetworkDialog', () => {
  const nodes = [
    labNode(1, 'PC1', 'vpcs', 2, ['1', '']),
    labNode(2, 'PC2', 'vpcs', 1, ['0'])
  ]
  const networks = [
    { id: '1', name: 'Net-1', type: 'bridge' },
    { id: '2', name: 'Net-2', type: 'ovs' }
  ]
  const mountDialog = (props = {}) => mount(AttachNetworkDialog, {
    props: { networks, nodes, ...props }
  })
  const attach = async (wrapper) => {
    const button = wrapper.findAll('button').find((item) => item.text() === 'Attach interface')
    await button.trigger('click')

    return wrapper.emitted('attach')[0][0]
  }

  it('defaults to a free interface and emits the attachment', async () => {
    const wrapper = mountDialog()

    expect(wrapper.find('select[aria-label="Network"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Node"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface"]').text()).toContain('eth1 · free')

    expect(await attach(wrapper)).toEqual({ networkId: '1', nodeId: '1', portIndex: 1 })
  })

  it('moves an already attached interface to another network', async () => {
    const wrapper = mountDialog()
    await wrapper.find('select[aria-label="Network"]').setValue('2')
    await wrapper.find('select[aria-label="Interface"]').setValue('0')

    expect(wrapper.find('.link-summary').text()).toContain('moves from Net-1 to Net-2')
    expect(await attach(wrapper)).toEqual({ networkId: '2', nodeId: '1', portIndex: 0 })
  })

  it('honours the initial network and node picked from a context menu', () => {
    const wrapper = mountDialog({ initialNetwork: '2', initialNode: '2' })

    expect(wrapper.find('select[aria-label="Network"]').element.value).toBe('2')
    expect(wrapper.find('select[aria-label="Node"]').element.value).toBe('2')
  })

  it('preselects the drag target and its first free interface', () => {
    const wrapper = mountDialog({ initialNetwork: '2', initialNode: '1' })

    expect(wrapper.find('select[aria-label="Network"]').element.value).toBe('2')
    expect(wrapper.find('select[aria-label="Node"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface"]').text()).toContain('eth1 · free')
    expect(wrapper.find('.link-summary').text()).toContain('PC1 eth1 joins Net-2')
  })

  it('marks a collapsed network as a direct link and still allows selecting it', async () => {
    const withDirect = [
      { id: '3', name: 'Link-3', type: 'bridge', attachments: 2, collapsed: true },
      ...networks
    ]
    const wrapper = mountDialog({ networks: withDirect })
    const option = wrapper.findAll('select[aria-label="Network"] option')
      .find((item) => item.text().includes('Link-3'))

    expect(option.text()).toContain('· direct link (2)')
    await wrapper.find('select[aria-label="Network"]').setValue('3')
    expect(await attach(wrapper)).toEqual({ networkId: '3', nodeId: '1', portIndex: 1 })
  })

  it('treats "0" as free when no network 0 is declared', async () => {
    const wrapper = mountDialog()
    await wrapper.find('select[aria-label="Node"]').setValue('2')
    expect(wrapper.find('select[aria-label="Interface"]').text()).toContain('eth0 · free')

    const withZero = mountDialog({ networks: [{ id: '0', name: 'Net-0', type: 'bridge' }, ...networks] })
    await withZero.find('select[aria-label="Node"]').setValue('2')
    expect(withZero.find('select[aria-label="Interface"]').text()).toContain('Net-0')
  })
})

describe('NetworkInspector', () => {
  const network = (data = {}) => ({
    id: '__network-1',
    type: 'network',
    position: { x: 0, y: 0 },
    data: {
      id: '1',
      name: 'Net-1',
      type: 'bridge',
      icon: 'lan.png',
      visibility: '0',
      attachments: 2,
      ...data
    }
  })
  const mountInspector = (data = {}) => mount(NetworkInspector, { props: { node: network(data) } })

  it('renames and retypes the network and shows the attachment count', async () => {
    const wrapper = mountInspector()
    await wrapper.find('input[aria-label="Network name"]').setValue('core')
    await wrapper.find('select[aria-label="Network type"]').setValue('ovs')

    expect(wrapper.emitted('update')[0][0]).toEqual({ key: 'name', value: 'core' })
    expect(wrapper.emitted('update')[1][0]).toEqual({ key: 'type', value: 'ovs' })
    expect(wrapper.find('.network-attachments').text()).toContain('2')
  })

  it('explains a collapsed direct link and how to expand it', () => {
    const wrapper = mountInspector({ collapsed: true })

    expect(wrapper.find('.network-direct-hint').text()).toContain('direct link')
    expect(wrapper.find('.network-direct-hint').text()).toContain('third interface')
  })

  it('preserves an imported type and warns that it runs as an isolated bridge', () => {
    const wrapper = mountInspector({ type: 'pnet0', icon: 'cloud.png' })
    const types = wrapper.find('select[aria-label="Network type"]').findAll('option').map((option) => option.text())

    expect(types).toContain('pnet0 (imported)')
    expect(wrapper.find('.network-warning').text()).toContain('isolated bridge')
  })

  it('emits delete with the network node', async () => {
    const wrapper = mountInspector()
    await wrapper.find('.delete-network').trigger('click')

    expect(wrapper.emitted('delete')[0][0].data.id).toBe('1')
  })
})

describe('Host network policy in NetworkInspector', () => {
  const network = (data = {}) => ({
    id: '__network-2',
    type: 'network',
    position: { x: 0, y: 0 },
    data: { id: '2', name: 'Uplink', type: 'host', uplink: 'br0', icon: 'cloud.png', attachments: 1, ...data }
  })
  const mountHost = (data = {}, options = {}) => mount(NetworkInspector, {
    props: { node: network(data), uplinks: options.uplinks || ['br0', 'pnet0'], ...options.props }
  })

  it('shows an editor a read-only binding and no type change or delete, but allows rename', async () => {
    const wrapper = mountHost({}, { props: { canAdmin: false } })

    expect(wrapper.find('[data-test="host-uplink-readonly"]').text()).toContain('br0')
    expect(wrapper.find('select[aria-label="Host uplink"]').exists()).toBe(false)
    expect(wrapper.find('select[aria-label="Network type"]').element.disabled).toBe(true)
    expect(wrapper.find('.delete-network').exists()).toBe(false)
    expect(wrapper.find('.host-network-hint').text()).toMatch(/guests need their own IP/i)

    await wrapper.find('input[aria-label="Network name"]').setValue('WAN')
    expect(wrapper.emitted('update')[0][0]).toEqual({ key: 'name', value: 'WAN' })
  })

  it('lets an administrator rebind, retype and delete a host network', async () => {
    const wrapper = mountHost({}, { props: { canAdmin: true } })

    await wrapper.find('select[aria-label="Host uplink"]').setValue('pnet0')
    expect(wrapper.emitted('update')[0][0]).toEqual({ key: 'uplink', value: 'pnet0' })
    await wrapper.find('select[aria-label="Network type"]').setValue('bridge')
    expect(wrapper.emitted('update')[1][0]).toEqual({ key: 'type', value: 'bridge' })
    await wrapper.find('.delete-network').trigger('click')
    expect(wrapper.emitted('delete')[0][0].data.id).toBe('2')
  })

  it('offers the admin-only bind action for imported networks', async () => {
    const admin = mountHost({ type: 'pnet0', icon: 'cloud.png', uplink: undefined }, { props: { canAdmin: true } })

    expect(admin.find('.network-warning').text()).toContain('isolated bridge')
    expect(admin.find('[data-test="bind-host-uplink"]').exists()).toBe(true)
    await admin.find('select[aria-label="Bind to host uplink"]').setValue('br0')
    await admin.find('[data-test="bind-host-uplink"]').trigger('click')
    expect(admin.emitted('bind')[0][0]).toEqual({ uplink: 'br0' })

    const editor = mountHost({ type: 'pnet0', icon: 'cloud.png', uplink: undefined }, { props: { canAdmin: false } })
    expect(editor.find('[data-test="bind-host-uplink"]').exists()).toBe(false)
    expect(editor.find('.network-warning').text()).toContain('isolated bridge')
  })
})

describe('AddLinkDialog', () => {
  const nodes = [
    labNode(1, 'R1', 'iol', 4, ['0']),
    labNode(2, 'R2', 'qemu', 2)
  ]
  const networks = [{ id: '0', name: 'Net-1' }]

  it('lists compact interface labels and emits the chosen pair', async () => {
    const wrapper = mount(AddLinkDialog, { props: { nodes, networks } })
    const source = wrapper.find('select[aria-label="Interface A"]')
    expect(source.findAll('option')[0].text()).toBe('e0/0 · Net-1 (0)')
    expect(source.findAll('option')[1].text()).toBe('e0/1 · free')

    await wrapper.find('select[aria-label="Node B"]').setValue('2')
    const target = wrapper.find('select[aria-label="Interface B"]')
    expect(target.findAll('option')[0].text()).toBe('eth0 · free')
    await target.setValue('1')
    await wrapper.findAll('button').find((button) => button.text() === 'Create link').trigger('click')
    expect(wrapper.emitted('create')[0][0]).toEqual({ sourceId: '1', sourceIndex: 1, targetId: '2', targetIndex: 1 })
  })

  it('keeps the two ends on different nodes', async () => {
    const wrapper = mount(AddLinkDialog, { props: { nodes, networks } })
    await wrapper.find('select[aria-label="Node B"]').setValue('1')
    expect(wrapper.find('select[aria-label="Node A"]').element.value).toBe('2')
    expect(wrapper.find('select[aria-label="Node B"]').element.value).toBe('1')
    expect(wrapper.text()).not.toContain('Pick two different nodes.')
  })

  it('swaps both ends including interfaces', async () => {
    const wrapper = mount(AddLinkDialog, { props: { nodes, networks } })
    await wrapper.find('select[aria-label="Interface A"]').setValue('2')
    await wrapper.find('select[aria-label="Interface B"]').setValue('1')
    await wrapper.find('button[aria-label="Swap ends"]').trigger('click')
    expect(wrapper.find('select[aria-label="Node A"]').element.value).toBe('2')
    expect(wrapper.find('select[aria-label="Interface A"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Node B"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface B"]').element.value).toBe('2')
  })

  it('preselects both drag ends and their first free interfaces', () => {
    const wrapper = mount(AddLinkDialog, {
      props: { nodes, networks, initialSource: '2', initialTarget: '1' }
    })

    expect(wrapper.find('select[aria-label="Node A"]').element.value).toBe('2')
    expect(wrapper.find('select[aria-label="Node B"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface A"]').element.value).toBe('0')
    // R1 e0/0 already belongs to Net-1, so the drag preselects e0/1.
    expect(wrapper.find('select[aria-label="Interface B"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Interface B"]').text()).toContain('e0/1 · free')
  })
})

describe('Inspector', () => {
  it('uses portable image references', async () => {
    const node = { id: '1', position: { x: 0, y: 0 }, data: { name: 'R1', template: 'linux', kind: 'qemu', image: 'base.qcow2', console: 'telnet', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] } }
    const wrapper = mount(Inspector, {
      props: {
        node,
        templates: [],
        images: [{ id: 'img1', kind: 'qemu', name: 'Base', reference: 'base.qcow2', format: 'qcow2', path: '/var/lib/teralab/images/qemu/base.qcow2' }]
      }
    })
    const select = wrapper.findAll('select').find((candidate) => candidate.findAll('option').some((option) => option.text().includes('Base')))
    expect(select.findAll('option').map((option) => option.element.value)).toContain('base.qcow2')
    expect(wrapper.text()).not.toContain('unmapped')
  })

  it('allows more than the former 16-interface cap from the Ethernet field', async () => {
    const node = { id: '1', position: { x: 0, y: 0 }, data: { name: 'R1', template: 'linux', kind: 'qemu', image: 'base.qcow2', console: 'telnet', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] } }
    const wrapper = mount(Inspector, { props: { node, templates: [], images: [] } })
    const ethernet = wrapper.findAll('label').find((label) => label.text().includes('Ethernet')).find('input')

    expect(ethernet.attributes('max')).toBeUndefined()
    await ethernet.setValue('20')

    expect(wrapper.emitted('ports')).toEqual([[20]])
  })

  it('lists only the template-mapped images and keeps a stale value visible', () => {
    const node = {
      id: '1',
      position: { x: 0, y: 0 },
      data: { name: 'R1', template: 'linux', kind: 'qemu', image: 'old.qcow2', console: 'telnet', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] }
    }
    const images = [
      { id: 'img1', kind: 'qemu', name: 'Base', reference: 'base.qcow2', format: 'qcow2', template: 'linux' },
      { id: 'img2', kind: 'qemu', name: 'Other', reference: 'other.qcow2', format: 'qcow2', template: 'vpcs' },
      { id: 'img3', kind: 'iol', name: 'IOL', reference: 'iol.bin', format: 'bin', template: 'iol' }
    ]
    const wrapper = mount(Inspector, { props: { node, templates: [], images } })
    const imageSelect = wrapper.findAll('label').find((label) => label.text().includes('Image')).find('select')
    expect(imageSelect.findAll('option').map((option) => option.element.value)).toEqual(['', 'old.qcow2', 'base.qcow2'])
    expect(imageSelect.text()).toContain('⚠ old.qcow2 (not mapped to this template)')
    expect(imageSelect.text()).not.toContain('Other')
    expect(imageSelect.text()).not.toContain('IOL')
  })

  it('falls back to all images of the kind when the template has no mapping', () => {
    const node = {
      id: '1',
      position: { x: 0, y: 0 },
      data: { name: 'R1', template: 'unmapped', kind: 'qemu', image: '', console: 'telnet', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] }
    }
    const images = [
      { id: 'img1', kind: 'qemu', name: 'Base', reference: 'base.qcow2', format: 'qcow2', template: 'linux' },
      { id: 'img2', kind: 'qemu', name: 'Other', reference: 'other.qcow2', format: 'qcow2', template: 'vpcs' },
      { id: 'img3', kind: 'iol', name: 'IOL', reference: 'iol.bin', format: 'bin', template: 'iol' }
    ]
    const wrapper = mount(Inspector, { props: { node, templates: [], images } })
    const imageSelect = wrapper.findAll('label').find((label) => label.text().includes('Image')).find('select')
    expect(imageSelect.findAll('option').map((option) => option.element.value)).toEqual(['', 'base.qcow2', 'other.qcow2'])
  })

  it('renders the ISO select for an ISO-bearing node without crashing (regression: undefined hasReference)', () => {
    const node = {
      id: '1',
      position: { x: 0, y: 0 },
      data: { name: 'VNC1', template: 'linux', kind: 'qemu', image: '', iso: 'seed.iso', console: 'vnc', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] }
    }
    const images = [
      { id: 'img1', kind: 'qemu', name: 'Base', reference: 'base.qcow2', format: 'qcow2', template: 'linux' },
      { id: 'iso1', kind: 'iso', name: 'Seed', reference: 'seed.iso', format: 'iso' }
    ]
    const wrapper = mount(Inspector, { props: { node, templates: [], images } })
    const isoSelect = wrapper.findAll('label').find((label) => label.text().includes('ISO')).find('select')
    expect(isoSelect.findAll('option').map((option) => option.element.value)).toEqual(['', 'seed.iso'])
    expect(isoSelect.text()).not.toContain('unmapped')
  })

  it('warns when the node ISO matches no iso image', () => {
    const node = {
      id: '1',
      position: { x: 0, y: 0 },
      data: { name: 'VNC1', template: 'linux', kind: 'qemu', image: '', iso: 'missing.iso', console: 'vnc', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] }
    }
    const images = [
      { id: 'iso1', kind: 'iso', name: 'Other', reference: 'other.iso', format: 'iso' }
    ]
    const wrapper = mount(Inspector, { props: { node, templates: [], images } })
    const isoSelect = wrapper.findAll('label').find((label) => label.text().includes('ISO')).find('select')
    expect(isoSelect.findAll('option').map((option) => option.element.value)).toEqual(['', 'missing.iso', 'other.iso'])
    expect(isoSelect.text()).toContain('⚠ missing.iso (unmapped)')
  })

  it('marks an unmapped image and emits nvram', async () => {
    const node = { id: '1', position: { x: 0, y: 0 }, data: { name: 'R1', template: 'iol', kind: 'iol', image: 'missing.bin', console: 'telnet', cpu: 1, ram: 512, serial: 0, nvram: 0, interfaces: [{ id: 0 }] } }
    const wrapper = mount(Inspector, { props: { node, templates: [], images: [] } })
    expect(wrapper.text()).toContain('missing.bin (not mapped to this template)')
    const nvram = wrapper.findAll('label').find((label) => label.text().includes('NVRAM')).find('input')
    await nvram.setValue('1024')
    expect(wrapper.emitted('update').some((entry) => entry[0].key === 'nvram' && entry[0].value === 1024)).toBe(true)
  })

  it('offers the agent NIC drivers and maps legacy aliases', () => {
    const node = {
      id: '1',
      position: { x: 0, y: 0 },
      data: {
        name: 'R1', template: 'linux', kind: 'qemu', image: '', console: 'telnet',
        cpu: 1, ram: 512, serial: 0, nic: 'virtio-net-pci', interfaces: [{ id: 0 }]
      }
    }
    const wrapper = mount(Inspector, { props: { node, templates: [], images: [] } })
    const nicSelect = wrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'vmxnet3'))
    expect(nicSelect.findAll('option').map((option) => option.element.value)).toEqual(['virtio', 'vmxnet3', 'e1000', 'rtl8139'])
    expect(nicSelect.element.value).toBe('virtio')
    expect(node.data.nic).toBe('virtio-net-pci')

    const legacy = {
      id: '2',
      position: { x: 0, y: 0 },
      data: {
        name: 'R2', template: 'linux', kind: 'qemu', image: '', console: 'telnet',
        cpu: 1, ram: 512, serial: 0, nic: 'i82559er', interfaces: [{ id: 0 }]
      }
    }
    const legacyWrapper = mount(Inspector, { props: { node: legacy, templates: [], images: [] } })
    const legacySelect = legacyWrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'vmxnet3'))
    expect(legacySelect.element.value).toBe('e1000')
    expect(legacy.data.nic).toBe('i82559er')

    const custom = { ...legacy, data: { ...legacy.data, nic: 'ne2k_pci' } }
    const customWrapper = mount(Inspector, { props: { node: custom, templates: [], images: [] } })
    const customSelect = customWrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'vmxnet3'))
    expect(customSelect.element.value).toBe('')
    expect(custom.data.nic).toBe('ne2k_pci')
  })

  it('edits a docker container reference with pulled-image suggestions', async () => {
    const templates = [{ id: 'frr', name: 'FRR Router', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } } }]
    const node = {
      id: '7',
      position: { x: 0, y: 0 },
      data: {
        name: 'FRR7', template: 'frr', kind: 'docker', image: '', iso: '', console: 'telnet',
        cpu: 1, ram: 256, serial: 0, interfaces: [{ id: 0 }]
      }
    }
    const dockerImages = [
      { reference: 'frrouting/frr:v8.4.1', id: 'sha256:a', size: '1MB', created: '' },
      { reference: 'alpine:3.20', id: 'sha256:b', size: '7.81MB', created: '' }
    ]
    const wrapper = mount(Inspector, { props: { node, templates, images: [], dockerImages } })

    const input = wrapper.find('input[list="docker-image-options"]')
    expect(input.exists()).toBe(true)
    expect(input.element.value).toBe('')
    expect(input.attributes('placeholder')).toBe('frrouting/frr:v8.4.1')
    expect(wrapper.findAll('datalist#docker-image-options option').map((option) => option.element.value))
      .toEqual(['frrouting/frr:v8.4.1', 'alpine:3.20'])
    expect(wrapper.text()).toContain('Empty uses the template default (frrouting/frr:v8.4.1)')
    expect(wrapper.text()).toContain('Pulled images are offered as you type')

    await input.setValue('alpine:3.20')
    expect(wrapper.emitted('update')).toContainEqual([{ key: 'image', value: 'alpine:3.20' }])

    const typeSelect = wrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'docker'))
    expect(typeSelect.element.value).toBe('docker')
    const consoleSelect = wrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'telnet'))
    expect(consoleSelect.findAll('option').map((option) => option.element.value)).toEqual(['telnet'])

    const labels = wrapper.findAll('label').map((label) => label.text())
    expect(labels.some((text) => text.includes('NIC driver'))).toBe(false)
    expect(labels.some((text) => text.includes('Serial ports'))).toBe(false)
    expect(labels.some((text) => text.includes('ISO'))).toBe(false)
    expect(labels.some((text) => text.includes('Startup config'))).toBe(false)
  })

  const configNode = (kind) => ({
    id: '1',
    type: 'lab',
    position: { x: 0, y: 0 },
    data: {
      id: '1', name: 'R1', template: kind, kind, image: '', console: 'telnet',
      cpu: 1, ram: 512, serial: 0,
      config: 'hostname R1\ninterface Ethernet0/0',
      interfaces: [{ id: 0 }]
    }
  })
  const configField = (wrapper) => wrapper.findAll('label').find((label) => label.find('textarea').exists())

  it('labels an IOL config as applied on first boot and keeps its IOL placeholder', () => {
    const node = configNode('iol')
    const wrapper = mount(Inspector, { props: { node, templates: [], images: [] } })
    const field = configField(wrapper)

    expect(field.text()).toContain('(IOL')
    expect(field.text()).toContain('applied on first boot')
    expect(field.find('textarea').attributes('placeholder')).toBe('hostname R1\ninterface Ethernet0/0')
    // The label is copy only: the stored text must survive unchanged.
    expect(field.find('textarea').element.value).toBe('hostname R1\ninterface Ethernet0/0')
    expect(node.data.config).toBe('hostname R1\ninterface Ethernet0/0')
    wrapper.unmount()
  })

  it('labels a QEMU config as stored but not applied by the engine', () => {
    const node = configNode('qemu')
    const wrapper = mount(Inspector, { props: { node, templates: [], images: [] } })
    const field = configField(wrapper)

    expect(field.text()).toContain('not applied')
    expect(field.text()).not.toContain('IOL')
    expect(field.find('textarea').attributes('placeholder')).toContain('Stored with the lab')
    // Non-IOL stored configs stay editable and exportable, never rewritten.
    expect(field.find('textarea').element.value).toBe('hostname R1\ninterface Ethernet0/0')
    expect(node.data.config).toBe('hostname R1\ninterface Ethernet0/0')
    wrapper.unmount()
  })

  it('hides the config field entirely for a Docker node', () => {
    const wrapper = mount(Inspector, { props: { node: configNode('docker'), templates: [], images: [] } })

    expect(configField(wrapper)).toBeUndefined()
    expect(wrapper.find('textarea').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Startup config')
    expect(wrapper.text()).not.toContain('Stored config')
    expect(wrapper.text()).not.toContain('VPCS does not consume')
    wrapper.unmount()
  })

  it('names and titles the Config action as a download of stored text', async () => {
    const node = configNode('qemu')
    const wrapper = mount(Inspector, { props: { node, templates: [], images: [] } })
    const button = wrapper.find('button[aria-label="Download config"]')

    expect(button.exists()).toBe(true)
    expect(button.text()).toBe('Download config')
    expect(button.attributes('title')).toContain('Download')
    expect(wrapper.findAll('button').some((item) => item.text() === 'Config')).toBe(false)

    await button.trigger('click')
    expect(wrapper.emitted('config')).toEqual([[node]])
    wrapper.unmount()
  })

  it('hints that VPCS does not consume a startup config while keeping the field editable', () => {
    const wrapper = mount(Inspector, { props: { node: configNode('vpcs'), templates: [], images: [] } })

    expect(wrapper.text()).toContain('VPCS does not consume a startup config.')
    const field = configField(wrapper)
    expect(field.text()).toContain('not applied')
    expect(field.find('textarea').element.value).toBe('hostname R1\ninterface Ethernet0/0')
    wrapper.unmount()
  })

  it('shows only a read-only inherited image when the caller may not override Docker images', () => {
    const templates = [{ id: 'frr', name: 'FRR Router', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } } }]
    const node = {
      id: '7',
      position: { x: 0, y: 0 },
      data: {
        name: 'FRR7', template: 'frr', kind: 'docker', image: '', iso: '', console: 'telnet',
        cpu: 1, ram: 256, serial: 0, interfaces: [{ id: 0 }]
      }
    }
    const wrapper = mount(Inspector, {
      props: {
        node,
        templates,
        images: [],
        dockerImages: [{ reference: 'frrouting/frr:v8.4.1' }],
        dockerImageEditable: false,
        dockerImageSuggestions: false
      }
    })

    expect(wrapper.find('input[list="docker-image-options"]').exists()).toBe(false)
    expect(wrapper.find('datalist#docker-image-options').exists()).toBe(false)
    expect(wrapper.get('[data-test="docker-image-value"]').text()).toBe('frrouting/frr:v8.4.1')
    expect(wrapper.text()).toContain('Custom images require an administrator-created/configured template.')
    expect(wrapper.text()).not.toContain('Pulled images are offered')
    expect(wrapper.emitted('update')).toBeUndefined()
  })

  it('falls back to a generic container placeholder without a template image', () => {
    const node = {
      id: '8',
      position: { x: 0, y: 0 },
      data: { name: 'C8', template: 'custom', kind: 'docker', image: '', console: 'telnet', cpu: 1, ram: 128, serial: 0, interfaces: [{ id: 0 }] }
    }
    const wrapper = mount(Inspector, { props: { node, templates: [{ id: 'custom', name: 'Custom', kind: 'docker' }], images: [] } })

    expect(wrapper.find('input[list="docker-image-options"]').attributes('placeholder')).toBe('e.g. frrouting/frr:v8.4.1')
    expect(wrapper.text()).toContain('No container image set — enter a container reference. Pulled images are offered as you type.')
    expect(wrapper.text()).not.toContain('Empty uses the template default')
    expect(wrapper.findAll('datalist#docker-image-options option')).toHaveLength(0)
  })

  it('keeps a stored vnc console visible on a docker node', async () => {
    const node = {
      id: '9',
      position: { x: 0, y: 0 },
      data: { name: 'D9', template: 'frr', kind: 'docker', image: '', console: 'vnc', cpu: 1, ram: 128, serial: 0, interfaces: [{ id: 0 }] }
    }
    const templates = [{ id: 'frr', name: 'FRR Router', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } } }]
    const wrapper = mount(Inspector, { props: { node, templates, images: [] } })

    const consoleSelect = wrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'telnet'))
    expect(consoleSelect.findAll('option').map((option) => option.element.value)).toEqual(['telnet', 'vnc'])
    expect(consoleSelect.element.value).toBe('vnc')
    expect(consoleSelect.text()).toContain('vnc (docker uses telnet)')
    expect(node.data.console).toBe('vnc')

    await consoleSelect.setValue('telnet')
    expect(wrapper.emitted('update')).toContainEqual([{ key: 'console', value: 'telnet' }])
  })

  it('emits updates and actions', async () => {
    const node = { id: '1', position: { x: 0, y: 0 }, data: { name: 'R1', template: 'linux', kind: 'qemu', image: '', console: 'telnet', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] } }
    const wrapper = mount(Inspector, {
      props: { node, templates: [{ id: 'linux', name: 'Linux' }, { id: 'vpcs', name: 'VPCS' }] }
    })
    await wrapper.findAll('input')[0].setValue('R2')
    expect(wrapper.emitted('update')[0][0]).toEqual({ key: 'name', value: 'R2' })
    const nic = wrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'e1000'))
    await nic.setValue('virtio')
    expect(wrapper.emitted('update').some((entry) => entry[0].key === 'nic' && entry[0].value === 'virtio')).toBe(true)
    const template = wrapper.findAll('select').find((select) => select.findAll('option').some((option) => option.element.value === 'vpcs'))
    await template.setValue('vpcs')
    expect(wrapper.emitted('template')[0][0]).toBe('vpcs')
    const consoleButton = wrapper.findAll('button').find((button) => button.text() === 'Console')
    const deleteButton = wrapper.findAll('button').find((button) => button.text() === 'Delete')
    await consoleButton.trigger('click')
    expect(wrapper.emitted('console')).toBeTruthy()
    await deleteButton.trigger('click')
    expect(wrapper.emitted('delete')).toBeTruthy()
  })

  const ramNode = (kind = 'qemu', type = 'lab') => ({
    id: '1', type, position: { x: 0, y: 0 },
    data: { id: '1', name: 'R1', template: 'linux', kind, image: '', console: 'telnet', cpu: 1, ram: 512, serial: 0, interfaces: [{ id: 0 }] }
  })
  const ramInput = (wrapper) => wrapper.findAll('label').find((label) => label.text().includes('RAM (MiB)')).find('input')

  it('exposes the agent RAM bounds and validates only on committed changes', async () => {
    const wrapper = mount(Inspector, { props: { node: ramNode() } })
    let input = ramInput(wrapper)
    expect(input.attributes('min')).toBe('64')
    expect(input.attributes('max')).toBe('131072')
    expect(input.attributes('aria-invalid')).toBe('false')

    // An intermediate keystroke is a draft, never an autosaved update.
    // (setValue triggers change in VTU, so drive the input event directly.)
    input.element.value = '1024'
    await input.trigger('input')
    expect(wrapper.emitted('update')).toBeUndefined()
    await input.trigger('change')
    expect(wrapper.emitted('update')).toContainEqual([{ key: 'ram', value: 1024 }])
    expect(wrapper.emitted('ram-valid')).toBeTruthy()
    expect(input.attributes('aria-invalid')).toBe('false')
    wrapper.unmount()

    const dynamips = mount(Inspector, { props: { node: ramNode('dynamips') } })
    expect(ramInput(dynamips).attributes('max')).toBe('8192')
    dynamips.unmount()
  })

  it('rejects zero, negative, fractional, too small and too large RAM without rewriting the draft', async () => {
    const wrapper = mount(Inspector, { props: { node: ramNode() } })
    const input = ramInput(wrapper)
    for (const [value, expected] of [
      ['0', /between 64 and 131072/],
      ['-5', /whole number/],
      ['1.5', /whole number/],
      ['63', /between 64 and 131072/],
      ['131073', /between 64 and 131072/]
    ]) {
      await input.setValue(value)
      await input.trigger('change')
      expect(wrapper.emitted('update')).toBeUndefined()
      expect(input.element.value).toBe(value)
      expect(input.attributes('aria-invalid')).toBe('true')
      expect(wrapper.find('.field-error').text()).toMatch(expected)
      expect(wrapper.emitted('ram-invalid')).toBeTruthy()
    }
    wrapper.unmount()

    const dynamips = mount(Inspector, { props: { node: ramNode('dynamips') } })
    await ramInput(dynamips).setValue('8193')
    await ramInput(dynamips).trigger('change')
    expect(dynamips.find('.field-error').text()).toMatch(/between 64 and 8192/)
    expect(dynamips.emitted('update')).toBeUndefined()
    dynamips.unmount()
  })

  it('shows a server-side RAM error inline and hides engine resources for text/picture objects', async () => {
    const wrapper = mount(Inspector, { props: { node: ramNode(), ramError: 'ram must be between 64 and 131072 MiB.' } })
    expect(ramInput(wrapper).attributes('aria-invalid')).toBe('true')
    expect(wrapper.find('.field-error').text()).toContain('ram must be between 64 and 131072')
    wrapper.unmount()

    const text = mount(Inspector, { props: { node: ramNode('qemu', 'text') } })
    expect(text.find('details[data-section="resources"]').exists()).toBe(false)
    expect(text.findAll('label').some((label) => label.text().includes('RAM (MiB)'))).toBe(false)
    expect(text.findAll('label').some((label) => label.text().includes('CPU'))).toBe(false)
    expect(text.text()).not.toContain('CPU')
    expect(text.emitted('ram-invalid')).toBeUndefined()
    text.unmount()
  })
})

describe('LabsView responsive table wrappers', () => {
  const mountLabsView = async () => {
    const localRouter = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/labs', name: 'labs', component: { template: '<div />' } },
        { path: '/labs/:id', name: 'editor', component: { template: '<div />' } }
      ]
    })
    await localRouter.push('/labs')
    await localRouter.isReady()
    const wrapper = mount(LabsView, {
      global: {
        plugins: [localRouter],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    await flushPromises()
    return wrapper
  }

  it('puts both the lab table and the trash table in horizontal scroll wrappers', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.labs.mockResolvedValue({ data: [
      { id: '1', name: 'Lab A', owner: 'user1', path: 'a.unl', revision: 1, nodes: 1, running: false }
    ] })
    api.trash.mockResolvedValue({ data: [
      { id: 't1', trash_token: 't1', name: 'Trashed A', deleted_at: 1, expires_at: 2 }
    ] })
    const wrapper = await mountLabsView()

    expect(wrapper.findAll('.table-scroll')).toHaveLength(1)
    expect(wrapper.find('.table-scroll > table.lab-table tbody tr').text()).toContain('Lab A')
    expect(wrapper.find('p.empty[role="status"]').exists()).toBe(false)

    const trashButton = wrapper.findAll('button').find((button) => button.text().startsWith('Trash ('))
    await trashButton.trigger('click')
    await flushPromises()

    expect(wrapper.findAll('.table-scroll')).toHaveLength(2)
    expect(wrapper.find('.trash > .table-scroll > table.lab-table').exists()).toBe(true)
    expect(wrapper.find('.trash > .table-scroll tbody').text()).toContain('Trashed A')
    expect(wrapper.find('.trash p.empty[role="status"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps the loading paragraphs outside the wrappers until both tables resolve', async () => {
    let resolveLabs
    let resolveTrash
    api.labs.mockReturnValue(new Promise((resolve) => { resolveLabs = resolve }))
    api.trash.mockReturnValue(new Promise((resolve) => { resolveTrash = resolve }))
    const wrapper = await mountLabsView()

    expect(wrapper.find('p.empty[role="status"]').text()).toContain('Loading labs…')
    expect(wrapper.find('.table-scroll').exists()).toBe(false)

    resolveLabs({ data: [] })
    await flushPromises()
    expect(wrapper.findAll('.table-scroll')).toHaveLength(1)
    expect(wrapper.text()).not.toContain('Loading labs…')

    const trashButton = wrapper.findAll('button').find((button) => button.text().startsWith('Trash ('))
    await trashButton.trigger('click')
    await flushPromises()
    expect(wrapper.find('.trash p.empty[role="status"]').text()).toContain('Loading trash…')
    expect(wrapper.find('.trash .table-scroll').exists()).toBe(false)

    resolveTrash({ data: [] })
    await flushPromises()
    expect(wrapper.find('.trash .table-scroll > table.lab-table').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('Loading trash…')
    wrapper.unmount()
  })
})

describe('ToastHost', () => {
  it('renders and dismisses notifications', async () => {
    for (const item of [...toasts]) dismiss(item.id)
    const id = notify('success', 'Saved', 0)
    const wrapper = mount(ToastHost)
    expect(wrapper.text()).toContain('Saved')
    await wrapper.find('button').trigger('click')
    expect(toasts.find((item) => item.id === id)).toBeUndefined()
  })
})

describe('ImagesView', () => {
  it('shows the adopt action only to admins', async () => {
    const wrapper = mount(ImagesView)
    await flushPromises()
    expect(wrapper.text()).not.toContain('Adopt images')

    session.user = { username: 'admin', role: 'admin' }
    await wrapper.vm.$nextTick()
    expect(wrapper.text()).toContain('Adopt images')
    wrapper.unmount()
  })

  it('keeps the catalogue readable but hides every mutation from editors', async () => {
    session.user = { username: 'editor', role: 'editor' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', template: 'csr1000v', path: '/var/lib/teralab/images/qemu/base.qcow2', created_at: 0 }]
    })
    const wrapper = mount(ImagesView)
    await flushPromises()

    expect(wrapper.find('form.upload').exists()).toBe(false)
    expect(wrapper.text()).toContain('read-only for your account')
    expect(wrapper.text()).not.toContain('Adopt images')
    const buttons = wrapper.findAll('tbody button').map((button) => button.text())
    expect(buttons).not.toContain('Rename')
    expect(buttons).not.toContain('Delete')
    expect(buttons).not.toContain('Unlink')
    expect(wrapper.find('tbody tr select').exists()).toBe(false)
    expect(wrapper.find('tbody tr').text()).toContain('base')
    expect(wrapper.find('tbody tr').text()).toContain('csr1000v')
    expect(api.images).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('hides absolute path rows from non-admins while keeping portable image details', async () => {
    session.user = { username: 'editor', role: 'editor' }
    api.images.mockResolvedValue({ data: [{
      id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', format: 'qcow2',
      size: 1024, template: 'csr1000v', sha256: 'abcdef1234567890',
      path: '/var/lib/teralab/images/qemu/base.qcow2',
      backing_file: '/srv/images/backing.qcow2', created_at: 0
    }] })
    const wrapper = mount(ImagesView)
    await flushPromises()

    expect(wrapper.find('[data-test="image-path"]').exists()).toBe(false)
    expect(wrapper.find('tbody tr').text()).not.toContain('/var/lib/teralab')
    await wrapper.findAll('tbody button').find((button) => button.text() === 'Details').trigger('click')
    await flushPromises()

    const dialog = wrapper.get('[role="dialog"]')
    expect(dialog.find('[data-test="image-detail-path-label"]').exists()).toBe(false)
    expect(dialog.find('[data-test="image-detail-backing-label"]').exists()).toBe(false)
    expect(dialog.text()).not.toContain('/var/lib/teralab')
    expect(dialog.text()).not.toContain('/srv/images')
    expect(dialog.text()).toContain('base.qcow2')
    expect(dialog.text()).toContain('csr1000v')
    expect(dialog.text()).toContain('qcow2')
    expect(dialog.text()).toContain('abcdef123456')
    wrapper.unmount()
  })

  it('shows path and backing-file rows to admins', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({ data: [{
      id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', format: 'qcow2',
      size: 1024, template: 'csr1000v', sha256: 'abcdef1234567890',
      path: '/var/lib/teralab/images/qemu/base.qcow2',
      backing_file: '/srv/images/backing.qcow2', created_at: 0
    }] })
    const wrapper = mount(ImagesView)
    await flushPromises()

    expect(wrapper.get('[data-test="image-path"]').text()).toBe('/var/lib/teralab/images/qemu/base.qcow2')
    await wrapper.findAll('tbody button').find((button) => button.text() === 'Details').trigger('click')
    await flushPromises()

    const dialog = wrapper.get('[role="dialog"]')
    expect(dialog.get('[data-test="image-detail-path"]').text()).toBe('/var/lib/teralab/images/qemu/base.qcow2')
    expect(dialog.get('[data-test="image-detail-backing"]').text()).toBe('/srv/images/backing.qcow2')
    expect(dialog.text()).toContain('base.qcow2')
    wrapper.unmount()
  })

  it('shows the API 403 message when an editor forces a rename', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', path: '/var/lib/teralab/images/qemu/base.qcow2', created_at: 0 }]
    })
    api.renameImage.mockRejectedValue(new Error('Administrator role required.'))
    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.findAll('button').find((button) => button.text() === 'Rename').trigger('click')
    session.user = { username: 'editor', role: 'editor' }
    await wrapper.vm.$nextTick()
    await wrapper.find('input[aria-label="Display name"]').setValue('forced')
    await wrapper.find('.rename-modal form').trigger('submit')
    await flushPromises()

    expect(api.renameImage).toHaveBeenCalledWith('img1', 'forced')
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('Administrator role required.'))).toBe(true)
    wrapper.unmount()
  })

  it('marks linked images and labels their delete action Unlink', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [
        { id: '1', name: 'hda.qcow2', kind: 'qemu', path: '/var/lib/teralab/images/qemu/a/hda.qcow2', external: 1, created_at: 0 },
        { id: '2', name: 'base.qcow2', kind: 'qemu', path: '/var/lib/teralab/images/qemu/b/base.qcow2', external: 0, created_at: 0 }
      ]
    })
    const wrapper = mount(ImagesView)
    await flushPromises()

    const rows = wrapper.findAll('tbody tr')
    const linked = rows[0]
    expect(linked.find('.badge.linked').exists()).toBe(true)
    expect(linked.find('.badge.linked').attributes('title')).toBe('linked from the legacy addons tree; no copy in the store')
    expect(linked.findAll('button').some((button) => button.text() === 'Unlink')).toBe(true)
    expect(linked.findAll('button').some((button) => button.text() === 'Delete')).toBe(false)

    const internal = rows[1]
    expect(internal.find('.badge.linked').exists()).toBe(false)
    expect(internal.findAll('button').some((button) => button.text() === 'Delete')).toBe(true)
    wrapper.unmount()
  })

  it('scans legacy addons and imports the selected new rows', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.importLegacyImages
      .mockResolvedValueOnce({
        data: {
          root: '/opt/unetlab/addons',
          dry_run: true,
          entries: [
            { path: 'qemu/csr1000vng/hda.qcow2', kind: 'qemu', size: 2048, reference: 'csr1000vng', template: 'csr1000v', template_suggestion: 'csr1000v', status: 'new', warnings: [], error: null },
            { path: 'qemu/legacy/hda.qcow2', kind: 'qemu', size: 1024, reference: 'legacy', template: null, template_suggestion: '', status: 'existing', warnings: [], error: null }
          ],
          warnings: [],
          summary: { new: 1, existing: 1, duplicate: 0, unreadable: 0, skipped: 0 }
        }
      })
      .mockResolvedValueOnce({
        data: {
          root: '/opt/unetlab/addons',
          dry_run: false,
          results: [{ path: 'qemu/csr1000vng/hda.qcow2', status: 'imported', image: { id: 'img1' }, error: null }],
          summary: { imported: 1, duplicate: 0, skipped: 0, failed: 0 }
        }
      })

    const wrapper = mount(ImagesView)
    await flushPromises()
    await wrapper.findAll('button').find((button) => button.text().startsWith('Adopt images')).trigger('click')
    await wrapper.findAll('button').find((button) => button.text() === 'Scan').trigger('click')
    await flushPromises()

    expect(api.importLegacyImages).toHaveBeenCalledWith({ root: '/opt/unetlab/addons', dry_run: true })
    expect(wrapper.findAll('.adopt-table tbody tr')).toHaveLength(2)
    expect(wrapper.find('input[aria-label="Select all new images"]').element.checked).toBe(true)
    expect(wrapper.find('input[aria-label="Include qemu/legacy/hda.qcow2"]').element.disabled).toBe(true)
    expect(wrapper.find('select[aria-label="Template for qemu/csr1000vng/hda.qcow2"]').element.value).toBe('csr1000v')

    await wrapper.findAll('button').find((button) => button.text() === 'Import 1').trigger('click')
    await flushPromises()

    expect(api.importLegacyImages).toHaveBeenLastCalledWith({
      root: '/opt/unetlab/addons',
      dry_run: false,
      files: ['qemu/csr1000vng/hda.qcow2'],
      templates: { 'qemu/csr1000vng/hda.qcow2': 'csr1000v' }
    })
    expect(wrapper.text()).toContain('1 imported · 0 duplicate · 0 skipped · 0 failed')
    expect(wrapper.find('.adopt-results .badge.status-imported').exists()).toBe(true)
    wrapper.unmount()
  })

  it('renames an image from one dialog with name and reference', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', path: '/var/lib/teralab/images/qemu/base.qcow2', created_at: 0 }]
    })
    api.renameImage.mockResolvedValue({ data: { id: 'img1' } })
    api.setImageReference.mockResolvedValue({ data: { id: 'img1' } })
    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.findAll('button').find((button) => button.text() === 'Rename').trigger('click')
    expect(wrapper.find('.rename-modal').exists()).toBe(true)
    expect(wrapper.find('input[aria-label="Display name"]').element.value).toBe('base')
    expect(wrapper.find('input[aria-label="Reference"]').element.value).toBe('base.qcow2')

    await wrapper.find('input[aria-label="Display name"]').setValue('Base image')
    await wrapper.find('input[aria-label="Reference"]').setValue('base-v2.qcow2')
    await wrapper.find('.rename-modal form').trigger('submit')
    await flushPromises()

    expect(api.renameImage).toHaveBeenCalledTimes(1)
    expect(api.renameImage).toHaveBeenCalledWith('img1', 'Base image')
    expect(api.setImageReference).toHaveBeenCalledTimes(1)
    expect(api.setImageReference).toHaveBeenCalledWith('img1', 'base-v2.qcow2')
    expect(wrapper.find('.rename-modal').exists()).toBe(false)
    expect(api.images).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('only sends the fields that changed', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', created_at: 0 }]
    })
    api.setImageReference.mockResolvedValue({ data: { id: 'img1' } })
    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.findAll('button').find((button) => button.text() === 'Rename').trigger('click')
    await wrapper.find('input[aria-label="Reference"]').setValue('base-v2.qcow2')
    await wrapper.find('.rename-modal form').trigger('submit')
    await flushPromises()

    expect(api.renameImage).not.toHaveBeenCalled()
    expect(api.setImageReference).toHaveBeenCalledWith('img1', 'base-v2.qcow2')
    wrapper.unmount()
  })

  it('closes without calling the API when nothing changed', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', created_at: 0 }]
    })
    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.findAll('button').find((button) => button.text() === 'Rename').trigger('click')
    await wrapper.find('.rename-modal form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('.rename-modal').exists()).toBe(false)
    expect(api.renameImage).not.toHaveBeenCalled()
    expect(api.setImageReference).not.toHaveBeenCalled()
    expect(api.images).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('validates both rename fields inline', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', created_at: 0 }]
    })
    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.findAll('button').find((button) => button.text() === 'Rename').trigger('click')
    const display = wrapper.find('input[aria-label="Display name"]')
    const reference = wrapper.find('input[aria-label="Reference"]')
    await display.setValue('   ')
    expect(wrapper.text()).toContain('Display name is required.')
    expect(wrapper.find('.rename-modal button[type="submit"]').element.disabled).toBe(true)

    await display.setValue('é'.repeat(65))
    expect(wrapper.text()).toContain('Display name must be 128 characters or fewer.')
    expect(wrapper.find('.rename-modal button[type="submit"]').element.disabled).toBe(true)

    await display.setValue('Base')
    await reference.setValue('paths/are/not/portable')
    expect(wrapper.text()).toContain('Reference must be a single name, without slashes.')
    expect(wrapper.find('.rename-modal button[type="submit"]').element.disabled).toBe(true)

    await reference.setValue('two words')
    expect(wrapper.text()).toContain('Reference cannot contain spaces.')
    expect(wrapper.find('.rename-modal button[type="submit"]').element.disabled).toBe(true)

    await reference.setValue('é'.repeat(65))
    expect(wrapper.text()).toContain('Reference must be 128 characters or fewer.')
    expect(wrapper.find('.rename-modal button[type="submit"]').element.disabled).toBe(true)

    await reference.setValue('base-v2.qcow2')
    expect(wrapper.find('.rename-modal button[type="submit"]').element.disabled).toBe(false)
    wrapper.unmount()
  })

  it('keeps the dialog open and refreshes when the reference fails after the name', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.images.mockResolvedValue({
      data: [{ id: 'img1', name: 'base', reference: 'base.qcow2', kind: 'qemu', created_at: 0 }]
    })
    api.renameImage.mockResolvedValue({ data: { id: 'img1' } })
    api.setImageReference.mockRejectedValue(new Error('Another image already uses that reference.'))
    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.findAll('button').find((button) => button.text() === 'Rename').trigger('click')
    await wrapper.find('input[aria-label="Display name"]').setValue('Base image')
    await wrapper.find('input[aria-label="Reference"]').setValue('taken.qcow2')
    await wrapper.find('.rename-modal form').trigger('submit')
    await flushPromises()

    expect(api.renameImage).toHaveBeenCalledWith('img1', 'Base image')
    expect(api.setImageReference).toHaveBeenCalledWith('img1', 'taken.qcow2')
    expect(wrapper.find('.rename-modal').exists()).toBe(true)
    expect(wrapper.find('input[aria-label="Reference"]').element.value).toBe('taken.qcow2')
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('Another image already uses that reference.'))).toBe(true)
    expect(api.images).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  const submitUpload = async (wrapper) => {
    const input = wrapper.find('form.upload input[type="file"]')
    const file = new File(['image'], 'base.qcow2', { type: 'application/octet-stream' })
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    await wrapper.find('form.upload').trigger('submit')
    await flushPromises()
  }

  it('maps an uploaded image to the chosen template', async () => {
    session.user = { username: 'admin', role: 'admin' }
    api.templates.mockResolvedValue({
      data: [
        { id: 'csr1000v', name: 'CSR1000V', kind: 'qemu' },
        { id: 'iol', name: 'Cisco IOL', kind: 'iol' }
      ]
    })
    uploadImageWithProgress.mockResolvedValue({ data: { id: 'img-new', name: 'base' } })
    api.mapImageTemplate.mockResolvedValue({ status: 'success' })

    const wrapper = mount(ImagesView)
    await flushPromises()

    const templateSelect = wrapper.find('select[aria-label="Upload template"]')
    expect(templateSelect.exists()).toBe(true)
    expect(templateSelect.findAll('option').map((option) => option.element.value)).toEqual(['', 'csr1000v'])
    await templateSelect.setValue('csr1000v')
    await submitUpload(wrapper)

    expect(uploadImageWithProgress).toHaveBeenCalledTimes(1)
    expect(api.mapImageTemplate).toHaveBeenCalledWith('img-new', 'csr1000v')
    expect(toasts.some((toast) => toast.kind === 'success' && toast.message === 'Image uploaded and mapped to csr1000v')).toBe(true)
    expect(wrapper.find('select[aria-label="Upload template"]').element.value).toBe('')

    await wrapper.find('select[aria-label="Image kind"]').setValue('iso')
    expect(wrapper.find('select[aria-label="Upload template"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps the uploaded image when the template mapping fails', async () => {
    session.user = { username: 'admin', role: 'admin' }
    uploadImageWithProgress.mockResolvedValue({ data: { id: 'img-new', name: 'base' } })
    api.mapImageTemplate.mockRejectedValue(new Error('template not found'))

    const wrapper = mount(ImagesView)
    await flushPromises()

    await wrapper.find('select[aria-label="Upload template"]').setValue('csr1000v')
    await submitUpload(wrapper)

    expect(api.mapImageTemplate).toHaveBeenCalledWith('img-new', 'csr1000v')
    expect(toasts.some((toast) => toast.kind === 'warning'
      && toast.message === 'Image uploaded but the template mapping failed: template not found')).toBe(true)
    expect(wrapper.find('p.error[role="alert"]').exists()).toBe(false)
    expect(api.images).toHaveBeenCalledTimes(2)
    expect(wrapper.find('select[aria-label="Upload template"]').element.value).toBe('')
    wrapper.unmount()
  })
})

describe('TemplatesView', () => {
  const templateFixture = (overrides = {}) => ({
    id: 'linux',
    name: 'Linux',
    kind: 'qemu',
    source: 'builtin',
    icon: 'Router.png',
    defaults: {},
    options: {},
    yaml: 'id: linux\nkind: qemu\n',
    ...overrides
  })

  const openTemplate = async (wrapper) => {
    await wrapper.find('.palette li').trigger('click')
    await flushPromises()
  }

  it('hides template mutations and keeps the YAML readable for editors', async () => {
    session.user = { username: 'editor', role: 'editor' }
    const template = templateFixture()
    api.templates.mockResolvedValue({ data: [template] })
    api.template.mockResolvedValue({ data: template })
    const wrapper = mount(TemplatesView)
    await flushPromises()

    expect(wrapper.text()).toContain('read-only for your account')
    expect(wrapper.find('input[type="file"]').exists()).toBe(false)
    await openTemplate(wrapper)

    const buttons = wrapper.findAll('.template-editor button').map((button) => button.text())
    expect(buttons).toContain('Export')
    expect(buttons).not.toContain('Duplicate')
    expect(buttons).not.toContain('Save')
    expect(buttons).not.toContain('Delete')
    expect(wrapper.find('textarea').attributes('readonly')).toBeDefined()
    expect(wrapper.find('.template-icon img').attributes('src')).toBe('/images/icons/Router.png')
    wrapper.unmount()
  })

  it('offers import, duplicate, delete and save to admins', async () => {
    session.user = { username: 'admin', role: 'admin' }
    const template = templateFixture({ id: 'custom-x', source: 'custom' })
    api.templates.mockResolvedValue({ data: [template] })
    api.template.mockResolvedValue({ data: template })
    const wrapper = mount(TemplatesView)
    await flushPromises()

    expect(wrapper.find('input[type="file"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('read-only')
    await openTemplate(wrapper)

    const buttons = wrapper.findAll('.template-editor button').map((button) => button.text())
    expect(buttons).toContain('Duplicate')
    expect(buttons).toContain('Delete')
    expect(buttons).toContain('Save')
    expect(wrapper.find('textarea').attributes('readonly')).toBeUndefined()
    wrapper.unmount()
  })

  it('does not build an icon URL from an unsafe template value', async () => {
    session.user = { username: 'admin', role: 'admin' }
    const template = templateFixture({ icon: '../../about.php' })
    api.templates.mockResolvedValue({ data: [template] })
    api.template.mockResolvedValue({ data: template })
    const wrapper = mount(TemplatesView)
    await flushPromises()
    await openTemplate(wrapper)

    expect(wrapper.find('.template-icon img').exists()).toBe(false)
    expect(wrapper.find('.template-icon span').text()).toBe('../../about.php')
    wrapper.unmount()
  })

  it('surfaces the API 403 when an editor forces a template save', async () => {
    session.user = { username: 'editor', role: 'editor' }
    const template = templateFixture()
    api.templates.mockResolvedValue({ data: [template] })
    api.template.mockResolvedValue({ data: template })
    api.saveTemplate.mockRejectedValue(new Error('Administrator role required.'))
    const wrapper = mount(TemplatesView)
    await flushPromises()
    await openTemplate(wrapper)

    await wrapper.vm.saveTemplate()
    await flushPromises()

    expect(api.saveTemplate).toHaveBeenCalledWith('linux', 'id: linux\nkind: qemu\n')
    expect(wrapper.find('p.error[role="alert"]').text()).toContain('Administrator role required.')
    wrapper.unmount()
  })

  it('shows a no-results row for an unmatched filter and restores rows when it is cleared', async () => {
    api.templates.mockResolvedValue({
      data: [templateFixture(), templateFixture({ id: 'linux-2', name: 'Linux 2' })]
    })
    const wrapper = mount(TemplatesView)
    await flushPromises()
    expect(wrapper.findAll('.palette li')).toHaveLength(2)

    const filter = wrapper.find('input[aria-label="Filter templates"]')
    await filter.setValue('zzzz')
    const noResults = wrapper.find('.palette li.empty')
    expect(noResults.exists()).toBe(true)
    expect(noResults.attributes('role')).toBe('status')
    expect(noResults.text()).toBe('No templates match “zzzz”.')
    expect(wrapper.findAll('.palette li')).toHaveLength(1)

    await filter.setValue('')
    expect(wrapper.findAll('.palette li')).toHaveLength(2)
    expect(wrapper.find('.palette li.empty').exists()).toBe(false)
    wrapper.unmount()
  })

  it('does not report no results for a catalogue that is still loading', async () => {
    let resolveTemplates
    api.templates.mockReturnValue(new Promise((resolve) => { resolveTemplates = resolve }))
    const wrapper = mount(TemplatesView)
    await flushPromises()

    expect(wrapper.text()).toContain('Loading templates…')
    expect(wrapper.text()).not.toContain('No templates match')
    expect(wrapper.findAll('.palette li')).toHaveLength(0)

    resolveTemplates({ data: [templateFixture()] })
    await flushPromises()
    expect(wrapper.findAll('.palette li')).toHaveLength(1)
    wrapper.unmount()
  })
})

function aiSettingsFixture() {
  return {
    ai_enabled: true,
    mcp_enabled: true,
    configured: { mcp_token: false, provider_api_key: false },
    settings: {
      mcp_server: 'builtin',
      mcp_server_url: '/mcp',
      mcp_server_approved: true,
      provider: 'local',
      model: 'test-model',
      endpoint: 'https://model.example.test/v1',
      provider_endpoint_approved: true,
      updated_at: 1
    },
    providers: [
      { id: 'local', label: 'Local test model', url: 'https://model.example.test/v1', models: ['test-model'] }
    ],
    mcp_servers: [{ id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true }],
    starter_actions: [],
    context_notice: 'Only saved lab data is sent; node configurations, console output and secrets are excluded.'
  }
}

const settingsFixture = () => ({
  timezone: 'UTC',
  console_default: 'telnet',
  session_ttl: 3600,
  max_upload_bytes: 33554432,
  demo_enabled: 1,
  demo_landing: 'demo',
  demo_max_guests: 25,
  demo_guest_ttl_hours: 12,
  demo_guest_idle_hours: 2,
  demo_max_nodes_per_lab: 4,
  demo_allowed_templates: 'vpcs,linux',
  demo_max_ram_per_node: 768,
  demo_memory_floor_mb: 4096,
  demo_idle_wipe_minutes: 60,
  demo_sweep_interval: 120,
  turnstile_enabled: 1,
  turnstile_site_key: 'site-key',
  turnstile_hostname: 'labs.example.test',
  turnstile_secret_key: 'configured-secret'
})

const usersFixture = () => [
  {
    id: 'user1', username: 'admin', email: 'admin@example.test', name: 'Ada Admin', role: 'admin',
    expiration: -1, created_at: 1700000000, updated_at: 1700000000,
    session_count: 2, last_seen_at: 1700000500, lab_count: 1
  },
  {
    id: 'user2', username: 'editor', email: 'editor@example.test', name: '', role: 'editor',
    expiration: 1800000000, created_at: 1700000000, updated_at: 1700000000,
    session_count: 0, last_seen_at: null, lab_count: 2
  },
  {
    id: 'user3', username: 'viewer', email: '', name: 'Vera Viewer', role: 'user',
    expiration: -1, created_at: 1700000000, updated_at: 1700000000,
    session_count: 0, last_seen_at: null, lab_count: 0
  }
]

// Mirror the view's rule: a date-only value expires at 23:59:59 local time.
const endOfDayUnix = (value) => Math.floor(new Date(`${value}T23:59:59`).getTime() / 1000)

const dateInputValue = (unix) => {
  const when = new Date(unix * 1000)
  const pad = (part) => String(part).padStart(2, '0')
  return `${when.getFullYear()}-${pad(when.getMonth() + 1)}-${pad(when.getDate())}`
}

function systemTestRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/system', name: 'system', component: { template: '<div />' } }]
  })
}

async function mountSystemApp() {
  const router = systemTestRouter()
  await router.push('/system')
  await router.isReady()
  const wrapper = mount(SystemView, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

async function openSystemTab(wrapper, name) {
  const tab = wrapper.findAll('[role="tab"]').find((candidate) => candidate.text() === name)
  await tab.trigger('click')
  await flushPromises()
}

async function mountSystemView() {
  const wrapper = await mountSystemApp()
  await openSystemTab(wrapper, 'Users')
  return wrapper
}

async function mountSystemDemoView() {
  const wrapper = await mountSystemApp()
  await openSystemTab(wrapper, 'Demo')
  return wrapper
}

function rowButton(wrapper, username, label) {
  return wrapper.find(`tr[data-user="${username}"]`).findAll('button').find((button) => button.text() === label)
}

describe('SystemView users', () => {
  beforeEach(() => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockResolvedValue({
      data: { load1: 0.1, load5: 0.1, load15: 0.1, cpu_usage_percent: 5, disk_free_bytes: 1, disk_total_bytes: 2, nodes: [], engines: [], interfaces: [] }
    })
    api.settings.mockResolvedValue({ data: settingsFixture() })
    api.logs.mockResolvedValue({ data: { lines: [] } })
    api.tokens.mockResolvedValue({ data: [] })
    api.users.mockResolvedValue({ data: usersFixture() })
    api.version.mockResolvedValue({ product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://example.test', components: [] })
  })

  it('hides the Users and Demo tabs from non-admins', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const router = systemTestRouter()
    await router.push('/system')
    await router.isReady()
    const wrapper = mount(SystemView, { global: { plugins: [router] } })
    await flushPromises()
    const tabNames = wrapper.findAll('[role="tab"]').map((tab) => tab.text())
    expect(tabNames).not.toContain('Users')
    expect(tabNames).not.toContain('Demo')
    expect(api.users).not.toHaveBeenCalled()
    expect(api.templates).not.toHaveBeenCalled()
    expect(api.demoStatus).not.toHaveBeenCalled()
    expect(api.demoSweep).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('renders roles, expiration, session and lab counts for an admin', async () => {
    const wrapper = await mountSystemView()
    expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toContain('Users')
    expect(api.users).toHaveBeenCalledTimes(1)

    const rows = wrapper.findAll('.users-table tbody tr')
    expect(rows).toHaveLength(3)
    const adminRow = wrapper.find('tr[data-user="admin"]')
    expect(adminRow.text()).toContain('(you)')
    expect(adminRow.text()).toContain('never')
    expect(adminRow.text()).toContain('Ada Admin · admin@example.test')
    expect(adminRow.find('.badge.role').text()).toBe('admin')
    const cells = adminRow.findAll('td').map((cell) => cell.text())
    expect(cells[3]).toBe('2')
    expect(cells[5]).toBe('1')

    const editorRow = wrapper.find('tr[data-user="editor"]')
    expect(editorRow.findAll('td')[2].text()).toBe(new Date(1800000000 * 1000).toLocaleDateString())

    const viewerRow = wrapper.find('tr[data-user="viewer"]')
    expect(viewerRow.text()).toContain('Vera Viewer')
    expect(viewerRow.findAll('td')[4].text()).toBe('never')
    expect(viewerRow.find('.badge.you').exists()).toBe(false)
    wrapper.unmount()
  })

  it('sends the add-user payload and shows a generated password once', async () => {
    api.createUser
      .mockResolvedValueOnce({ data: { user: { id: 'user4', username: 'newuser' } } })
      .mockResolvedValueOnce({ data: { user: { id: 'user5', username: 'genuser' }, password: 'Generated-Pass-1234' } })
    const wrapper = await mountSystemView()

    await wrapper.findAll('button').find((button) => button.text() === 'Add user').trigger('click')
    await wrapper.find('input[aria-label="Username"]').setValue('newuser')
    await wrapper.find('select[aria-label="Role"]').setValue('editor')
    await wrapper.find('input[aria-label="Email"]').setValue('new@example.test')
    await wrapper.find('input[aria-label="Display name"]').setValue('New User')
    const expiration = '2027-01-02'
    const expiryInput = wrapper.find('input[aria-label="Expires on"]')
    expect(expiryInput.element.type).toBe('date')
    await expiryInput.setValue(expiration)
    await wrapper.find('input[aria-label="Password"]').setValue('Typed-Password-123!')
    await wrapper.find('.add-user-modal form').trigger('submit')
    await flushPromises()

    expect(api.createUser).toHaveBeenNthCalledWith(1, {
      username: 'newuser',
      role: 'editor',
      email: 'new@example.test',
      name: 'New User',
      expiration: endOfDayUnix(expiration),
      password: 'Typed-Password-123!'
    })
    expect(wrapper.find('.add-user-modal').exists()).toBe(false)
    expect(wrapper.find('.add-user-modal .token-once').exists()).toBe(false)

    await wrapper.findAll('button').find((button) => button.text() === 'Add user').trigger('click')
    await wrapper.find('input[aria-label="Username"]').setValue('genuser')
    await wrapper.find('.add-user-modal form').trigger('submit')
    await flushPromises()

    expect(api.createUser).toHaveBeenNthCalledWith(2, { username: 'genuser', role: 'user' })
    expect(wrapper.find('.add-user-modal .token-once code').text()).toBe('Generated-Pass-1234')
    expect(wrapper.find('.add-user-modal form').exists()).toBe(false)

    await wrapper.find('.add-user-modal').findAll('button').find((button) => button.text() === 'Close').trigger('click')
    expect(wrapper.find('.add-user-modal').exists()).toBe(false)
    wrapper.unmount()
  })

  it('edits email, name, expiration and role, but not your own role', async () => {
    api.updateUser.mockResolvedValue({ data: { user: { id: 'user2' } } })
    const wrapper = await mountSystemView()

    await rowButton(wrapper, 'editor', 'Edit').trigger('click')
    expect(wrapper.find('.edit-user-modal input[aria-label="Email"]').element.value).toBe('editor@example.test')
    const expiryInput = wrapper.find('.edit-user-modal input[aria-label="Expires on"]')
    expect(expiryInput.element.type).toBe('date')
    expect(expiryInput.element.value).toBe(dateInputValue(1800000000))
    await wrapper.find('.edit-user-modal input[aria-label="Display name"]').setValue('Edited Editor')
    await expiryInput.setValue('2027-03-04')
    await wrapper.find('.edit-user-modal select[aria-label="Role"]').setValue('admin')
    await wrapper.find('.edit-user-modal form').trigger('submit')
    await flushPromises()

    expect(api.updateUser).toHaveBeenNthCalledWith(1, 'user2', {
      email: 'editor@example.test',
      name: 'Edited Editor',
      expiration: endOfDayUnix('2027-03-04'),
      role: 'admin'
    })
    expect(wrapper.find('.edit-user-modal').exists()).toBe(false)

    // Clearing the date resets the account to never expiring.
    await rowButton(wrapper, 'editor', 'Edit').trigger('click')
    await wrapper.find('.edit-user-modal input[aria-label="Expires on"]').setValue('2027-03-04')
    await wrapper.find('.edit-user-modal button[aria-label="Clear expiration"]').trigger('click')
    expect(wrapper.find('.edit-user-modal input[aria-label="Expires on"]').element.value).toBe('')
    await wrapper.find('.edit-user-modal form').trigger('submit')
    await flushPromises()

    expect(api.updateUser).toHaveBeenNthCalledWith(2, 'user2', {
      email: 'editor@example.test',
      name: '',
      expiration: -1,
      role: 'editor'
    })

    await rowButton(wrapper, 'admin', 'Edit').trigger('click')
    expect(wrapper.find('.edit-user-modal select[aria-label="Role"]').element.disabled).toBe(true)
    expect(wrapper.find('.edit-user-modal').text()).toContain('You cannot change your own role.')
    wrapper.unmount()
  })

  it('resets a password with a typed value and shows a generated one once', async () => {
    api.resetUserPassword
      .mockResolvedValueOnce({ data: { password: 'Reset-Generated-1234' } })
      .mockResolvedValueOnce({ data: {} })
    const wrapper = await mountSystemView()

    await rowButton(wrapper, 'editor', 'Reset password').trigger('click')
    await wrapper.find('.reset-password-modal form').trigger('submit')
    await flushPromises()
    expect(api.resetUserPassword).toHaveBeenNthCalledWith(1, 'user2', {})
    expect(wrapper.find('.reset-password-modal .token-once code').text()).toBe('Reset-Generated-1234')
    await wrapper.find('.reset-password-modal').findAll('button').find((button) => button.text() === 'Close').trigger('click')

    await rowButton(wrapper, 'viewer', 'Reset password').trigger('click')
    await wrapper.find('.reset-password-modal input[aria-label="New password"]').setValue('Typed-Reset-1234!')
    await wrapper.find('.reset-password-modal form').trigger('submit')
    await flushPromises()
    expect(api.resetUserPassword).toHaveBeenNthCalledWith(2, 'user3', { password: 'Typed-Reset-1234!' })
    expect(wrapper.find('.reset-password-modal').exists()).toBe(false)
    expect(wrapper.find('.reset-password-modal .token-once').exists()).toBe(false)
    expect(toasts.some((toast) => toast.kind === 'success' && toast.message.includes('Password reset for viewer'))).toBe(true)
    wrapper.unmount()
  })

  it('force logs out after confirmation', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    api.revokeUserSessions.mockResolvedValue({ data: { revoked: 3 } })
    const wrapper = await mountSystemView()

    await rowButton(wrapper, 'editor', 'Force logout').trigger('click')
    await flushPromises()

    expect(confirm).toHaveBeenCalled()
    expect(api.revokeUserSessions).toHaveBeenCalledWith('user2')
    expect(toasts.some((toast) => toast.kind === 'success' && toast.message.includes('3 sessions revoked'))).toBe(true)
    confirm.mockRestore()
    wrapper.unmount()
  })

  it('deletes with and without the delete_labs option', async () => {
    api.deleteUser.mockResolvedValue({ data: { deleted: true, labs_trashed: 0 } })
    const wrapper = await mountSystemView()

    await rowButton(wrapper, 'editor', 'Delete').trigger('click')
    await wrapper.find('input[aria-label="Also delete their labs"]').setValue(true)
    await wrapper.find('.delete-user-modal').findAll('button').find((button) => button.text() === 'Delete user').trigger('click')
    await flushPromises()
    expect(api.deleteUser).toHaveBeenNthCalledWith(1, 'user2', { delete_labs: true })
    expect(wrapper.find('.delete-user-modal').exists()).toBe(false)

    await rowButton(wrapper, 'viewer', 'Delete').trigger('click')
    await wrapper.find('.delete-user-modal').findAll('button').find((button) => button.text() === 'Delete user').trigger('click')
    await flushPromises()
    expect(api.deleteUser).toHaveBeenNthCalledWith(2, 'user3', { delete_labs: false })
    wrapper.unmount()
  })

  it('keeps the dialog open and toasts the server guard message', async () => {
    api.deleteUser.mockRejectedValue(new Error('You cannot delete your own account.'))
    const wrapper = await mountSystemView()

    await rowButton(wrapper, 'admin', 'Delete').trigger('click')
    await wrapper.find('.delete-user-modal').findAll('button').find((button) => button.text() === 'Delete user').trigger('click')
    await flushPromises()

    expect(api.deleteUser).toHaveBeenCalledWith('user1', { delete_labs: false })
    expect(wrapper.find('.delete-user-modal').exists()).toBe(true)
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('You cannot delete your own account.'))).toBe(true)
    wrapper.unmount()
  })

  it('explains the last-admin guard when a role update is rejected', async () => {
    api.updateUser.mockRejectedValue(new Error('The last administrator cannot be demoted.'))
    const wrapper = await mountSystemView()

    await rowButton(wrapper, 'editor', 'Edit').trigger('click')
    await wrapper.find('.edit-user-modal select[aria-label="Role"]').setValue('user')
    await wrapper.find('.edit-user-modal form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('.edit-user-modal').exists()).toBe(true)
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('last administrator cannot be demoted'))).toBe(true)
    wrapper.unmount()
  })
})

describe('SystemView demo', () => {
  beforeEach(() => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockResolvedValue({
      data: { load1: 0.1, load5: 0.1, load15: 0.1, cpu_usage_percent: 5, disk_free_bytes: 1, disk_total_bytes: 2, nodes: [], engines: [], interfaces: [] }
    })
    api.settings.mockResolvedValue({ data: settingsFixture() })
    api.logs.mockResolvedValue({ data: { lines: [] } })
    api.tokens.mockResolvedValue({ data: [] })
    api.users.mockResolvedValue({ data: usersFixture() })
    api.health.mockResolvedValue({ turnstile: { enabled: false, site_key: '', test_keys: false } })
    api.version.mockResolvedValue({ product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://example.test', components: [] })
    api.templates.mockResolvedValue({
      data: [
        { id: 'vpcs', name: 'VPCS', kind: 'vpcs' },
        { id: 'linux', name: 'Linux', kind: 'qemu' },
        { id: 'iol', name: 'Cisco IOL', kind: 'iol' }
      ]
    })
    api.saveSettings.mockResolvedValue({ data: settingsFixture() })
    api.demoStatus.mockResolvedValue({
      data: { last_sweep_at: 1800000000, mem_available_mb: 4096, guests_active: 1, demo_nodes_running: 2 }
    })
    api.demoSweep.mockResolvedValue({
      data: { guests_purged: 0, labs_wiped: 0, nodes_reaped: 0, mem_available_mb: 4096 }
    })
  })

  it('shows the demo tab to admins and loads templates lazily', async () => {
    const wrapper = await mountSystemApp()
    expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toContain('Demo')
    expect(api.templates).not.toHaveBeenCalled()

    await openSystemTab(wrapper, 'Demo')

    expect(api.templates).toHaveBeenCalledTimes(1)
    expect(wrapper.find('select[aria-label="Demo mode"]').element.value).toBe('1')
    expect(wrapper.find('select[aria-label="Landing page for signed-out visitors"]').element.value).toBe('demo')
    expect(wrapper.find('input[aria-label="Max guest sessions"]').element.value).toBe('25')
    expect(wrapper.find('input[aria-label="Guest lifetime (hours)"]').element.value).toBe('12')
    expect(wrapper.find('input[aria-label="Guest idle timeout (hours)"]').element.value).toBe('2')
    expect(wrapper.find('input[aria-label="Max nodes per guest lab"]').element.value).toBe('4')
    expect(wrapper.find('input[aria-label="Max RAM per node (MB)"]').element.value).toBe('768')
    expect(wrapper.find('input[aria-label="Host memory floor (MB)"]').element.value).toBe('4096')
    expect(wrapper.find('input[aria-label="Idle lab wipe (minutes)"]').element.value).toBe('60')
    expect(wrapper.find('input[aria-label="Guest sweep interval (seconds)"]').element.value).toBe('120')
    expect(wrapper.find('select[aria-label="Turnstile"]').element.value).toBe('1')
    expect(wrapper.find('input[aria-label="Turnstile site key"]').element.value).toBe('site-key')
    expect(wrapper.find('input[aria-label="Turnstile hostname"]').element.value).toBe('labs.example.test')

    const labels = wrapper.findAll('.demo-panel label').map((label) => label.text())
    for (const text of [
      'Max guest sessions', 'Guest lifetime (hours)', 'Guest idle timeout (hours)',
      'Max nodes per guest lab', 'Max RAM per node (MB)', 'Host memory floor (MB)',
      'Idle lab wipe (minutes)', 'Guest sweep interval (seconds)'
    ]) {
      expect(labels.some((label) => label.includes(text))).toBe(true)
    }

    const allowlist = wrapper.find('[role="group"][aria-label="Allowed templates"]')
    expect(allowlist.text()).toContain('VPCS')
    expect(allowlist.text()).toContain('Linux')
    expect(allowlist.text()).toContain('Cisco IOL')
    expect(wrapper.find('#demo-template-vpcs').element.checked).toBe(true)
    expect(wrapper.find('#demo-template-linux').element.checked).toBe(true)
    expect(wrapper.find('#demo-template-iol').element.checked).toBe(false)

    const secret = wrapper.find('input[aria-label="Turnstile secret key"]')
    expect(secret.element.value).toBe('')
    expect(wrapper.find('.secret-field .badge').text()).toBe('configured')
    expect(wrapper.text()).toContain("Cloudflare's public testing keys")
    wrapper.unmount()
  })

  it('renders the default resource caps with the API bounds and enforcement hints', async () => {
    const wrapper = await mountSystemDemoView()

    const labs = wrapper.find('input[aria-label="Max labs per guest"]')
    expect(labs.element.value).toBe('3')
    expect(labs.attributes('min')).toBe('1')
    expect(labs.attributes('max')).toBe('20')
    expect(labs.attributes('step')).toBe('1')

    const labBytes = wrapper.find('input[aria-label="Max lab size per guest (bytes)"]')
    expect(labBytes.element.value).toBe('20971520')
    expect(labBytes.attributes('min')).toBe('1048576')
    expect(labBytes.attributes('max')).toBe('268435456')
    expect(wrapper.text()).toContain('20.0 MiB')

    const snapshots = wrapper.find('input[aria-label="Max snapshots per lab"]')
    expect(snapshots.element.value).toBe('3')
    expect(snapshots.attributes('min')).toBe('1')
    expect(snapshots.attributes('max')).toBe('20')

    const tokens = wrapper.find('input[aria-label="Max tokens per user"]')
    expect(tokens.element.value).toBe('5')
    expect(tokens.attributes('min')).toBe('1')
    expect(tokens.attributes('max')).toBe('50')

    const hints = wrapper.find('.demo-panel').text()
    expect(hints).toContain('Guests always get the smallest caps.')
    expect(hints).toContain('before a lab is written')
    wrapper.unmount()
  })

  it('loads the resource caps from api.settings and normalises out-of-range values', async () => {
    api.settings.mockResolvedValue({
      data: {
        ...settingsFixture(),
        demo_max_labs_per_guest: 7,
        demo_max_lab_bytes_per_guest: 8388608,
        demo_max_snapshots_per_lab: 9,
        demo_max_tokens_per_user: 12
      }
    })

    const wrapper = await mountSystemDemoView()
    expect(wrapper.find('input[aria-label="Max labs per guest"]').element.value).toBe('7')
    expect(wrapper.find('input[aria-label="Max lab size per guest (bytes)"]').element.value).toBe('8388608')
    expect(wrapper.find('input[aria-label="Max snapshots per lab"]').element.value).toBe('9')
    expect(wrapper.find('input[aria-label="Max tokens per user"]').element.value).toBe('12')
    wrapper.unmount()
  })

  it('clamps resource caps the API reports outside its bounds', async () => {
    api.settings.mockResolvedValue({
      data: {
        ...settingsFixture(),
        demo_max_labs_per_guest: 999,
        demo_max_lab_bytes_per_guest: 0,
        demo_max_snapshots_per_lab: '8',
        demo_max_tokens_per_user: null
      }
    })

    const wrapper = await mountSystemDemoView()
    expect(wrapper.find('input[aria-label="Max labs per guest"]').element.value).toBe('20')
    expect(wrapper.find('input[aria-label="Max lab size per guest (bytes)"]').element.value).toBe('1048576')
    expect(wrapper.find('input[aria-label="Max snapshots per lab"]').element.value).toBe('8')
    expect(wrapper.find('input[aria-label="Max tokens per user"]').element.value).toBe('5')
    wrapper.unmount()
  })

  it('saves the resource caps as bounded numbers', async () => {
    const wrapper = await mountSystemDemoView()

    await wrapper.find('input[aria-label="Max labs per guest"]').setValue('10')
    await wrapper.find('input[aria-label="Max lab size per guest (bytes)"]').setValue('10485760')
    await wrapper.find('input[aria-label="Max snapshots per lab"]').setValue('6')
    await wrapper.find('input[aria-label="Max tokens per user"]').setValue('25')
    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    const payload = api.saveSettings.mock.calls[0][0]
    expect(payload).toMatchObject({
      demo_max_labs_per_guest: 10,
      demo_max_lab_bytes_per_guest: 10485760,
      demo_max_snapshots_per_lab: 6,
      demo_max_tokens_per_user: 25
    })
    for (const key of [
      'demo_max_labs_per_guest', 'demo_max_lab_bytes_per_guest',
      'demo_max_snapshots_per_lab', 'demo_max_tokens_per_user'
    ]) {
      expect(typeof payload[key]).toBe('number')
    }
    wrapper.unmount()
  })

  it('prevents saving resource caps outside the API bounds', async () => {
    const wrapper = await mountSystemDemoView()

    const save = wrapper.find('.demo-panel button[type="submit"]')
    const labs = wrapper.find('input[aria-label="Max labs per guest"]')
    await labs.setValue('21')
    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).not.toHaveBeenCalled()
    expect(wrapper.find('p.error[role="alert"]').text()).toContain('allowed range')
    expect(save.element.disabled).toBe(true)

    await labs.setValue('20')
    await flushPromises()
    expect(save.element.disabled).toBe(false)

    const labBytes = wrapper.find('input[aria-label="Max lab size per guest (bytes)"]')
    expect(labBytes.attributes('min')).toBe('1048576')
    expect(labBytes.attributes('max')).toBe('268435456')
    await labBytes.setValue('268435457')
    await flushPromises()
    expect(save.element.disabled).toBe(true)
    wrapper.unmount()
  })

  it('warns when health reports the shipped Turnstile test keys', async () => {
    api.health.mockResolvedValue({
      turnstile: { enabled: true, site_key: '1x00000000000000000000AA', test_keys: true }
    })
    const wrapper = await mountSystemDemoView()

    const warning = wrapper.get('[data-test="turnstile-test-key-warning"]')
    expect(warning.text()).toMatch(/public test keys/i)
    expect(warning.text()).toMatch(/not production-ready/i)
    wrapper.unmount()
  })

  it('saves the optional Turnstile hostname with the demo settings', async () => {
    const wrapper = await mountSystemDemoView()

    const hostname = wrapper.find('input[aria-label="Turnstile hostname"]')
    expect(hostname.attributes('maxlength')).toBe('255')
    await hostname.setValue('demo.example.test')
    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    expect(api.saveSettings.mock.calls[0][0].turnstile_hostname).toBe('demo.example.test')
    wrapper.unmount()
  })

  it('keeps both save buttons disabled until settings load', async () => {
    let resolveSettings
    api.settings.mockReturnValue(new Promise((resolve) => { resolveSettings = resolve }))

    const router = systemTestRouter()
    await router.push('/system')
    await router.isReady()
    const wrapper = mount(SystemView, { global: { plugins: [router] } })
    await flushPromises()

    const settingsSave = wrapper.find('[data-test="instance-settings-form"] button[type="submit"]')
    const demoSave = wrapper.find('.demo-panel button[type="submit"]')
    expect(settingsSave.element.disabled).toBe(true)
    expect(demoSave.element.disabled).toBe(true)

    resolveSettings({ data: settingsFixture() })
    await flushPromises()

    expect(settingsSave.element.disabled).toBe(false)
    expect(demoSave.element.disabled).toBe(false)
    wrapper.unmount()
  })

  it('saves numeric, enum and csv fields and omits an unchanged secret', async () => {
    const wrapper = await mountSystemDemoView()

    await wrapper.find('select[aria-label="Demo mode"]').setValue('0')
    await wrapper.find('select[aria-label="Landing page for signed-out visitors"]').setValue('login')
    await wrapper.find('input[aria-label="Max guest sessions"]').setValue('100')
    await wrapper.find('input[aria-label="Guest lifetime (hours)"]').setValue('24')
    await wrapper.find('input[aria-label="Guest idle timeout (hours)"]').setValue('3')
    await wrapper.find('input[aria-label="Max nodes per guest lab"]').setValue('6')
    await wrapper.find('input[aria-label="Max RAM per node (MB)"]').setValue('512')
    await wrapper.find('input[aria-label="Host memory floor (MB)"]').setValue('8192')
    await wrapper.find('input[aria-label="Idle lab wipe (minutes)"]').setValue('90')
    await wrapper.find('input[aria-label="Guest sweep interval (seconds)"]').setValue('600')
    await wrapper.find('select[aria-label="Turnstile"]').setValue('0')
    await wrapper.find('input[aria-label="Turnstile site key"]').setValue('new-site-key')
    await wrapper.find('#demo-template-vpcs').setValue(false)
    await wrapper.find('#demo-template-iol').setValue(true)
    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    const payload = api.saveSettings.mock.calls[0][0]
    expect(payload).toMatchObject({
      demo_enabled: 0,
      demo_landing: 'login',
      demo_max_guests: 100,
      demo_guest_ttl_hours: 24,
      demo_guest_idle_hours: 3,
      demo_max_nodes_per_lab: 6,
      demo_max_ram_per_node: 512,
      demo_memory_floor_mb: 8192,
      demo_idle_wipe_minutes: 90,
      demo_sweep_interval: 600,
      turnstile_enabled: 0,
      turnstile_site_key: 'new-site-key'
    })
    expect(payload.demo_allowed_templates).toBe('linux,iol')
    expect('turnstile_secret_key' in payload).toBe(false)
    expect(toasts.some((toast) => toast.kind === 'success' && toast.message.includes('Demo settings saved'))).toBe(true)
    wrapper.unmount()
  })

  it('sends the secret only when the admin types a replacement', async () => {
    const wrapper = await mountSystemDemoView()
    const secret = wrapper.find('input[aria-label="Turnstile secret key"]')

    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()
    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    expect('turnstile_secret_key' in api.saveSettings.mock.calls[0][0]).toBe(false)

    await secret.setValue('replacement-secret')
    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).toHaveBeenCalledTimes(2)
    expect(api.saveSettings.mock.calls[1][0].turnstile_secret_key).toBe('replacement-secret')
    expect(wrapper.find('input[aria-label="Turnstile secret key"]').element.value).toBe('')
    wrapper.unmount()
  })

  it('keeps invalid server values visible', async () => {
    api.saveSettings.mockRejectedValue(new Error('demo_guest_ttl_hours must be between 1 and 720.'))
    const wrapper = await mountSystemDemoView()

    await wrapper.find('input[aria-label="Guest lifetime (hours)"]').setValue('0')
    await wrapper.find('.demo-panel form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('p.error[role="alert"]').text()).toContain('demo_guest_ttl_hours must be between 1 and 720.')
    expect(wrapper.find('input[aria-label="Guest lifetime (hours)"]').element.value).toBe('0')
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('demo_guest_ttl_hours'))).toBe(true)
    wrapper.unmount()
  })

  it('renders the sweep status, including never and unknown values', async () => {
    api.demoStatus
      .mockResolvedValueOnce({
        data: {
          last_sweep_at: null, mem_available_mb: null, guests_active: 3, demo_nodes_running: 0,
          guest_labs: 4, guest_lab_bytes: 1572864, guest_snapshots: 2
        }
      })
      .mockResolvedValueOnce({
        data: {
          last_sweep_at: 1800000000, mem_available_mb: 6144, guests_active: 0, demo_nodes_running: 1,
          guest_labs: 0, guest_lab_bytes: 0, guest_snapshots: 0
        }
      })

    const wrapper = await mountSystemDemoView()
    expect(api.demoStatus).toHaveBeenCalledTimes(1)
    const status = wrapper.find('[data-test="demo-status"]')
    expect(status.find('[data-test="demo-last-sweep"]').text()).toBe('never')
    expect(status.find('[data-test="demo-memory"]').text()).toBe('unknown')
    expect(status.find('[data-test="demo-guests"]').text()).toBe('3')
    expect(status.find('[data-test="demo-nodes"]').text()).toBe('0')
    expect(status.find('[data-test="demo-guest-labs"]').text()).toBe('4')
    expect(status.find('[data-test="demo-guest-bytes"]').text()).toBe('1.5 MiB')
    expect(status.find('[data-test="demo-guest-snapshots"]').text()).toBe('2')

    await openSystemTab(wrapper, 'Host')
    await openSystemTab(wrapper, 'Demo')

    expect(api.demoStatus).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-test="demo-last-sweep"]').text()).toBe(new Date(1800000000 * 1000).toLocaleString())
    expect(wrapper.find('[data-test="demo-memory"]').text()).toBe('6144 MB')
    expect(wrapper.find('[data-test="demo-guests"]').text()).toBe('0')
    expect(wrapper.find('[data-test="demo-nodes"]').text()).toBe('1')
    expect(wrapper.find('[data-test="demo-guest-labs"]').text()).toBe('0')
    expect(wrapper.find('[data-test="demo-guest-bytes"]').text()).toBe('0 B')
    expect(wrapper.find('[data-test="demo-guest-snapshots"]').text()).toBe('0')
    wrapper.unmount()
  })

  it('sweeps once, summarises the result in a toast, and refreshes the status', async () => {
    api.demoStatus
      .mockResolvedValueOnce({
        data: { last_sweep_at: null, mem_available_mb: 8192, guests_active: 1, demo_nodes_running: 1 }
      })
      .mockResolvedValueOnce({
        data: { last_sweep_at: 1800000123, mem_available_mb: 6144, guests_active: 0, demo_nodes_running: 0 }
      })
      .mockResolvedValueOnce({
        data: { last_sweep_at: 1800000456, mem_available_mb: 6144, guests_active: 0, demo_nodes_running: 0 }
      })
    api.demoSweep.mockResolvedValue({
      data: {
        guests_purged: 2, labs_wiped: 3, nodes_reaped: 1, mem_available_mb: 6144,
        guest_files_removed: 4, snapshots_removed: 2
      }
    })

    const wrapper = await mountSystemDemoView()
    const button = wrapper.find('[data-test="demo-sweep"]')
    expect(button.text()).toBe('Sweep now')

    await button.trigger('click')
    await flushPromises()

    expect(api.demoSweep).toHaveBeenCalledTimes(1)
    expect(toasts.some((toast) => toast.kind === 'success'
      && toast.message === 'Sweep complete: 2 guests purged, 3 labs wiped, 1 node stopped; 4 guest files and 2 snapshots removed.')).toBe(true)
    expect(api.demoStatus).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-test="demo-last-sweep"]').text()).toBe(new Date(1800000123 * 1000).toLocaleString())
    expect(wrapper.find('[data-test="demo-memory"]').text()).toBe('6144 MB')
    expect(wrapper.find('[data-test="demo-sweep"]').element.disabled).toBe(false)

    api.demoSweep.mockResolvedValueOnce({
      data: {
        guests_purged: 0, labs_wiped: 0, nodes_reaped: 1, labs_failed: 2, mem_available_mb: 6144,
        guest_files_removed: 0, snapshots_removed: 0
      }
    })
    await wrapper.find('[data-test="demo-sweep"]').trigger('click')
    await flushPromises()

    expect(api.demoSweep).toHaveBeenCalledTimes(2)
    expect(toasts.some((toast) => toast.kind === 'warn'
      && toast.message === 'Sweep complete: 0 guests purged, 0 labs wiped, 1 node stopped; 0 guest files and 0 snapshots removed; 2 labs could not be wiped and will be retried.')).toBe(true)
    expect(api.demoStatus).toHaveBeenCalledTimes(3)
    expect(wrapper.find('[data-test="demo-last-sweep"]').text()).toBe(new Date(1800000456 * 1000).toLocaleString())
    expect(wrapper.find('[data-test="demo-sweep"]').element.disabled).toBe(false)
    wrapper.unmount()
  })

  it('shows a sweep error, keeps the status, and re-enables the button', async () => {
    api.demoSweep.mockRejectedValue(new Error('The sweeper is unavailable.'))

    const wrapper = await mountSystemDemoView()
    const statusBefore = wrapper.find('[data-test="demo-status"]').text()
    await wrapper.find('[data-test="demo-sweep"]').trigger('click')
    await flushPromises()

    expect(api.demoSweep).toHaveBeenCalledTimes(1)
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('The sweeper is unavailable.'))).toBe(true)
    expect(api.demoStatus).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="demo-status"]').text()).toBe(statusBefore)
    expect(wrapper.find('[data-test="demo-sweep"]').element.disabled).toBe(false)
    expect(wrapper.find('[data-test="demo-sweep"]').text()).toBe('Sweep now')
    wrapper.unmount()
  })
})

describe('SystemView account settings', () => {
  beforeEach(() => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.host.mockResolvedValue({
      data: { load1: 0.1, load5: 0.1, load15: 0.1, cpu_usage_percent: 5, disk_free_bytes: 1, disk_total_bytes: 2, nodes: [], engines: [], interfaces: [] }
    })
    api.settings.mockResolvedValue({ data: settingsFixture() })
    api.logs.mockResolvedValue({ data: { lines: [] } })
    api.tokens.mockResolvedValue({ data: [] })
    api.users.mockResolvedValue({ data: usersFixture() })
    api.version.mockResolvedValue({ product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://example.test', components: [] })
  })

  it('offers the password dialog from Settings to non-admins', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const account = wrapper.find('.account-block')
    expect(account.exists()).toBe(true)
    expect(account.text()).toContain('Account')
    expect(account.text()).toContain('Change the password for your own account.')
    expect(wrapper.find('[data-test="instance-settings-form"]').exists()).toBe(false)
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)

    const changePassword = account.findAll('button').find((button) => button.text() === 'Change password')
    expect(changePassword).toBeTruthy()
    await changePassword.trigger('click')
    expect(wrapper.find('#password-modal-title').exists()).toBe(true)
    expect(wrapper.find('.password-modal').exists()).toBe(true)

    await wrapper.find('.password-modal').findAll('button').find((button) => button.text() === 'Cancel').trigger('click')
    expect(wrapper.find('.password-modal').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows regular users Account in Settings and AI & MCP in its own tab without the privileged instance form', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    expect(wrapper.find('.account-block').exists()).toBe(true)
    expect(wrapper.find('[data-test="instance-settings-form"]').exists()).toBe(false)
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
    await openSystemTab(wrapper, 'AI & MCP')
    const aiSection = wrapper.get('#ai-mcp')
    expect(aiSection.get('h2').text()).toBe('AI & MCP')
    expect(aiSection.find('.ai-settings-form').exists()).toBe(true)
    expect(aiSection.find('[data-test="open-provider-manager"]').exists()).toBe(false)
    expect(wrapper.find('.settings-panel:not(.demo-panel)').text()).not.toContain('Retention and limits')
    expect(wrapper.text()).not.toContain('Session TTL (seconds)')
    expect(wrapper.text()).not.toContain('Max upload (bytes)')
    expect(wrapper.find('input[aria-label="Login attempt retention (days)"]').exists()).toBe(false)
    expect(wrapper.find('input[aria-label="Max backup archive (bytes)"]').exists()).toBe(false)
    expect(wrapper.find('input[aria-label="Max backup entries"]').exists()).toBe(false)
    expect(wrapper.find('input[aria-label="Max uncompressed backup (bytes)"]').exists()).toBe(false)
    expect(wrapper.find('input[aria-label="Max backup database (bytes)"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the Account block to admins as well', async () => {
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const account = wrapper.find('.account-block')
    expect(account.exists()).toBe(true)
    expect(account.findAll('button').some((button) => button.text() === 'Change password')).toBe(true)
    expect(wrapper.find('[data-test="instance-settings-form"] button[type="submit"]').element.disabled).toBe(false)
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
    await openSystemTab(wrapper, 'AI & MCP')
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)
    expect(wrapper.find('[data-test="open-provider-manager"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('orders Settings sections and keeps the AI form independent from instance settings and maintenance', async () => {
    api.saveSettings.mockResolvedValue({ data: settingsFixture() })
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const panel = wrapper.get('.settings-panel')
    const order = [...panel.element.querySelectorAll('.account-block, [data-test="instance-settings-form"]')]
      .map((element) => {
        if (element.id === 'ai-mcp') return 'ai'
        if (element.matches('[data-test="instance-settings-form"]')) return 'instance'
        if (element.classList.contains('maintenance-block')) return 'maintenance'
        return 'account'
      })
    expect(order).toEqual(['account', 'instance', 'maintenance'])
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
    await openSystemTab(wrapper, 'AI & MCP')
    expect(wrapper.get('#ai-mcp h2').text()).toBe('AI & MCP')
    expect(wrapper.get('#ai-mcp').element.closest('form')).toBe(null)
    expect(wrapper.findAll('form').every((form) => form.element.querySelector('form') === null)).toBe(true)
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)

    const syntheticSecret = 'tl_synthetic_independent_secret'
    await wrapper.get('#ai-mcp input[aria-label="MCP API token"]').setValue(syntheticSecret)
    await wrapper.get('#ai-mcp input[aria-label="Model"]').setValue('independent-model')
    await wrapper.get('#ai-mcp form.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings).toHaveBeenCalledTimes(1)
    expect(api.saveAiSettings.mock.calls[0][0]).toMatchObject({
      model: 'independent-model',
      mcp_token: syntheticSecret
    })
    expect(api.saveSettings).not.toHaveBeenCalled()
    expect(api.maintenance).not.toHaveBeenCalled()

    await openSystemTab(wrapper, 'Settings')
    await wrapper.get('[data-test="instance-settings-form"]').trigger('submit')
    await flushPromises()
    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    expect(api.saveAiSettings).toHaveBeenCalledTimes(1)
    expect(api.maintenance).not.toHaveBeenCalled()

    await openSystemTab(wrapper, 'AI & MCP')
    await wrapper.get('[data-test="test-mcp"]').trigger('click')
    await wrapper.get('[data-test="test-model"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenCalledWith({ target: 'mcp' })
    expect(api.aiTest).toHaveBeenCalledWith({ target: 'model' })
    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    expect(api.maintenance).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps AI save, clear and connection tests independent for non-admins', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    api.aiSettings.mockResolvedValue({ data: { ...aiSettingsFixture(), configured: { mcp_token: true, provider_api_key: true } } })
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
    await openSystemTab(wrapper, 'AI & MCP')

    await wrapper.get('#ai-mcp input[aria-label="Clear MCP API token"]').setValue(true)
    await wrapper.get('#ai-mcp input[aria-label="Clear provider API key"]').setValue(true)
    await wrapper.get('#ai-mcp form.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings).toHaveBeenCalledTimes(1)
    expect(api.saveAiSettings.mock.calls[0][0]).toMatchObject({
      clear_mcp_token: true,
      clear_provider_api_key: true
    })
    expect(api.saveSettings).not.toHaveBeenCalled()
    expect(api.maintenance).not.toHaveBeenCalled()

    await wrapper.get('[data-test="test-mcp"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenCalledWith({ target: 'mcp' })
    expect(api.saveSettings).not.toHaveBeenCalled()
    expect(api.maintenance).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('renders default retention and backup limits with the API bounds', async () => {
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const expected = [
      ['Login attempt retention (days)', '30', '1', '3650'],
      ['Audit log retention (days)', '90', '1', '3650'],
      ['Finished job retention (days)', '30', '1', '3650'],
      ['Max finished jobs kept', '1000', '100', '1000000'],
      ['Maintenance interval (seconds)', '3600', '60', '86400'],
      ['Max backup archive (bytes)', '2147483648', '1048576', '10737418240'],
      ['Max backup entries', '10000', '1', '1000000'],
      ['Max uncompressed backup (bytes)', '4294967296', '1048576', '42949672960'],
      ['Max backup database (bytes)', '1073741824', '1048576', '10737418240']
    ]
    for (const [label, value, min, max] of expected) {
      const input = wrapper.find(`input[aria-label="${label}"]`)
      expect(input.exists()).toBe(true)
      expect(input.element.value).toBe(value)
      expect(input.attributes('min')).toBe(min)
      expect(input.attributes('max')).toBe(max)
    }

    const settingsText = wrapper.find('.settings-panel:not(.demo-panel)').text()
    expect(settingsText).toContain('2.0 GiB')
    expect(settingsText).toContain('4.0 GiB')
    expect(settingsText).toContain('1.0 GiB')
    wrapper.unmount()
  })

  it('loads retention and backup limits from api.settings', async () => {
    api.settings.mockResolvedValue({
      data: {
        ...settingsFixture(),
        retention_login_attempts_days: 14,
        retention_audit_log_days: 45,
        retention_jobs_days: 7,
        retention_jobs_max_rows: 500,
        maintenance_interval_seconds: 900,
        backup_max_archive_bytes: 104857600,
        backup_max_entries: 5000,
        backup_max_uncompressed_bytes: 209715200,
        backup_max_database_bytes: 52428800
      }
    })

    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const values = {
      'Login attempt retention (days)': '14',
      'Audit log retention (days)': '45',
      'Finished job retention (days)': '7',
      'Max finished jobs kept': '500',
      'Maintenance interval (seconds)': '900',
      'Max backup archive (bytes)': '104857600',
      'Max backup entries': '5000',
      'Max uncompressed backup (bytes)': '209715200',
      'Max backup database (bytes)': '52428800'
    }
    for (const [label, value] of Object.entries(values)) {
      expect(wrapper.find(`input[aria-label="${label}"]`).element.value).toBe(value)
    }
    wrapper.unmount()
  })

  it('clamps retention and backup limits the API reports outside its bounds', async () => {
    api.settings.mockResolvedValue({
      data: {
        ...settingsFixture(),
        retention_login_attempts_days: 0,
        retention_audit_log_days: 99999,
        retention_jobs_days: '10',
        retention_jobs_max_rows: null,
        maintenance_interval_seconds: 1,
        backup_max_archive_bytes: 1,
        backup_max_entries: 2000000,
        backup_max_uncompressed_bytes: undefined,
        backup_max_database_bytes: 10737418241
      }
    })

    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    expect(wrapper.find('input[aria-label="Login attempt retention (days)"]').element.value).toBe('1')
    expect(wrapper.find('input[aria-label="Audit log retention (days)"]').element.value).toBe('3650')
    expect(wrapper.find('input[aria-label="Finished job retention (days)"]').element.value).toBe('10')
    expect(wrapper.find('input[aria-label="Max finished jobs kept"]').element.value).toBe('1000')
    expect(wrapper.find('input[aria-label="Maintenance interval (seconds)"]').element.value).toBe('60')
    expect(wrapper.find('input[aria-label="Max backup archive (bytes)"]').element.value).toBe('1048576')
    expect(wrapper.find('input[aria-label="Max backup entries"]').element.value).toBe('1000000')
    expect(wrapper.find('input[aria-label="Max uncompressed backup (bytes)"]').element.value).toBe('4294967296')
    expect(wrapper.find('input[aria-label="Max backup database (bytes)"]').element.value).toBe('10737418240')
    wrapper.unmount()
  })

  it('saves retention and backup limits as bounded numbers', async () => {
    api.saveSettings.mockResolvedValue({ data: settingsFixture() })
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    await wrapper.find('input[aria-label="Login attempt retention (days)"]').setValue('21')
    await wrapper.find('input[aria-label="Audit log retention (days)"]').setValue('120')
    await wrapper.find('input[aria-label="Finished job retention (days)"]').setValue('14')
    await wrapper.find('input[aria-label="Max finished jobs kept"]').setValue('2000')
    await wrapper.find('input[aria-label="Maintenance interval (seconds)"]').setValue('1800')
    await wrapper.find('input[aria-label="Max backup archive (bytes)"]').setValue('536870912')
    await wrapper.find('input[aria-label="Max backup entries"]').setValue('20000')
    await wrapper.find('input[aria-label="Max uncompressed backup (bytes)"]').setValue('1073741824')
    await wrapper.find('input[aria-label="Max backup database (bytes)"]').setValue('268435456')
    await wrapper.find('[data-test="instance-settings-form"]').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).toHaveBeenCalledTimes(1)
    const payload = api.saveSettings.mock.calls[0][0]
    expect(payload).toMatchObject({
      retention_login_attempts_days: 21,
      retention_audit_log_days: 120,
      retention_jobs_days: 14,
      retention_jobs_max_rows: 2000,
      maintenance_interval_seconds: 1800,
      backup_max_archive_bytes: 536870912,
      backup_max_entries: 20000,
      backup_max_uncompressed_bytes: 1073741824,
      backup_max_database_bytes: 268435456
    })
    for (const key of [
      'retention_login_attempts_days', 'retention_audit_log_days', 'retention_jobs_days',
      'retention_jobs_max_rows', 'maintenance_interval_seconds', 'backup_max_archive_bytes',
      'backup_max_entries', 'backup_max_uncompressed_bytes', 'backup_max_database_bytes'
    ]) {
      expect(typeof payload[key]).toBe('number')
    }
    expect(toasts.some((toast) => toast.kind === 'success' && toast.message.includes('Settings saved'))).toBe(true)
    wrapper.unmount()
  })

  it('blocks saving retention limits outside the API bounds', async () => {
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const save = wrapper.find('[data-test="instance-settings-form"] button[type="submit"]')
    await wrapper.find('input[aria-label="Finished job retention (days)"]').setValue('0')
    await wrapper.find('[data-test="instance-settings-form"]').trigger('submit')
    await flushPromises()

    expect(api.saveSettings).not.toHaveBeenCalled()
    expect(wrapper.find('p.error[role="alert"]').text()).toContain('allowed range')
    expect(save.element.disabled).toBe(true)

    await wrapper.find('input[aria-label="Finished job retention (days)"]').setValue('30')
    await flushPromises()
    expect(save.element.disabled).toBe(false)
    wrapper.unmount()
  })

  it('shows the backup restore caps from the loaded settings', async () => {
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Backup')

    const limits = wrapper.find('[data-test="backup-limits"]')
    expect(limits.exists()).toBe(true)
    expect(limits.text()).toContain('2.0 GiB')
    expect(limits.text()).toContain('10000 entries')
    expect(limits.text()).toContain('4.0 GiB')
    expect(limits.text()).toContain('1.0 GiB')
    wrapper.unmount()
  })

  it('runs maintenance, disables the button while running, and summarises the result', async () => {
    let resolveMaintenance
    api.maintenance.mockReturnValue(new Promise((resolve) => { resolveMaintenance = resolve }))
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const button = wrapper.find('[data-test="run-maintenance"]')
    expect(button.text()).toBe('Run maintenance')
    await button.trigger('click')
    expect(button.element.disabled).toBe(true)
    expect(button.text()).toBe('Running…')

    resolveMaintenance({
      data: {
        sessions_deleted: 2, login_attempts_deleted: 1, audit_log_deleted: 4,
        jobs_deleted: 3, snapshots_deleted: 2, trash_deleted: 1
      }
    })
    await flushPromises()

    expect(api.maintenance).toHaveBeenCalledTimes(1)
    expect(toasts.some((toast) => toast.kind === 'success'
      && toast.message === 'Maintenance complete: 2 sessions, 1 login attempt, 4 audit rows, 3 jobs, 2 snapshots, and 1 trash lab removed.')).toBe(true)
    expect(button.element.disabled).toBe(false)
    expect(button.text()).toBe('Run maintenance')
    wrapper.unmount()
  })

  it('toasts a maintenance error and re-enables the button', async () => {
    api.maintenance.mockRejectedValue(new Error('Maintenance is unavailable.'))
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    const button = wrapper.find('[data-test="run-maintenance"]')
    await button.trigger('click')
    await flushPromises()

    expect(api.maintenance).toHaveBeenCalledTimes(1)
    expect(toasts.some((toast) => toast.kind === 'error' && toast.message.includes('Maintenance is unavailable.'))).toBe(true)
    expect(button.element.disabled).toBe(false)
    expect(button.text()).toBe('Run maintenance')
    wrapper.unmount()
  })

  it('hides the maintenance action from non-admins', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const wrapper = await mountSystemApp()
    await openSystemTab(wrapper, 'Settings')

    expect(wrapper.find('[data-test="run-maintenance"]').exists()).toBe(false)
    expect(wrapper.find('.maintenance-block').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('PasswordChangeDialog', () => {
  it('validates the confirmation and calls the API with the auth field names', async () => {
    api.changePassword.mockResolvedValue({ status: 'success' })
    const wrapper = mount(PasswordChangeDialog, { props: { open: true } })
    expect(wrapper.text()).toContain('Your other sessions will be signed out; this session stays signed in.')

    await wrapper.find('input[aria-label="Current password"]').setValue('Old-Password-123!')
    await wrapper.find('input[aria-label="New password"]').setValue('New-Password-123!')
    await wrapper.find('input[aria-label="Confirm new password"]').setValue('Mismatch-123!')
    await wrapper.find('form').trigger('submit')
    expect(api.changePassword).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('The new passwords do not match.')

    await wrapper.find('input[aria-label="Confirm new password"]').setValue('New-Password-123!')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(api.changePassword).toHaveBeenCalledWith({
      current_password: 'Old-Password-123!',
      new_password: 'New-Password-123!'
    })
    expect(wrapper.emitted('close')).toHaveLength(1)
    expect(toasts.some((toast) => toast.kind === 'success' && toast.message.includes('Password changed'))).toBe(true)
    wrapper.unmount()
  })

  it('shows the server error and stays open', async () => {
    api.changePassword.mockRejectedValue(new Error('Current password is incorrect.'))
    const wrapper = mount(PasswordChangeDialog, { props: { open: true } })

    await wrapper.find('input[aria-label="Current password"]').setValue('Wrong-Password-123!')
    await wrapper.find('input[aria-label="New password"]').setValue('New-Password-123!')
    await wrapper.find('input[aria-label="Confirm new password"]').setValue('New-Password-123!')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('.error').text()).toContain('Current password is incorrect.')
    expect(wrapper.emitted('close')).toBeUndefined()
    wrapper.unmount()
  })
})

describe('D2 MED-18 AddLinkDialog zero network semantics', () => {
  const portNode = (id, name, networkIds) => ({
    id: String(id),
    type: 'lab',
    position: { x: 0, y: 0 },
    data: {
      id: String(id),
      name,
      kind: 'qemu',
      interfaces: networkIds.map((networkId, index) => ({
        id: index,
        name: `eth${index}`,
        type: 'ethernet',
        network_id: networkId
      }))
    }
  })

  it('treats "0" as free when network 0 is absent and allows creating the link', async () => {
    const nodes = [
      portNode(1, 'R1', ['0', '']),
      portNode(2, 'R2', ['0', ''])
    ]
    const wrapper = mount(AddLinkDialog, {
      props: { nodes, networks: [{ id: '1', name: 'Net-1' }] }
    })
    const source = wrapper.find('select[aria-label="Interface A"]')
    expect(source.element.value).toBe('0')
    expect(source.findAll('option').map((option) => option.text())).toEqual(['eth0 · free', 'eth1 · free'])
    expect(wrapper.find('select[aria-label="Interface B"]').element.value).toBe('0')
    expect(wrapper.find('.link-summary').classes()).not.toContain('error')
    expect(wrapper.find('.link-summary').text()).toContain('creates a new link')
    const create = wrapper.findAll('button').find((button) => button.text() === 'Create link')
    expect(create.element.disabled).toBe(false)
    await create.trigger('click')
    expect(wrapper.emitted('create')[0][0]).toEqual({
      sourceId: '1', sourceIndex: 0, targetId: '2', targetIndex: 0
    })
  })

  it('treats a declared network 0 as attached and blocks joining the same link', async () => {
    const nodes = [
      portNode(1, 'R1', ['0', '']),
      portNode(2, 'R2', ['0', ''])
    ]
    const wrapper = mount(AddLinkDialog, {
      props: { nodes, networks: [{ id: '0', name: 'Zero-LAN' }, { id: '1', name: 'Net-1' }] }
    })
    const source = wrapper.find('select[aria-label="Interface A"]')
    expect(source.element.value).toBe('1')
    expect(source.findAll('option')[0].text()).toBe('eth0 · Zero-LAN (1)')
    expect(source.findAll('option')[1].text()).toBe('eth1 · free')

    await source.setValue('0')
    await wrapper.find('select[aria-label="Interface B"]').setValue('0')
    expect(wrapper.find('.link-summary').classes()).toContain('error')
    expect(wrapper.find('.link-summary').text()).toContain('already on the same link')
    const create = wrapper.findAll('button').find((button) => button.text() === 'Create link')
    expect(create.element.disabled).toBe(true)
  })
})
