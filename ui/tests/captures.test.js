// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const frames = []
globalThis.requestAnimationFrame = (callback) => { frames.push(callback); return frames.length }

function flushFrames() {
  const pending = frames.splice(0, frames.length)
  for (const callback of pending) callback(0)
}

class FakeSocket {
  static instances = []
  constructor(url, protocols) {
    this.url = url
    this.protocols = protocols
    this.binaryType = ''
    this.readyState = 1
    this.sent = []
    this.onmessage = null
    this.onclose = null
    this.onerror = null
    FakeSocket.instances.push(this)
  }
  receive(data) { this.onmessage?.({ data }) }
  close(code = 1000, reason = '') {
    if (this.readyState === 3) return
    this.readyState = 3
    this.closed = { code, reason }
    this.onclose?.({ code })
  }
  drop(code = 1006) {
    if (this.readyState === 3) return
    this.readyState = 3
    this.onclose?.({ code })
  }
}

let captures

const createResponse = (limits = {}) => ({
  ok: true,
  status: 201,
  text: async () => JSON.stringify({
    data: {
      id: 'capture-1',
      token: 'cap-_ABC123',
      expires_in: 60,
      format: 'pcapng',
      ws_path: '/ws/capture',
      subprotocol: 'teralab.capture.cap-_ABC123',
      limits: { max_packets: 100000, max_bytes: 1024, max_seconds: 300, snaplen: 0, ...limits }
    }
  })
})

const start = async (options = {}) => captures.startCapture({
  labId: 'lab 1',
  nodeId: '2',
  labName: 'Editor Lab',
  nodeName: 'R2',
  index: 1,
  label: 'e0/1',
  options
})

const event = (type, data = {}) => JSON.stringify({ v: 1, type, id: '0123456789abcdef', seq: 1, data })
const bytes = (...values) => new Uint8Array(values).buffer

beforeAll(async () => {
  captures = await import('../src/stores/captures')
})

beforeEach(() => {
  frames.length = 0
  FakeSocket.instances.length = 0
  captures.closeAllCaptures()
  captures.setCaptureSocketFactory((url, protocols) => new FakeSocket(url, protocols))
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue(createResponse()))
})

afterEach(() => {
  vi.unstubAllGlobals()
  captures.setCaptureSocketFactory(null)
})

