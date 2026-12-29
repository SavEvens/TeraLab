// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { describe, expect, it } from 'vitest'
import { apacheNode } from '../e2e/lib/apache-fixture.mjs'
import {
  attachmentIndex,
  buildEdges,
  defaultNetworkIcon,
  defaultPortName,
  firstFreePort,
  isAttachedNetworkId,
  networkAttachmentState,
  networkNodeFromLab,
  nextFreePositions,
  nextNetworkId,
  nodeControls,
  nodeFromLab,
  portLabel,
  sanitizeLinks,
  toPayload,
  usedNetworks
} from '../src/topology'

const labNode = (id, network, position = { x: 0, y: 0 }) => ({
  id: String(id),
  type: 'lab',
  position: { ...position },
  data: {
    id: String(id),
    name: `N${id}`,
    kind: 'qemu',
    template: 'linux',
    icon: '',
    image: '',
    iso: '',
    console: 'telnet',
    cpu: 1,
    ram: 512,
    uuid: '',
    platform: '',
    nic: '',
    serial: 0,
    config: '',
    interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: network }]
  }
})

const netNode = (id, position = { x: 300, y: 0 }, extra = {}) => ({
  id: `__network-${id}`,
  type: 'network',
  position: { ...position },
  data: {
    id: String(id),
    name: extra.name || `Net-${id}`,
    kind: extra.type || 'bridge',
    type: extra.type || 'bridge',
    icon: extra.icon || 'lan.png',
    visibility: extra.visibility || '0',
    attachments: 0,
    attributes: {
      icon: extra.icon || 'lan.png',
      visibility: extra.visibility || '0',
      ...(extra.attributes || {})
    }
  }
})

