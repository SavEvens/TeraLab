// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Graph ids for network objects use a reserved prefix so a network node can
// never shadow an imported device id. The network id itself stays in data.id.
export const NETWORK_NODE_PREFIX = '__network-'

export function nodeFromLab(raw, index) {
  const interfaces = Array.isArray(raw.interfaces) ? raw.interfaces : []
  return {
    id: String(raw.id),
    type: 'lab',
    position: {
      x: raw.left ?? 80 + (index % 4) * 220,
      y: raw.top ?? 80 + Math.floor(index / 4) * 140
    },
    data: {
      id: String(raw.id),
      name: raw.name || raw.id,
      kind: raw.type || 'qemu',
      template: raw.template || '',
      icon: raw.icon || '',
      image: raw.image || '',
      iso: raw.iso || '',
      console: raw.console || 'telnet',
      cpu: raw.cpu || 1,
      // A lab may legitimately store an explicit 0 while it is being edited;
      // keep it visible so validation can reject it instead of silently
      // rewriting it to the default.
      ram: raw.ram ?? 512,
      uuid: raw.uuid || '',
      platform: raw.platform || '',
      nic: raw.nic || '',
      serial: raw.serial || 0,
      nvram: Number(raw.nvram || 0),
      delay: Number(raw.delay || 0),
      sat: Number.isInteger(raw.sat) ? raw.sat : -1,
      config: raw.config || '',
      extraXml: Array.isArray(raw.extra_xml) ? raw.extra_xml : [],
      attributes: raw.attributes && typeof raw.attributes === 'object' ? raw.attributes : {},
      interfaces: interfaces.map((iface, port) => ({
        id: Number(iface.id ?? port),
        name: iface.name || defaultPortName(raw.type || 'qemu', port),
        type: iface.type || 'ethernet',
        network_id: iface.network_id === null || iface.network_id === undefined
          ? ''
          : String(iface.network_id),
        attributes: iface.attributes && typeof iface.attributes === 'object' ? iface.attributes : {}
      }))
    }
  }
}

// Default icon for a network type. Bridges and OVS bridges render as a LAN;
// host uplinks and imported cloud, NAT, pnet and internal segments render as a
// cloud.
export function defaultNetworkIcon(type) {
  const kind = String(type || '').toLowerCase()
  if (kind === '' || kind === 'bridge' || kind === 'ovs') return 'lan.png'
  // Host uplinks share the cloud icon with imported cloud/NAT/pnet segments.
  return 'cloud.png'
}

// Network positions are authoritative only when the lab stored a real
// position. A missing or 0/0 position falls back to the attached devices, or
// to the same cascade the device nodes use.
function networkPosition(network, index, attached) {
  const left = Number(network.left)
  const top = Number(network.top)
  if (Number.isFinite(left) && Number.isFinite(top) && (left !== 0 || top !== 0)) {
    return { x: left, y: top }
  }
  if (attached.length === 1) {
    const node = attached[0]
    return { x: Math.round((node.position?.x || 0) + 150), y: Math.round(node.position?.y || 0) }
  }
  if (attached.length > 1) {
    const x = attached.reduce((sum, node) => sum + (node.position?.x || 0), 0) / attached.length
    const y = attached.reduce((sum, node) => sum + (node.position?.y || 0), 0) / attached.length

    return { x: Math.round(x), y: Math.round(y) }
  }

  return { x: 80 + (index % 4) * 220, y: 80 + Math.floor(index / 4) * 140 }
}

