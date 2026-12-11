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

test('batch B: form builders escape values interpolated into form HTML', () => {
  const folder = sliceBetween(functionsJs, 'function printFormFolder(', 'function printFormImport(')
  for (const needle of [
    `value="' + escapeHtml(path) + '"`,
    `value="' + escapeHtml(name) + '"`,
    `value="' + escapeHtml(original) + '"`
  ]) assertContains(folder, needle, 'printFormFolder')

  const importForm = sliceBetween(functionsJs, 'function printFormImport(', 'function printFormLab(')
  assertContains(importForm, `value="' + escapeHtml(path) + '"`, 'printFormImport path')

  const lab = sliceBetween(functionsJs, 'function printFormLab(', 'function printFormNetwork(')
  for (const needle of [
    `value="' + escapeHtml(path) + '"`,
    `value="' + escapeHtml(name) + '"`,
    `value="' + escapeHtml(version) + '"`,
    `value="' + escapeHtml(author) + '"`,
    `>' + escapeHtml(description) + '</textarea>`,
    `>' + escapeHtml(body) + '</textarea>`,
    `value="' + escapeHtml(scripttimeout) + '"`
  ]) assertContains(lab, needle, 'printFormLab')
  assertNotContains(lab, `>' + description + '</textarea>`, 'printFormLab raw description')
  assertNotContains(lab, `>' + body + '</textarea>`, 'printFormLab raw body')

  const network = sliceBetween(functionsJs, 'function printFormNetwork(', 'function printFormNode(')
  for (const needle of [
    `value="' + escapeHtml(id) + '"`,
    `value="' + escapeHtml(name) + '"`,
    `value="' + escapeHtml(left) + '"`,
    `value="' + escapeHtml(top) + '"`,
    `value="' + escapeHtml(key) + '">' + escapeHtml(value) + '</option>'`
  ]) assertContains(network, needle, 'printFormNetwork')

  const nodeForm = sliceBetween(functionsJs, 'function printFormNode(', 'function printFormNodeConfigs(')
  assertContains(nodeForm, `'<option value="' + escapeHtml(key) + '">' + escapeHtml(value) + '</option>'`, 'printFormNode template option')

  const nodeLinks = sliceBetween(functionsJs, 'function printFormNodeInterfaces(', 'function printPictureInForm(')
  assertContains(nodeLinks, `value="' + escapeHtml(values['node_id']) + '"`, 'node interfaces node_id')
  assert.equal(countOccurrences(nodeLinks, `escapeHtml(interfc['name'])`), 4)
  assert.equal(countOccurrences(nodeLinks, `name="interfc[' + escapeHtml(interfc_id) + ']"`), 4)
  assert.equal(countOccurrences(nodeLinks, `escapeHtml(link_id)`), 4)
  assert.equal(countOccurrences(nodeLinks, `escapeHtml(link)`), 4)
  assertContains(nodeLinks, `escapeHtml(node_id) + ':' + escapeHtml(link_id)`, 'serial link option value')
  assertNotContains(nodeLinks, `">' + link + '</option>'`, 'raw link label')

  const picture = sliceBetween(functionsJs, 'function printFormPicture(', 'function printFormUser(')
  assert.equal(countOccurrences(picture, `value="' + escapeHtml(name) + '"`), 2)
  assert.equal(countOccurrences(picture, `>' + escapeHtml(map) + '</textarea>`), 2)
  assertContains(picture, `data-path="' + escapeHtml(values['id']) + '"`, 'picture id attr quoted+escaped')
  assertContains(picture, `alt="' + escapeHtml(values['name']) + '"`, 'picture alt')
  assertContains(picture, `width="' + escapeHtml(values['width']) + '"`, 'picture width')
  assertContains(picture, `height="' + escapeHtml(values['height']) + '"`, 'picture height')
  assertContains(picture, `escapeHtml($('#lab-viewport').attr('data-path'))`, 'picture src lab path')
  assertNotContains(picture, `data-path=' + values['id'] + '>`, 'picture unquoted id attr')

  const user = sliceBetween(functionsJs, 'function printFormUser(', 'function printLabPreview(')
  for (const needle of [
    `value="' + escapeHtml(username) + '"`,
    `value="' + escapeHtml(name) + '"`,
    `value="' + escapeHtml(email) + '"`,
    `value="' + escapeHtml(expiration) + '"`,
    `value="' + escapeHtml(pod) + '"`,
    `value="' + escapeHtml(pexpiration) + '"`,
    `value="' + escapeHtml(key) + '">' + escapeHtml(value) + '</option>'`
  ]) assertContains(user, needle, 'printFormUser')
})