describe('topology helpers', () => {
  it('maps .unl nodes with positions and interfaces', () => {
    const node = nodeFromLab({
      id: '7',
      name: 'R1',
      type: 'qemu',
      image: 'base.qcow2',
      nic: 'virtio-net-pci',
      serial: 2,
      cpu: 2,
      ram: 1024,
      left: 120,
      top: 80,
      interfaces: [{ id: 0, network_id: '3' }]
    }, 0)
    expect(node.id).toBe('7')
    expect(node.position).toEqual({ x: 120, y: 80 })
    expect(node.data.interfaces[0].network_id).toBe('3')
    expect(node.data.nic).toBe('virtio-net-pci')
    expect(node.data.serial).toBe(2)
  })

  it('maps a network to a reserved, collision-safe graph node', () => {
    const network = networkNodeFromLab({
      id: '3',
      name: 'lan-a',
      type: 'bridge',
      left: 300,
      top: 40,
      attributes: { icon: 'lan.png', visibility: '0', vid: '12' }
    })
    expect(network.id).toBe('__network-3')
    expect(network.id).not.toBe(network.data.id)
    expect(network.type).toBe('network')
    expect(network.position).toEqual({ x: 300, y: 40 })
    expect(network.data.name).toBe('lan-a')
    expect(network.data.type).toBe('bridge')
    expect(network.data.icon).toBe('lan.png')
    expect(network.data.visibility).toBe('0')
    expect(network.data.attributes.vid).toBe('12')

    const colliding = networkNodeFromLab({ id: '3' }, 0, [{ id: '__network-3', type: 'lab' }])
    expect(colliding.id).toBe('__network-3-2')
  })

  it('places a network from its attachments or the cascade when it has no stored position', () => {
    const left = labNode(1, '3', { x: 100, y: 100 })
    const right = labNode(2, '3', { x: 300, y: 100 })
    const shared = networkNodeFromLab({ id: '3', left: 0, top: 0 }, 0, [left, right])
    expect(shared.position).toEqual({ x: 200, y: 100 })

    const single = networkNodeFromLab({ id: '3' }, 0, [left])
    expect(single.position).toEqual({ x: 250, y: 100 })
    expect(single.data.attachments).toBe(1)

    expect(networkNodeFromLab({ id: '4' }, 0, []).position).toEqual({ x: 80, y: 80 })
    expect(networkNodeFromLab({ id: '5' }, 5, []).position).toEqual({ x: 300, y: 220 })
  })

  it('defaults LAN and cloud icons by network type', () => {
    expect(defaultNetworkIcon('bridge')).toBe('lan.png')
    expect(defaultNetworkIcon('ovs')).toBe('lan.png')
    expect(defaultNetworkIcon('')).toBe('lan.png')
    for (const type of ['cloud', 'pnet0', 'nat0', 'internal']) {
      expect(defaultNetworkIcon(type)).toBe('cloud.png')
    }
    expect(networkNodeFromLab({ id: '1', type: 'pnet0' }).data.icon).toBe('cloud.png')
  })

  it('round-trips a host uplink binding and uses the cloud icon', () => {
    expect(defaultNetworkIcon('host')).toBe('cloud.png')
    const host = networkNodeFromLab({ id: '4', name: 'WAN', type: 'host', uplink: 'br0', left: 300, top: 40 })
    expect(host.data.type).toBe('host')
    expect(host.data.kind).toBe('host')
    expect(host.data.uplink).toBe('br0')
    expect(host.data.icon).toBe('cloud.png')

    const bridge = networkNodeFromLab({ id: '5', type: 'bridge', uplink: 'br0' })
    expect(bridge.data.uplink).toBe('')

    const devices = [labNode(1, '4'), labNode(2, '5')]
    const payload = toPayload('Host Lab', 7, [...devices, host, bridge])
    expect(payload.networks).toHaveLength(2)
    expect(payload.networks[0]).toMatchObject({ id: '4', name: 'WAN', type: 'host', uplink: 'br0' })
    expect(payload.networks[1].type).toBe('bridge')
    expect(Object.hasOwn(payload.networks[1], 'uplink')).toBe(false)
  })

  it('never collapses a two-endpoint host uplink into a direct link', () => {
    const left = labNode(1, '3', { x: 100, y: 100 })
    const right = labNode(2, '3', { x: 400, y: 100 })
    const host = networkNodeFromLab({ id: '3', type: 'host', uplink: 'br0', left: 250, top: 100 })
    const nodes = [left, right, host]

    const state = networkAttachmentState(nodes).get('3')
    expect(state.attachments).toBe(2)
    expect(state.collapsed).toBe(false)

    const built = buildEdges(nodes)
    expect(built.edges).toHaveLength(2)
    expect(built.edges.every((edge) => edge.data.collapsed !== true)).toBe(true)
    expect(built.edges.some((edge) => edge.data.networkId === '3')).toBe(true)
  })

  it('builds one spoke edge per attached interface and orients it by x', () => {
    const device = labNode(1, '3', { x: 0, y: 0 })
    const network = netNode(3, { x: 300, y: 0 })
    const built = buildEdges([device, network])
    expect(built.edges).toHaveLength(1)
    expect(built.edges[0].source).toBe('1')
    expect(built.edges[0].target).toBe('__network-3')
    expect(built.edges[0].sourceHandle).toBe('node-s')
    expect(built.edges[0].targetHandle).toBe('network-l')
    expect(built.edges[0].data.sourcePort).toBe('eth0')
    expect(built.edges[0].data.targetPort).toBe('')
    expect(built.networks.get(built.edges[0].id)).toBe('3')

    const rightOf = labNode(2, '3', { x: 600, y: 0 })
    const reversed = buildEdges([rightOf, network]).edges[0]
    expect(reversed.source).toBe('__network-3')
    expect(reversed.target).toBe('2')
    expect(reversed.sourceHandle).toBe('network-r')
    expect(reversed.targetHandle).toBe('node-t')
    expect(reversed.data.sourcePort).toBe('')
    expect(reversed.data.targetPort).toBe('eth0')
  })

  it('emits a spoke for every interface and shared-network member', () => {
    const multi = labNode(1, '3', { x: 0, y: 0 })
    multi.data.interfaces.push({ id: 1, name: 'eth1', type: 'ethernet', network_id: '3' })
    const peer = labNode(2, '3', { x: 0, y: 200 })
    const built = buildEdges([multi, peer, netNode(3)])
    expect(built.edges).toHaveLength(3)
    expect(new Set(built.edges.map((edge) => edge.id)).size).toBe(3)

    // A dangling reference has no network node, so no edge is invented.
    expect(buildEdges([labNode(4, '9'), netNode(3)]).edges).toEqual([])
  })

  it('carries compact interface labels into built spokes', () => {
    const from = labNode(1, '0', { x: 0, y: 0 })
    from.data.kind = 'iol'
    from.data.interfaces[0].name = 'Ethernet0/2'
    const built = buildEdges([from, netNode(0, { x: 300, y: 0 })])
    expect(built.edges[0].type).toBe('link')
    expect(built.edges[0].data.sourcePort).toBe('e0/2')
    expect(built.edges[0].data.port).toBe('e0/2')
  })

  it('groups attachments and marks only two-device bridge links as collapsed', () => {
    const left = labNode(1, '3', { x: 100, y: 100 })
    const right = labNode(2, '3', { x: 300, y: 100 })
    const state = networkAttachmentState([left, right, netNode(3)])

    expect(state.get('3').attachments).toBe(2)
    expect([...state.get('3').devices]).toEqual(['1', '2'])
    expect(state.get('3').ports.map((entry) => entry.port)).toEqual(['eth0', 'eth0'])
    expect(state.get('3').collapsed).toBe(true)

    const sameDevice = labNode(4, '3', { x: 0, y: 0 })
    sameDevice.data.interfaces.push({ id: 1, name: 'eth1', type: 'ethernet', network_id: '3' })
    expect(networkAttachmentState([sameDevice, netNode(3)]).get('3').collapsed).toBe(false)
    expect(networkAttachmentState([netNode(3)]).get('3')).toMatchObject({ attachments: 0, collapsed: false })
  })

  it('renders a two-endpoint bridge as one direct edge in left-to-right order', () => {
    const left = labNode(1, '3', { x: 100, y: 100 })
    const right = labNode(2, '3', { x: 400, y: 100 })
    // The right device comes first to prove ordering follows positions, not
    // array order, and the graph is compared afterwards to prove no mutation.
    const graph = [right, netNode(3, { x: 250, y: 100 }), left]
    const before = JSON.parse(JSON.stringify(graph))
    const built = buildEdges(graph)

    expect(graph).toEqual(before)
    expect(built.edges).toHaveLength(1)
    const [edge] = built.edges
    expect(edge.id).toBe('e-3-direct-1-0-2-0')
    expect(edge.source).toBe('1')
    expect(edge.target).toBe('2')
    expect(edge.sourceHandle).toBe('node-s')
    expect(edge.targetHandle).toBe('node-t')
    expect(edge.data).toMatchObject({
      networkId: '3',
      collapsed: true,
      sourceNodeId: '1',
      sourcePortIndex: 0,
      sourcePort: 'eth0',
      targetNodeId: '2',
      targetPortIndex: 0,
      targetPort: 'eth0'
    })
    expect(built.directNetworks.has('3')).toBe(true)
    expect(built.networks.size).toBe(0)
  })

  it('collapses OVS two-endpoint networks too', () => {
    const built = buildEdges([
      labNode(1, '3', { x: 100, y: 100 }),
      labNode(2, '3', { x: 400, y: 100 }),
      netNode(3, { x: 250, y: 100 }, { type: 'ovs' })
    ])

    expect(built.edges).toHaveLength(1)
    expect(built.directNetworks.has('3')).toBe(true)
  })

  it('keeps spokes for zero, one and three-or-more endpoints', () => {
    const empty = buildEdges([netNode(3)])
    expect(empty.edges).toEqual([])
    expect(empty.directNetworks.has('3')).toBe(false)

    const one = buildEdges([labNode(1, '3', { x: 0, y: 0 }), netNode(3, { x: 300, y: 0 })])
    expect(one.edges).toHaveLength(1)
    expect(one.edges[0].data.collapsed).toBeUndefined()
    expect(one.directNetworks.has('3')).toBe(false)

    const three = [
      labNode(1, '3', { x: 0, y: 0 }),
      labNode(2, '3', { x: 0, y: 200 }),
      labNode(3, '3', { x: 0, y: 400 })
    ]
    const multi = buildEdges([...three, netNode(3, { x: 300, y: 200 })])
    expect(multi.edges).toHaveLength(3)
    expect(multi.directNetworks.size).toBe(0)
    expect(multi.networks.size).toBe(3)
  })

  it('keeps a same-device pair visible as spokes', () => {
    const node = labNode(1, '3', { x: 0, y: 0 })
    node.data.interfaces.push({ id: 1, name: 'eth1', type: 'ethernet', network_id: '3' })
    const built = buildEdges([node, netNode(3, { x: 300, y: 0 })])

    expect(built.edges).toHaveLength(2)
    expect(built.directNetworks.size).toBe(0)
  })

  it('keeps imported two-endpoint networks visible as spokes', () => {
    for (const type of ['pnet0', 'cloud']) {
      const built = buildEdges([
        labNode(1, '3', { x: 0, y: 0 }),
        labNode(2, '3', { x: 0, y: 200 }),
        netNode(3, { x: 300, y: 100 }, { type })
      ])
      expect(built.directNetworks.size).toBe(0)
      expect(built.edges).toHaveLength(2)
      expect(built.edges.every((edge) => edge.target === '__network-3')).toBe(true)
    }
  })

  it('keeps a collapsed network and both interface references in the payload', () => {
    const graph = [
      labNode(1, '3', { x: 100, y: 100 }),
      labNode(2, '3', { x: 400, y: 100 }),
      netNode(3, { x: 250, y: 100 }, { name: 'link-1' })
    ]
    buildEdges(graph)
    const payload = toPayload('R', 1, graph)

    expect(payload.networks).toHaveLength(1)
    expect(payload.networks[0]).toMatchObject({ id: '3', name: 'link-1', type: 'bridge' })
    expect(payload.nodes.map((node) => node.interfaces[0].network_id)).toEqual(['3', '3'])
  })

  it('splits the graph into node and network payloads', () => {
    const device = labNode(1, '3', { x: 20, y: 30 })
    const text = {
      id: '9',
      type: 'text',
      position: { x: 0, y: 0 },
      data: { id: '9', name: 'Note', kind: 'text', interfaces: [] }
    }
    const network = netNode(3, { x: 300, y: 40 }, { name: 'lan-a', attributes: { vid: '12' } })
    const payload = toPayload('Lab', 4, [device, text, network])

    expect(payload.revision).toBe(4)
    expect(payload.nodes.map((node) => node.id)).toEqual(['1', '9'])
    expect(payload.nodes[0].left).toBe(20)
    expect(payload.nodes[0].interfaces[0].network_id).toBe('3')
    expect(payload.nodes[0].nic).toBe('')
    expect(payload.networks).toEqual([{
      id: '3',
      name: 'lan-a',
      type: 'bridge',
      left: 300,
      top: 40,
      attributes: { icon: 'lan.png', visibility: '0', vid: '12' }
    }])
    expect(payload.networks[0]).not.toHaveProperty('interfaces')
  })

  it('handles 200 nodes within an interactive budget', () => {
    const devices = Array.from({ length: 200 }, (_, index) => {
      const node = labNode(index + 1, String(index))
      node.data.kind = 'qemu'
      node.position = { x: (index % 20) * 200, y: Math.floor(index / 20) * 120 }
      return node
    })
    const networks = devices.map((node, index) => netNode(index, { x: node.position.x + 100, y: node.position.y }))
    const graph = [...devices, ...networks]
    const start = performance.now()
    const payload = toPayload('Large', 1, graph)
    buildEdges(graph)
    const elapsed = performance.now() - start
    expect(payload.nodes).toHaveLength(200)
    expect(payload.networks).toHaveLength(200)
    expect(elapsed).toBeLessThan(250)
  })

  it('finds a free node port for node-level links', () => {
    const node = labNode(1, '0')
    expect(firstFreePort(node)).toBeNull()
    node.data.interfaces.push({ id: 1, name: 'eth1', type: 'ethernet', network_id: '' })
    expect(firstFreePort(node)).toEqual(node.data.interfaces[1])
    expect(firstFreePort(node, '0')).toEqual(node.data.interfaces[1])
  })

  it('treats "0" as attached only when network 0 exists', () => {
    expect(isAttachedNetworkId('')).toBe(false)
    expect(isAttachedNetworkId(null)).toBe(false)
    expect(isAttachedNetworkId(undefined)).toBe(false)
    expect(isAttachedNetworkId('3')).toBe(true)
    expect(isAttachedNetworkId('0')).toBe(false)
    expect(isAttachedNetworkId('0', true)).toBe(true)
  })

  it('defaults to the first free interface and falls back to the first port', () => {
    const node = labNode(1, '0')
    node.data.interfaces = [
      { id: 0, name: 'eth0', network_id: '0' },
      { id: 1, name: 'eth1', network_id: '1' },
      { id: 2, name: 'eth2', network_id: '' }
    ]
    expect(attachmentIndex(node)).toBe(0)
    expect(attachmentIndex(node, true)).toBe(2)

    node.data.interfaces = [{ id: 0, name: 'eth0', network_id: '1' }]
    expect(attachmentIndex(node)).toBe(0)
  })

  it('allocates the next numeric network and reports used ids', () => {
    expect(nextNetworkId([])).toBe('1')
    expect(nextNetworkId([{ id: '0' }, { id: '4' }])).toBe('5')
    expect([...usedNetworks([labNode(1, '2'), netNode(2)])]).toEqual(['2'])
  })

  it('labels engine interfaces compactly', () => {
    const iol = labNode(1, '0')
    iol.data.kind = 'iol'
    iol.data.interfaces = [0, 1, 4].map((index) => ({ id: index, name: `Ethernet${Math.floor(index / 4)}/${index % 4}`, network_id: '' }))
    expect(portLabel(iol, 0)).toBe('e0/0')
    expect(portLabel(iol, 1)).toBe('e0/1')
    expect(portLabel(iol, 2)).toBe('e1/0')

    const imported = labNode(2, '')
    imported.data.interfaces[0].name = 'Ethernet1/2'
    expect(portLabel(imported, 0)).toBe('e1/2')
    expect(portLabel(labNode(3, ''), 0)).toBe('eth0')

    expect(defaultPortName('iol', 5)).toBe('Ethernet1/1')
    expect(defaultPortName('qemu', 5)).toBe('eth5')
  })

  it('offers only stop for a running node', () => {
    expect(nodeControls('running')).toEqual({ start: false, stop: true, wipe: false })
  })

  it('offers start and wipe for a stopped node', () => {
    expect(nodeControls('stopped')).toEqual({ start: true, stop: false, wipe: true })
  })

  it('keeps every control when the node state is unknown', () => {
    expect(nodeControls('unknown')).toEqual({ start: true, stop: true, wipe: true })
    expect(nodeControls(undefined)).toEqual({ start: true, stop: true, wipe: true })
  })
})

