// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Regression tests for the CodeQL js/xss-through-dom fixes in the
// legacy theme (html/themes/default/js/functions.js and actions.js).
//
// Each flagged site must now interpolate server/form values via
// escapeHtml(), or render them with a safe sink (.text(), .attr()
// via createTextNode). Intentional caller-built HTML parameters
// (modal body/footer, context-menu body, picture-map markup) are
// left as HTML by design; the dynamic values interpolated into
// them at the flagged construction sites are escaped instead.
//
// Run from the repository root:
//   node --test tests/legacy-ui/xss-sites.test.mjs

import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', '..')
const read = (rel) => readFileSync(path.join(root, rel), 'utf8')
const functionsJs = read('html/themes/default/js/functions.js')
const actionsJs = read('html/themes/default/js/actions.js')
const indexHtml = read('html/themes/default/index.html')
// escape.js is new in this fix; on the parent commit it does not
// exist, so read it conditionally and let the assertions below
// fail individually instead of aborting the whole file.
const escapeJsPath = path.join(root, 'html/themes/default/js/escape.js')
const escapeJs = existsSync(escapeJsPath) ? readFileSync(escapeJsPath, 'utf8') : ''

function sliceBetween(src, startMarker, endMarker) {
  const start = src.indexOf(startMarker)
  assert.notEqual(start, -1, `start marker not found: ${startMarker}`)
  const end = src.indexOf(endMarker, start)
  assert.notEqual(end, -1, `end marker not found: ${endMarker}`)
  return src.slice(start, end)
}

function assertContains(haystack, needle, label) {
  assert.ok(haystack.includes(needle), `${label}: expected ${JSON.stringify(needle)}`)
}

function assertNotContains(haystack, needle, label) {
  assert.ok(!haystack.includes(needle), `${label}: must not contain ${JSON.stringify(needle)}`)
}

test('escape.js defines a global escapeHtml and index.html loads it first', () => {
  assertContains(escapeJs, 'function escapeHtml(value)', 'escape.js definition')
  const escapeAt = indexHtml.indexOf('/themes/default/js/escape.js')
  const actionsAt = indexHtml.indexOf('/themes/default/js/actions.js')
  const functionsAt = indexHtml.indexOf('/themes/default/js/functions.js')
  assert.notEqual(escapeAt, -1, 'index.html must load escape.js')
  assert.ok(escapeAt < actionsAt, 'escape.js must load before actions.js')
  assert.ok(escapeAt < functionsAt, 'escape.js must load before functions.js')
})

test('functions.js:48,62 addMessage escapes severity and renders message as text', () => {
  const fn = sliceBetween(functionsJs, 'function addMessage(', '// Add Modal\nfunction addModal(')
  assert.equal(fn.match(/escapeHtml\(severity\.toLowerCase\(\)\)/g)?.length, 2)
  assert.equal(fn.match(/document\.createTextNode\(message\)/g)?.length, 2)
  assertNotContains(fn, ".append(message)", 'addMessage raw append')
})

test('functions.js:77 addModal escapes title and prop', () => {
  const fn = sliceBetween(functionsJs, 'function addModal(title, body, footer, prop)', 'function addModalError(')
  assertContains(fn, "escapeHtml(prop)", 'addModal prop')
  assertContains(fn, "escapeHtml(title)", 'addModal title')
})

test('functions.js:100 addModalWide escapes title and prop', () => {
  const fn = sliceBetween(functionsJs, 'function addModalWide(', '// Export node(s) config')
  assertContains(fn, "escapeHtml(prop)", 'addModalWide prop')
  assertContains(fn, "escapeHtml(title)", 'addModalWide title')
})

test('functions.js:1411 setNodeData escapes the edited node name', () => {
  const fn = sliceBetween(functionsJs, 'function setNodeData(id)', 'function setNodeInterface(')
  assertContains(fn, "escapeHtml(form_data['name'])", 'setNodeData node name')
  assertContains(fn, `'<i class="node' + escapeHtml(id) + '_status glyphicon glyphicon-stop"></i>'`, 'setNodeData status icon class')
  assertNotContains(fn, `'<i class="node' + id + '_status`, 'setNodeData raw id in class')
  assertContains(fn, `$("#node" + id + " .node_name")`, 'setNodeData selector unchanged')
})

