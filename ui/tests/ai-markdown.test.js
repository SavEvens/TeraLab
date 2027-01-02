// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import * as markdownModule from '../src/markdown'
import AiMarkdown from '../src/components/AiMarkdown.vue'

describe('AI assistant Markdown renderer', () => {
  it('renders headings, paragraphs, emphasis, inline code, lists, code fences and safe links', () => {
    const source = [
      '# Topology summary',
      '## Observations',
      '',
      'R1 is **connected** to *Net-1* with `eth0` and see [docs](https://example.test/docs).',
      '',
      '- one item',
      '- second item',
      '',
      '1. first step',
      '2. second step',
      '',
      '```text',
      'R1 eth0 -> Net-1',
      '```'
    ].join('\n')
    const wrapper = mount(AiMarkdown, { props: { source } })

    expect(wrapper.get('[data-test="assistant-markdown"]').classes()).toContain('ai-message-markdown')
    expect(wrapper.get('h3.ai-md-heading').text()).toBe('Topology summary')
    expect(wrapper.get('h4.ai-md-heading').text()).toBe('Observations')
    expect(wrapper.findAll('.ai-md-paragraph')).toHaveLength(1)
    expect(wrapper.get('.ai-md-paragraph strong').text()).toBe('connected')
    expect(wrapper.get('.ai-md-paragraph em').text()).toBe('Net-1')
    expect(wrapper.get('code.ai-md-inline-code').text()).toBe('eth0')
    expect(wrapper.findAll('ul.ai-md-list li').map((item) => item.text())).toEqual(['one item', 'second item'])
    expect(wrapper.findAll('ol.ai-md-list li').map((item) => item.text())).toEqual(['first step', 'second step'])
    expect(wrapper.get('pre.ai-md-code code').text()).toBe('R1 eth0 -> Net-1')

    const link = wrapper.get('a')
    expect(link.attributes('href')).toBe('https://example.test/docs')
    expect(link.attributes('rel')).toBe('noopener noreferrer nofollow')
    expect(link.attributes('target')).toBe('_blank')
    expect(link.text()).toBe('docs')
    wrapper.unmount()
  })

  it('renders raw HTML and image notation as escaped text and refuses dangerous links', () => {
    const source = [
      'Keep <script>alert(1)</script> and <img src="https://images.example.test/x.png" onerror="alert(1)"> as text.',
      '',
      '![remote image](https://images.example.test/pic.png)',
      '',
      '[bad](javascript:alert(1)) [data](data:text/html,hi) [vb](vbscript:msgbox(1)) [file](file:///etc/passwd) [proto](//evil.example/x)',
      '',
      '[quote](https://example.test/" onmouseover="alert(1)) [good](https://example.test/ok)'
    ].join('\n')
    const wrapper = mount(AiMarkdown, { props: { source } })
    const root = wrapper.get('[data-test="assistant-markdown"]')

    expect(wrapper.find('script').exists()).toBe(false)
    expect(wrapper.find('img').exists()).toBe(false)
    expect(root.text()).toContain('<script>alert(1)</script>')
    expect(root.text()).toContain('<img src="https://images.example.test/x.png" onerror="alert(1)">')
    expect(root.text()).toContain('![remote image](https://images.example.test/pic.png)')
    expect(root.text()).toContain('[bad](javascript:alert(1))')
    expect(root.text()).toContain('[data](data:text/html,hi)')
    expect(root.text()).toContain('[proto](//evil.example/x)')
    expect(root.text()).toContain('[quote](https://example.test/" onmouseover="alert(1))')

    const anchors = wrapper.findAll('a')
    expect(anchors).toHaveLength(1)
    expect(anchors[0].attributes('href')).toBe('https://example.test/ok')
    expect(anchors[0].attributes('rel')).toBe('noopener noreferrer nofollow')
    expect(wrapper.find('[onerror]').exists()).toBe(false)
    expect(wrapper.find('[onmouseover]').exists()).toBe(false)
    expect(root.html()).toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
    expect(root.html()).toContain('&lt;img src="https://images.example.test/x.png" onerror="alert(1)"&gt;')
    wrapper.unmount()
  })

  it('keeps fenced code content literal and tolerates unclosed markup', () => {
    const source = [
      '```html',
      'const unsafe = "<img src=x onerror=alert(1)>"',
      '**not bold inside code**',
      '```',
      '',
      '**unclosed emphasis and [partial link](https://example.test'
    ].join('\n')
    const wrapper = mount(AiMarkdown, { props: { source } })

    expect(wrapper.find('img').exists()).toBe(false)
    const code = wrapper.get('pre.ai-md-code code')
    expect(code.text()).toContain('const unsafe = "<img src=x onerror=alert(1)>"')
    expect(code.text()).toContain('**not bold inside code**')
    expect(wrapper.get('.ai-md-paragraph').text()).toContain('**unclosed emphasis and [partial link](https://example.test')
    expect(wrapper.findAll('strong')).toHaveLength(0)
    expect(wrapper.findAll('a')).toHaveLength(0)
    wrapper.unmount()
  })

  it('exposes deterministic work/node bounds and memoizes parsing per content', () => {
    expect(markdownModule.MARKDOWN_LIMITS).toEqual({
      workFactor: 12,
      minWork: 8192,
      nodeFactor: 2,
      minNodes: 512,
      maxNodes: 10000,
      maxInlineDepth: 6,
      maxListDepth: 12
    })
    const source = '## Heading\n\nR1 uses **bold** and `code` with [docs](https://example.test/docs).'
    const first = markdownModule.parseAssistantMarkdown(source)
    const second = markdownModule.parseAssistantMarkdown(source)
    expect(second).toBe(first)
    expect(first.some((block) => block.type === 'fallback')).toBe(false)
  })

  it('keeps substantial valid assistant Markdown in formatted mode below the caps', () => {
    const lines = []
    for (let index = 0; index < 500; index += 1) {
      lines.push(
        `### Section ${index}`,
        '',
        `R${index} is **connected** to \`Net-${index}\` and see [reference](https://example.test/${index}).`,
        '',
        '- observation',
        '- suggestion',
        ''
      )
    }
    const source = lines.join('\n')
    expect(source.length).toBeGreaterThan(60000)
    expect(source.length).toBeLessThanOrEqual(65536)
    const blocks = markdownModule.parseAssistantMarkdown(source)
    expect(blocks.some((block) => block.type === 'fallback')).toBe(false)
    expect(blocks.some((block) => block.type === 'heading')).toBe(true)
    expect(blocks.some((block) => block.type === 'list')).toBe(true)
  })

  it('falls back to exact escaped plain text for repeated-scan and near-cap ambiguous inputs', () => {
    const unsafeSuffix = '\n\n<script>alert(1)</script> [unsafe](javascript:alert(1)) ![remote](https://images.example.test/markdown-fallback.png)'
    const unmatchedBackticks = []
    for (let run = 40; run >= 1; run -= 1) {
      unmatchedBackticks.push('`'.repeat(run) + 'a'.repeat(120))
    }
    const fixtures = [
      {
        name: 'unclosed link brackets',
        source: '[a '.repeat(1800) + unsafeSuffix
      },
      {
        name: 'unclosed image brackets',
        source: '![a '.repeat(1200) + unsafeSuffix
      },
      {
        name: 'ambiguous spaced emphasis delimiters',
        source: '*a '.repeat(1800) + unsafeSuffix
      },
      {
        name: 'unclosed underscore emphasis delimiters',
        source: '_a '.repeat(1800) + unsafeSuffix
      },
      {
        name: 'unmatched descending backtick runs',
        source: unmatchedBackticks.join('') + unsafeSuffix
      }
    ]
    for (const fixture of fixtures) {
      const blocks = markdownModule.parseAssistantMarkdown(fixture.source)
      expect(blocks, fixture.name).toHaveLength(1)
      expect(blocks[0].type, fixture.name).toBe('fallback')
      expect(blocks[0].text, fixture.name).toBe(fixture.source)
    }
  })

  it('falls back without truncation when the render node bound is exceeded', () => {
    const source = '**a**'.repeat(6000)
    const blocks = markdownModule.parseAssistantMarkdown(source)
    expect(blocks).toHaveLength(1)
    expect(blocks[0].type).toBe('fallback')
    expect(blocks[0].text).toBe(source)
  })

  it('renders fallback answers as full escaped literal text with no links or resources', () => {
    const suffix = '\n\n<script>alert(1)</script> [unsafe](javascript:alert(1)) ![remote](https://images.example.test/markdown-fallback.png)'
    const source = '![a '.repeat(1200) + suffix
    expect(markdownModule.parseAssistantMarkdown(source)).toHaveLength(1)
    expect(markdownModule.parseAssistantMarkdown(source)[0].type).toBe('fallback')
    const wrapper = mount(AiMarkdown, { props: { source } })

    const fallback = wrapper.get('[data-md-fallback="true"]')
    expect(fallback.text()).toBe(source)
    expect(wrapper.findAll('a')).toHaveLength(0)
    expect(wrapper.findAll('img')).toHaveLength(0)
    expect(wrapper.findAll('script')).toHaveLength(0)
    expect(wrapper.html()).toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
    expect(fallback.classes()).toContain('ai-md-fallback')
    wrapper.unmount()
  })

  it('preserves long valid ATX headings, trailing trim, code fences and inline code exactly', () => {
    markdownModule.clearMarkdownParseCache()
    const headingText = 'Heading-' + 'a'.repeat(30000)
    const headingLine = `# ${headingText}  ##  `
    const codeLine = 'const backtick = "`";'
    const codeBlockSource = ['', '```text', codeLine.repeat(1200), '```', ''].join('\n')
    const inlineCodeRun = '`'.repeat(30000)
    const inlineCodeSource = `${inlineCodeRun} code ${inlineCodeRun}`

    const headingBlocks = markdownModule.parseAssistantMarkdown(headingLine)
    expect(headingBlocks).toHaveLength(1)
    expect(headingBlocks[0].type).toBe('heading')
    expect(headingBlocks[0].tokens.map((token) => token.text).join('')).toBe(headingText)

    const codeBlocks = markdownModule.parseAssistantMarkdown(codeBlockSource)
    expect(codeBlocks).toHaveLength(1)
    expect(codeBlocks[0].type).toBe('code')
    expect(codeBlocks[0].text).toBe(codeLine.repeat(1200))

    const inlineBlocks = markdownModule.parseAssistantMarkdown(inlineCodeSource)
    expect(inlineBlocks).toHaveLength(1)
    expect(inlineBlocks[0].type).toBe('paragraph')
    expect(inlineBlocks[0].tokens).toHaveLength(1)
    expect(inlineBlocks[0].tokens[0].type).toBe('code')
    expect(inlineBlocks[0].tokens[0].text).toBe(' code ')
  })

  it('keeps unusual trailing-hash ATX heading content exact without superlinear matching', () => {
    markdownModule.clearMarkdownParseCache()
    const content = 'a'.repeat(16000)
    const firstHashRun = '#'.repeat(15000)
    const closingHashRun = '#'.repeat(14000)
    const source = `# ${content} ${firstHashRun} ${closingHashRun}`
    expect(source.length).toBeGreaterThan(44000)
    const started = performance.now()
    const blocks = markdownModule.parseAssistantMarkdown(source)
    const elapsed = performance.now() - started
    expect(blocks).toHaveLength(1)
    expect(blocks[0].type).toBe('heading')
    expect(blocks[0].tokens.map((token) => token.text).join('')).toBe(`${content} ${firstHashRun}`)
    expect(elapsed).toBeLessThan(1000)
  })

  it('scans long backtick needles without prefix-comparison blowup', () => {
    markdownModule.clearMarkdownParseCache()
    const runLength = 6000
    const block = '`'.repeat(runLength - 1) + 'a'
    const source = '`'.repeat(runLength) + block.repeat(8)
    expect(source.length).toBeGreaterThan(50000)
    const started = performance.now()
    const blocks = markdownModule.parseAssistantMarkdown(source)
    const elapsed = performance.now() - started
    expect(blocks).not.toHaveLength(0)
    expect(blocks[0].type).toBe('paragraph')
    expect(blocks.some((blockItem) => blockItem.type === 'fallback')).toBe(false)
    expect(elapsed).toBeLessThan(300)
  })

  it('falls back safely for excessive nested lists without losing text', () => {
    markdownModule.clearMarkdownParseCache()
    const listLines = []
    for (let depth = 0; depth < 16; depth += 1) {
      listLines.push(`${'  '.repeat(depth)}- level ${depth}`)
    }
    const listSource = listLines.join('\n')
    const listBlocks = markdownModule.parseAssistantMarkdown(listSource)
    expect(listBlocks).toHaveLength(1)
    expect(listBlocks[0].type).toBe('fallback')
    expect(listBlocks[0].text).toBe(listSource)
  })
})