// A network is a standalone, selectable graph node. Its id is reserved and
// collision-checked against every device node already in the graph.
export function networkNodeFromLab(network, index = 0, nodes = [], occupied = []) {
  const networkId = String(network.id)
  const attached = nodes.filter((node) => {
    if (node.type === 'network') return false
    const interfaces = Array.isArray(node.data?.interfaces) ? node.data.interfaces : []

    return interfaces.some((iface) => String(iface.network_id ?? '') === networkId)
  })
  const attributes = network.attributes && typeof network.attributes === 'object' ? { ...network.attributes } : {}
  const type = String(network.type || 'bridge')
  const icon = attributes.icon || defaultNetworkIcon(type)
  const used = new Set([...nodes.map((node) => String(node.id)), ...occupied.map(String)])
  let id = `${NETWORK_NODE_PREFIX}${networkId}`
  if (used.has(id)) {
    let suffix = 2
    while (used.has(`${id}-${suffix}`)) suffix += 1
    id = `${id}-${suffix}`
  }

  return {
    id,
    type: 'network',
    position: networkPosition(network, index, attached),
    data: {
      id: networkId,
      name: network.name || `Net-${networkId}`,
      kind: type,
      type,
      // Only a host network carries an uplink binding; ordinary bridges keep
      // this empty so no stray binding can reach the API.
      uplink: type === 'host' ? String(network.uplink || '') : '',
      icon,
      visibility: String(attributes.visibility ?? '0'),
      attachments: attached.length,
      attributes: {
        ...attributes,
        icon,
        visibility: String(attributes.visibility ?? '0')
      }
    }
  }
}

// Interface names used by the engine for a freshly created port.
export function defaultPortName(kind, index) {
  if (kind === 'iol' || kind === 'dynamips') {
    return `Ethernet${Math.floor(index / 4)}/${index % 4}`
  }

  return `eth${index}`
}

// Compact interface label shown in dialogs and on link ends (e0/0, e0/1…).
export function portLabel(node, index) {
  const iface = node?.data?.interfaces?.[index]
  const name = String(iface?.name || '')
  const ethernet = /^ethernet(\d+)\/(\d+)$/i.exec(name)
  if (ethernet) return `e${ethernet[1]}/${ethernet[2]}`
  if (/^e\d+\/\d+$/i.test(name)) return name.toLowerCase()
  if (name && !/^eth\d+$/.test(name)) return name
  if (['iol', 'dynamips'].includes(node?.data?.kind)) {
    return `e${Math.floor(index / 4)}/${index % 4}`
  }

  return name || `e${index}`
}

// Single grouping source for network attachments. A bridge/OVS network with
// exactly two attached interfaces on two different devices is a direct link:
// the editor hides its network node and draws one device-to-device edge.
// Imported types, host uplinks and 0/1/3+ attachment networks stay visible with
// spokes: a two-endpoint uplink must not look like a plain direct cable.
const COLLAPSIBLE_NETWORK_TYPES = new Set(['bridge', 'ovs'])

export function networkAttachmentState(nodes) {
  const state = new Map()
  for (const node of nodes) {
    if (node.type === 'network') continue
    const interfaces = Array.isArray(node.data?.interfaces) ? node.data.interfaces : []
    interfaces.forEach((iface, index) => {
      const networkId = String(iface.network_id ?? '')
      if (!networkId) return
      let group = state.get(networkId)
      if (!group) {
        group = { ports: [], attachments: 0, devices: new Set(), collapsed: false }
        state.set(networkId, group)
      }
      group.ports.push({ node, index, port: portLabel(node, index) })
    })
  }
  for (const node of nodes) {
    if (node.type !== 'network') continue
    const networkId = String(node.data.id)
    let group = state.get(networkId)
    if (!group) {
      group = { ports: [], attachments: 0, devices: new Set(), collapsed: false }
      state.set(networkId, group)
    }
    group.attachments = group.ports.length
    for (const entry of group.ports) {
      group.devices.add(String(entry.node.data?.id ?? entry.node.id))
    }
    const type = String(node.data?.type || 'bridge').toLowerCase()
    group.collapsed = COLLAPSIBLE_NETWORK_TYPES.has(type)
      && group.ports.length === 2
      && group.devices.size === 2
  }

  return state
}

// Left-to-right direct-link endpoint order: x, then y, then node id and port
// index. The left device becomes the edge source so each port tag stays beside
// its own device.
function directEndpoints(ports) {
  return [...ports].sort((a, b) => {
    const ax = a.node.position?.x ?? 0
    const bx = b.node.position?.x ?? 0
    if (ax !== bx) return ax - bx
    const ay = a.node.position?.y ?? 0
    const by = b.node.position?.y ?? 0
    if (ay !== by) return ay - by
    const aid = String(a.node.data?.id ?? a.node.id)
    const bid = String(b.node.data?.id ?? b.node.id)
    if (aid !== bid) return aid < bid ? -1 : 1

    return a.index - b.index
  })
}