describe('sanitizeLinks', () => {
  const linkedNode = (id, ...networkIds) => ({
    id: String(id),
    type: 'lab',
    position: { x: 0, y: 0 },
    data: {
      id: String(id),
      name: `N${id}`,
      kind: 'iol',
      interfaces: networkIds.map((network, index) => ({
        id: index,
        name: `Ethernet0/${index}`,
        type: 'ethernet',
        network_id: network
      }))
    }
  })

  it('keeps a standalone network with no attachments', () => {
    const result = sanitizeLinks([netNode(1)])
    expect(result.nodes.map((node) => node.id)).toEqual(['__network-1'])
    expect(result.nodes[0].data.attachments).toBe(0)
  })

  it('keeps a single attachment on a standalone network', () => {
    const result = sanitizeLinks([linkedNode(1, '1'), netNode(1)])
    expect(result.nodes[0].data.interfaces[0].network_id).toBe('1')
    expect(result.nodes.filter((node) => node.type === 'network')).toHaveLength(1)
  })

  it('detaches a dangling network id but keeps every declared network', () => {
    const result = sanitizeLinks([linkedNode(1, '9'), netNode(1), netNode(2)])
    expect(result.nodes[0].data.interfaces[0].network_id).toBe('')
    expect(result.nodes.filter((node) => node.type === 'network').map((node) => node.data.id)).toEqual(['1', '2'])
  })

  it('treats 0 as a real attachment when a network 0 exists', () => {
    const withZero = sanitizeLinks([linkedNode(1, '0'), netNode(0)])
    expect(withZero.nodes[0].data.interfaces[0].network_id).toBe('0')

    // Without a network 0, '0' is the lab format's unconnected value.
    const withoutZero = sanitizeLinks([linkedNode(1, '0')])
    expect(withoutZero.nodes[0].data.interfaces[0].network_id).toBe('0')
  })

  it('leaves unconnected values untouched and copies its inputs', () => {
    const nodes = [linkedNode(1, '', '0', null, '2'), netNode(2)]
    const before = JSON.parse(JSON.stringify(nodes))

    const result = sanitizeLinks(nodes)

    expect(nodes).toEqual(before)
    expect(result.nodes).not.toBe(nodes)
    expect(result.nodes[0]).not.toBe(nodes[0])
    expect(result.nodes[0].data.interfaces.map((iface) => iface.network_id)).toEqual(['', '0', null, '2'])
    expect(result.nodes.filter((node) => node.type === 'network').map((node) => node.data.id)).toEqual(['2'])
  })
})