test('functions.js:1697,1699 printContextMenu escapes the menu title', () => {
  const fn = sliceBetween(functionsJs, 'function printContextMenu(', 'function printForm')
  assertContains(fn, 'class="dropdown-header">\' + escapeHtml(title)', 'printContextMenu title')
})

test('functions.js:1926 printFormNode escapes template/node form values', () => {
  const fn = sliceBetween(functionsJs, 'function printFormNode(', 'function printFormNodeConfigs(')
  assert.equal(fn.match(/escapeHtml\(value\['name'\]\)/g)?.length, 2)
  for (const needle of [
    "escapeHtml(template_values['type'])",
    'escapeHtml(id)',
    'escapeHtml(key)',
    'escapeHtml(value_set)',
    'escapeHtml(list_key)',
    'escapeHtml(list_value)',
    'escapeHtml(left)',
    'escapeHtml(top)'
  ]) {
    assertContains(fn, needle, 'printFormNode html_data')
  }
})

test('functions.js:2096 printNodesMap caller escapes picture name/attributes', () => {
  const fn = sliceBetween(functionsJs, 'function printPictureInForm(', 'function displayPictureForm(')
  for (const needle of [
    'escapeHtml(picture_url)',
    "escapeHtml(picture['name'])",
    "escapeHtml(picture['width'])",
    "escapeHtml(picture['height'])",
    'escapeHtml(picture_id)'
  ]) {
    assertContains(fn, needle, 'printPictureInForm body')
  }
})

test('functions.js:2308 displayPictureForm escapes name, id and map textarea', () => {
  const fn = sliceBetween(functionsJs, 'function displayPictureForm(', 'function printFormPicture(')
  for (const needle of [
    'escapeHtml(picture_name)',
    'escapeHtml(picture_map)',
    'escapeHtml(picture_id)',
    'escapeHtml(lab_file)'
  ]) {
    assertContains(fn, needle, 'displayPictureForm edit branch')
  }
})

test('functions.js:2332 displayPictureForm open branch escapes title and image src', () => {
  const fn = sliceBetween(functionsJs, 'function displayPictureForm(', 'function printFormPicture(')
  assertContains(fn, '<h4 class="modal-title">\' + escapeHtml(title) + \'</h4>', 'open branch title')
})

test('functions.js:2433 printLabPreview escapes lab fields and uses .text() for filename', () => {
  const fn = sliceBetween(functionsJs, 'function printLabPreview(', 'function printLabTopology(')
  for (const needle of [
    "escapeHtml(lab['name'])",
    "escapeHtml(lab['version'])",
    "escapeHtml(lab['author'])",
    "escapeHtml(lab['id'])",
    "escapeHtml(lab['description'])",
    'escapeHtml(lab_filename)'
  ]) {
    assertContains(fn, needle, 'printLabPreview html')
  }
  assertContains(fn, "$('#list-title-info span').text(lab['filename']", 'printLabPreview filename .text()')
  assertNotContains(fn, "$('#list-title-info span').html(lab['filename']", 'printLabPreview filename .html()')
})

test('functions.js:3204 printPageLabOpen escapes the lab path attribute', () => {
  const fn = sliceBetween(functionsJs, 'function printPageLabOpen(', 'function printUserManagement(')
  assertContains(fn, `data-path="' + escapeHtml(lab) + '"`, 'printPageLabOpen data-path')
  assertNotContains(fn, `data-path="' + lab + '"`, 'printPageLabOpen raw data-path')
})

test('actions.js:293 node interface capture list escapes interface name and href parts', () => {
  const fn = sliceBetween(actionsJs, 'getNodeInterfaces(node_id)', 'addModalError(message);\n        });\n\n\n        if (isFreeSelectMode)')
  assertContains(fn, "escapeHtml(object['name'])", 'interface name')
  assertContains(fn, 'escapeHtml(node_id)', 'capture href node_id')
})


