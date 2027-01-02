// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Small, dependency-free Markdown subset for assistant answers. The output is
// structured tokens rendered as Vue text/VNodes (never raw HTML) so untrusted
// model text cannot inject markup, scripts, images or unsafe link schemes.
//
// A deterministic work and render-node budget bounds every scanning path
// (including unmatched delimiters, brackets, images, backtick runs and
// line/block classifiers). If a hostile or pathological answer exceeds the
// budget, the full original answer is returned as one escaped literal-text
// fallback block instead of being truncated or partially interpreted.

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
const ESCAPABLE_CHARS = '\\`*_{}[]()#+-.!>'

class MarkdownLimitExceeded extends Error {}

export function clearMarkdownParseCache() {
  parseCache.clear()
}

function normalizeSource(source) {
  const parts = []
  let start = 0
  for (let index = 0; index < source.length; index += 1) {
    if (source.charCodeAt(index) !== 13) continue
    parts.push(source.slice(start, index))
    parts.push('\n')
    if (index + 1 < source.length && source.charCodeAt(index + 1) === 10) index += 1
    start = index + 1
  }
  if (parts.length === 0) return source
  parts.push(source.slice(start))
  return parts.join('')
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

// Every scanning path charges the characters it inspects (or copies) so
// ambiguous/unclosed delimiter patterns hit a deterministic ceiling.

function findCharWithin(text, char, fromIndex, budget) {
  for (let index = Math.max(0, fromIndex); index < text.length; index += 1) {
    chargeWork(budget, 1)
    if (text[index] === char) return index
  }
  return -1
}

// Linear run-index scanner for inline backtick delimiters. It never compares
// a potentially long delimiter prefix at every candidate position: each
// character in the scanned range is visited and charged exactly once.
function findBacktickRun(text, runLength, fromIndex, budget) {
  let index = Math.max(0, fromIndex)
  while (index < text.length) {
    if (text[index] === '`') {
      const start = index
      while (index < text.length && text[index] === '`') {
        chargeWork(budget, 1)
        index += 1
      }
      if (index - start >= runLength) return start
    } else {
      chargeWork(budget, 1)
      index += 1
    }
  }
  return -1
}

function isMarkdownSpace(char) {
  return char === ' ' || char === '\t' || char === '\r' || char === '\f' || char === '\v'
}

function isWordChar(char) {
  if (typeof char !== 'string' || char.length !== 1) return false
  const code = char.charCodeAt(0)
  return (code >= 48 && code <= 57)
    || (code >= 65 && code <= 90)
    || (code >= 97 && code <= 122)
}

function isEscapable(char) {
  return typeof char === 'string' && ESCAPABLE_CHARS.includes(char)
}

function isBlankLine(line, budget) {
  for (let index = 0; index < line.length; index += 1) {
    chargeWork(budget, 1)
    if (!isMarkdownSpace(line[index])) return false
  }
  return true
}

function trimLine(line, budget) {
  let start = 0
  let end = line.length
  while (start < end) {
    chargeWork(budget, 1)
    if (!isMarkdownSpace(line[start])) break
    start += 1
  }
  while (end > start) {
    chargeWork(budget, 1)
    if (!isMarkdownSpace(line[end - 1])) break
    end -= 1
  }
  if (start === 0 && end === line.length) return line
  const trimmed = line.slice(start, end)
  chargeWork(budget, trimmed.length)
  return trimmed
}

function leadingIndentWidth(line, budget) {
  let index = 0
  let width = 0
  while (index < line.length) {
    chargeWork(budget, 1)
    const char = line[index]
    if (char === ' ') {
      width += 1
      index += 1
      continue
    }
    if (char === '\t') {
      width += 4
      index += 1
      continue
    }
    break
  }
  return width
}

// Manual linear ATX heading scanner. No regex backtracking is involved; all
// inspected characters and trailing trim passes are budget-accounted.
function scanHeading(line, budget) {
  let pos = 0
  while (pos < line.length && pos < 3) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ') break
    pos += 1
  }
  if (pos >= line.length) return null
  if (line[pos] !== '#') {
    chargeWork(budget, 1)
    return null
  }
  let level = 0
  while (pos < line.length && level <= 6) {
    if (line[pos] !== '#') break
    chargeWork(budget, 1)
    level += 1
    pos += 1
  }
  if (level === 0 || level > 6) return null
  if (pos >= line.length) return null
  if (line[pos] !== ' ' && line[pos] !== '\t') {
    chargeWork(budget, 1)
    return null
  }
  while (pos < line.length) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ' && line[pos] !== '\t') break
    pos += 1
  }
  if (pos >= line.length) return null

  let end = line.length
  while (end > pos) {
    chargeWork(budget, 1)
    const char = line[end - 1]
    if (char === ' ' || char === '\t') {
      end -= 1
      continue
    }
    break
  }
  let hashStart = end
  while (hashStart > pos) {
    chargeWork(budget, 1)
    if (line[hashStart - 1] !== '#') break
    hashStart -= 1
  }
  if (hashStart < end) {
    let before = hashStart
    while (before > pos) {
      chargeWork(budget, 1)
      const char = line[before - 1]
      if (char === ' ' || char === '\t') {
        before -= 1
        continue
      }
      break
    }
    end = before
    // Preserve the lazy-group contract for lines such as "# ###".
    if (end <= pos) end = pos + 1
  } else {
    end = hashStart
  }
  if (end <= pos) return null
  return { level, start: pos, end }
}

