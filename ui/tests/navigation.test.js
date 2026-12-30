// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.mock('../src/api', () => ({
  api: {
    labs: vi.fn(),
    trash: vi.fn(),
    createLab: vi.fn(),
    moveLab: vi.fn(),
    deleteLab: vi.fn(),
    duplicateLab: vi.fn(),
    importLab: vi.fn(),
    exportLab: vi.fn(),
    restoreLab: vi.fn(),
    purgeLab: vi.fn(),
    stopLab: vi.fn(),
    startLab: vi.fn(),
    wipeLab: vi.fn(),
    job: vi.fn(),
    host: vi.fn(),
    settings: vi.fn(),
    saveSettings: vi.fn(),
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    maintenance: vi.fn(),
    demoStatus: vi.fn(),
    demoSweep: vi.fn(),
    logs: vi.fn(),
    tokens: vi.fn(),
    createToken: vi.fn(),
    users: vi.fn(),
    images: vi.fn(),
    dockerImages: vi.fn(),
    labNodeConsole: vi.fn(),
    labNodeStart: vi.fn(),
    labNodeStop: vi.fn(),
    labNodeWipe: vi.fn(),
    templates: vi.fn(),
    template: vi.fn(),
    version: vi.fn(),
    health: vi.fn(),
    me: vi.fn(),
    logout: vi.fn()
  },
  setCsrf: vi.fn(),
  setCsrfRefreshHandler: vi.fn(),
  setUnauthorizedHandler: vi.fn(),
  ApiError: class ApiError extends Error {}
}))

import { api } from '../src/api'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import App from '../src/App.vue'
// jsdom does not apply media-query CSS, so assert the mobile visibility rule
// at source level here; Chromium Tab behaviour is covered by the E2E suite.
const shellStyles = readFileSync(resolve(process.cwd(), 'src/style.css'), 'utf8')
import router from '../src/router'
import { session } from '../src/stores/session'
import AboutView from '../src/views/AboutView.vue'
import AppliancesView from '../src/views/AppliancesView.vue'
import LabsView from '../src/views/LabsView.vue'
import NotFoundView from '../src/views/NotFoundView.vue'
import SystemView from '../src/views/SystemView.vue'

beforeEach(() => {
  vi.resetAllMocks()
  session.ready = true
  session.user = { id: 'user1', username: 'admin', role: 'admin' }
  api.labs.mockResolvedValue({ data: [] })
  api.trash.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.templates.mockResolvedValue({ data: [{ id: 'linux', name: 'Linux', kind: 'qemu', source: 'builtin' }] })
  api.host.mockResolvedValue({
    data: { load1: 0.1, load5: 0.1, load15: 0.1, cpu_usage_percent: 5, disk_free_bytes: 1, disk_total_bytes: 2, nodes: [], engines: [], interfaces: [] }
  })
  api.settings.mockResolvedValue({ data: { timezone: 'UTC', console_default: 'telnet', session_ttl: 3600, max_upload_bytes: 33554432 } })
  api.saveSettings.mockImplementation(async (payload) => ({ data: payload }))
  api.aiSettings.mockResolvedValue({ data: aiSettingsFixture() })
  api.saveAiSettings.mockResolvedValue({ data: aiSettingsFixture() })
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'mcp', message: 'MCP connection succeeded.' } })
  api.logs.mockResolvedValue({ data: { lines: [] } })
  api.tokens.mockResolvedValue({ data: [] })
  api.users.mockResolvedValue({ data: [] })
  api.version.mockResolvedValue({
    product: 'TeraLab',
    version: '1.7-dev',
    license: 'AGPL-3.0-or-later',
    source: 'https://example.test/source',
    components: []
  })
  api.health.mockResolvedValue({ version: '1.7-dev' })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

function aiSettingsFixture() {
  return {
    ai_enabled: true,
    mcp_enabled: true,
    configured: { mcp_token: false, provider_api_key: false },
    settings: {
      mcp_server: 'builtin',
      mcp_server_url: '/mcp',
      mcp_server_approved: true,
      provider: 'local',
      model: 'test-model',
      endpoint: 'https://model.example.test/v1',
      provider_endpoint_approved: true,
      updated_at: 1
    },
    providers: [
      { id: 'local', label: 'Local test model', url: 'https://model.example.test/v1', models: ['test-model'] }
    ],
    mcp_servers: [{ id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true }],
    starter_actions: [],
    context_notice: 'Only saved lab data is sent; node configurations, console output and secrets are excluded.'
  }
}

function testRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div />' } },
      { path: '/labs/:id', name: 'editor', component: { template: '<div />' } },
      { path: '/appliances', name: 'appliances', component: { template: '<div />' } },
      { path: '/system', name: 'system', component: { template: '<div />' } }
    ]
  })
}

async function mountAt(component, path) {
  const localRouter = testRouter()
  await localRouter.push(path)
  await localRouter.isReady()
  const wrapper = mount(component, { global: { plugins: [localRouter] } })
  await flushPromises()
  return { wrapper, router: localRouter }
}

const clickButton = async (wrapper, label) => {
  const button = wrapper.findAll('button').find((candidate) => candidate.text() === label)
  expect(button, `button "${label}"`).toBeTruthy()
  await button.trigger('click')
  await flushPromises()
}