// One edge per attached interface (device <-> network), except a collapsed
// bridge/OVS network, which becomes one direct device-to-device edge. Spoke
// edges are oriented by relative x so the port tag stays beside the device.
export function buildEdges(nodes) {
  const edges = []
  const networks = new Map()
  const directNetworks = new Set()
  const networkNodes = new Map()
  const attachments = networkAttachmentState(nodes)
  for (const node of nodes) {
    if (node.type === 'network') networkNodes.set(String(node.data.id), node)
  }

  for (const [networkId, group] of attachments) {
    if (!group.collapsed || group.ports.length !== 2) continue
    const networkNode = networkNodes.get(networkId)
    if (!networkNode) continue
    const [left, right] = directEndpoints(group.ports)
    const sourceNodeId = String(left.node.data?.id ?? left.node.id)
    const targetNodeId = String(right.node.data?.id ?? right.node.id)
    edges.push({
      id: `e-${networkId}-direct-${sourceNodeId}-${left.index}-${targetNodeId}-${right.index}`,
      source: left.node.id,
      target: right.node.id,
      sourceHandle: 'node-s',
      targetHandle: 'node-t',
      data: {
        networkId,
        collapsed: true,
        sourceNodeId,
        sourcePortIndex: left.index,
        sourcePort: left.port,
        targetNodeId,
        targetPortIndex: right.index,
        targetPort: right.port
      },
      type: 'link',
      style: { stroke: '#5b8cff', strokeWidth: 2 }
    })
    directNetworks.add(networkId)
  }

  for (const node of nodes) {
    if (node.type === 'network') continue
    const interfaces = Array.isArray(node.data?.interfaces) ? node.data.interfaces : []
    interfaces.forEach((iface, index) => {
      const networkId = String(iface.network_id ?? '')
      if (!networkId || directNetworks.has(networkId)) return
      const networkNode = networkNodes.get(networkId)
      if (!networkNode) return
      const deviceOnLeft = (node.position?.x ?? 0) <= (networkNode.position?.x ?? 0)
      const port = portLabel(node, index)
      const id = `e-${networkId}-${node.id}-${index}`
      edges.push({
        id,
        source: deviceOnLeft ? node.id : networkNode.id,
        target: deviceOnLeft ? networkNode.id : node.id,
        sourceHandle: deviceOnLeft ? 'node-s' : 'network-r',
        targetHandle: deviceOnLeft ? 'network-l' : 'node-t',
        data: {
          networkId,
          nodeId: node.data.id,
          portIndex: index,
          port,
          sourcePort: deviceOnLeft ? port : '',
          targetPort: deviceOnLeft ? '' : port
        },
        type: 'link',
        style: { stroke: '#5b8cff', strokeWidth: 2 }
      })
      networks.set(id, networkId)
    })
  }

  return { edges, networks, directNetworks }
}

// Network attributes keep imported unknowns and the shared icon allowlist
// values; the display fields are folded back so a save round-trips them.
function networkAttributes(data) {
  const attributes = data.attributes && typeof data.attributes === 'object' ? { ...data.attributes } : {}
  if (data.icon) attributes.icon = data.icon
  if (data.visibility !== undefined && data.visibility !== null && data.visibility !== '') {
    attributes.visibility = String(data.visibility)
  }

  return attributes
}