function isHeadingLine(line, budget) {
  return scanHeading(line, budget) !== null
}

function parseHeading(line, budget) {
  const heading = scanHeading(line, budget)
  if (heading === null) return null
  const text = line.slice(heading.start, heading.end)
  chargeWork(budget, text.length)
  return { type: 'heading', level: heading.level, tokens: parseInline(text, 0, budget) }
}

function parseListMarker(line, budget) {
  let pos = 0
  let indent = 0
  while (pos < line.length) {
    const char = line[pos]
    if (char !== ' ' && char !== '\t') break
    chargeWork(budget, 1)
    indent += char === '\t' ? 4 : 1
    pos += 1
  }
  if (pos >= line.length) return null
  chargeWork(budget, 1)
  const marker = line[pos]
  let ordered = false
  let start = 1
  if (marker === '-' || marker === '+' || marker === '*') {
    pos += 1
  } else if (marker >= '0' && marker <= '9') {
    let digits = 1
    let value = marker.charCodeAt(0) - 48
    pos += 1
    while (pos < line.length && digits < 9) {
      const char = line[pos]
      if (char < '0' || char > '9') break
      chargeWork(budget, 1)
      value = value * 10 + (char.charCodeAt(0) - 48)
      digits += 1
      pos += 1
    }
    if (pos >= line.length || (line[pos] !== '.' && line[pos] !== ')')) {
      if (pos < line.length) chargeWork(budget, 1)
      return null
    }
    chargeWork(budget, 1)
    pos += 1
    ordered = true
    start = value
  } else {
    return null
  }
  let whitespace = 0
  while (pos < line.length) {
    const char = line[pos]
    if (char !== ' ' && char !== '\t') break
    chargeWork(budget, 1)
    whitespace += 1
    pos += 1
  }
  if (whitespace === 0) return null
  const text = line.slice(pos)
  chargeWork(budget, text.length)
  return { indent, ordered, start, text }
}

function parseFenceStart(line, budget) {
  let pos = 0
  while (pos < line.length && pos < 3) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ') break
    pos += 1
  }
  if (pos >= line.length) return null
  if (line[pos] !== '`') {
    chargeWork(budget, 1)
    return null
  }
  let markerLength = 0
  while (pos < line.length && line[pos] === '`') {
    chargeWork(budget, 1)
    markerLength += 1
    pos += 1
  }
  if (markerLength < 3) return null
  while (pos < line.length) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ' && line[pos] !== '\t') break
    pos += 1
  }
  const langStart = pos
  while (pos < line.length) {
    const char = line[pos]
    const code = char.charCodeAt(0)
    const valid = (code >= 48 && code <= 57)
      || (code >= 65 && code <= 90)
      || (code >= 97 && code <= 122)
      || char === '_' || char === '+' || char === '.' || char === '-'
    if (!valid) break
    chargeWork(budget, 1)
    pos += 1
  }
  const lang = line.slice(langStart, pos)
  chargeWork(budget, lang.length)
  while (pos < line.length) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ' && line[pos] !== '\t') return null
    pos += 1
  }
  return { markerLength, lang }
}

