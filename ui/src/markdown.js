// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Small, dependency-free Markdown subset for assistant answers. The output is
// structured tokens rendered as Vue text/VNodes (never raw HTML) so untrusted
// model text cannot inject markup, scripts, images or unsafe link schemes.
//
// A deterministic work and render-node budget bounds every scanning path
// (including unmatched delimiters, brackets, images and backtick runs). If a
// hostile or pathological answer exceeds the budget, the full original answer
// is returned as one escaped literal-text fallback block instead of being
// truncated or partially interpreted.

export const MARKDOWN_LIMITS = Object.freeze({
  workFactor: 12,
  minWork: 8192,
  nodeFactor: 2,
  minNodes: 512,
  maxNodes: 10000,
  maxInlineDepth: 6,
  maxListDepth: 12
})

const PARSE_CACHE_MAX_ENTRIES = 32
const parseCache = new Map()

class MarkdownLimitExceeded extends Error {}

export function clearMarkdownParseCache() {
  parseCache.clear()
}

function normalizeSource(source) {
  return String(source ?? '').replace(/\r\n?/g, '\n')
}

function createBudget(length) {
  return {
    work: 0,
    workLimit: Math.max(MARKDOWN_LIMITS.minWork, length * MARKDOWN_LIMITS.workFactor),
    nodes: 0,
    nodeLimit: Math.min(
      MARKDOWN_LIMITS.maxNodes,
      Math.max(MARKDOWN_LIMITS.minNodes, length * MARKDOWN_LIMITS.nodeFactor)
    )
  }
}

function chargeWork(budget, amount) {
  if (!(amount > 0)) return
  budget.work += amount
  if (budget.work > budget.workLimit) throw new MarkdownLimitExceeded()
}

function chargeNode(budget) {
  budget.nodes += 1
  if (budget.nodes > budget.nodeLimit) throw new MarkdownLimitExceeded()
}

// Every potentially repeated scan charges the characters it inspects so
// ambiguous/unclosed delimiter patterns hit a deterministic ceiling.

function findCharWithin(text, char, fromIndex, budget) {
  for (let index = Math.max(0, fromIndex); index < text.length; index += 1) {
    chargeWork(budget, 1)
    if (text[index] === char) return index
  }
  return -1
}

function findTextWithin(text, needle, fromIndex, budget) {
  const lastStart = text.length - needle.length
  for (let index = Math.max(0, fromIndex); index <= lastStart; index += 1) {
    chargeWork(budget, 1)
    if (text.startsWith(needle, index)) return index
  }
  return -1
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

const HEADING_RE = /^ {0,3}(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$/

function isHeadingLine(line) {
  return HEADING_RE.test(line)
}

function parseHeading(line, budget) {
  const match = HEADING_RE.exec(line)
  if (!match) return null
  return { type: 'heading', level: match[1].length, tokens: parseInline(match[2], 0, budget) }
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

function parseList(lines, start, baseIndent, ordered, budget, listDepth) {
  if (listDepth > MARKDOWN_LIMITS.maxListDepth) throw new MarkdownLimitExceeded()
  chargeNode(budget)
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
          const nested = parseList(
            lines,
            index,
            currentMarker.indent,
            currentMarker.ordered,
            budget,
            listDepth + 1
          )
          if (nested.block.items.length === 0) break
          children.push(nested.block)
          index = nested.next
          continue
        }
        break
      }
      if (isHeadingLine(current) || parseFenceStart(current)) break
      const indent = indentWidth(/^[ \t]*/.exec(current)?.[0] || '')
      if (indent > baseIndent + 1) {
        parts.push(current.trim())
        index += 1
        continue
      }
      break
    }
    chargeNode(budget)
    items.push({ tokens: parseInline(parts.join('\n'), 0, budget), children })
  }

  return {
    block: { type: 'list', ordered, items, start: startNumber },
    next: index
  }
}

function parseBlocks(source, budget) {
  const lines = source.split('\n')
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
      chargeNode(budget)
      blocks.push({ type: 'code', lang: fence.lang, text: code.join('\n') })
      continue
    }
    const heading = parseHeading(line, budget)
    if (heading) {
      chargeNode(budget)
      blocks.push(heading)
      index += 1
      continue
    }
    const marker = parseListMarker(line)
    if (marker) {
      const parsed = parseList(lines, index, marker.indent, marker.ordered, budget, 1)
      if (parsed.next > index) {
        blocks.push(parsed.block)
        index = parsed.next
        continue
      }
    }
    const paragraph = []
    while (index < lines.length) {
      const current = lines[index]
      if (current.trim() === '' || parseFenceStart(current) || isHeadingLine(current) || parseListMarker(current)) break
      paragraph.push(current.trim())
      index += 1
    }
    if (paragraph.length) {
      chargeNode(budget)
      blocks.push({ type: 'paragraph', tokens: parseInline(paragraph.join('\n'), 0, budget) })
    } else {
      index += 1
    }
  }

  return blocks
}

