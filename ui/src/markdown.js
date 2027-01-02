// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Small, dependency-free Markdown subset for assistant answers. The output is
// structured tokens rendered as Vue text/VNodes (never raw HTML) so untrusted
// model text cannot inject markup, scripts, images or unsafe link schemes.

const MAX_INLINE_DEPTH = 6

function normalizeSource(source) {
  return String(source ?? '').replace(/\r\n?/g, '\n')
}

function indentWidth(raw) {
  let width = 0
  for (const char of raw) width += char === '\t' ? 4 : 1
  return width
}

function parseListMarker(line) {
  const match = /^([ \t]*)([-+*]|(\d{1,9})[.)])[ \t]+(.*)$/.exec(line)
  if (!match) return null
  return {
    indent: indentWidth(match[1]),
    ordered: Boolean(match[3]),
    start: match[3] ? Number(match[3]) : 1,
    text: match[4]
  }
}

function parseHeading(line) {
  const match = /^ {0,3}(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$/.exec(line)
  if (!match) return null
  return { type: 'heading', level: match[1].length, tokens: parseInline(match[2]) }
}

function parseFenceStart(line) {
  const match = /^ {0,3}(`{3,})[ \t]*([A-Za-z0-9_+.-]*)[ \t]*$/.exec(line)
  if (!match) return null
  return { marker: match[1], lang: match[2] || '' }
}

function isFenceClose(line, marker) {
  const match = /^ {0,3}(`{3,})[ \t]*$/.exec(line)
  return Boolean(match) && match[1].length >= marker.length
}

function parseList(lines, start, baseIndent, ordered) {
  const items = []
  let startNumber = 1
  let index = start
  while (index < lines.length) {
    const line = lines[index]
    if (line.trim() === '') {
      let look = index + 1
      while (look < lines.length && lines[look].trim() === '') look += 1
      const nextMarker = look < lines.length ? parseListMarker(lines[look]) : null
      if (nextMarker && nextMarker.indent === baseIndent && nextMarker.ordered === ordered) {
        index = look
        continue
      }
      break
    }
    const marker = parseListMarker(line)
    if (!marker || marker.indent !== baseIndent || marker.ordered !== ordered) break
    if (items.length === 0 && marker.ordered) startNumber = marker.start
    const parts = [marker.text]
    const children = []
    index += 1
    while (index < lines.length) {
      const current = lines[index]
      if (current.trim() === '') break
      const currentMarker = parseListMarker(current)
      if (currentMarker) {
        if (currentMarker.indent > baseIndent) {
          const nested = parseList(lines, index, currentMarker.indent, currentMarker.ordered)
          if (nested.block.items.length === 0) break
          children.push(nested.block)
          index = nested.next
          continue
        }
        break
      }
      if (parseHeading(current) || parseFenceStart(current)) break
      const indent = indentWidth(/^[ \t]*/.exec(current)?.[0] || '')
      if (indent > baseIndent + 1) {
        parts.push(current.trim())
        index += 1
        continue
      }
      break
    }
    items.push({ tokens: parseInline(parts.join('\n')), children })
  }

  return {
    block: { type: 'list', ordered, items, start: startNumber },
    next: index
  }
}

export function parseAssistantMarkdown(source) {
  const lines = normalizeSource(source).split('\n')
  const blocks = []
  let index = 0
  while (index < lines.length) {
    const line = lines[index]
    if (line.trim() === '') {
      index += 1
      continue
    }
    const fence = parseFenceStart(line)
    if (fence) {
      index += 1
      const code = []
      while (index < lines.length && !isFenceClose(lines[index], fence.marker)) {
        code.push(lines[index])
        index += 1
      }
      if (index < lines.length) index += 1
      blocks.push({ type: 'code', lang: fence.lang, text: code.join('\n') })
      continue
    }
    const heading = parseHeading(line)
    if (heading) {
      blocks.push(heading)
      index += 1
      continue
    }
    const marker = parseListMarker(line)
    if (marker) {
      const parsed = parseList(lines, index, marker.indent, marker.ordered)
      if (parsed.next > index) {
        blocks.push(parsed.block)
        index = parsed.next
        continue
      }
    }
    const paragraph = []
    while (index < lines.length) {
      const current = lines[index]
      if (current.trim() === '' || parseFenceStart(current) || parseHeading(current) || parseListMarker(current)) break
      paragraph.push(current.trim())
      index += 1
    }
    if (paragraph.length) {
      blocks.push({ type: 'paragraph', tokens: parseInline(paragraph.join('\n')) })
    } else {
      index += 1
    }
  }

  return blocks
}

function isWordChar(char) {
  return typeof char === 'string' && /[A-Za-z0-9]/.test(char)
}

function safeHref(raw) {
  const href = raw.trim()
  if (!/^https?:\/\/[^\s<>"']+$/i.test(href)) return null
  try {
    const parsed = new URL(href)
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null
    if (!parsed.hostname) return null
  } catch {
    return null
  }
  return href
}

function matchLink(text, bracketIndex) {
  if (text[bracketIndex] !== '[') return null
  const closeLabel = text.indexOf(']', bracketIndex + 1)
  if (closeLabel < 0 || text[closeLabel + 1] !== '(') return null
  const closeUrl = text.indexOf(')', closeLabel + 2)
  if (closeUrl < 0) return null
  const label = text.slice(bracketIndex + 1, closeLabel)
  const url = text.slice(closeLabel + 2, closeUrl).trim()
  if (!label || !url) return null
  return { label, url, end: closeUrl + 1 }
}

function findDoubleClose(text, start, delimiter) {
  let index = start
  while (index < text.length) {
    if (text[index] === '\\') {
      index += 2
      continue
    }
    if (text.startsWith(delimiter, index)) {
      if (index > start
        && (delimiter[0] !== '_' || !isWordChar(text[index + delimiter.length]))) {
        return index
      }
    }
    index += 1
  }
  return -1
}

function findSingleClose(text, start, marker) {
  let index = start
  while (index < text.length) {
    if (text[index] === '\\') {
      index += 2
      continue
    }
    if (text[index] === '`') {
      const close = text.indexOf('`', index + 1)
      if (close > index) {
        index = close + 1
        continue
      }
    }
    if (text[index] === marker) {
      const previous = text[index - 1]
      const next = text[index + 1]
      if (next === marker || previous === marker) {
        index += 1
        continue
      }
      if (index > start && previous !== ' '
        && (marker !== '_' || !isWordChar(next))) {
        return index
      }
    }
    index += 1
  }
  return -1
}

function parseInline(text, depth = 0) {
  const tokens = []
  let buffer = ''
  let index = 0
  const flush = () => {
    if (buffer !== '') {
      tokens.push({ type: 'text', text: buffer })
      buffer = ''
    }
  }
  while (index < text.length) {
    const char = text[index]
    if (char === '\\' && index + 1 < text.length && /[\\`*_{}\[\]()#+\-.!>]/.test(text[index + 1])) {
      buffer += text[index + 1]
      index += 2
      continue
    }
    if (char === '`') {
      let run = 1
      while (text[index + run] === '`') run += 1
      const delimiter = '`'.repeat(run)
      const close = text.indexOf(delimiter, index + run)
      if (close > index + run) {
        flush()
        tokens.push({ type: 'code', text: text.slice(index + run, close).replace(/\n/g, ' ') })
        index = close + run
        continue
      }
      buffer += delimiter
      index += run
      continue
    }
    if (char === '!' && text[index + 1] === '[') {
      const image = matchLink(text, index + 1)
      if (image) {
        flush()
        tokens.push({ type: 'text', text: text.slice(index, image.end) })
        index = image.end
        continue
      }
    }
    if (char === '[') {
      const link = matchLink(text, index)
      if (link) {
        const href = safeHref(link.url)
        flush()
        if (href) {
          tokens.push({ type: 'link', href, children: parseInline(link.label, depth + 1) })
        } else {
          tokens.push({ type: 'text', text: text.slice(index, link.end) })
        }
        index = link.end
        continue
      }
    }
    if ((char === '*' || char === '_') && depth < MAX_INLINE_DEPTH) {
      const double = text[index + 1] === char
      if (double) {
        if (char === '_' && isWordChar(text[index - 1])) {
          buffer += char
          index += 1
          continue
        }
        const close = findDoubleClose(text, index + 2, char + char)
        if (close > index + 2) {
          flush()
          tokens.push({ type: 'strong', children: parseInline(text.slice(index + 2, close), depth + 1) })
          index = close + 2
          continue
        }
        buffer += char + char
        index += 2
        continue
      }
      if (char === '_' && isWordChar(text[index - 1])) {
        buffer += char
        index += 1
        continue
      }
      if (text[index + 1] !== ' ' && text[index + 1] !== undefined) {
        const close = findSingleClose(text, index + 1, char)
        if (close > index + 1) {
          flush()
          tokens.push({ type: 'em', children: parseInline(text.slice(index + 1, close), depth + 1) })
          index = close + 1
          continue
        }
      }
    }
    buffer += char
    index += 1
  }
  flush()
  return tokens
}