function isFenceClose(line, markerLength, budget) {
  let pos = 0
  while (pos < line.length && pos < 3) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ') break
    pos += 1
  }
  if (pos >= line.length) return false
  if (line[pos] !== '`') {
    chargeWork(budget, 1)
    return false
  }
  let count = 0
  while (pos < line.length && line[pos] === '`') {
    chargeWork(budget, 1)
    count += 1
    pos += 1
  }
  if (count < 3) return false
  while (pos < line.length) {
    chargeWork(budget, 1)
    if (line[pos] !== ' ' && line[pos] !== '\t') return false
    pos += 1
  }
  return count >= markerLength
}

function parseList(lines, start, baseIndent, ordered, budget, listDepth) {
  if (listDepth > MARKDOWN_LIMITS.maxListDepth) throw new MarkdownLimitExceeded()
  chargeNode(budget)
  const items = []
  let startNumber = 1
  let index = start
  while (index < lines.length) {
    const line = lines[index]
    if (isBlankLine(line, budget)) {
      let look = index + 1
      while (look < lines.length && isBlankLine(lines[look], budget)) look += 1
      const nextMarker = look < lines.length ? parseListMarker(lines[look], budget) : null
      if (nextMarker && nextMarker.indent === baseIndent && nextMarker.ordered === ordered) {
        index = look
        continue
      }
      break
    }
    const marker = parseListMarker(line, budget)
    if (!marker || marker.indent !== baseIndent || marker.ordered !== ordered) break
    if (items.length === 0 && marker.ordered) startNumber = marker.start
    const parts = [marker.text]
    const children = []
    index += 1
    while (index < lines.length) {
      const current = lines[index]
      if (isBlankLine(current, budget)) break
      const currentMarker = parseListMarker(current, budget)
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
      if (isHeadingLine(current, budget) || parseFenceStart(current, budget)) break
      const indent = leadingIndentWidth(current, budget)
      if (indent > baseIndent + 1) {
        parts.push(trimLine(current, budget))
        index += 1
        continue
      }
      break
    }
    const itemText = parts.join('\n')
    chargeWork(budget, itemText.length)
    chargeNode(budget)
    items.push({ tokens: parseInline(itemText, 0, budget), children })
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
    if (isBlankLine(line, budget)) {
      index += 1
      continue
    }
    const fence = parseFenceStart(line, budget)
    if (fence) {
      index += 1
      const code = []
      while (index < lines.length && !isFenceClose(lines[index], fence.markerLength, budget)) {
        const codeLine = lines[index]
        code.push(codeLine)
        chargeWork(budget, codeLine.length)
        index += 1
      }
      if (index < lines.length) index += 1
      const codeText = code.join('\n')
      chargeWork(budget, codeText.length)
      chargeNode(budget)
      blocks.push({ type: 'code', lang: fence.lang, text: codeText })
      continue
    }
    const heading = parseHeading(line, budget)
    if (heading) {
      chargeNode(budget)
      blocks.push(heading)
      index += 1
      continue
    }
    const marker = parseListMarker(line, budget)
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
      if (isBlankLine(current, budget)
        || parseFenceStart(current, budget)
        || isHeadingLine(current, budget)
        || parseListMarker(current, budget)
      ) break
      paragraph.push(trimLine(current, budget))
      index += 1
    }
    if (paragraph.length) {
      const paragraphText = paragraph.join('\n')
      chargeWork(budget, paragraphText.length)
      chargeNode(budget)
      blocks.push({ type: 'paragraph', tokens: parseInline(paragraphText, 0, budget) })
    } else {
      index += 1
    }
  }

  return blocks
}