function isWordChar(char) {
  return typeof char === 'string' && /[A-Za-z0-9]/.test(char)
}

function safeHref(raw, budget) {
  chargeWork(budget, raw.length)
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

function matchLink(text, bracketIndex, budget) {
  if (text[bracketIndex] !== '[') return null
  const closeLabel = findCharWithin(text, ']', bracketIndex + 1, budget)
  if (closeLabel < 0 || text[closeLabel + 1] !== '(') return null
  const closeUrl = findCharWithin(text, ')', closeLabel + 2, budget)
  if (closeUrl < 0) return null
  const label = text.slice(bracketIndex + 1, closeLabel)
  const url = text.slice(closeLabel + 2, closeUrl).trim()
  if (!label || !url) return null
  return { label, url, end: closeUrl + 1 }
}

function findDoubleClose(text, start, delimiter, budget) {
  let index = start
  const lastStart = text.length - delimiter.length
  while (index <= lastStart) {
    chargeWork(budget, 1)
    if (text[index] === '\\') {
      index += 2
      chargeWork(budget, 1)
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

function findSingleClose(text, start, marker, budget) {
  let index = start
  while (index < text.length) {
    chargeWork(budget, 1)
    if (text[index] === '\\') {
      index += 2
      chargeWork(budget, 1)
      continue
    }
    if (text[index] === '`') {
      const close = findCharWithin(text, '`', index + 1, budget)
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

function parseInline(text, depth, budget) {
  if (depth > MARKDOWN_LIMITS.maxInlineDepth) throw new MarkdownLimitExceeded()
  chargeWork(budget, text.length)
  const tokens = []
  let buffer = ''
  let index = 0
  const pushToken = (token) => {
    chargeNode(budget)
    tokens.push(token)
  }
  const flush = () => {
    if (buffer !== '') {
      pushToken({ type: 'text', text: buffer })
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
      const close = findTextWithin(text, delimiter, index + run, budget)
      if (close > index + run) {
        flush()
        pushToken({ type: 'code', text: text.slice(index + run, close).replace(/\n/g, ' ') })
        index = close + run
        continue
      }
      buffer += delimiter
      index += run
      continue
    }
    if (char === '!' && text[index + 1] === '[') {
      const image = matchLink(text, index + 1, budget)
      if (image) {
        flush()
        pushToken({ type: 'text', text: text.slice(index, image.end) })
        index = image.end
        continue
      }
    }
    if (char === '[') {
      const link = matchLink(text, index, budget)
      if (link) {
        const href = safeHref(link.url, budget)
        flush()
        if (href) {
          pushToken({
            type: 'link',
            href,
            children: parseInline(link.label, depth + 1, budget)
          })
        } else {
          pushToken({ type: 'text', text: text.slice(index, link.end) })
        }
        index = link.end
        continue
      }
    }
    if ((char === '*' || char === '_') && depth < MARKDOWN_LIMITS.maxInlineDepth) {
      const double = text[index + 1] === char
      if (double) {
        if (char === '_' && isWordChar(text[index - 1])) {
          buffer += char
          index += 1
          continue
        }
        const close = findDoubleClose(text, index + 2, char + char, budget)
        if (close > index + 2) {
          flush()
          pushToken({
            type: 'strong',
            children: parseInline(text.slice(index + 2, close), depth + 1, budget)
          })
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
        const close = findSingleClose(text, index + 1, char, budget)
        if (close > index + 1) {
          flush()
          pushToken({
            type: 'em',
            children: parseInline(text.slice(index + 1, close), depth + 1, budget)
          })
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

function memoize(source, result) {
  if (parseCache.has(source)) parseCache.delete(source)
  if (parseCache.size >= PARSE_CACHE_MAX_ENTRIES) {
    const oldest = parseCache.keys().next().value
    if (oldest !== undefined) parseCache.delete(oldest)
  }
  parseCache.set(source, result)
  return result
}

export function parseAssistantMarkdown(source) {
  const original = String(source ?? '')
  const cached = parseCache.get(original)
  if (cached !== undefined) {
    parseCache.delete(original)
    parseCache.set(original, cached)
    return cached
  }
  const budget = createBudget(original.length)
  let result
  try {
    chargeWork(budget, original.length)
    result = parseBlocks(normalizeSource(original), budget)
  } catch (error) {
    if (!(error instanceof MarkdownLimitExceeded)) throw error
    result = [{ type: 'fallback', text: original }]
  }
  return memoize(original, result)
}
