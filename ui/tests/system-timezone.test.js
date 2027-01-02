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

const originalSupportedValuesOf = Intl.supportedValuesOf

const settingsFor = (timezone) => ({
  timezone,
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
})

beforeEach(() => {
  vi.resetAllMocks()
  session.user = { id: 'user1', username: 'admin', role: 'admin' }
  api.settings.mockResolvedValue({ data: settingsFor('UTC') })
  api.saveSettings.mockImplementation(async (payload) => ({ data: { ...payload } }))
  api.host.mockResolvedValue({
    data: { load1: 0.1, load5: 0.1, load15: 0.1, cpu_usage_percent: 5, disk_free_bytes: 1, disk_total_bytes: 2, nodes: [], engines: [], interfaces: [] }
  })
  api.health.mockResolvedValue({ turnstile: { test_keys: false } })
  const aiSettings = {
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
  api.aiSettings.mockResolvedValue({ data: aiSettings })
  api.saveAiSettings.mockResolvedValue({ data: aiSettings })
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'mcp', message: 'MCP connection succeeded.' } })
  api.logs.mockResolvedValue({ data: { lines: [] } })
  api.tokens.mockResolvedValue({ data: [] })
  api.users.mockResolvedValue({ data: [] })
  api.version.mockResolvedValue({ product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://example.test', components: [] })
  Intl.supportedValuesOf = () => ['Africa/Abidjan', 'America/New_York', 'Asia/Tokyo']
})

afterEach(() => {
  Intl.supportedValuesOf = originalSupportedValuesOf
})

function settingsForm(wrapper) {
  return wrapper.find('[data-test="instance-settings-form"]')
}

async function mountSettings(path = '/system?tab=Settings') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/system', name: 'system', component: SystemView }]
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(SystemView, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

describe('SystemView timezone options', () => {
  it('offers UTC and keeps the stored UTC value on save', async () => {
    const wrapper = await mountSettings()
    const select = settingsForm(wrapper).find('select')

    expect(select.findAll('option').map((option) => option.element.value)).toContain('UTC')
    expect(select.element.value).toBe('UTC')
    await settingsForm(wrapper).trigger('submit')
    await flushPromises()

    expect(api.saveSettings.mock.calls[0][0].timezone).toBe('UTC')
    wrapper.unmount()
  })

  it('merges a stored Etc/UTC omitted by the browser and keeps it on save', async () => {
    api.settings.mockResolvedValue({ data: settingsFor('Etc/UTC') })
    const wrapper = await mountSettings()
    const select = settingsForm(wrapper).find('select')

    expect(select.element.value).toBe('Etc/UTC')
    expect(select.findAll('option').map((option) => option.element.value)).toEqual(
      expect.arrayContaining(['UTC', 'Etc/UTC', 'America/New_York'])
    )
    await settingsForm(wrapper).trigger('submit')
    await flushPromises()

    expect(api.saveSettings.mock.calls[0][0].timezone).toBe('Etc/UTC')
    wrapper.unmount()
  })

  it('falls back to UTC plus the stored value when Intl.supportedValuesOf is unavailable', async () => {
    Intl.supportedValuesOf = undefined
    api.settings.mockResolvedValue({ data: settingsFor('Etc/UTC') })
    const wrapper = await mountSettings()
    const select = settingsForm(wrapper).find('select')

    expect(select.findAll('option').map((option) => option.element.value)).toEqual(['UTC', 'Etc/UTC'])
    expect(select.element.value).toBe('Etc/UTC')
    wrapper.unmount()
  })

  it('keeps Account available in Settings and AI & MCP in its own tab without the privileged instance form', async () => {
    session.user = { id: 'user3', username: 'viewer', role: 'user' }
    const wrapper = await mountSettings('/system')

    expect(wrapper.find('.account-block').exists()).toBe(true)
    expect(wrapper.find('[data-test="instance-settings-form"]').exists()).toBe(false)
    expect(settingsForm(wrapper).exists()).toBe(false)
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
    expect(api.aiSettings).not.toHaveBeenCalled()
    expect(wrapper.find('.settings-panel').text()).not.toContain('Timezone')
    expect(api.host).not.toHaveBeenCalled()

    const aiTab = wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'AI & MCP')
    expect(aiTab).toBeTruthy()
    await aiTab.trigger('click')
    await flushPromises()
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)
    expect(api.aiSettings).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="open-provider-manager"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
