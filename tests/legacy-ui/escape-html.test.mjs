// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Unit tests for escapeHtml() in the legacy theme
// (html/themes/default/js/escape.js).
//
// Run from the repository root:
//   node --test tests/legacy-ui/escape-html.test.mjs

import assert from 'node:assert/strict'
import { createRequire } from 'node:module'
import { test } from 'node:test'

const require = createRequire(import.meta.url)
const { escapeHtml } = require('../../html/themes/default/js/escape.js')

test('escapeHtml escapes &, <, >, double quote, single quote and backtick', () => {
  assert.equal(escapeHtml(`&<>"'` + '`'), '&amp;&lt;&gt;&quot;&#39;&#96;')
})

test('escapeHtml replaces every occurrence, not just the first', () => {
  assert.equal(escapeHtml('<<>>&&""'), '&lt;&lt;&gt;&gt;&amp;&amp;&quot;&quot;')
  assert.equal(escapeHtml("a'b'c"), 'a&#39;b&#39;c')
})

test('escapeHtml neutralises markup and attribute breakouts', () => {
  assert.equal(
    escapeHtml('<script>alert(1)</script>'),
    '&lt;script&gt;alert(1)&lt;/script&gt;'
  )
  assert.equal(
    escapeHtml('" onmouseover="alert(1)'),
    '&quot; onmouseover=&quot;alert(1)'
  )
  assert.ok(!escapeHtml('<img src=x onerror=alert(1)>').includes('<'))
})

test('escapeHtml treats existing entities as raw text (single pass)', () => {
  // Input is raw text; an ampersand that already looks like an
  // entity must still be escaped so it cannot smuggle markup.
  assert.equal(escapeHtml('&lt;b&gt;'), '&amp;lt;b&amp;gt;')
})

test('escapeHtml leaves plain text unchanged', () => {
  assert.equal(escapeHtml('eth0 (uplink) 192.168.1.1:80'), 'eth0 (uplink) 192.168.1.1:80')
  assert.equal(escapeHtml(''), '')
})

test('escapeHtml coerces non-string values and maps nullish to empty', () => {
  assert.equal(escapeHtml(null), '')
  assert.equal(escapeHtml(undefined), '')
  assert.equal(escapeHtml(0), '0')
  assert.equal(escapeHtml(42), '42')
  assert.equal(escapeHtml(false), 'false')
})
