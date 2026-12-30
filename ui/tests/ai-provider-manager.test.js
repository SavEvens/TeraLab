// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.mock('../src/api', () => ({
  api: {
    host: vi.fn(),
    health: vi.fn(),
    settings: vi.fn(),
    saveSettings: vi.fn(),
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    logs: vi.fn(),
    tokens: vi.fn(),
    users: vi.fn(),
    version: vi.fn(),
    templates: vi.fn(),
    demoStatus: vi.fn(),
    demoSweep: vi.fn()
  },
  setCsrf: vi.fn(),
  ApiError: class ApiError extends Error {}
}))

vi.mock('../src/stores/toasts', () => ({ notify: vi.fn() }))

import { api } from '../src/api'
import { session } from '../src/stores/session'
import SystemView from '../src/views/SystemView.vue'

const LOCAL = {
  id: 'local',
  label: 'Local approved model',
  url: 'https://model.example.test/v1',
  models: ['test-model'],
  source: 'config',
  read_only: true
}
const MANAGED = {
  id: 'managed-1',
  label: 'Managed endpoint',
  url: 'http://192.168.1.29:14444/v1',
  models: [],
  source: 'database',
  read_only: false
}

function aiState(overrides = {}) {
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
      endpoint: LOCAL.url,
      provider_endpoint_approved: true,
      updated_at: 1,
      ...(overrides.settings || {})
    },
    providers: overrides.providers || [LOCAL],
    mcp_servers: [{ id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true }],
    starter_actions: [],
    context_notice: 'Only saved lab data is sent; node configurations, console output and secrets are excluded.'
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  session.ready = true
  session.user = { id: 'admin1', username: 'admin', role: 'admin' }
  api.settings.mockResolvedValue({
    data: {
      timezone: 'UTC',
      console_default: 'telnet',
      session_ttl: 3600,
      max_upload_bytes: 33554432,
      retention_login_attempts_days: 30,
      retention_audit_log_days: 90,
      retention_jobs_days: 30,
      retention_jobs_max_rows: 1000,
      maintenance_interval_seconds: 3600,
      backup_max_archive_bytes: 2147483648,
      backup_max_entries: 10000,
      backup_max_uncompressed_bytes: 4294967296,
      backup_max_database_bytes: 1073741824
    }
  })
  api.saveSettings.mockImplementation(async (payload) => ({ data: payload }))
  api.host.mockResolvedValue({
    data: { load1: 0.1, load5: 0.1, load15: 0.1, cpu_usage_percent: 5, disk_free_bytes: 1, disk_total_bytes: 2, nodes: [], engines: [], interfaces: [] }
  })
  api.health.mockResolvedValue({ turnstile: { test_keys: false } })
  api.aiSettings.mockResolvedValue({ data: aiState() })
  api.saveAiSettings.mockResolvedValue({ data: aiState() })
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'model', message: 'Model connection succeeded.' } })
  api.logs.mockResolvedValue({ data: { lines: [] } })
  api.tokens.mockResolvedValue({ data: [] })
  api.users.mockResolvedValue({ data: [] })
  api.version.mockResolvedValue({ product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://example.test', components: [] })
  api.demoStatus.mockResolvedValue({ data: {} })
  api.demoSweep.mockResolvedValue({ data: {} })
})

afterEach(() => {
  document.body.innerHTML = ''
})

async function mountSystem(path = '/system?tab=AI%20%26%20MCP') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div>Labs</div>' } },
      { path: '/system', name: 'system', component: SystemView },
      {
        path: '/ai-settings',
        name: 'ai-settings',
        redirect: (to) => ({ name: 'system', query: { ...to.query, tab: 'AI & MCP' }, hash: '#ai-mcp' })
      }
    ]
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount({ template: '<router-view />' }, {
    attachTo: document.body,
    global: { plugins: [router] }
  })
  await flushPromises()
  return { wrapper, router }
}