describe('nextFreePositions', () => {
  const rectOf = (position, node = {}) => ({
    x: position.x,
    y: position.y,
    width: node.type === 'text' || node.type === 'picture' ? 200 : 96,
    height: node.type === 'text' || node.type === 'picture' ? 72 : 86
  })
  const intersects = (a, b, margin = 16) => a.x < b.x + b.width + margin
    && a.x + a.width + margin > b.x
    && a.y < b.y + b.height + margin
    && a.y + a.height + margin > b.y

  it('cascades five columns from the base then wraps into the next row', () => {
    expect(nextFreePositions({ x: 100, y: 100 }, [], 7)).toEqual([
      { x: 100, y: 100 }, { x: 310, y: 100 }, { x: 520, y: 100 },
      { x: 730, y: 100 }, { x: 940, y: 100 },
      { x: 100, y: 230 }, { x: 310, y: 230 }
    ])
    expect(nextFreePositions({ x: 20, y: 40 }, [], 0)).toEqual([])
  })

  it('skips occupied slots at arbitrary coordinates, including every object type', () => {
    const base = { x: 100, y: 100 }
    const occupied = [
      { ...labNode(1, '', { x: 105, y: 105 }) },
      { ...netNode(0, { x: 310, y: 108 }) },
      { ...labNode(2, '', { x: 100, y: 228 }), type: 'text' },
      { ...labNode(3, '', { x: 525, y: 95 }), type: 'picture' }
    ]
    const positions = nextFreePositions(base, occupied, 4)

    expect(positions).toHaveLength(4)
    expect(new Set(positions.map((position) => `${position.x}:${position.y}`)).size).toBe(4)
    for (const position of positions) {
      const rect = rectOf(position)
      for (const node of occupied) {
        expect(intersects(rect, rectOf(node.position, node))).toBe(false)
      }
    }
  })

  it('never chooses a slot planned earlier in the same batch', () => {
    const positions = nextFreePositions({ x: 0, y: 0 }, [], 12)
    const unique = new Set(positions.map((position) => `${position.x}:${position.y}`))
    expect(unique.size).toBe(12)
    positions.forEach((position, index) => {
      positions.slice(index + 1).forEach((later) => {
        expect(intersects(rectOf(position), rectOf(later))).toBe(false)
      })
    })
  })

  it('terminates on a large valid canvas and reports a bounded failure instead of looping', () => {
    const start = performance.now()
    const farAway = Array.from({ length: 60 }, (_, index) => labNode(index + 1, '', {
      x: 100000 + index * 300, y: 100000
    }))
    expect(nextFreePositions({ x: 100, y: 100 }, farAway, 4)).toHaveLength(4)
    expect(performance.now() - start).toBeLessThan(250)

    // A bounded scan that runs out of candidate slots reports a controlled
    // error rather than looping indefinitely.
    const occupied = [labNode(1, '', { x: 0, y: 0 })]
    expect(() => nextFreePositions({ x: 0, y: 0 }, occupied, 2, { limit: 2 }))
      .toThrow(/1 of 2 free canvas positions/i)
  })

  it('enlarges the step only when an object cannot fit the default slot', () => {
    const wide = { ...labNode(1, '', { x: 100, y: 100 }), type: 'picture' }
    const positions = nextFreePositions({ x: 100, y: 100 }, [wide], 3)
    expect(positions[0].x).toBe(100 + 200 + 16)
    expect(positions[1].x).toBe(positions[0].x + 216)
  })
})