test('batch B: createNodeListRow escapes every node/template value', () => {
  const fn = sliceBetween(functionsJs, 'function createNodeListRow(', 'function printListNodes(')
  for (const needle of [
    `escapeHtml(template_values['type'])`,
    `escapeHtml(node_values['left'])`,
    `escapeHtml(node_values['top'])`,
    `escapeHtml(value_name)`,
    `escapeHtml(template)`,
    `escapeHtml(value_cpu)`,
    `escapeHtml(value_idlepc)`,
    `escapeHtml(value_nvram)`,
    `escapeHtml(value_ram)`,
    `escapeHtml(value_ethernet)`,
    `escapeHtml(value_serial)`,
    `escapeHtml(value_console)`
  ]) assertContains(fn, needle, 'createNodeListRow value')
  assert.equal(countOccurrences(fn, `escapeHtml(list_key)`), 4)
  assert.equal(countOccurrences(fn, `escapeHtml(list_value)`), 4)
  assert.equal(countOccurrences(fn, `escapeHtml(checkTemplateValue(template_values['options'],'name'))`), 7)
  assert.ok(countOccurrences(fn, `escapeHtml(id)`) >= 20, 'createNodeListRow escapes id at every site')
  assertNotContains(fn, `value="' + value_name + '"`, 'raw node name value')
  assertNotContains(fn, `value="' + template + '"`, 'raw template value')
})

test('batch B: adjacent sink printFormNodeConfigs escapes config data in <pre>', () => {
  // Adjacent to the alerted sinks (direct .html() write): node startup
  // config text is user-authored lab content and must render as text.
  const fn = sliceBetween(functionsJs, 'function printFormNodeConfigs(', 'function printFormCustomShape(')
  assertContains(fn, `value="' + escapeHtml(values['id']) + '"`, 'config id')
  assertContains(fn, `<pre>' + escapeHtml(values['data']) + '</pre>`, 'config data pre')
  assertNotContains(fn, `<pre>' + values['data'] + '</pre>`, 'raw config data')
})

test('batch B: shape/text forms escape coordinate values (defence in depth)', () => {
  const shape = sliceBetween(functionsJs, 'function printFormCustomShape(', 'function printFormText(')
  assertContains(shape, `value="' + escapeHtml(left) + '"`, 'shape left')
  assertContains(shape, `value="' + escapeHtml(top) + '"`, 'shape top')
  const text = sliceBetween(functionsJs, 'function printFormText(', 'function printNodesMap(')
  assertContains(text, `value="' + escapeHtml(left) + '"`, 'text left')
  assertContains(text, `value="' + escapeHtml(top) + '"`, 'text top')
})

test('batch C: lab-info, config and picture lists escape server names (alert #49)', () => {
  const labBody = sliceBetween(actionsJs, "'.action-labbodyget'", '// Edit/print lab network')
  for (const needle of [
    `escapeHtml(info['name'])`,
    `escapeHtml(info['description'])`,
    `escapeHtml(info['id'])`
  ]) assertContains(labBody, needle, 'labbodyget info')
  assertNotContains(labBody, `'<h1>' + info['name'] + '</h1>'`, 'raw lab name')

  const configs = sliceBetween(actionsJs, "'.action-configsget'", '// Change opacity')
  assertContains(configs, `data-path="' + escapeHtml(key) + '"`, 'config key')
  assertContains(configs, `escapeHtml(config['name'])`, 'config name')
  assertNotContains(configs, `">' + config['name']`, 'raw config name')

  const pictures = sliceBetween(actionsJs, "'.action-picturesget', function", '// Get picture list old')
  assert.equal(countOccurrences(pictures, `escapeHtml(key)`), 2)
  assertContains(pictures, `title="' + escapeHtml(title) + '"`, 'picture title attr')
  assertContains(pictures, `escapeHtml(picture['name'].split(' ')[0])`, 'picture name text')
  assertNotContains(pictures, `">' + picture['name'].split(' ')[0] + '</a>`, 'raw picture name')
})

