// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Small, deterministic pcapng and TShark-EK-shaped events generated in memory.
// No capture fixture is written to or committed from the repository.

function block(type, body, total = 12 + body.length) {
  const buffer = Buffer.alloc(total)
  buffer.writeUInt32LE(type, 0)
  buffer.writeUInt32LE(total, 4)
  Buffer.from(body).copy(buffer, 8)
  buffer.writeUInt32LE(total, total - 4)
  return buffer
}

function u32(value) {
  const bytes = Buffer.alloc(4)
  bytes.writeUInt32LE(value >>> 0, 0)
  return bytes
}

function u64(value) {
  const bytes = Buffer.alloc(8)
  bytes.writeBigUInt64LE(BigInt(value), 0)
  return bytes
}

const FRAMES = [
  Buffer.from('4500003c000100004001f3e4c0000201c000020208008e5d00010001000000000000', 'hex'),
  Buffer.from('4500003c000200004001f3e3c0000201c000020208008e4d00020002000000000000', 'hex'),
  Buffer.from('4500003c000300004001f3e2c0000201c000020208008e3d00030003000000000000', 'hex')
]

// Epoch-millisecond TShark EK timestamps (2026-12-04 21:41:41.000 UTC plus
// 54 ms per frame), so the analyzer exercises formatted local date/time output.
const CAPTURE_BASE_MS = 1796420501000

export function capturePcapng() {
  const shbBody = Buffer.concat([
    u32(0x1a2b3c4d),
    Buffer.from([1, 0]),
    u64(0xffffffffffffffffn),
    u32(0), u32(0)
  ])
  const idbBody = Buffer.concat([u32(1), u32(0), u32(65535)])
  const parts = [block(0x0a0d0d0a, shbBody, 28), block(1, idbBody, 20)]
  FRAMES.forEach((frame, index) => {
    const padding = (4 - (frame.length % 4)) % 4
    const data = Buffer.concat([frame, Buffer.alloc(padding)])
    const body = Buffer.concat([
      u32(0), u32(0), u32(1700000000 + index), u32(frame.length), u32(frame.length), data, u32(0), u32(0)
    ])
    parts.push(block(6, body, 32 + data.length))
  })
  return Buffer.concat(parts)
}

export function captureEvents() {
  const ready = {
    v: 1, type: 'ready', id: '0123456789abcdef', seq: 0,
    data: {
      format: 'pcapng', lab: 'Editor Lab', node: 'R1', interface: 'e0/0', interface_index: 0,
      limits: { max_packets: 100000, max_bytes: 16777216, max_seconds: 300, snaplen: 0 }
    }
  }
  const packets = FRAMES.map((frame, index) => ({
    v: 1, type: 'packet', id: '0123456789abcdef', seq: index + 1,
    data: {
      number: index + 1,
      timestamp: String(CAPTURE_BASE_MS + index * 54),
      length: frame.length,
      summary: {
        source: '192.0.2.1',
        destination: '192.0.2.2',
        protocol: 'ICMP',
        // The first row deliberately looks like markup: the UI must render it
        // as text, never as HTML.
        info: index === 0 ? '<img src=x onerror="alert(1)"> echo request' : `echo request ${index + 1}`
      },
      tree: [
        { field: 'frame', label: 'Frame ' + (index + 1), children: [{ field: 'frame.len', label: String(frame.length) }] },
        { field: 'ip', label: 'Internet Protocol', children: [{ field: 'ip.src', label: '192.0.2.1' }, { field: 'ip.dst', label: '192.0.2.2' }] },
        { field: 'icmp', label: 'Internet Control Message Protocol', children: [{ field: 'icmp.type', label: '8' }] }
      ],
      hex: frame.toString('hex')
    }
  }))
  const status = {
    v: 1, type: 'status', id: '0123456789abcdef', seq: packets.length + 1,
    data: { captured: packets.length, displayed: packets.length, dropped: 0, bytes: capturePcapng().length, state: 'live' }
  }
  return { ready, packets, status }
}

export function captureEnd(reason = 'packet_limit', complete = true) {
  return {
    v: 1, type: 'end', id: '0123456789abcdef', seq: 99,
    data: {
      reason, complete,
      captured: 3, displayed: 3, dropped: 0, bytes: capturePcapng().length
    }
  }
}

export function captureError(code = 'capture_error') {
  return {
    v: 1, type: 'error', id: '0123456789abcdef', seq: 99,
    data: { code, message: `Mock ${code} event` }
  }
}