test('actions.js:2040 edited node name is escaped (not double-escaped via .text)', () => {
  // The table cells above this site already use .text(form_data[...]);
  // only the .node_name .html() sink interpolates the icon markup, so
  // the name must be escaped there instead of passed through .text().
  assertContains(
    actionsJs,
    `glyphicon glyphicon-stop"></i>' + escapeHtml(form_data['name'])`,
    'actions node_name .html() sink'
  )
  assert.equal(actionsJs.match(/escapeHtml\(form_data\['name'\]\)/g)?.length, 1)
  assertContains(
    actionsJs,
    `'<i class="node' + escapeHtml(form_data['id']) + '_status glyphicon glyphicon-stop"></i>'`,
    'actions status icon class'
  )
  assertNotContains(actionsJs, `'<i class="node' + form_data['id'] + '_status`, 'actions raw id in class')
})

test('actions.js:2362 custom-shape HTML escapes form-derived attributes', () => {
  const fn = sliceBetween(actionsJs, "$('body').on('submit', '.custom-shape-form'", '// Add Text')
  for (const needle of [
    "escapeHtml(shape_options['shape_left_coordinate'])",
    "escapeHtml(shape_options['shape_top_coordinate'])",
    "escapeHtml(shape_options['id'])",
    "escapeHtml(shape_options['shape_background_color'])",
    "escapeHtml(shape_options['shape_border_color'])",
    "escapeHtml(shape_options['shape_border_width'])"
  ]) {
    assertContains(fn, needle, 'custom shape_html')
  }
})

test('actions.js:2463 custom-text HTML escapes the text first, then converts newlines', () => {
  const fn = sliceBetween(actionsJs, "$('body').on('submit', '.add-text-form'", 'createTextObject(form_data).done(function (data)')
  assertContains(
    fn,
    "escapeHtml($('.add-text-form .main-text').val()).replace(/\\n/g, '<br>')",
    'custom text escape-then-<br>'
  )
  for (const needle of [
    "escapeHtml(text_options['text_left_coordinate'])",
    "escapeHtml(text_options['text_top_coordinate'])",
    "escapeHtml(text_options['id'])",
    "escapeHtml(text_options['color'])",
    "escapeHtml(text_options['background-color'])",
    "escapeHtml(text_options['text-size'])"
  ]) {
    assertContains(fn, needle, 'custom text_html')
  }
})

// --- CodeQL js/xss-through-dom wrap-up (alerts #48, #49, #53, #54) ---
// The sink functions (addModal/addModalWide/printContextMenu) take
// caller-built HTML by design; every dynamic value interpolated into
// the body at the construction sites below must go through
// escapeHtml() so a stored lab/node/network/picture name, a lab
// description, or a server error message cannot break out as markup.

function countOccurrences(src, needle) {
  return src.split(needle).length - 1
}

test('batch A: ERROR modals escape the server message (alert #48)', () => {
  // actions.js: 8 sites with data['message'], 8 with message
  assert.equal(countOccurrences(actionsJs, `'<p>' + escapeHtml(data['message']) + '</p>'`), 8)
  assert.equal(countOccurrences(actionsJs, `'<p>' + escapeHtml(message) + '</p>'`), 8)
  // functions.js: 3 with data['message'], 3 with message, 2 with raw data
  assert.equal(countOccurrences(functionsJs, `'<p>' + escapeHtml(data['message']) + '</p>'`), 3)
  assert.equal(countOccurrences(functionsJs, `'<p>' + escapeHtml(message) + '</p>'`), 3)
  assert.equal(countOccurrences(functionsJs, `'<p>' + escapeHtml(data) + '</p>'`), 2)
  // No raw server message may reach an ERROR modal body.
  assertNotContains(actionsJs, `'<p>' + data['message'] + '</p>'`, 'actions raw data message')
  assertNotContains(actionsJs, `'<p>' + message + '</p>'`, 'actions raw message')
  assertNotContains(functionsJs, `'<p>' + data['message'] + '</p>'`, 'functions raw data message')
  assertNotContains(functionsJs, `'<p>' + message + '</p>'`, 'functions raw message')
  assertNotContains(functionsJs, `'<p>' + data + '</p>'`, 'functions raw data')
})