describe('RAM serialization', () => {
  it('preserves an explicit zero and defaults only a missing value', () => {
    const node = labNode(1, '')
    node.data.ram = 0
    expect(toPayload('Lab', 1, [node]).nodes[0].ram).toBe(0)

    delete node.data.ram
    expect(toPayload('Lab', 1, [node]).nodes[0].ram).toBe(512)

    const imported = nodeFromLab({ id: '7', name: 'R1', type: 'qemu', ram: 0 }, 0)
    expect(imported.data.ram).toBe(0)
  })
})

describe('Apache E2E fixture node placement', () => {
  // Mirrors LabService::normalizeNodes(): missing coordinates become explicit 0.
  const apiNormalizedNode = (raw) => ({
    ...raw,
    left: Math.max(0, Math.min(1000000, Math.trunc(Number(raw.left ?? 0)))),
    top: Math.max(0, Math.min(1000000, Math.trunc(Number(raw.top ?? 0))))
  })

  it('keeps two console nodes distinct and clickable after API zero normalization and topology mapping', () => {
    const stored = [
      apacheNode(1, 'PC1', 'vpcs'),
      apacheNode(2, 'PC2', 'vpcs')
    ].map(apiNormalizedNode)
    const graph = stored.map((node, index) => nodeFromLab(node, index))
    const [first, second] = graph.map((node) => node.position)

    expect(first).not.toEqual(second)
    // Lab nodes are 96x86 CSS pixels. Require at least one full node width or
    // height of separation so neither target can intercept the other's click.
    const horizontalClearance = Math.abs(first.x - second.x) >= 96
    const verticalClearance = Math.abs(first.y - second.y) >= 86
    expect(horizontalClearance || verticalClearance).toBe(true)
    expect(graph.map((node) => node.data.name)).toEqual(['PC1', 'PC2'])
  })

  it('preserves explicit position overrides and other fixture extras', () => {
    const raw = apacheNode(1, 'VNC1', 'qemu', {
      left: 415,
      top: 265,
      template: 'linux',
      console: 'vnc',
      iso: 'fixture.iso'
    })
    expect(raw.left).toBe(415)
    expect(raw.top).toBe(265)
    expect(raw.template).toBe('linux')
    expect(raw.console).toBe('vnc')
    expect(raw.iso).toBe('fixture.iso')
    expect(raw.cpu).toBe(1)
    expect(raw.ram).toBe(512)
    expect(raw.interfaces).toEqual([{ id: 0, network_id: '0' }])

    const mapped = nodeFromLab(apiNormalizedNode(raw), 0)
    expect(mapped.position).toEqual({ x: 415, y: 265 })
    expect(mapped.data.kind).toBe('qemu')
  })
})