describe('App mobile navigation drawer', () => {
  const mountShell = async () => {
    const localRouter = testRouter()
    await localRouter.push('/labs')
    await localRouter.isReady()
    const wrapper = mount(App, {
      attachTo: document.body,
      global: {
        plugins: [localRouter],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    await flushPromises()
    return { wrapper, router: localRouter }
  }

  const openDrawer = async (wrapper) => {
    await wrapper.find('.nav-toggle').trigger('click')
    await flushPromises()
    expect(wrapper.find('nav#primary-nav.rail-open').exists()).toBe(true)
  }

  it('labels the toggle and opens the drawer with the first link focused', async () => {
    const { wrapper } = await mountShell()
    const toggle = wrapper.find('.nav-toggle')

    expect(toggle.exists()).toBe(true)
    expect(toggle.attributes('type')).toBe('button')
    expect(toggle.attributes('aria-controls')).toBe('primary-nav')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    expect(toggle.attributes('aria-label')).toBe('Open navigation')

    await openDrawer(wrapper)
    expect(wrapper.find('.nav-toggle').attributes('aria-expanded')).toBe('true')
    expect(wrapper.find('.nav-toggle').attributes('aria-label')).toBe('Close navigation')
    expect(wrapper.find('.nav-scrim').exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.find('#primary-nav .rail-link').element)
    wrapper.unmount()
  })

  it('closes the drawer on a route change and returns focus to the toggle', async () => {
    const { wrapper, router: localRouter } = await mountShell()
    await openDrawer(wrapper)
    expect(document.activeElement).toBe(wrapper.find('#primary-nav .rail-link').element)

    await localRouter.push('/appliances')
    await flushPromises()

    expect(wrapper.find('nav#primary-nav.rail-open').exists()).toBe(false)
    expect(wrapper.find('.nav-scrim').exists()).toBe(false)
    expect(wrapper.find('.nav-toggle').attributes('aria-expanded')).toBe('false')
    expect(document.activeElement).toBe(wrapper.find('.nav-toggle').element)
    wrapper.unmount()
  })

  const mobileCssBlock = () => {
    for (const match of shellStyles.matchAll(/@media \(max-width: 820px\)\s*\{/g)) {
      let depth = 0
      let end = match.index
      for (let index = match.index + match[0].length - 1; index < shellStyles.length; index += 1) {
        if (shellStyles[index] === '{') depth += 1
        else if (shellStyles[index] === '}') {
          depth -= 1
          if (depth === 0) { end = index + 1; break }
        }
      }
      const block = shellStyles.slice(match.index, end)
      if (block.includes('.rail {') && block.includes('.nav-scrim')) return block
    }
    return ''
  }

  const compactCssBlock = () => {
    const start = shellStyles.indexOf('@media (max-width: 1180px)')
    if (start === -1) return ''
    return shellStyles.slice(start, shellStyles.indexOf('@media (max-width: 820px)', start))
  }

  it('takes the closed mobile drawer out of the tab order via visibility', () => {
    const mobileCss = mobileCssBlock()
    expect(mobileCss).not.toBe('')
    const closedRail = /\.rail\s*\{([^}]*)\}/.exec(mobileCss)?.[1] || ''
    const openRail = /\.rail\.rail-open\s*\{([^}]*)\}/.exec(mobileCss)?.[1] || ''

    expect(closedRail).toContain('visibility: hidden')
    expect(closedRail).not.toMatch(/transition:[^;]*visibility/)
    expect(openRail).toContain('visibility: visible')
  })

  it('starts the mobile drawer and scrim at the viewport top and keeps the toggle standalone', () => {
    const mobileCss = mobileCssBlock()
    const closedRail = /\.rail\s*\{([^}]*)\}/.exec(mobileCss)?.[1] || ''
    const scrim = /\.nav-scrim\s*\{([^}]*)\}/.exec(mobileCss)?.[1] || ''
    const toggle = /\.nav-toggle\s*\{([^}]*)\}/.exec(mobileCss)?.[1] || ''

    expect(closedRail).toContain('top: 0')
    expect(closedRail).not.toMatch(/top:\s*48px/)
    expect(scrim).toContain('inset: 0')
    expect(scrim).not.toMatch(/48px/)
    expect(toggle).toContain('display: inline-flex')
    expect(mobileCss).toContain('.app-main')
  })

  it('keeps a compact brand mark and discoverable account identity on the compact rail', () => {
    const compactCss = compactCssBlock()
    expect(compactCss).not.toBe('')
    expect(compactCss).toMatch(/\.brand-word\s*\{[^}]*display:\s*none/)
    expect(compactCss).toMatch(/\.account-text\s*\{[^}]*display:\s*none/)
    expect(compactCss).toMatch(/\.account-avatar\s*\{[^}]*display:\s*(?:inline-)?flex/)
  })

  it('locks the non-bare shell to the viewport without a top bar and keeps the rail footer pinned', () => {
    const lockedShell = /\.app-shell:not\(\.bare\)\s*\{([^}]*)\}/.exec(shellStyles)?.[1] || ''
    const rail = /\.rail\s*\{([^}]*)\}/.exec(shellStyles)?.[1] || ''
    const footer = /\.rail-footer\s*\{([^}]*)\}/.exec(shellStyles)?.[1] || ''

    expect(lockedShell).toContain('height: 100dvh')
    expect(shellStyles).not.toMatch(/^\.topbar\s*\{/m)
    expect(shellStyles).not.toMatch(/^\.topbar-link\s*\{/m)
    expect(shellStyles).not.toContain('.ai-settings-view')
    expect(rail).toContain('min-height: 0')
    expect(rail).toContain('overflow-y: auto')
    // margin-top:auto only pins the footer when the rail's height is bounded
    // by the locked shell instead of growing with page content.
    expect(footer).toContain('margin-top: auto')
    expect(footer).not.toContain('text-transform: uppercase')
  })

  it('removes the top bar, moves the brand into the rail, and renders the account card above the version', async () => {
    session.user = { id: 'user9', username: 'AdaMixedCase', role: 'editor' }
    const { wrapper } = await mountShell()

    expect(wrapper.find('header').exists()).toBe(false)
    expect(wrapper.find('.topbar').exists()).toBe(false)
    expect(wrapper.find('.rail-footer-status').exists()).toBe(false)
    expect(wrapper.find('.rail-footer .dot').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('System online')
    expect(wrapper.find('a[aria-label="AI and MCP settings"]').exists()).toBe(false)

    const nav = wrapper.get('#primary-nav')
    const brand = nav.get('a.brand')
    expect(brand.attributes('href')).toBe('/labs')
    expect(brand.text()).toContain('TeraLab')
    expect(brand.element.compareDocumentPosition(nav.get('.rail-link').element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()

    const links = nav.findAll('.rail-link')
    expect(links.map((link) => link.text().trim())).toEqual(['Labs', 'Appliances', 'System'])
    expect(links.map((link) => link.attributes('href'))).toEqual(['/labs', '/appliances', '/system'])

    const card = wrapper.get('.rail-footer .account-card')
    expect(card.get('.account-username').text()).toBe('AdaMixedCase')
    expect(card.get('.account-username').attributes('title')).toBe('AdaMixedCase')
    expect(card.get('.account-role').text()).toBe('editor')
    expect(card.get('.account-identity').attributes('tabindex')).toBe('0')
    expect(card.get('.account-identity').attributes('aria-label')).toContain('AdaMixedCase')
    const logout = card.get('button[aria-label="Log out"]')
    expect(logout.attributes('type')).toBe('button')
    expect(logout.attributes('title')).toBe('Log out')

    const version = wrapper.get('.rail-footer .rail-footer-version')
    expect(version.text()).toContain('TeraLab')
    expect(version.text()).toContain('v1.7-dev')
    expect(card.element.compareDocumentPosition(version.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    wrapper.unmount()
  })

  it('closes an open drawer and clears the scrim when resized above the mobile breakpoint', async () => {
    let mediaListener = null
    const media = {
      matches: true,
      addEventListener: (event, listener) => { if (event === 'change') mediaListener = listener },
      removeEventListener: vi.fn()
    }
    vi.stubGlobal('matchMedia', vi.fn(() => media))
    const { wrapper } = await mountShell()
    await openDrawer(wrapper)
    expect(mediaListener).toBeTypeOf('function')

    media.matches = false
    mediaListener({ matches: false })
    await flushPromises()

    expect(wrapper.find('nav#primary-nav.rail-open').exists()).toBe(false)
    expect(wrapper.find('.nav-scrim').exists()).toBe(false)
    expect(document.activeElement).not.toBe(wrapper.find('.nav-toggle').element)
    wrapper.unmount()
  })

  it('anchors the page background to the viewport without tiling', () => {
    const body = /^body\s*\{([^}]*)\}/m.exec(shellStyles)?.[1] || ''

    expect(body).toContain('background-repeat: no-repeat')
    expect(body).toContain('background-attachment: fixed')
  })

  it('closes the drawer on Escape and returns focus to the toggle', async () => {
    const { wrapper } = await mountShell()
    await openDrawer(wrapper)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()

    expect(wrapper.find('nav#primary-nav.rail-open').exists()).toBe(false)
    expect(wrapper.find('.nav-scrim').exists()).toBe(false)
    expect(wrapper.find('.nav-toggle').attributes('aria-expanded')).toBe('false')
    expect(document.activeElement).toBe(wrapper.find('.nav-toggle').element)
    wrapper.unmount()
  })

  it('closes the drawer when the scrim is clicked', async () => {
    const { wrapper } = await mountShell()
    await openDrawer(wrapper)

    await wrapper.find('.nav-scrim').trigger('click')
    await flushPromises()

    expect(wrapper.find('nav#primary-nav.rail-open').exists()).toBe(false)
    expect(wrapper.find('.nav-scrim').exists()).toBe(false)
    expect(document.activeElement).toBe(wrapper.find('.nav-toggle').element)
    wrapper.unmount()
  })
})

describe('router redirects', () => {
  it('redirects legacy deep links to the new destinations', async () => {
    await router.push('/templates?from=bookmark')
    expect(router.currentRoute.value.name).toBe('appliances')
    expect(router.currentRoute.value.path).toBe('/appliances')
    expect(router.currentRoute.value.query.tab).toBe('templates')
    expect(router.currentRoute.value.query.from).toBe('bookmark')

    await router.push('/images?from=bookmark')
    expect(router.currentRoute.value.name).toBe('appliances')
    expect(router.currentRoute.value.query.tab).toBe('images')
    expect(router.currentRoute.value.query.from).toBe('bookmark')

    await router.push('/about?from=bookmark')
    expect(router.currentRoute.value.name).toBe('system')
    expect(router.currentRoute.value.path).toBe('/system')
    expect(router.currentRoute.value.query.tab).toBe('About')
    expect(router.currentRoute.value.query.from).toBe('bookmark')
  })

  it('keeps the legacy route names usable', async () => {
    await router.push({ name: 'templates', query: { from: 'nav' } })
    expect(router.currentRoute.value.name).toBe('appliances')
    expect(router.currentRoute.value.query.tab).toBe('templates')
    expect(router.currentRoute.value.query.from).toBe('nav')

    await router.push({ name: 'images', query: { from: 'nav' } })
    expect(router.currentRoute.value.query.tab).toBe('images')
    expect(router.currentRoute.value.query.from).toBe('nav')

    await router.push({ name: 'about', query: { from: 'nav' } })
    expect(router.currentRoute.value.query.tab).toBe('About')
    expect(router.currentRoute.value.query.from).toBe('nav')
  })

  it('redirects /ai-settings to the System AI & MCP tab while preserving query parameters', async () => {
    await router.push('/ai-settings?from=bookmark&tab=Host')
    expect(router.currentRoute.value.name).toBe('system')
    expect(router.currentRoute.value.path).toBe('/system')
    expect(router.currentRoute.value.query.tab).toBe('AI & MCP')
    expect(router.currentRoute.value.query.from).toBe('bookmark')
    expect(router.currentRoute.value.hash).toBe('#ai-mcp')

    await router.push({ name: 'ai-settings', query: { from: 'nav', tab: 'Tokens' } })
    expect(router.currentRoute.value.name).toBe('system')
    expect(router.currentRoute.value.query.tab).toBe('AI & MCP')
    expect(router.currentRoute.value.query.from).toBe('nav')
    expect(router.currentRoute.value.hash).toBe('#ai-mcp')
  })
})

describe('SystemView AI & MCP deep link', () => {
  const mountSystemSettings = async (path) => {
    const localRouter = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/system', name: 'system', component: { template: '<div />' } }]
    })
    await localRouter.push(path)
    await localRouter.isReady()
    const wrapper = mount(SystemView, {
      attachTo: document.body,
      global: { plugins: [localRouter] }
    })
    await flushPromises()
    return { wrapper, router: localRouter }
  }

  const stubScroll = () => {
    const original = HTMLElement.prototype.scrollIntoView
    const scrollIntoView = vi.fn()
    HTMLElement.prototype.scrollIntoView = scrollIntoView
    return {
      scrollIntoView,
      restore: () => { HTMLElement.prototype.scrollIntoView = original }
    }
  }

  it('focuses and scrolls the AI & MCP heading for the deep link and clears the fragment on tab change', async () => {
    const scroll = stubScroll()
    try {
      const { wrapper, router: localRouter } = await mountSystemSettings('/system?tab=Settings#ai-mcp')
      const heading = wrapper.get('#ai-mcp h2')
      expect(wrapper.get('[role="tab"][aria-selected="true"]').text()).toBe('AI & MCP')
      expect(localRouter.currentRoute.value.query.tab).toBe('AI & MCP')
      expect(localRouter.currentRoute.value.hash).toBe('')
      expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)
      expect(heading.attributes('tabindex')).toBe('-1')
      expect(document.activeElement).toBe(heading.element)
      expect(scroll.scrollIntoView).toHaveBeenCalled()

      const callsBeforeTabChange = scroll.scrollIntoView.mock.calls.length
      await clickButton(wrapper, 'Host')
      await flushPromises()
      expect(localRouter.currentRoute.value.query.tab).toBe('Host')
      expect(localRouter.currentRoute.value.hash).toBe('')
      document.activeElement?.blur?.()

      await clickButton(wrapper, 'Settings')
      await flushPromises()
      expect(localRouter.currentRoute.value.query.tab).toBe('Settings')
      expect(localRouter.currentRoute.value.hash).toBe('')
      expect(scroll.scrollIntoView.mock.calls.length).toBe(callsBeforeTabChange)
      expect(document.activeElement).not.toBe(wrapper.get('#ai-mcp h2').element)
      wrapper.unmount()
    } finally {
      scroll.restore()
    }
  })

  it('does not force scroll or focus on an ordinary Settings visit', async () => {
    const scroll = stubScroll()
    try {
      const { wrapper } = await mountSystemSettings('/system?tab=Settings')
      const heading = wrapper.get('#ai-mcp h2')
      expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
      expect(scroll.scrollIntoView).not.toHaveBeenCalled()
      expect(document.activeElement).not.toBe(heading.element)
      wrapper.unmount()
    } finally {
      scroll.restore()
    }
  })

  it('reveals the heading when the deep link arrives while already on System', async () => {
    const scroll = stubScroll()
    try {
      const { wrapper, router: localRouter } = await mountSystemSettings('/system?tab=Host')
      expect(wrapper.get('[role="tab"][aria-selected="true"]').text()).toBe('Host')
      await localRouter.push('/system?tab=Settings#ai-mcp')
      await flushPromises()
      expect(localRouter.currentRoute.value.query.tab).toBe('AI & MCP')
      expect(localRouter.currentRoute.value.hash).toBe('')
      expect(wrapper.get('[role="tab"][aria-selected="true"]').text()).toBe('AI & MCP')
      expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)
      expect(document.activeElement).toBe(wrapper.get('#ai-mcp h2').element)
      expect(scroll.scrollIntoView).toHaveBeenCalled()
      wrapper.unmount()
    } finally {
      scroll.restore()
    }
  })

  it('rechecks the heading position after asynchronous settings load', async () => {
    const scroll = stubScroll()
    let resolveSettings
    api.settings.mockReturnValueOnce(new Promise((resolve) => { resolveSettings = resolve }))
    try {
      const { wrapper } = await mountSystemSettings('/system?tab=Settings#ai-mcp')
      const callsBeforeLoad = scroll.scrollIntoView.mock.calls.length
      resolveSettings({ data: { timezone: 'UTC', console_default: 'telnet', session_ttl: 3600, max_upload_bytes: 33554432 } })
      await flushPromises()
      await flushPromises()
      expect(scroll.scrollIntoView.mock.calls.length).toBeGreaterThan(callsBeforeLoad)
      expect(document.activeElement).toBe(wrapper.get('#ai-mcp h2').element)
      wrapper.unmount()
    } finally {
      scroll.restore()
    }
  })
})

