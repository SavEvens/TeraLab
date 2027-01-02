<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<script>
import { computed, defineComponent, h } from 'vue'
import { parseAssistantMarkdown } from '../markdown'

const HEADING_TAGS = ['h3', 'h4', 'h5', 'h6']

function renderInline(tokens) {
  return (tokens || []).map((token) => {
    if (token.type === 'code') {
      return h('code', { class: 'ai-md-inline-code' }, token.text)
    }
    if (token.type === 'strong') {
      return h('strong', renderInline(token.children))
    }
    if (token.type === 'em') {
      return h('em', renderInline(token.children))
    }
    if (token.type === 'link') {
      return h('a', {
        href: token.href,
        target: '_blank',
        rel: 'noopener noreferrer nofollow'
      }, renderInline(token.children))
    }
    return token.text
  })
}

function renderBlock(block) {
  if (block.type === 'fallback') {
    return h('p', {
      class: 'ai-md-paragraph ai-md-fallback',
      'data-md-fallback': 'true'
    }, block.text)
  }
  if (block.type === 'heading') {
    const tag = HEADING_TAGS[Math.min(HEADING_TAGS.length - 1, Math.max(0, block.level - 1))]
    return h(tag, { class: 'ai-md-heading' }, renderInline(block.tokens))
  }
  if (block.type === 'list') {
    const tag = block.ordered ? 'ol' : 'ul'
    const props = { class: 'ai-md-list' }
    if (block.ordered && block.start && block.start !== 1) props.start = block.start
    return h(tag, props, block.items.map((item) => h('li', [
      ...renderInline(item.tokens),
      ...(item.children || []).map(renderBlock)
    ])))
  }
  if (block.type === 'code') {
    const code = h('code', block.lang ? { 'data-language': block.lang } : {}, block.text)
    return h('pre', { class: 'ai-md-code' }, [code])
  }
  return h('p', { class: 'ai-md-paragraph' }, renderInline(block.tokens || []))
}

export default defineComponent({
  name: 'AiMarkdown',
  props: {
    source: { type: String, default: '' }
  },
  setup(props) {
    const blocks = computed(() => parseAssistantMarkdown(props.source))
    return () => h(
      'div',
      { class: 'ai-message-markdown', 'data-test': 'assistant-markdown' },
      blocks.value.map(renderBlock)
    )
  }
})
</script>
