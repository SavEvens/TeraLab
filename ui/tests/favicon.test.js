// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { existsSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

// vitest runs with ui/ as its working directory (see package.json test script).
const REPO_ROOT = path.resolve(process.cwd(), '..')
const HTML_ROOT = path.join(REPO_ROOT, 'html')
const IMAGES = path.join(HTML_ROOT, 'themes', 'default', 'images')

function headOf(file) {
  const source = readFileSync(file, 'utf8')
  const match = source.match(/<head\b[^>]*>([\s\S]*?)<\/head>/i)
  expect(match, `${file} has no <head>`).not.toBeNull()
  return match[1]
}

function rootRelativeHrefs(head) {
  const hrefs = []
  for (const match of head.matchAll(/\bhref\s*=\s*"([^"]*)"/gi)) {
    if (match[1].startsWith('/')) hrefs.push(match[1])
  }
  return hrefs
}

function parseIco(buffer) {
  expect(buffer.length).toBeGreaterThanOrEqual(6)
  const reserved = buffer.readUInt16LE(0)
  const type = buffer.readUInt16LE(2)
  const count = buffer.readUInt16LE(4)
  expect(buffer.length).toBeGreaterThanOrEqual(6 + count * 16)
  const entries = []
  for (let i = 0; i < count; i += 1) {
    const base = 6 + i * 16
    const widthByte = buffer.readUInt8(base)
    const heightByte = buffer.readUInt8(base + 1)
    entries.push({
      width: widthByte === 0 ? 256 : widthByte,
      height: heightByte === 0 ? 256 : heightByte,
      colorCount: buffer.readUInt8(base + 2),
      reserved: buffer.readUInt8(base + 3),
      planes: buffer.readUInt16LE(base + 4),
      bitCount: buffer.readUInt16LE(base + 6),
      bytesInRes: buffer.readUInt32LE(base + 8),
      offset: buffer.readUInt32LE(base + 12)
    })
  }
  return { reserved, type, count, entries }
}

function pngSize(buffer) {
  expect(buffer.subarray(0, 8)).toEqual(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))
  expect(buffer.subarray(12, 16).toString('ascii')).toBe('IHDR')
  return { width: buffer.readUInt32BE(16), height: buffer.readUInt32BE(20) }
}

function assertIcoEntries(file, expectedSizes) {
  const ico = parseIco(readFileSync(file))
  expect(ico.reserved).toBe(0)
  expect(ico.type).toBe(1)
  expect(ico.count).toBe(expectedSizes.length)
  expect(ico.entries.map((entry) => entry.width)).toEqual(expectedSizes)
  expect(ico.entries.map((entry) => entry.height)).toEqual(expectedSizes)
  for (const entry of ico.entries) {
    expect(entry.reserved).toBe(0)
    expect(entry.planes).toBe(1)
    expect(entry.bitCount).toBe(32)
    expect(entry.bytesInRes).toBeGreaterThan(0)
    expect(entry.offset).toBeGreaterThanOrEqual(6 + ico.count * 16)
  }
}

describe('favicon assets', () => {
  it('theme head root-relative asset hrefs all resolve under html/', () => {
    const hrefs = rootRelativeHrefs(headOf(path.join(HTML_ROOT, 'themes', 'default', 'index.html')))
    expect(hrefs.length).toBeGreaterThan(0)
    const missing = hrefs.filter((href) => {
      const relative = href.replace(/[?#].*$/, '')
      return !existsSync(path.join(HTML_ROOT, relative))
    })
    expect(missing, `missing theme assets: ${missing.join(', ')}`).toEqual([])
  })

  it('ui head root-relative asset hrefs all resolve under html/', () => {
    const hrefs = rootRelativeHrefs(headOf(path.join(REPO_ROOT, 'ui', 'index.html')))
    expect(hrefs.length).toBeGreaterThan(0)
    const missing = hrefs.filter((href) => {
      const relative = href.replace(/[?#].*$/, '')
      return !existsSync(path.join(HTML_ROOT, relative))
    })
    expect(missing, `missing ui assets: ${missing.join(', ')}`).toEqual([])
  })

  it('html/favicon.ico is a multi-size 16/32/48 ICO', () => {
    assertIcoEntries(path.join(HTML_ROOT, 'favicon.ico'), [16, 32, 48])
  })

  it('single-size ICOs declare exactly the size their name promises', () => {
    assertIcoEntries(path.join(IMAGES, 'favicon-16x16.ico'), [16])
    assertIcoEntries(path.join(IMAGES, 'favicon-32x32.ico'), [32])
    assertIcoEntries(path.join(IMAGES, 'favicon-96x96.ico'), [96])
  })

  it('apple-touch-icon.png has a 180x180 IHDR', () => {
    expect(pngSize(readFileSync(path.join(IMAGES, 'apple-touch-icon.png')))).toEqual({
      width: 180,
      height: 180
    })
  })

  it('favicon.svg is SVG text declaring a 32x32 viewBox', () => {
    const svg = readFileSync(path.join(IMAGES, 'favicon.svg'), 'utf8')
    expect(svg.startsWith('<?xml version="1.0" encoding="UTF-8"?>')).toBe(true)
    expect(svg).toMatch(/<svg\b[^>]*xmlns="http:\/\/www\.w3\.org\/2000\/svg"/)
    expect(svg).toMatch(/<svg\b[^>]*viewBox="0 0 32 32"/)
    expect(svg).toContain('<title>TeraLab</title>')
    expect(svg.trimEnd().endsWith('</svg>')).toBe(true)
  })
})