function safeHref(raw, budget) {
  chargeWork(budget, raw.length)
  if (raw.length < 7) return null
  const lowerPrefix = raw.slice(0, 8).toLowerCase()
  if (!lowerPrefix.startsWith('http://') && !lowerPrefix.startsWith('https://')) return null
  for (let index = 0; index < raw.length; index += 1) {
    const code = raw.charCodeAt(index)
    if (code <= 32 || code === 127 || code === 60 || code === 62 || code === 34 || code === 39) {
      return null
    }
  }
  try {
    const parsed = new URL(raw)
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null
    if (!parsed.hostname) return null
  } catch {
    return null
  }
  return raw
}

function trimSliceWhitespace(value, budget) {
  let start = 0
  let end = value.length
  while (start < end) {
    chargeWork(budget, 1)
    if (!isMarkdownSpace(value[start])) break
    start += 1
  }
  while (end > start) {
    chargeWork(budget, 1)
    if (!isMarkdownSpace(value[end - 1])) break
    end -= 1
  }
  if (start === 0 && end === value.length) return value
  const trimmed = value.slice(start, end)
  chargeWork(budget, trimmed.length)
  return trimmed
}

function matchLink(text, bracketIndex, budget) {
  if (text[bracketIndex] !== '[') return null
  const closeLabel = findCharWithin(text, ']', bracketIndex + 1, budget)
  if (closeLabel < 0 || text[closeLabel + 1] !== '(') return null
  const closeUrl = findCharWithin(text, ')', closeLabel + 2, budget)
  if (closeUrl < 0) return null
  const labelLength = closeLabel - bracketIndex - 1
  const urlLength = closeUrl - closeLabel - 1
  chargeWork(budget, labelLength + urlLength)
  const label = text.slice(bracketIndex + 1, closeLabel)
  const rawUrl = text.slice(closeLabel + 2, closeUrl)
  const url = trimSliceWhitespace(rawUrl, budget)
  if (!label || !url) return null
  return { label, url, end: closeUrl + 1 }
}

function findDoubleClose(text, start, marker, budget) {
  let index = start
  while (index + 1 < text.length) {
    if (text[index] === '\\') {
      chargeWork(budget, 2)
      index += 2
      continue
    }
    chargeWork(budget, 1)
    if (text[index] === marker) {
      chargeWork(budget, 1)
      if (text[index + 1] === marker) {
        if (index > start && (marker !== '_' || !isWordChar(text[index + 2]))) {
          return index
        }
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
    if (char === '\\' && index + 1 < text.length && isEscapable(text[index + 1])) {
      chargeWork(budget, 2)
      buffer += text[index + 1]
      index += 2
      continue
    }
    if (char === '`') {
      chargeWork(budget, 1)
      let run = 1
      while (text[index + run] === '`') {
        chargeWork(budget, 1)
        run += 1
      }
      const close = findBacktickRun(text, run, index + run, budget)
      if (close > index + run) {
        const codeLength = close - (index + run)
        chargeWork(budget, codeLength)
        const rawCode = text.slice(index + run, close)
        chargeWork(budget, rawCode.length)
        const codeText = rawCode.includes('\n') ? rawCode.split('\n').join(' ') : rawCode
        chargeWork(budget, codeText.length)
        flush()
        pushToken({ type: 'code', text: codeText })
        index = close + run
        continue
      }
      const delimiter = '`'.repeat(run)
      chargeWork(budget, run)
      buffer += delimiter
      index += run
      continue
    }
    if (char === '!' && text[index + 1] === '[') {
      const image = matchLink(text, index + 1, budget)
      if (image) {
        chargeWork(budget, image.end - index)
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
          chargeWork(budget, link.end - index)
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
        const close = findDoubleClose(text, index + 2, char, budget)
        if (close > index + 2) {
          const innerLength = close - (index + 2)
          chargeWork(budget, innerLength)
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
          const innerLength = close - (index + 1)
          chargeWork(budget, innerLength)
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