describe('browser capture store transport', () => {
  it('opens one capability-protocol socket and dispatches text events and binary pcapng parts', async () => {
    const tab = await start({ capture_filter: 'icmp' })
    const socket = FakeSocket.instances[0]

    expect(fetch.mock.calls[0][0]).toBe('/api/v2/labs/lab%201/nodes/2/interfaces/1/captures')
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ capture_filter: 'icmp' })
    expect(socket.url).toContain('/ws/capture')
    expect(socket.url).not.toContain('cap-_ABC123')
    expect(socket.protocols).toEqual(['teralab.capture.cap-_ABC123'])
    expect(socket.binaryType).toBe('arraybuffer')

    socket.receive(event('ready', { format: 'pcapng', interface_index: 1, limits: { max_bytes: 1024 } }))
    socket.receive(event('packet', {
      number: 7,
      timestamp: '12:00:00',
      length: 60,
      summary: { source: '192.0.2.1', destination: '192.0.2.2', protocol: 'ICMP', info: 'Echo request' },
      tree: [{ field: 'ip.src', label: '192.0.2.1' }],
      hex: 'aabbccdd'
    }))
    socket.receive(bytes(1, 2, 3))
    socket.receive(bytes(4, 5))
    flushFrames()

    expect(tab.state).toBe('live')
    expect(tab.limits.max_bytes).toBe(1024)
    expect(tab.packets).toHaveLength(1)
    expect(tab.packets[0]).toMatchObject({ number: 7, hex: 'AABBCCDD', summary: { protocol: 'ICMP' } })
    expect([...tab.exportParts.flatMap((part) => [...part])]).toEqual([1, 2, 3, 4, 5])
    expect(tab.exportBytes).toBe(5)
  })

  it('ignores malformed events and normalizes markup-like TShark strings as text', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]

    socket.receive('{not json')
    socket.receive(JSON.stringify({ v: 2, type: 'packet', data: { number: 1 } }))
    socket.receive(event('packet', { number: -1 }))
    socket.receive(event('packet', {
      number: 2,
      summary: { info: '<img src=x onerror=alert(1)>' },
      tree: [{ field: 'x', label: '<script>alert(1)</script>', children: [{ field: 'y', label: 'child' }] }],
      hex: 'zz00ffgg'
    }))
    flushFrames()

    expect(tab.rejectedEvents).toBe(2)
    expect(tab.rejectedPackets).toBe(1)
    expect(tab.packets).toHaveLength(1)
    expect(tab.packets[0].summary.info).toBe('<img src=x onerror=alert(1)>')
    expect(tab.packets[0].tree[0].label).toBe('<script>alert(1)</script>')
    expect(tab.packets[0].tree[0].children[0].label).toBe('child')
    expect(tab.packets[0].hex).toBe('00FF')
  })

  it('bounds the retained packet ring by count and by bytes', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]
    socket.receive(event('ready', {}))

    for (let index = 1; index <= 501; index += 1) {
      socket.receive(event('packet', { number: index, summary: { info: `frame ${index}` } }))
    }
    flushFrames()
    expect(tab.packets).toHaveLength(captures.CAPTURE_PACKET_LIMIT)
    expect(tab.totalPackets).toBe(501)
    expect(tab.packets[0].number).toBe(2)

    tab.packetBytes = captures.CAPTURE_BYTE_LIMIT - 1
    socket.receive(event('packet', { number: 502, hex: 'aabbccddeeff0011' }))
    flushFrames()
    expect(tab.packetBytes).toBeLessThanOrEqual(captures.CAPTURE_BYTE_LIMIT)
    expect(tab.totalPackets).toBe(502)
  })

  it('accounts retained bytes once across successive flushes, matching one equivalent batch', async () => {
    // More packets than the 500-packet ring: the byte estimate of all packets
    // ever seen exceeds 32 MiB, while the retained 500 do not. A flush that
    // re-adds every retained packet therefore evicts far too many packets.
    const total = captures.CAPTURE_PACKET_LIMIT + 150
    const streamed = await start()
    const batched = await start()
    const streamSocket = FakeSocket.instances[0]
    const batchSocket = FakeSocket.instances[1]
    const packetEvents = Array.from({ length: total }, (_, index) => event('packet', {
      number: index + 1,
      summary: { info: `frame ${index + 1}` }
    }))

    for (const payload of packetEvents) {
      streamSocket.receive(payload)
      flushFrames()
    }
    for (const payload of packetEvents) batchSocket.receive(payload)
    flushFrames()

    const retainedNumbers = Array.from({ length: captures.CAPTURE_PACKET_LIMIT }, (_, index) => total - captures.CAPTURE_PACKET_LIMIT + index + 1)
    expect(streamed.packets.map((packet) => packet.number)).toEqual(retainedNumbers)
    expect(batched.packets.map((packet) => packet.number)).toEqual(retainedNumbers)
    expect(streamed.packetBytes).toBe(batched.packetBytes)
    expect(streamed.packetBytes).toBeLessThanOrEqual(captures.CAPTURE_BYTE_LIMIT)
    expect(streamed.totalPackets).toBe(total)
    expect(streamed.packets).toHaveLength(captures.CAPTURE_PACKET_LIMIT)
  })

  it('caps the export at the negotiated max_bytes and labels an overrun partial', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]
    socket.receive(bytes(1, 2, 3, 4, 5, 6))
    socket.receive(bytes(7, 8, 9))
    expect(tab.exportBytes).toBe(9)

    socket.receive(event('end', { reason: 'byte_limit', complete: false, captured: 3 }))
    expect(tab.partial).toBe(true)
    expect(tab.endReason).toBe('byte_limit')

    const result = captures.exportCapture(tab.id)
    expect(result.partial).toBe(true)
    expect([...tab.exportParts.flatMap((part) => [...part])]).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9])
    expect(result.blob.size).toBe(9)
  })

  it('treats a clean end as complete and uses a sanitized export filename', async () => {
    const tab = await start()
    FakeSocket.instances[0].receive(bytes(0x0a, 0x0d, 0x0a, 0x0d))
    FakeSocket.instances[0].receive(event('status', { captured: 1, displayed: 1, dropped: 0, bytes: 4, state: 'live' }))
    FakeSocket.instances[0].receive(event('end', { reason: 'user', complete: true, captured: 1 }))

    expect(tab.captured).toBe(1)
    const result = captures.exportCapture(tab.id)
    expect(result.partial).toBe(false)
    expect(result.filename).toMatch(/^Editor-Lab-R2-e0-1-\d{4}-\d\d-\d\dT\d\d-\d\d-\d\d-\d+Z\.pcapng$/)
    expect(result.filename).not.toMatch(/[\\/:*?"<>|]/)
  })

  it('marks an unexpected close partial, clears the capability and never replays it', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]
    socket.receive(bytes(1, 2))

    socket.drop(1006)
    expect(tab.partial).toBe(true)
    expect(tab.complete).toBe(false)
    expect(tab.token).toBe('')
    expect(tab.error).toMatch(/new capture/i)
    expect(FakeSocket.instances).toHaveLength(1)
    expect(captures.exportCapture(tab.id).partial).toBe(true)
  })
})