describe('System AI & MCP tab and provider manager', () => {
  it('opens a dedicated AI & MCP tab and admin provider manager modal from empty allowlist', async () => {
    const { wrapper } = await mountSystem('/system?tab=Settings')
    const aiTab = wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'AI & MCP')
    expect(aiTab, 'dedicated AI & MCP tab').toBeTruthy()
    await aiTab.trigger('click')
    await flushPromises()
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)

    const managerButton = wrapper.get('[data-test="open-provider-manager"]')
    await managerButton.trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[role="dialog"][aria-labelledby="ai-provider-manager-title"]')
    expect(dialog.attributes('aria-modal')).toBe('true')
    expect(document.activeElement).toBe(wrapper.get('#ai-provider-manager-title').element)
    expect(dialog.text()).toContain('Manage model providers')
    expect(dialog.text()).toContain('Local approved model')
    expect(dialog.text()).toContain('config/env · read-only')

    await dialog.get('input[aria-label="New provider URL"]').setValue('http://192.168.1.29:14444/v1')
    expect(dialog.get('[data-test="lan-origin-confirmation"]').text()).toContain('http://192.168.1.29:14444')
    expect(dialog.get('button[type="submit"]').element.disabled).toBe(true)
    await dialog.get('[data-test="confirm-lan-origin-checkbox"]').setValue(true)
    expect(dialog.get('button[type="submit"]').element.disabled).toBe(false)
    api.createAiProvider.mockResolvedValue({
      data: {
        provider: {
          id: 'custom-1',
          label: '192.168.1.29',
          url: 'http://192.168.1.29:14444/v1',
          models: [],
          source: 'database',
          read_only: false
        }
      }
    })
    await dialog.get('[data-test="provider-manager-add-form"]').trigger('submit')
    await flushPromises()
    expect(api.createAiProvider).toHaveBeenCalledWith({
      url: 'http://192.168.1.29:14444/v1',
      confirm_lan_origin: 'http://192.168.1.29:14444'
    })
    expect(dialog.text()).toContain('http://192.168.1.29:14444/v1')
    // Tab focus stays trapped in the modal.
    const focusable = dialog.findAll('button:not([disabled]), input:not([disabled])')
    expect(focusable.length).toBeGreaterThan(1)
    focusable[focusable.length - 1].element.focus()
    await dialog.trigger('keydown', { key: 'Tab' })
    expect(dialog.element.contains(document.activeElement)).toBe(true)

    await dialog.get('[data-test="close-provider-manager"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="dialog"][aria-labelledby="ai-provider-manager-title"]').exists()).toBe(false)
    expect(wrapper.get('#ai-mcp select[aria-label="Model provider"]').element.value).toBe('custom-1')
    expect(wrapper.get('[data-test="http-provider-warning"]').text()).toContain('Unencrypted HTTP provider selected')
    expect(document.activeElement).toBe(managerButton.element)
    wrapper.unmount()
  })

  it('wraps Shift+Tab and Tab from the initially focused heading or dialog and Escape restores trigger focus', async () => {
    const { wrapper } = await mountSystem('/system?tab=Settings')
    const aiTab = wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'AI & MCP')
    await aiTab.trigger('click')
    await flushPromises()
    const managerButton = wrapper.get('[data-test="open-provider-manager"]')
    await managerButton.trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[data-test="provider-manager-dialog"]')
    const heading = wrapper.get('#ai-provider-manager-title')
    expect(document.activeElement).toBe(heading.element)
    const focusable = dialog.findAll('button:not([disabled]), input:not([disabled])')
    expect(focusable.length).toBeGreaterThan(1)
    const first = focusable[0].element
    const last = focusable[focusable.length - 1].element

    await dialog.trigger('keydown', { key: 'Tab', shiftKey: true })
    expect(document.activeElement).toBe(last)

    heading.element.focus()
    await dialog.trigger('keydown', { key: 'Tab' })
    expect(document.activeElement).toBe(first)

    dialog.element.focus()
    await dialog.trigger('keydown', { key: 'Tab', shiftKey: true })
    expect(document.activeElement).toBe(last)

    dialog.element.focus()
    await dialog.trigger('keydown', { key: 'Tab' })
    expect(document.activeElement).toBe(first)

    last.focus()
    await dialog.trigger('keydown', { key: 'Tab' })
    expect(document.activeElement).toBe(first)

    first.focus()
    await dialog.trigger('keydown', { key: 'Tab', shiftKey: true })
    expect(document.activeElement).toBe(last)

    heading.element.focus()
    await dialog.trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('[data-test="provider-manager-dialog"]').exists()).toBe(false)
    expect(document.activeElement).toBe(managerButton.element)
    wrapper.unmount()
  })

  it('confirms removal inline, reports errors with focus, and clears the selected provider', async () => {
    session.user = { id: 'admin1', username: 'admin', role: 'admin' }
    api.aiSettings.mockResolvedValue({
      data: aiState({
        providers: [LOCAL, MANAGED],
        settings: { provider: MANAGED.id, endpoint: MANAGED.url, model: 'managed-model' }
      })
    })
    api.deleteAiProvider
      .mockRejectedValueOnce(new Error('Could not remove shared provider.'))
      .mockResolvedValueOnce({ data: { removed: MANAGED.id } })
    const { wrapper } = await mountSystem('/system?tab=AI%20%26%20MCP')
    const managerButton = wrapper.get('[data-test="open-provider-manager"]')
    await managerButton.trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[data-test="provider-manager-dialog"]')
    const managedItem = dialog.findAll('.ai-provider-item').find((item) => item.text().includes('Managed endpoint'))
    await managedItem.get('[data-test="remove-provider"]').trigger('click')
    expect(api.deleteAiProvider).not.toHaveBeenCalled()
    await managedItem.get('[data-test="cancel-remove-provider"]').trigger('click')
    expect(managedItem.find('[data-test="remove-provider"]').exists()).toBe(true)

    await managedItem.get('[data-test="remove-provider"]').trigger('click')
    await managedItem.get('[data-test="confirm-remove-provider"]').trigger('click')
    await flushPromises()
    expect(api.deleteAiProvider).toHaveBeenCalledWith(MANAGED.id)
    const removalError = dialog.get('[data-test="provider-manager-removal-error"]')
    expect(removalError.text()).toContain('Could not remove shared provider.')
    expect(document.activeElement).toBe(removalError.element)

    const stillManaged = dialog.findAll('.ai-provider-item').find((item) => item.text().includes('Managed endpoint'))
    await stillManaged.get('[data-test="confirm-remove-provider"]').trigger('click')
    await flushPromises()
    expect(api.deleteAiProvider).toHaveBeenCalledTimes(2)
    expect(dialog.findAll('.ai-provider-item').some((item) => item.text().includes('Managed endpoint'))).toBe(false)
    expect(dialog.get('[data-test="provider-manager-message"]').text()).toContain('Removed "Managed endpoint"')
    await dialog.get('[data-test="close-provider-manager"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('#ai-mcp select[aria-label="Model provider"]').element.value).toBe('')
    expect(wrapper.text()).toContain('selected model endpoint is no longer approved')
    wrapper.unmount()
  })

  it('shows modal loading/error states with retry and focuses add errors', async () => {
    session.user = { id: 'admin1', username: 'admin', role: 'admin' }
    let resolveModalLoad
    const modalLoad = new Promise((resolve) => { resolveModalLoad = resolve })
    api.aiSettings
      .mockResolvedValueOnce({ data: aiState() })
      .mockReturnValueOnce(modalLoad)
    const { wrapper } = await mountSystem('/system?tab=AI%20%26%20MCP')
    await wrapper.get('[data-test="open-provider-manager"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="provider-manager-loading"]').text()).toContain('Loading shared model providers')
    resolveModalLoad({ data: aiState({ providers: [LOCAL] }) })
    await flushPromises()
    const dialog = wrapper.get('[data-test="provider-manager-dialog"]')
    expect(dialog.text()).toContain('Local approved model')

    api.createAiProvider.mockRejectedValueOnce(new Error('Provider already exists.'))
    await dialog.get('input[aria-label="New provider URL"]').setValue('https://duplicate.example/v1')
    await dialog.get('[data-test="provider-manager-add-form"]').trigger('submit')
    await flushPromises()
    const addError = dialog.get('[data-test="provider-manager-error"]')
    expect(addError.text()).toContain('Provider already exists.')
    expect(document.activeElement).toBe(addError.element)
    expect(dialog.get('input[aria-label="New provider URL"]').element.value).toBe('https://duplicate.example/v1')
    await dialog.get('[data-test="close-provider-manager"]').trigger('click')
    await flushPromises()

    api.aiSettings.mockRejectedValueOnce(new Error('Shared providers are unavailable.'))
    await wrapper.get('[data-test="open-provider-manager"]').trigger('click')
    await flushPromises()
    const loadError = wrapper.get('[data-test="provider-manager-load-error"]')
    expect(loadError.text()).toContain('Shared providers are unavailable.')
    expect(document.activeElement).toBe(loadError.element)
    api.aiSettings.mockResolvedValueOnce({ data: aiState({ providers: [LOCAL] }) })
    await wrapper.get('[data-test="retry-provider-manager"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="provider-manager-dialog"]').text()).toContain('Local approved model')
    wrapper.unmount()
  })

  it('keeps management admin-only while regular users can use the dedicated AI tab', async () => {
    session.user = { id: 'viewer1', username: 'viewer', role: 'user' }
    const { wrapper, router } = await mountSystem('/system?tab=Settings')
    const aiTab = wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'AI & MCP')
    expect(aiTab).toBeTruthy()
    await aiTab.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.tab).toBe('AI & MCP')
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)
    expect(wrapper.find('[data-test="open-provider-manager"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="provider-manager-dialog"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-test="remove-provider"]').length).toBe(0)

    // Even a forged local manager state cannot expose management controls.
    session.user = { id: 'editor1', username: 'editor', role: 'editor' }
    await router.push('/system?tab=AI%20%26%20MCP')
    await flushPromises()
    expect(wrapper.find('[data-test="open-provider-manager"]').exists()).toBe(false)
    expect(wrapper.find('#ai-mcp select[aria-label="Model provider"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