describe('D2 MED-17/18 zero coordinates and zero network semantics', () => {
  it('MED-17 preserves numeric zero coordinates on either axis and defaults only absent values', () => {
    expect(nodeFromLab({ id: '1', left: 0, top: 120 }, 0).position).toEqual({ x: 0, y: 120 })
    expect(nodeFromLab({ id: '2', left: 120, top: 0 }, 1).position).toEqual({ x: 120, y: 0 })
    expect(nodeFromLab({ id: '3', left: 0, top: 0 }, 2).position).toEqual({ x: 0, y: 0 })
    expect(nodeFromLab({ id: '4' }, 0).position).toEqual({ x: 80, y: 80 })
    expect(nodeFromLab({ id: '5', top: 40 }, 2).position).toEqual({ x: 520, y: 40 })
    expect(nodeFromLab({ id: '6', left: 40 }, 0).position).toEqual({ x: 40, y: 80 })
  })

  it('MED-17/18 keeps zero coordinates and declared zero network links through sanitize and payload serialization', () => {
    const zeroNode = nodeFromLab({
      id: '1',
      name: 'Zero Node',
      left: 0,
      top: 0,
      interfaces: [{ id: 0, name: 'eth0', network_id: 0 }]
    }, 0)
    expect(zeroNode.position).toEqual({ x: 0, y: 0 })
    expect(zeroNode.data.interfaces[0].network_id).toBe('0')

    const zeroNetwork = networkNodeFromLab({ id: '0', name: 'Zero-LAN', left: 10, top: 20 }, 0, [zeroNode])
    const declared = sanitizeLinks([zeroNode, zeroNetwork])
    expect(declared.nodes[0].data.interfaces[0].network_id).toBe('0')
    const declaredPayload = toPayload('Zero Lab', 1, declared.nodes)
    expect(declaredPayload.nodes[0]).toMatchObject({ left: 0, top: 0 })
    expect(declaredPayload.nodes[0].interfaces[0].network_id).toBe('0')
    expect(declaredPayload.networks[0]).toMatchObject({ id: '0', left: 10, top: 20 })

    const sentinelNode = nodeFromLab({
      id: '2',
      left: 5,
      top: 0,
      interfaces: [{ id: 0, name: 'eth0', network_id: '0' }]
    }, 0)
    const sentinel = sanitizeLinks([sentinelNode])
    expect(sentinel.nodes[0].data.interfaces[0].network_id).toBe('0')
    const sentinelPayload = toPayload('Sentinel Lab', 1, sentinel.nodes)
    expect(sentinelPayload.nodes[0]).toMatchObject({ left: 5, top: 0 })
    expect(sentinelPayload.networks).toEqual([])
    expect(sentinelPayload.nodes[0].interfaces[0].network_id).toBe('0')
  })
})