// Split the single graph array into the API payload: device/text/picture
// nodes become `nodes`, network nodes become `networks` with position and
// attributes. Network nodes never leak into the node payload.
export function toPayload(name, revision, nodes) {
  const networks = nodes.filter((node) => node.type === 'network')
  return {
    name,
    revision,
    nodes: nodes.filter((node) => node.type !== 'network').map((node) => ({
      id: node.data.id,
      name: node.data.name,
      type: node.data.kind,
      template: node.data.template || '',
      icon: node.data.icon || '',
      image: node.data.image || '',
      iso: node.data.iso || '',
      console: node.data.console || 'telnet',
      cpu: node.data.cpu || 1,
      // Only a missing/null RAM takes the default. An explicit zero must reach
      // the API so it can be rejected instead of being saved as 512 MiB.
      ram: node.data.ram ?? 512,
      uuid: node.data.uuid || '',
      platform: node.data.platform || '',
      nic: node.data.nic || '',
      serial: node.data.serial || 0,
      nvram: node.data.nvram || 0,
      delay: node.data.delay || 0,
      sat: Number.isInteger(node.data.sat) ? node.data.sat : -1,
      config: node.data.config || '',
      extra_xml: node.data.extraXml || [],
      attributes: node.data.attributes || {},
      left: Math.round(node.position?.x || 0),
      top: Math.round(node.position?.y || 0),
      interfaces: (node.data.interfaces || []).map((iface) => ({
        id: iface.id,
        name: iface.name,
        type: iface.type,
        network_id: iface.network_id,
        attributes: iface.attributes || {}
      }))
    })),
    networks: networks.map((network) => {
      const type = network.data.type || 'bridge'
      const payload = {
        id: network.data.id,
        name: network.data.name,
        type,
        left: Math.round(network.position?.x || 0),
        top: Math.round(network.position?.y || 0),
        attributes: networkAttributes(network.data)
      }
      // The binding is a host-only field; every other network type must not
      // send one (the API rejects uplinks on non-host networks).
      if (type === 'host') payload.uplink = String(network.data.uplink || '')
      return payload
    })
  }
}

export function firstFreePort(node, preferredNetwork = '') {
  const interfaces = Array.isArray(node?.data?.interfaces) ? node.data.interfaces : []
  const free = interfaces.find((iface) => !iface.network_id)
  if (free) return free
  if (preferredNetwork !== '') {
    return interfaces.find((iface) => iface.network_id === preferredNetwork) || null
  }

  return null
}

// The lab format writes "0" for an unconnected interface unless the lab
// actually declares a network 0. Every attach/detach path shares this rule.
export function isAttachedNetworkId(value, hasZeroNetwork = false) {
  if (value === null || value === undefined) return false
  const networkId = String(value)
  if (networkId === '') return false

  return networkId !== '0' || hasZeroNetwork
}

// Index of the first free interface to offer as a default, or 0 when every
// interface is already attached (moving an existing interface is allowed).
export function attachmentIndex(node, hasZeroNetwork = false) {
  const interfaces = Array.isArray(node?.data?.interfaces) ? node.data.interfaces : []
  const index = interfaces.findIndex((iface) => !isAttachedNetworkId(iface.network_id, hasZeroNetwork))

  return index >= 0 ? index : 0
}

export function nextNetworkId(networks) {
  let max = 0
  for (const network of networks) {
    const numeric = Number(network.id)
    if (Number.isInteger(numeric)) max = Math.max(max, numeric)
  }

  return String(max + 1)
}

export function usedNetworks(nodes) {
  const used = new Set()
  for (const node of nodes) {
    if (node.type === 'network') continue
    for (const iface of node.data.interfaces || []) {
      if (iface.network_id) used.add(String(iface.network_id))
    }
  }

  return used
}

// Detach interfaces whose network_id names a network the lab does not declare.
// Declared networks are standalone objects and are always kept, including
// zero- and one-attachment networks. `''` (and `'0'` when no network id 0
// exists) are the lab format's unconnected values and are left alone. Returns
// copies so the editor's arrays stay reactive; the inputs are never mutated.
export function sanitizeLinks(nodes) {
  const networkIds = new Set()
  for (const node of nodes) {
    if (node.type === 'network') networkIds.add(String(node.data.id))
  }
  // "0" is written for an empty network_id, but it is a real attachment when
  // the lab actually contains a network with id 0.
  const hasZeroNetwork = networkIds.has('0')

  const sanitized = nodes.map((node) => {
    const data = { ...(node.data || {}) }
    if (node.type !== 'network') {
      data.interfaces = (Array.isArray(data.interfaces) ? data.interfaces : []).map((iface) => ({ ...iface }))
    }

    return { ...node, data }
  })

  for (const node of sanitized) {
    if (node.type === 'network') continue
    for (const iface of node.data.interfaces) {
      if (!isAttachedNetworkId(iface.network_id, hasZeroNetwork)) continue
      if (!networkIds.has(String(iface.network_id))) iface.network_id = ''
    }
  }

  return { nodes: sanitized }
}