describe('browser capture lifecycle', () => {
  it('stop retains the completed session for inspection and export', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]
    socket.receive(bytes(9, 9))
    captures.stopCapture(tab.id)

    expect(socket.closed).toEqual({ code: 1000, reason: 'user stop' })
    expect(tab.endReason).toBe('user')
    expect(tab.complete).toBe(true)
    expect(captures.captureState.tabs.some((candidate) => candidate.id === tab.id)).toBe(true)
    expect(captures.exportCapture(tab.id).blob).toBeTruthy()
  })

  it('removing a tab stops its socket and releases packet and export buffers', async () => {
    const first = await start()
    const second = await start()
    FakeSocket.instances[0].receive(bytes(1))

    captures.removeCapture(first.id)

    expect(FakeSocket.instances[0].readyState).toBe(3)
    expect(captures.captureState.tabs).toEqual([second])
    expect(captures.captureState.active).toBe(second.id)
    expect(first.packets).toEqual([])
    expect(first.exportParts).toEqual([])
    expect(FakeSocket.instances[1].readyState).toBe(1)
  })

  it('logout closes every socket and clears every sensitive field', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]
    socket.receive(event('packet', { number: 1, summary: { info: 'secret' } }))
    flushFrames()

    captures.closeAllCaptures()

    expect(socket.readyState).toBe(3)
    expect(tab.token).toBe('')
    expect(tab.subprotocol).toBe('')
    expect(tab.wsPath).toBe('')
    expect(tab.packets).toEqual([])
    expect(tab.exportParts).toEqual([])
    expect(captures.captureState.tabs).toEqual([])
    expect(captures.captureState.active).toBe(null)
  })

  it('clear keeps the socket but empties the packet ring and counters', async () => {
    const tab = await start()
    const socket = FakeSocket.instances[0]
    socket.receive(event('status', { captured: 4, displayed: 4, bytes: 40 }))
    socket.receive(event('packet', { number: 1, summary: { info: 'one' } }))
    flushFrames()

    captures.clearCapture(tab.id)

    expect(tab.packets).toEqual([])
    expect(tab.totalPackets).toBe(0)
    expect(tab.captured).toBe(0)
    expect(socket.readyState).toBe(1)
  })
})

describe('D2 MED-15 capture socket construction rollback', () => {
  const deleteCalls = () => fetch.mock.calls.filter(([, init]) => init?.method === 'DELETE')

  it('rolls back a throwing socket constructor, preserves prior selection and deletes the server capture once', async () => {
    const first = await start()
    expect(FakeSocket.instances).toHaveLength(1)
    expect(captures.captureState.active).toBe(first.id)
    const tabIds = captures.captureState.tabs.map((tab) => tab.id)
    fetch.mockClear()

    captures.setCaptureSocketFactory(() => { throw new Error('socket construction failed') })
    await expect(start()).rejects.toThrow('socket construction failed')

    expect(captures.captureState.tabs.map((tab) => tab.id)).toEqual(tabIds)
    expect(captures.captureState.active).toBe(first.id)
    expect(FakeSocket.instances).toHaveLength(1)
    const deletes = deleteCalls()
    expect(deletes).toHaveLength(1)
    expect(deletes[0][0]).toBe('/api/v2/labs/lab%201/nodes/2/interfaces/1/captures/capture-1')
  })

  it('keeps no tab or active selection when socket creation fails and treats cleanup failure as best-effort', async () => {
    fetch.mockImplementation(async (url, init) => {
      if (init?.method === 'DELETE') throw new Error('cleanup unavailable')
      return createResponse()
    })
    captures.setCaptureSocketFactory(() => { throw new Error('blocked by browser') })

    await expect(start()).rejects.toThrow('blocked by browser')

    expect(captures.captureState.tabs).toEqual([])
    expect(captures.captureState.active).toBe(null)
    const deletes = deleteCalls()
    expect(deletes).toHaveLength(1)
    expect(deletes[0][0]).toBe('/api/v2/labs/lab%201/nodes/2/interfaces/1/captures/capture-1')
  })
})