test('batch C: network/text-object list tables escape row values (alert #49)', () => {
  const networks = sliceBetween(functionsJs, 'function printListNetworks(', 'function checkTemplateValue(')
  assert.equal(countOccurrences(networks, `escapeHtml(value['id'])`), 4)
  assert.equal(countOccurrences(networks, `escapeHtml(value['name'])`), 3)
  assertContains(networks, `escapeHtml(value['type'])`, 'network type')
  assertContains(networks, `escapeHtml(value['count'])`, 'network count')
  assertNotContains(networks, `<td>' + value['name'] + '</td>`, 'raw network name cell')

  const texts = sliceBetween(functionsJs, 'function printListTextobjects(', 'function printPageAuthentication(')
  assert.equal(countOccurrences(texts, `escapeHtml(value['id'])`), 3)
  assert.equal(countOccurrences(texts, `escapeHtml(value['name'])`), 2)
  assertContains(texts, `escapeHtml(value['type'])`, 'text object type')
  assertNotContains(texts, `<td>' + value['name'] + '</td>`, 'raw text object name cell')
  // The text column is the rendered custom-text markup, escaped at
  // render time in actions.js (escapeHtml(...).replace(/\n/g, '<br>'));
  // it is re-emitted as HTML by design and must stay that way.
  assertContains(texts, `'<td>' + text + '</td>'`, 'pre-escaped text markup column')
})

test('batch D: object context menus escape DOM-read names/ids in body attrs (alerts #53/#54)', () => {
  // Node menu: title is the DOM data-name (node name) + id; every
  // menu item repeats data-path/data-name with both values.
  assert.equal(countOccurrences(actionsJs, `data-path="' + escapeHtml(node_id) + '" data-name="' + escapeHtml(title) + '"`), 7)
  // Network menu: same pattern twice on one line.
  assert.equal(countOccurrences(actionsJs, `data-path="' + escapeHtml(network_id) + '" data-name="' + escapeHtml(title) + '"`), 2)
  // Text-object menu items.
  assert.equal(countOccurrences(actionsJs, `data-path="' + escapeHtml(textObject_id) + '"`), 5)
  assertNotContains(actionsJs, `data-name="' + title + '"`, 'raw title in menu data-name')
  assertNotContains(actionsJs, `data-path="' + node_id + '" data-name="`, 'raw node_id in menu data-path')
})

test('batch D: nodeClicked interface menu escapes network/node/interface names (alerts #53/#54)', () => {
  // contextMenuInterfaces() delegates node clicks to nodeClicked().
  const fn = sliceBetween(actionsJs, 'function nodeClicked(', 'function networkClicked(')
  assertContains(fn, `escapeHtml(networks[object['network_id']].name)`, 'connected network name')
  assertContains(fn, `escapeHtml(nodes[object['remote_id']].name)`, 'remote node name')
  assertContains(fn, `escapeHtml(object['remote_if_name'])`, 'remote interface name')
  assert.equal(countOccurrences(fn, `escapeHtml(object['network_id'])`), 2)
  assert.equal(countOccurrences(fn, `escapeHtml(object['name'])`), 6)
  assert.equal(countOccurrences(fn, `escapeHtml(node_id)`), 3)
  assert.equal(countOccurrences(fn, `escapeHtml(object.id)`), 2)
  assert.equal(countOccurrences(fn, `escapeHtml(networkId)`), 2)
  assertNotContains(fn, `+ object['name'] +`, 'raw interface name interpolation')
  assertNotContains(fn, `+ networks[object['network_id']].name`, 'raw network name interpolation')
})

test('batch D: stopped-node and old picture menus escape names (alerts #53/#54)', () => {
  const stopped = sliceBetween(actionsJs, '//show context menu when node is off', "addMessage('danger', message)")
  assert.equal(countOccurrences(stopped, `escapeHtml(node.name)`), 2)
  assert.equal(countOccurrences(stopped, `escapeHtml(node_id)`), 2)
  assertNotContains(stopped, `data-name="' + node.name + '"`, 'raw node name attr')

  const oldPictures = sliceBetween(actionsJs, "'.action-picturesget-stop'", '//Detele picture')
  assertContains(oldPictures, `data-path="' + escapeHtml(key) + '"`, 'old picture key')
  assert.equal(countOccurrences(oldPictures, `escapeHtml(picture['name'])`), 2)
  assertNotContains(oldPictures, `title="' + picture['name'] + '"`, 'raw picture name title')

  const delPicture = sliceBetween(actionsJs, "'.delete-picture'", 'addModal(title, body')
  assertContains(delPicture, `data-path="' + escapeHtml(picture_id) + '"`, 'delete picture id')
})
