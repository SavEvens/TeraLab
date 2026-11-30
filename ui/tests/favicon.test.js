// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { existsSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'

// vitest runs with ui/ as its working directory (see package.json test script).
const REPO_ROOT = path.resolve(process.cwd(), '..')
const HTML_ROOT = path.join(REPO_ROOT, 'html')
const IMAGES = path.join(HTML_ROOT, 'themes', 'default', 'images')

const THEME_INDEX = path.join(HTML_ROOT, 'themes', 'default', 'index.html')
const UI_INDEX = path.join(REPO_ROOT, 'ui', 'index.html')
const ABOUT_PAGE = path.join(HTML_ROOT, 'about.php')

// The exact icon contract: plan Step 4. Keep in sync with the templates.
const THEME_ICON_LINKS = [
  {
    href: '/themes/default/images/favicon.svg',
    rel: 'icon',
    type: 'image/svg+xml',
    sizes: null
  },
  {
    href: '/themes/default/images/favicon.ico',
    rel: 'icon',
    type: 'image/x-icon',
    sizes: '16x16 32x32 48x48'
  },
  {
    href: '/themes/default/images/favicon-16x16.ico',
    rel: 'icon',
    type: 'image/x-icon',
    sizes: '16x16'
  },
  {
    href: '/themes/default/images/favicon-32x32.ico',
    rel: 'icon',
    type: 'image/x-icon',
    sizes: '32x32'
  },
  {
    href: '/themes/default/images/favicon-96x96.ico',
    rel: 'icon',
    type: 'image/x-icon',
    sizes: '96x96'
  },
  {
    href: '/themes/default/images/apple-touch-icon.png',
    rel: 'apple-touch-icon',
    type: null,
    sizes: '180x180'
  }
]

const APP_ICON_LINKS = [
  {
    href: '/themes/default/images/favicon.svg',
    rel: 'icon',
    type: 'image/svg+xml',
    sizes: null
  },
  {
    href: '/themes/default/images/favicon.ico',
    rel: 'icon',
    type: 'image/x-icon',
    sizes: '16x16 32x32 48x48'
  },
  {
    href: '/themes/default/images/apple-touch-icon.png',
    rel: 'apple-touch-icon',
    type: null,
    sizes: '180x180'
  }
]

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

function iconLinksOf(file) {
  const links = []
  for (const [tag] of headOf(file).matchAll(/<link\b[^>]*>/gi)) {
    const attrs = {}
    for (const match of tag.matchAll(/([a-zA-Z-]+)\s*=\s*"([^"]*)"/g)) {
      attrs[match[1].toLowerCase()] = match[2]
    }
    // Include legacy `shortcut icon` too, so a regression fails the exact match.
    if (!attrs.rel || !/icon/i.test(attrs.rel)) continue
    links.push({
      href: attrs.href ?? null,
      rel: attrs.rel,
      type: attrs.type ?? null,
      sizes: attrs.sizes ? attrs.sizes.trim().split(/\s+/).join(' ') : null
    })
  }
  return links
}

function assertIconLinks(file, expected) {
  const links = iconLinksOf(file)
  const actualHrefs = links.map((link) => link.href)
  const missing = expected.map((link) => link.href).filter((href) => !actualHrefs.includes(href))

  expect(missing, `${path.basename(file)} missing icon links`).toEqual([])
  expect(links, `${path.basename(file)} icon links`).toEqual(expected)

  for (const link of links) {
    const relative = link.href.replace(/[?#].*$/, '')
    expect(existsSync(path.join(HTML_ROOT, relative)), `${path.basename(file)} -> ${link.href}`).toBe(
      true
    )
  }
}

function assertRootRelativeHrefsResolve(file) {
  const hrefs = rootRelativeHrefs(headOf(file))
  expect(hrefs.length).toBeGreaterThan(0)
  const missing = hrefs.filter((href) => {
    const relative = href.replace(/[?#].*$/, '')
    return !existsSync(path.join(HTML_ROOT, relative))
  })
  expect(missing, `missing assets in ${path.basename(file)}: ${missing.join(', ')}`).toEqual([])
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
  const buffer = readFileSync(file)
  const ico = parseIco(buffer)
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
    expect(entry.offset + entry.bytesInRes).toBeLessThanOrEqual(buffer.length)

    // The directory entry must describe the payload actually stored there.
    const payload = buffer.subarray(entry.offset, entry.offset + entry.bytesInRes)
    expect(pngSize(payload), `${path.basename(file)} ${entry.width}x${entry.height} payload`).toEqual({
      width: entry.width,
      height: entry.height
    })
  }
}

describe('favicon links', () => {
  it('theme head declares and resolves the six expected icon links', () => {
    assertIconLinks(THEME_INDEX, THEME_ICON_LINKS)
  })

  it('ui head declares and resolves the three expected icon links', () => {
    assertIconLinks(UI_INDEX, APP_ICON_LINKS)
  })

  it('about page declares and resolves the three expected icon links', () => {
    assertIconLinks(ABOUT_PAGE, APP_ICON_LINKS)
  })

  it('theme head root-relative asset hrefs all resolve under html/', () => {
    assertRootRelativeHrefsResolve(THEME_INDEX)
  })

  it('ui head root-relative asset hrefs all resolve under html/', () => {
    assertRootRelativeHrefsResolve(UI_INDEX)
  })
})

describe('favicon binary assets', () => {
  it('html/favicon.ico is a multi-size 16/32/48 ICO with matching PNG payloads', () => {
    assertIcoEntries(path.join(HTML_ROOT, 'favicon.ico'), [16, 32, 48])
  })

  it('docroot and theme favicon.ico are byte-identical', () => {
    const docroot = path.join(HTML_ROOT, 'favicon.ico')
    const theme = path.join(IMAGES, 'favicon.ico')

    expect(existsSync(docroot), `missing ${docroot}`).toBe(true)
    expect(existsSync(theme), `missing ${theme}`).toBe(true)
    expect(
      readFileSync(docroot).equals(readFileSync(theme)),
      `${docroot} and ${theme} must be byte-identical`
    ).toBe(true)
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
