// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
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
})