// Deterministic grid used by the top-bar Add node flow. Five columns wrap to
// successive rows; the existing 210/130 spacing is kept unless a measured node
// is too large for a slot. Every candidate is checked as a full footprint so
// imported objects at arbitrary coordinates cannot be covered by a new node.
export const PLACEMENT_COLUMNS = 5
export const PLACEMENT_STEP_X = 210
export const PLACEMENT_STEP_Y = 130
export const PLACEMENT_MARGIN = 16
export const PLACEMENT_MAX_SLOTS = 64

const DEVICE_FOOTPRINT = { width: 96, height: 86 }
const SPECIAL_FOOTPRINT = { width: 200, height: 72 }

function positiveNumber(value, fallback) {
  const number = Number(value)
  return Number.isFinite(number) && number > 0 ? number : fallback
}

function nodeFootprint(node) {
  const special = node?.type === 'text' || node?.type === 'picture'
  const fallback = special ? SPECIAL_FOOTPRINT : DEVICE_FOOTPRINT
  const width = positiveNumber(node?.dimensions?.width ?? node?.width, fallback.width)
  const height = positiveNumber(node?.dimensions?.height ?? node?.height, fallback.height)

  return { width, height }
}

function footprintsIntersect(a, b, margin) {
  return a.x < b.x + b.width + margin
    && a.x + a.width + margin > b.x
    && a.y < b.y + b.height + margin
    && a.y + a.height + margin > b.y
}

// Return `count` free grid positions starting at `base`, or throw a controlled
// error when the bounded scan cannot satisfy the request. `graphNodes` may
// contain devices, networks, text and pictures; all of them occupy space.
export function nextFreePositions(base, graphNodes, count, options = {}) {
  const total = Number(count)
  if (!Number.isFinite(total) || total <= 0) return []
  const wanted = Math.trunc(total)
  const columns = Math.max(1, Math.trunc(positiveNumber(options.columns, PLACEMENT_COLUMNS)))
  const margin = Math.max(0, Number(options.margin ?? PLACEMENT_MARGIN))
  const planned = {
    width: positiveNumber(options.width, DEVICE_FOOTPRINT.width),
    height: positiveNumber(options.height, DEVICE_FOOTPRINT.height)
  }
  const originX = Number(base?.x)
  const originY = Number(base?.y)
  const x = Number.isFinite(originX) ? originX : 0
  const y = Number.isFinite(originY) ? originY : 0
  const occupied = (Array.isArray(graphNodes) ? graphNodes : []).map((node) => {
    const size = nodeFootprint(node)
    return {
      x: Number(node?.position?.x) || 0,
      y: Number(node?.position?.y) || 0,
      width: size.width,
      height: size.height
    }
  })
  // Only enlarge a step when an object cannot fit the default slot. This keeps
  // the familiar cascade for ordinary devices while accommodating wide media.
  const stepX = Math.max(PLACEMENT_STEP_X, planned.width + margin,
    ...occupied.map((node) => node.width + margin))
  const stepY = Math.max(PLACEMENT_STEP_Y, planned.height + margin,
    ...occupied.map((node) => node.height + margin))
  // Bound the scan by a floor of PLACEMENT_MAX_SLOTS and the requested batch
  // so a dense or arbitrarily positioned canvas terminates (the limit grows
  // with the occupied canvas; it is not a cap on lab size).
  const limit = Math.trunc(positiveNumber(options.limit, Math.max(PLACEMENT_MAX_SLOTS, occupied.length + wanted)))
  const positions = []
  for (let index = 0; index < limit && positions.length < wanted; index += 1) {
    const candidate = {
      x: x + (index % columns) * stepX,
      y: y + Math.floor(index / columns) * stepY
    }
    const rect = { ...candidate, ...planned }
    if (occupied.some((node) => footprintsIntersect(rect, node, margin))) continue
    positions.push(candidate)
    occupied.push(rect)
  }
  if (positions.length < wanted) {
    throw new Error(`Only ${positions.length} of ${wanted} free canvas positions are available.`)
  }

  return positions
}

// Runtime controls that make sense for a node in the given state. An
// unknown or absent state keeps every control so the user is never blocked.
export function nodeControls(state) {
  if (state === 'running') return { start: false, stop: true, wipe: false }
  if (state === 'stopped') return { start: true, stop: false, wipe: true }

  return { start: true, stop: true, wipe: true }
}
