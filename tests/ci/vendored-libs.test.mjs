// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// Vendored legacy-UI library checks: Bootstrap must be the 3.4.1 files
// that html/themes/default/index.html references, and the vendored EJS
// extension matcher must regex-escape every metacharacter in the
// configured extension (the previous code escaped none of it).
//
// Run from the repository root:
//   node --test tests/ci/vendored-libs.test.mjs

import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'
import vm from 'node:vm'

const REPO_ROOT = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  '../..'
)
const THEME = path.join(REPO_ROOT, 'html/themes/default')

async function readThemeFile(relative) {
  return readFile(path.join(THEME, relative), 'utf8')
}

async function loadEjs() {
  const source = await readThemeFile('js/ejs.js')
  const sandbox = { console }
  vm.createContext(sandbox)
  vm.runInContext(source, sandbox, { filename: 'ejs.js' })
  assert.equal(typeof sandbox.EJS, 'function', 'ejs.js should define global EJS')
  return sandbox.EJS
}

function ejsWithExt(EJS, ext) {
  const instance = {}
  EJS.prototype.set_options.call(instance, { ext })
  return instance
}

test('index.html references resolve to Bootstrap 3.4.1 files', async () => {
  const indexHtml = await readThemeFile('index.html')
  const refs = [
    ...indexHtml.matchAll(/(?:href|src)="(\/themes\/default\/bootstrap\/[^"]+)"/g)
  ].map((match) => match[1])
  const cssRef = refs.find((ref) => ref.endsWith('bootstrap/css/bootstrap.min.css'))
  const jsRef = refs.find((ref) => ref.endsWith('bootstrap/js/bootstrap.min.js'))
  assert.ok(cssRef, 'index.html should load bootstrap.min.css')
  assert.ok(jsRef, 'index.html should load bootstrap.min.js')

  for (const ref of [cssRef, jsRef]) {
    const relative = ref.replace('/themes/default/', '')
    const contents = await readThemeFile(relative)
    assert.ok(
      contents.includes('Bootstrap v3.4.1'),
      `${relative} referenced by index.html should be Bootstrap 3.4.1`
    )
    assert.equal(contents.includes('Bootstrap v3.3.5'), false, `${relative} should not be 3.3.5`)
  }
})

test('vendored Bootstrap core files are 3.4.1 with MIT headers', async () => {
  const coreFiles = [
    'bootstrap/css/bootstrap.css',
    'bootstrap/css/bootstrap.min.css',
    'bootstrap/css/bootstrap-theme.css',
    'bootstrap/css/bootstrap-theme.min.css',
    'bootstrap/js/bootstrap.js',
    'bootstrap/js/bootstrap.min.js'
  ]
  for (const relative of coreFiles) {
    const contents = await readThemeFile(relative)
    assert.ok(contents.includes('Bootstrap v3.4.1'), `${relative} should be 3.4.1`)
    assert.equal(contents.includes('Bootstrap v3.3.5'), false, `${relative} should not be 3.3.5`)
    assert.ok(/Licensed under (the )?MIT/.test(contents), `${relative} should keep its MIT header`)
  }
})

test('jQuery satisfies the Bootstrap 3.4.1 version requirement', async () => {
  // Bootstrap 3.4.1 rejects jQuery < 1.9.1 and jQuery >= 4; the vendored
  // jQuery 1.11.3 header/API version is inside that range.
  const jquery = await readThemeFile('bootstrap/js/jquery-1.11.3.min.js')
  assert.ok(jquery.includes('jQuery v1.11.3'), 'vendored jQuery should be 1.11.3')
  const bootstrap = await readThemeFile('bootstrap/js/bootstrap.js')
  assert.ok(bootstrap.includes('Bootstrap v3.4.1'), 'Bootstrap should be 3.4.1')
  assert.ok(
    bootstrap.includes('requires jQuery version 1.9.1 or higher, but lower than version 4'),
    'Bootstrap 3.4.1 should accept jQuery 1.11.3'
  )
})

test('bootstrap-select.min.css is v1.7.5 CSS, not saved HTML', async () => {
  const contents = await readThemeFile('bootstrap/css/bootstrap-select.min.css')
  const trimmed = contents.trimStart()
  assert.equal(
    trimmed.toLowerCase().startsWith('<!doctype html'),
    false,
    'bootstrap-select.min.css should be CSS, not a saved HTML page'
  )
  assert.ok(trimmed.startsWith('/*!'), 'stylesheet should start with its licence banner')
  assert.ok(contents.includes('Bootstrap-select v1.7.5'), 'should carry the v1.7.5 header')
  assert.ok(
    contents.includes('Copyright 2013-2015 bootstrap-select'),
    'should keep the bootstrap-select copyright line'
  )
  assert.ok(contents.includes('Licensed under MIT'), 'should keep its MIT header')
  assert.ok(contents.includes('.bootstrap-select'), 'should contain bootstrap-select CSS rules')
})

test('EJS escapes every dot in a multi-dot extension', async () => {
  const EJS = await loadEjs()
  const instance = ejsWithExt(EJS, '.tar.ejs')
  assert.equal(instance.extMatch.test('archive.tar.ejs'), true)
  assert.equal(
    instance.extMatch.test('archive.tarXejs'),
    false,
    'second dot in extension must be escaped, not a wildcard'
  )
  assert.equal(instance.extMatch.test('archiveXtar.ejs'), false)
})

test('EJS escapes non-dot regex metacharacters in the extension', async () => {
  const EJS = await loadEjs()
  const plus = ejsWithExt(EJS, '.ejs+')
  assert.equal(plus.extMatch.test('template.ejs+'), true)
  assert.equal(
    plus.extMatch.test('template.ejssss'),
    false,
    'plus in extension must be literal, not a quantifier'
  )

  const paren = ejsWithExt(EJS, '.(ejs)')
  assert.equal(paren.extMatch.test('template.(ejs)'), true)
  assert.equal(
    paren.extMatch.test('template.ejs'),
    false,
    'parentheses in extension must be literal, not a group'
  )
})

test('EJS endExt appends a literal multi-dot extension only when absent', async () => {
  const EJS = await loadEjs()
  const instance = ejsWithExt(EJS, '.tar.ejs')
  EJS.ext = '.tar.ejs'
  assert.equal(EJS.endExt('archive', instance.extMatch), 'archive.tar.ejs')
  assert.equal(EJS.endExt('archive.tar.ejs', instance.extMatch), 'archive.tar.ejs')
  assert.equal(
    EJS.endExt('archive.tarXejs', instance.extMatch),
    'archive.tarXejs.tar.ejs'
  )
})

test('EJS default .ejs extension and rendering still work', async () => {
  const EJS = await loadEjs()
  const instance = ejsWithExt(EJS, '.ejs')
  assert.equal(instance.extMatch.test('template.ejs'), true)
  assert.equal(instance.extMatch.test('templateXejs'), false)
  const rendered = new EJS({ text: 'Hello <%= name %>' }).render({ name: 'World' })
  assert.equal(rendered, 'Hello World')
})