describe('LabsView create-project dialog', () => {
  const mountLabs = async () => {
    const localRouter = testRouter()
    await localRouter.push('/labs')
    await localRouter.isReady()
    const wrapper = mount(LabsView, {
      global: {
        plugins: [localRouter],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    await flushPromises()
    return { wrapper, router: localRouter }
  }

  it('creates a project with a folder, closes the dialog, and opens the editor', async () => {
    api.createLab.mockResolvedValue({ data: { id: 'new1', name: 'Dialog Lab' } })
    api.moveLab.mockResolvedValue({ data: { id: 'new1' } })
    const { wrapper, router: localRouter } = await mountLabs()
    expect(wrapper.find('.empty').text()).toContain('Create a project, drop a `.unl` file, or import one.')

    await clickButton(wrapper, 'Create project')
    expect(wrapper.find('.create-project').exists()).toBe(true)

    const inputs = wrapper.find('.create-project').findAll('input')
    await inputs[0].setValue('Dialog Lab')
    await inputs[1].setValue('e2e-folder')
    await wrapper.find('.create-project form').trigger('submit')
    await flushPromises()

    expect(api.createLab).toHaveBeenCalledWith({ name: 'Dialog Lab', networks: [], nodes: [] })
    expect(api.moveLab).toHaveBeenCalledWith('new1', 'e2e-folder')
    expect(wrapper.find('.create-project').exists()).toBe(false)
    expect(localRouter.currentRoute.value.name).toBe('editor')
    expect(localRouter.currentRoute.value.params.id).toBe('new1')

    await localRouter.push('/labs')
    await flushPromises()
    await clickButton(wrapper, 'Create project')
    const reopened = wrapper.find('.create-project').findAll('input')
    expect(reopened[0].element.value).toBe('')
    expect(reopened[1].element.value).toBe('')
    wrapper.unmount()
  })

  it('opens the editor after creating a project from YAML', async () => {
    api.importLab.mockResolvedValue({ data: { id: 'yaml1', name: 'Yaml Lab' }, meta: { warnings: [] } })
    const { wrapper, router: localRouter } = await mountLabs()

    await clickButton(wrapper, 'Create project')
    await wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'From YAML').trigger('click')
    await flushPromises()
    await wrapper.find('textarea[aria-label="Lab YAML"]').setValue('name: Yaml Lab\nnodes: {}\n')
    await wrapper.find('.create-project form.yaml-form').trigger('submit')
    await flushPromises()

    expect(api.importLab).toHaveBeenCalled()
    expect(wrapper.find('.create-project').exists()).toBe(false)
    expect(localRouter.currentRoute.value.name).toBe('editor')
    expect(localRouter.currentRoute.value.params.id).toBe('yaml1')
    wrapper.unmount()
  })

  it('reloads the list instead of navigating when the created lab has no id', async () => {
    api.createLab.mockResolvedValue({ data: { name: 'Untitled' } })
    const { wrapper, router: localRouter } = await mountLabs()

    await clickButton(wrapper, 'Create project')
    await wrapper.find('.create-project').findAll('input')[0].setValue('Untitled')
    await wrapper.find('.create-project form').trigger('submit')
    await flushPromises()

    expect(localRouter.currentRoute.value.name).toBe('labs')
    expect(api.labs).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('dismisses the dialog with Cancel and resets the fields', async () => {
    const { wrapper } = await mountLabs()

    await clickButton(wrapper, 'Create project')
    const inputs = wrapper.find('.create-project').findAll('input')
    await inputs[0].setValue('Cancelled Lab')
    await inputs[1].setValue('cancelled-folder')
    await clickButton(wrapper, 'Cancel')

    expect(wrapper.find('.create-project').exists()).toBe(false)

    await clickButton(wrapper, 'Create project')
    const reopened = wrapper.find('.create-project').findAll('input')
    expect(reopened[0].element.value).toBe('')
    expect(reopened[1].element.value).toBe('')
    wrapper.unmount()
  })

  it('closes the dialog on Escape', async () => {
    const { wrapper } = await mountLabs()

    await clickButton(wrapper, 'Create project')
    expect(wrapper.find('.create-project').exists()).toBe(true)

    await wrapper.find('.modal-backdrop').trigger('keydown', { key: 'Escape' })
    await flushPromises()

    expect(wrapper.find('.create-project').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps a create error inside the dialog', async () => {
    api.createLab.mockRejectedValue(new Error('name already exists'))
    const { wrapper } = await mountLabs()

    await clickButton(wrapper, 'Create project')
    await wrapper.find('.create-project').findAll('input')[0].setValue('Duplicate')
    await wrapper.find('.create-project form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('.create-project').exists()).toBe(true)
    expect(wrapper.find('.create-project .error[role="alert"]').text()).toBe('name already exists')
    expect(api.moveLab).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('names the trash/runtime consequences of Delete and keeps permanent deletion separate', async () => {
    api.labs.mockResolvedValue({ data: [
      { id: 'doomed', name: 'Doomed Lab', owner: 'user1', path: 'doomed.unl', revision: 1, nodes: 0, running: false, lock: null, format: 'legacy' }
    ] })
    api.trash.mockResolvedValue({ data: [
      {
        id: 'doomed', name: 'Doomed Lab', original_path: 'doomed.unl', deleted_at: 1,
        expires_at: 2592001, trash_token: 'token-doomed'
      }
    ] })
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    const { wrapper } = await mountLabs()
    const confirm = vi.fn().mockReturnValue(false)
    vi.stubGlobal('confirm', confirm)

    await wrapper.findAll('tbody button').find((button) => button.text() === 'Delete').trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    const deleteMessage = confirm.mock.calls[0][0]
    expect(deleteMessage).toContain('Doomed Lab')
    expect(deleteMessage).toMatch(/stopped runtime is wiped/i)
    expect(deleteMessage).toMatch(/topology and configuration move to Trash/i)
    expect(deleteMessage).toMatch(/runtime state is not restored/i)
    expect(api.deleteLab).not.toHaveBeenCalled()

    await wrapper.findAll('button').find((button) => button.text().startsWith('Trash')).trigger('click')
    await flushPromises()
    await wrapper.findAll('tbody button').find((button) => button.text() === 'Delete forever').trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(2)
    expect(confirm.mock.calls[1][0]).toMatch(/permanently delete/i)
    expect(confirm.mock.calls[1][0]).not.toMatch(/move to Trash/i)
    expect(api.purgeLab).not.toHaveBeenCalled()
    vi.unstubAllGlobals()
    wrapper.unmount()
  })

  it('only offers Delete to global admins and the lab owner', async () => {
    const labs = [
      { id: 'own', name: 'Own lab', owner: 'user2', path: 'own.unl', revision: 1, nodes: 0, running: false, lock: null, format: 'legacy' },
      { id: 'other', name: 'Other lab', owner: 'user1', path: 'other.unl', revision: 1, nodes: 0, running: false, lock: null, format: 'legacy' }
    ]
    api.labs.mockResolvedValue({ data: labs })
    session.user = { id: 'user2', username: 'editor', role: 'editor' }

    const { wrapper } = await mountLabs()
    const rowFor = (name) => wrapper.findAll('tbody tr').find((row) => row.text().includes(name))
    const hasDelete = (row) => row.findAll('button').some((button) => button.text() === 'Delete')

    expect(hasDelete(rowFor('Own lab'))).toBe(true)
    expect(hasDelete(rowFor('Other lab'))).toBe(false)
    wrapper.unmount()

    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    const admin = await mountLabs()
    expect(admin.wrapper.findAll('button').filter((button) => button.text() === 'Delete')).toHaveLength(2)
    admin.wrapper.unmount()
  })

  it('shows the resolved owner username, searches it, and never prints the raw id as owner', async () => {
    api.labs.mockResolvedValue({ data: [
      {
        id: 'own', name: 'Own lab', owner: 'user2', owner_username: 'editor',
        path: 'own.unl', revision: 1, nodes: 0, running: false, lock: null, format: 'legacy'
      },
      {
        id: 'other', name: 'Other lab', owner: 'user1', owner_username: 'admin',
        path: 'other.unl', revision: 1, nodes: 0, running: false, lock: null, format: 'legacy'
      }
    ] })
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const { wrapper } = await mountLabs()
    const rowFor = (name) => wrapper.findAll('.lab-table tbody tr').find((row) => row.text().includes(name))
    const ownerCell = (name) => rowFor(name).findAll('td')[1].text()

    expect(ownerCell('Own lab')).toBe('editor')
    expect(ownerCell('Other lab')).toBe('admin')
    expect(ownerCell('Own lab')).not.toContain('user2')
    expect(ownerCell('Other lab')).not.toContain('user1')

    // Delete permission still follows the raw owner id, not the label.
    const hasDelete = (name) => rowFor(name).findAll('button').some((button) => button.text() === 'Delete')
    expect(hasDelete('Own lab')).toBe(true)
    expect(hasDelete('Other lab')).toBe(false)

    await wrapper.find('input[aria-label="Search labs"]').setValue('editor')
    expect(wrapper.findAll('.lab-table tbody tr').map((row) => row.text())).toEqual([expect.stringContaining('Own lab')])
    await wrapper.find('input[aria-label="Search labs"]').setValue('admin')
    expect(wrapper.findAll('.lab-table tbody tr').map((row) => row.text())).toEqual([expect.stringContaining('Other lab')])
    wrapper.unmount()
  })

  it('shows a dash for an unknown or deleted owner without hiding the lab', async () => {
    api.labs.mockResolvedValue({ data: [
      { id: 'orphan', name: 'Orphan lab', owner: 'missing', owner_username: null, path: 'orphan.unl', revision: 1, nodes: 0, running: false, lock: null, format: 'legacy' }
    ] })
    session.user = { id: 'user2', username: 'editor', role: 'editor' }
    const { wrapper } = await mountLabs()

    const row = wrapper.find('.lab-table tbody tr')
    expect(row.findAll('td')[1].text()).toBe('—')
    expect(row.text()).toContain('Orphan lab')
    expect(row.findAll('button').some((button) => button.text() === 'Delete')).toBe(false)
    wrapper.unmount()
  })
})

describe('LabsView initial loading', () => {
  const mountLabsView = async () => {
    const localRouter = testRouter()
    await localRouter.push('/labs')
    await localRouter.isReady()
    return mount(LabsView, {
      global: {
        plugins: [localRouter],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
  }

  it('shows a loading row instead of the empty state until labs resolve', async () => {
    let resolveLabs
    api.labs.mockReturnValue(new Promise((resolve) => { resolveLabs = resolve }))
    const wrapper = await mountLabsView()
    await flushPromises()

    expect(wrapper.text()).not.toContain('No labs yet')
    expect(wrapper.find('.labs p.empty[role="status"]').text()).toContain('Loading labs…')
    expect(wrapper.find('.lab-table').exists()).toBe(false)

    resolveLabs({ data: [{ id: '1', name: 'Lab A' }, { id: '2', name: 'Lab B' }] })
    await flushPromises()

    expect(wrapper.find('.lab-table tbody').findAll('tr')).toHaveLength(2)
    expect(wrapper.text()).toContain('Lab A')
    expect(wrapper.text()).not.toContain('Loading labs…')
    wrapper.unmount()
  })

  it('shows an ellipsis in the Trash label until the trash fetch resolves', async () => {
    let resolveTrash
    api.trash.mockReturnValue(new Promise((resolve) => { resolveTrash = resolve }))
    const wrapper = await mountLabsView()
    await flushPromises()

    const trashButton = () => wrapper.findAll('button').find((button) => button.text().startsWith('Trash ('))
    expect(trashButton().text()).toBe('Trash (…)')
    expect(wrapper.text()).not.toContain('Trash (0)')

    resolveTrash({ data: [{ id: '1' }, { id: '2' }, { id: '3' }] })
    await flushPromises()
    expect(trashButton().text()).toBe('Trash (3)')

    await trashButton().trigger('click')
    await flushPromises()
    expect(wrapper.find('.trash .lab-table tbody').findAll('tr')).toHaveLength(3)
    expect(wrapper.text()).not.toContain('Loading trash…')
    wrapper.unmount()
  })

  it('settles to the empty state after an initial labs error', async () => {
    api.labs.mockRejectedValueOnce(new Error('labs unavailable'))
    const wrapper = await mountLabsView()
    await flushPromises()

    expect(wrapper.find('.labs p.error[role="alert"]').text()).toContain('labs unavailable')
    expect(wrapper.text()).toContain('No labs yet')
    expect(wrapper.text()).not.toContain('Loading labs…')
    wrapper.unmount()
  })

  it('does not flash the loading row on a background refresh', async () => {
    const wrapper = await mountLabsView()
    await flushPromises()
    expect(wrapper.text()).toContain('No labs yet')

    let resolveNext
    api.labs.mockReturnValueOnce(new Promise((resolve) => { resolveNext = resolve }))
    const refresh = wrapper.vm.refreshLabs()
    await flushPromises()
    expect(wrapper.text()).not.toContain('Loading labs…')
    expect(wrapper.text()).toContain('No labs yet')

    resolveNext({ data: [{ id: '2', name: 'Later lab' }] })
    await refresh
    await flushPromises()
    expect(wrapper.text()).toContain('Later lab')
    wrapper.unmount()
  })
})

describe('SystemView About tab', () => {
  it('initializes the active tab from the query and updates the query on click', async () => {
    const { wrapper, router: localRouter } = await mountAt(SystemView, '/system?tab=About')

    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('About')
    expect(wrapper.find('.about-view').exists()).toBe(true)
    expect(wrapper.find('.about-view .page-head').exists()).toBe(false)
    expect(api.version).toHaveBeenCalled()

    await clickButton(wrapper, 'Host')
    expect(localRouter.currentRoute.value.query.tab).toBe('Host')
    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Host')
    wrapper.unmount()
  })

  it('falls back to Settings for unknown or hidden tabs for non-admins', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const { wrapper } = await mountAt(SystemView, '/system?tab=nope')
    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Settings')
    wrapper.unmount()

    const second = await mountAt(SystemView, '/system?tab=Users')
    expect(second.wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Settings')
    second.wrapper.unmount()

    const logs = await mountAt(SystemView, '/system?tab=Logs')
    expect(logs.wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Settings')
    logs.wrapper.unmount()

    const backup = await mountAt(SystemView, '/system?tab=Backup')
    expect(backup.wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Settings')
    backup.wrapper.unmount()
  })

  it('never shows Host or requests host status for non-admins', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const { wrapper } = await mountAt(SystemView, '/system?tab=Host')

    const tabs = wrapper.findAll('[role="tab"]').map((tab) => tab.text())
    expect(tabs).toEqual(['Settings', 'AI & MCP', 'Tokens', 'About'])
    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Settings')
    expect(api.host).not.toHaveBeenCalled()
    expect(api.logs).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps every admin-only panel out of the DOM for editor, user and guest roles', async () => {
    for (const user of [
      { id: 'user2', username: 'editor', role: 'editor' },
      { id: 'user3', username: 'viewer', role: 'user' },
      { id: 'guest1', username: 'guest', role: 'user', guest: true }
    ]) {
      session.user = user
      const { wrapper } = await mountAt(SystemView, '/system?tab=Host')
      const absent = {
        host: wrapper.find('.system-grid').exists(),
        logs: wrapper.find('.log-view').exists(),
        backup: wrapper.findAll('button').some((button) => button.text() === 'Download backup'),
        demo: wrapper.find('.demo-panel').exists(),
        users: wrapper.find('.users-table').exists(),
        guestLimits: wrapper.findAll('label').some((label) => label.text().includes('Max guest sessions')),
        allowedTemplates: wrapper.find('[role="group"][aria-label="Allowed templates"]').exists(),
        turnstile: wrapper.findAll('label').some((label) => label.text().includes('Turnstile')),
        sweeper: wrapper.find('[data-test="demo-status"]').exists()
      }
      expect([user.role, user.guest === true ? 'guest' : 'named', absent]).toEqual([
        user.role, user.guest === true ? 'guest' : 'named',
        { host: false, logs: false, backup: false, demo: false, users: false, guestLimits: false, allowedTemplates: false, turnstile: false, sweeper: false }
      ])
      expect(wrapper.find('.settings-panel:not(.demo-panel) .account-block').exists()).toBe(true)
      expect(wrapper.find('.token-form').exists()).toBe(true)
      expect(wrapper.find('.about-view').exists()).toBe(true)
      expect(api.host).not.toHaveBeenCalled()
      expect(api.logs).not.toHaveBeenCalled()
      wrapper.unmount()
    }
  })

  it('keeps every operational panel mounted for admins', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    const { wrapper } = await mountAt(SystemView, '/system')
    expect(wrapper.find('.system-grid').exists()).toBe(true)
    expect(wrapper.find('.log-view').exists()).toBe(true)
    expect(wrapper.findAll('button').some((button) => button.text() === 'Download backup')).toBe(true)
    expect(wrapper.find('.demo-panel').exists()).toBe(true)
    expect(wrapper.find('.users-table').exists()).toBe(true)
    expect(wrapper.find('[data-test="demo-status"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('rejects a token form with no scope before calling the API', async () => {
    session.user = { id: 'user1', username: 'admin', role: 'admin' }
    api.createToken.mockResolvedValue({ data: { token: 'tok' } })
    const { wrapper } = await mountAt(SystemView, '/system?tab=Tokens')
    const select = wrapper.get('select[aria-label="Token scope"]')
    await select.setValue('')
    await wrapper.get('.token-form').trigger('submit')
    await flushPromises()

    expect(api.createToken).not.toHaveBeenCalled()
    expect(wrapper.get('.token-form .error[role="alert"]').text()).toBe('At least one scope is required.')

    await select.setValue('write')
    await wrapper.get('.token-form').trigger('submit')
    await flushPromises()
    expect(api.createToken).toHaveBeenCalledTimes(1)
    expect(api.createToken.mock.calls[0][0].scopes).toEqual(['read', 'write'])
    wrapper.unmount()
  })

  it('shows every operational tab in order to admins', async () => {
    const { wrapper } = await mountAt(SystemView, '/system')

    expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toEqual([
      'Host', 'Settings', 'AI & MCP', 'Logs', 'Backup', 'Tokens', 'Users', 'Demo', 'About'
    ])
    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Host')
    expect(api.logs).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('keeps Host as the default tab and loads host status for admins', async () => {
    const { wrapper } = await mountAt(SystemView, '/system')

    expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toContain('Host')
    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Host')
    expect(api.host).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })
})

describe('AboutView embedded mode', () => {
  it('hides only its own page head when embedded', async () => {
    const embedded = mount(AboutView, { props: { embedded: true } })
    await flushPromises()
    expect(embedded.find('.about-view').classes()).toContain('embedded')
    expect(embedded.find('.page-head').exists()).toBe(false)
    expect(embedded.find('.about-grid').exists()).toBe(true)
    embedded.unmount()

    const standalone = mount(AboutView)
    await flushPromises()
    expect(standalone.find('.page-head').exists()).toBe(true)
    expect(standalone.find('.page-head h1').text()).toBe('About')
    standalone.unmount()
  })
})

describe('AppliancesView tabs', () => {
  it('renders the tab selected by the query and syncs clicks back to it', async () => {
    const { wrapper, router: localRouter } = await mountAt(AppliancesView, '/appliances?tab=images')

    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Images')
    expect(wrapper.find('.images-view').exists()).toBe(true)
    expect(wrapper.find('.images-view h1').exists()).toBe(false)
    expect(wrapper.find('.templates').exists()).toBe(false)

    await clickButton(wrapper, 'Templates')
    expect(localRouter.currentRoute.value.query.tab).toBe('templates')
    expect(wrapper.find('.templates').exists()).toBe(true)
    expect(wrapper.find('.templates .page-head').exists()).toBe(false)
    expect(wrapper.find('.images-view').exists()).toBe(false)

    await clickButton(wrapper, 'Images')
    expect(localRouter.currentRoute.value.query.tab).toBe('images')
    expect(wrapper.find('.images-view').exists()).toBe(true)
    wrapper.unmount()
  })

  it('defaults to Templates without a tab query', async () => {
    const { wrapper } = await mountAt(AppliancesView, '/appliances')
    expect(wrapper.find('[role="tab"][aria-selected="true"]').text()).toBe('Templates')
    expect(wrapper.find('.templates').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('unknown application routes', () => {
  it('resolves an unknown URL to a visible not-found view with a Labs link', async () => {
    await router.push('/nope-route')
    expect(router.currentRoute.value.name).toBe('not-found')
    expect(router.currentRoute.value.path).toBe('/nope-route')

    const wrapper = mount(NotFoundView, {
      global: {
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    expect(wrapper.find('.not-found').exists()).toBe(true)
    expect(wrapper.text()).toMatch(/does not exist/i)
    expect(wrapper.find('a[href="/labs"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps known routes and unauthenticated redirects unchanged', async () => {
    await router.push('/labs')
    expect(router.currentRoute.value.name).toBe('labs')
    await router.push('/labs/lab1')
    expect(router.currentRoute.value.name).toBe('editor')
    await router.push('/system')
    expect(router.currentRoute.value.name).toBe('system')

    session.user = null
    await router.push('/nope-route')
    expect(router.currentRoute.value.name).toBe('login')
    expect(router.currentRoute.value.query.next).toBe('/nope-route')
  })
})
