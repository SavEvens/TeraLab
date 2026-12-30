// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('../src/api', () => ({
  api: {
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn()
  },
  setCsrf: vi.fn(),
  ApiError: class ApiError extends Error {
    constructor(status, message, details = {}) {
      super(message)
      this.status = status
      this.details = details
    }
  }
}))

import { api, ApiError } from '../src/api'
import AiSettingsPanel from '../src/components/AiSettingsPanel.vue'
import { session } from '../src/stores/session'

const LOCAL = {
  id: 'local',
  label: 'Local approved model',
  url: 'https://model.example/v1',
  models: ['static-model'],
  source: 'config',
  read_only: true
}
const REMOTE = {
  id: 'remote',
  label: 'Remote provider',
  url: 'https://remote.example/v1',
  models: [],
  source: 'database',
  read_only: false
}
const CREATED = {
  id: 'custom-7',
  label: 'api.example.com',
  url: 'https://api.example.com/v1',
  models: [],
  source: 'database',
  read_only: false
}
const HTTP_LAN = {
  id: 'http-lan',
  label: 'LAN model',
  url: 'http://192.168.10.5:8000/v1',
  models: ['lan-static-model'],
  source: 'database',
  read_only: false
}
const HTTP_CREATED = {
  id: 'custom-8',
  label: '192.168.10.5',
  url: 'http://192.168.10.5:8000/v1',
  models: [],
  source: 'database',
  read_only: false
}

function settingsState({
  providers = [LOCAL],
  settings = {},
  configured = { mcp_token: true, provider_api_key: true },
  mcpServers = [{ id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true }]
} = {}) {
  return {
    data: {
      ai_enabled: true,
      mcp_enabled: true,
      configured,
      settings: {
        mcp_server: 'builtin',
        mcp_server_url: '/mcp',
        mcp_server_approved: true,
        provider: 'local',
        model: 'static-model',
        endpoint: 'https://model.example/v1',
        provider_endpoint_approved: true,
        updated_at: 1,
        ...settings
      },
      providers,
      mcp_servers: mcpServers,
      starter_actions: [
        { id: 'explain_topology', label: 'Explain the lab topology' },
        { id: 'suggest_improvements', label: 'Suggest improvements to the network' },
        { id: 'troubleshoot_topology', label: 'Troubleshoot the topology' }
      ],
      context_notice: 'Only saved lab data is sent; node configurations, console output and secrets are excluded.'
    }
  }
}

function deferred() {
  let resolve
  let reject
  const promise = new Promise((onResolve, onReject) => {
    resolve = onResolve
    reject = onReject
  })
  return { promise, resolve, reject }
}

beforeEach(() => {
  vi.resetAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  session.ready = true
  session.user = { id: 'admin1', username: 'admin', role: 'admin' }
  api.aiSettings.mockResolvedValue(settingsState())
  api.saveAiSettings.mockResolvedValue(settingsState())
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'model', message: 'Model connection succeeded.' } })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('AI & MCP provider setup workflow', () => {
  it('adds, immediately selects, loads models before save, allows manual entry, saves and tests', async () => {
    api.createAiProvider.mockResolvedValue({ data: { provider: CREATED } })
    api.discoverAiModels.mockResolvedValue({
      data: { provider: CREATED.id, models: ['discovered-a', 'static-model', 'discovered-a'], truncated: false }
    })
    api.saveAiSettings.mockResolvedValue(settingsState({
      providers: [LOCAL, CREATED],
      settings: {
        provider: CREATED.id,
        endpoint: CREATED.url,
        model: 'manual-model'
      }
    }))
    const wrapper = mount(AiSettingsPanel, { props: { providerManagement: true } })
    await flushPromises()
    expect(wrapper.find('[data-test="open-provider-manager"]').exists()).toBe(true)
    await wrapper.get('[data-test="open-provider-manager"]').trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[data-test="provider-manager-dialog"]')
    const configItem = dialog.findAll('.ai-provider-item').find((item) => item.text().includes('Local approved model'))
    expect(configItem.text()).toContain('config/env · read-only')
    expect(configItem.find('[data-test="remove-provider"]').exists()).toBe(false)
    expect(dialog.find('[data-test="provider-manager-add-form"]').exists()).toBe(false)

    await dialog.get('[data-test="open-add-provider"]').trigger('click')
    await flushPromises()
    await dialog.get('input[aria-label="New provider URL"]').setValue('https://api.example.com/v1')
    await dialog.get('[data-test="provider-manager-add-form"]').trigger('submit')
    await flushPromises()
    expect(api.createAiProvider).toHaveBeenCalledWith({ url: 'https://api.example.com/v1' })
    expect(dialog.get('[data-test="provider-manager-message"]').text()).toContain('Added "api.example.com"')
    expect(dialog.find('[data-test="add-http-warning"]').exists()).toBe(false)
    await dialog.get('[data-test="close-provider-manager"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('select[aria-label="Model provider"]').element.value).toBe(CREATED.id)
    expect(wrapper.text()).toContain('Endpoint: https://api.example.com/v1')
    expect(wrapper.find('[data-test="http-provider-warning"]').exists()).toBe(false)

    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-unsaved-transient')
    await wrapper.get('[data-test="load-models"]').trigger('click')
    await flushPromises()
    expect(api.discoverAiModels).toHaveBeenCalledWith({
      provider: CREATED.id,
      api_key: 'sk-unsaved-transient'
    })
    expect(api.saveAiSettings).not.toHaveBeenCalled()
    expect(api.aiTest).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="discovery-message"]').text()).toContain('Loaded 3 models')
    expect(wrapper.get('input[aria-label="Model"]').attributes('aria-expanded')).toBe('true')
    const options = wrapper.findAll('#ai-model-listbox [role="option"]').map((item) => item.text())
    expect(options).toEqual(['discovered-a', 'static-model'])

    await wrapper.findAll('#ai-model-listbox [role="option"]')[0].trigger('click')
    expect(wrapper.get('input[aria-label="Model"]').element.value).toBe('discovered-a')
    // Manual entry always remains possible.
    await wrapper.get('input[aria-label="Model"]').setValue('manual-model')
    await wrapper.get('.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings).toHaveBeenCalledTimes(1)
    expect(api.saveAiSettings.mock.calls[0][0]).toMatchObject({
      mcp_server: 'builtin',
      provider: CREATED.id,
      endpoint: CREATED.url,
      model: 'manual-model',
      provider_api_key: 'sk-unsaved-transient'
    })
    expect(wrapper.get('input[aria-label="Provider API key"]').element.value).toBe('')

    await wrapper.get('[data-test="test-model"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenCalledWith({ target: 'model' })
    expect(wrapper.text()).toContain('Model: Model connection succeeded.')
  })

  it('keeps manual entry working on discovery failure and empty results', async () => {
    api.discoverAiModels.mockRejectedValueOnce(new ApiError(502, 'Model discovery failed (HTTP 500). Check the provider URL and API key.'))
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()

    await wrapper.get('[data-test="load-models"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="discovery-error"]').text()).toContain('Model discovery failed')
    const modelInput = wrapper.get('input[aria-label="Model"]')
    expect(modelInput.element.disabled).toBe(false)
    await modelInput.setValue('manual-on-failure')
    expect(modelInput.element.value).toBe('manual-on-failure')

    api.discoverAiModels.mockResolvedValueOnce({ data: { provider: 'local', models: [], truncated: false } })
    await wrapper.get('[data-test="load-models"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="discovery-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="discovery-message"]').text()).toContain('No models were returned')
    await wrapper.get('input[aria-label="Model"]').setValue('manual-empty')
    expect(wrapper.get('input[aria-label="Model"]').element.value).toBe('manual-empty')

    await wrapper.get('.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings.mock.calls[0][0].model).toBe('manual-empty')
  })

  it('supports keyboard model suggestions and always keeps a manual fallback', async () => {
    api.discoverAiModels.mockResolvedValue({
      data: { provider: 'local', models: ['discovered-keyboard'], truncated: false }
    })
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    const input = wrapper.get('input[aria-label="Model"]')
    await input.trigger('keydown', { key: 'ArrowDown' })
    expect(input.attributes('aria-expanded')).toBe('true')
    expect(wrapper.findAll('#ai-model-listbox [role="option"]').map((item) => item.text()))
      .toEqual(['static-model'])

    await wrapper.get('[data-test="load-models"]').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('#ai-model-listbox [role="option"]').map((item) => item.text()))
      .toEqual(['static-model', 'discovered-keyboard'])
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'Enter' })
    expect(input.element.value).toBe('discovered-keyboard')
    expect(input.attributes('aria-expanded')).toBe('false')
  })

  it('clears unsaved credentials on provider switch and suppresses stale discovery responses', async () => {
    const localLoad = deferred()
    const remoteLoad = deferred()
    api.aiSettings.mockResolvedValue(settingsState({
      providers: [LOCAL, REMOTE],
      settings: { provider: 'local', endpoint: LOCAL.url, model: 'static-model' }
    }))
    api.discoverAiModels.mockImplementationOnce(() => localLoad.promise)
    api.discoverAiModels.mockImplementationOnce(() => remoteLoad.promise)
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()

    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-local-unsaved')
    await wrapper.get('[data-test="load-models"]').trigger('click')
    expect(api.discoverAiModels).toHaveBeenLastCalledWith({
      provider: 'local',
      api_key: 'sk-local-unsaved'
    })

    // Switch target while the first response is in flight.
    await wrapper.get('select[aria-label="Model provider"]').setValue(REMOTE.id)
    expect(wrapper.get('input[aria-label="Provider API key"]').element.value).toBe('')
    expect(wrapper.text()).toContain('Not configured')
    expect(wrapper.get('select[aria-label="Model provider"]').element.value).toBe(REMOTE.id)

    // The stale local success must be ignored for the new target.
    localLoad.resolve({ data: { provider: 'local', models: ['stale-local-model'], truncated: false } })
    await flushPromises()
    expect(wrapper.find('[data-test="discovery-message"]').exists()).toBe(false)
    expect(wrapper.find('#ai-model-listbox').exists()).toBe(false)

    // New provider request is keyless because switching cleared the unsaved key.
    await wrapper.get('[data-test="load-models"]').trigger('click')
    expect(api.discoverAiModels).toHaveBeenLastCalledWith({ provider: REMOTE.id })
    remoteLoad.resolve({ data: { provider: REMOTE.id, models: ['remote-model'], truncated: false } })
    await flushPromises()
    await wrapper.get('input[aria-label="Model"]').trigger('click')
    expect(wrapper.findAll('#ai-model-listbox [role="option"]').map((item) => item.text())).toEqual(['remote-model'])
    expect(wrapper.text()).not.toContain('stale-local-model')
  })

  it('ignores a stale discovery failure after switching providers', async () => {
    const staleLoad = deferred()
    api.aiSettings.mockResolvedValue(settingsState({
      providers: [LOCAL, REMOTE],
      settings: { provider: 'local', endpoint: LOCAL.url, model: 'static-model' }
    }))
    api.discoverAiModels.mockImplementationOnce(() => staleLoad.promise)
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()

    await wrapper.get('[data-test="load-models"]').trigger('click')
    await wrapper.get('select[aria-label="Model provider"]').setValue(REMOTE.id)
    staleLoad.reject(new ApiError(502, 'stale provider failure'))
    await flushPromises()
    expect(wrapper.find('[data-test="discovery-error"]').exists()).toBe(false)
    expect(wrapper.findAll('#ai-model-listbox').length).toBe(0)
  })

  it('supports safe removal for administrators and hides management from non-admins', async () => {
    const before = settingsState({
      providers: [LOCAL, REMOTE],
      settings: { provider: REMOTE.id, endpoint: REMOTE.url, model: 'remote-model' }
    })
    const after = settingsState({
      providers: [LOCAL],
      configured: { mcp_token: true, provider_api_key: false },
      settings: {
        provider: REMOTE.id,
        endpoint: REMOTE.url,
        model: 'remote-model',
        provider_endpoint_approved: false
      }
    })
    api.aiSettings.mockResolvedValue(before)
    api.deleteAiProvider.mockResolvedValue({ data: { removed: REMOTE.id } })
    const wrapper = mount(AiSettingsPanel, { props: { providerManagement: true } })
    await flushPromises()

    expect(wrapper.get('select[aria-label="Model provider"]').element.value).toBe(REMOTE.id)
    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-unsaved-remove')
    await wrapper.get('[data-test="open-provider-manager"]').trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[data-test="provider-manager-dialog"]')
    const removeButton = dialog.findAll('[data-test="remove-provider"]')
    expect(removeButton).toHaveLength(1)
    await removeButton[0].trigger('click')
    expect(api.deleteAiProvider).not.toHaveBeenCalled()
    await dialog.get('[data-test="confirm-remove-provider"]').trigger('click')
    await flushPromises()
    expect(api.deleteAiProvider).toHaveBeenCalledWith(REMOTE.id)
    expect(dialog.text()).not.toContain('https://remote.example/v1')
    expect(dialog.get('[data-test="provider-manager-message"]').text()).toContain('Removed "Remote provider"')
    await dialog.get('[data-test="close-provider-manager"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('select[aria-label="Model provider"]').element.value).toBe('')
    expect(wrapper.get('input[aria-label="Provider API key"]').element.value).toBe('')
    expect(wrapper.text()).toContain('selected model endpoint is no longer approved')
    wrapper.unmount()

    session.user = { id: 'editor1', username: 'editor', role: 'editor' }
    api.aiSettings.mockResolvedValue(settingsState({ providers: [LOCAL, REMOTE] }))
    const regular = mount(AiSettingsPanel, { props: { providerManagement: true } })
    await flushPromises()
    expect(regular.find('[data-test="open-provider-manager"]').exists()).toBe(false)
    expect(regular.find('[data-test="provider-manager-dialog"]').exists()).toBe(false)
    expect(regular.find('[data-test="remove-provider"]').exists()).toBe(false)
    expect(regular.find('[data-test="load-models"]').exists()).toBe(true)
    expect(regular.get('select[aria-label="Model provider"]').element.value).toBe('local')
    regular.unmount()
  })

  it('keeps built-in MCP default and offers a token-flow shortcut for all users', async () => {
    session.user = { id: 'editor1', username: 'editor', role: 'editor' }
    api.aiSettings.mockResolvedValue(settingsState({
      mcpServers: [
        { id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true },
        { id: 'peer', label: 'Peer server', url: 'https://peer.example/mcp', builtin: false }
      ]
    }))
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    expect(wrapper.get('select[aria-label="MCP server"]').element.value).toBe('builtin')
    const shortcut = wrapper.get('[data-test="mcp-token-shortcut"]')
    expect(shortcut.attributes('href')).toBe('/ui/system?tab=Tokens')
    expect(shortcut.text()).toContain('Create or manage an API token')
    await wrapper.get('input[aria-label="MCP API token"]').setValue('tl_unsaved-mcp-switch-token')
    await wrapper.get('select[aria-label="MCP server"]').setValue('peer')
    expect(wrapper.find('[data-test="mcp-token-shortcut"]').exists()).toBe(false)
    expect(wrapper.get('input[aria-label="MCP API token"]').element.value).toBe('')
  })

  it('warns clearly about unencrypted HTTP on setup and selection and still supports discovery/save', async () => {
    api.createAiProvider.mockResolvedValue({ data: { provider: HTTP_CREATED } })
    api.discoverAiModels.mockResolvedValue({
      data: { provider: HTTP_CREATED.id, models: ['http-discovered'], truncated: false }
    })
    api.saveAiSettings.mockResolvedValue(settingsState({
      providers: [LOCAL, HTTP_CREATED],
      settings: {
        provider: HTTP_CREATED.id,
        endpoint: HTTP_CREATED.url,
        model: 'http-discovered'
      }
    }))
    const wrapper = mount(AiSettingsPanel, { props: { providerManagement: true } })
    await flushPromises()
    await wrapper.get('[data-test="open-provider-manager"]').trigger('click')
    await flushPromises()
    const dialog = wrapper.get('[data-test="provider-manager-dialog"]')
    await dialog.get('[data-test="open-add-provider"]').trigger('click')
    await flushPromises()

    await dialog.get('input[aria-label="New provider URL"]').setValue('http://192.168.10.5:8000/v1')
    const addWarning = dialog.get('[data-test="add-http-warning"]')
    expect(addWarning.text()).toMatch(/Unencrypted HTTP provider/i)
    expect(addWarning.text()).toContain('model provider API keys')
    expect(addWarning.text()).toContain('lab context')
    expect(addWarning.attributes('role')).toBe('alert')
    expect(dialog.get('[data-test="lan-origin-confirmation"]').text()).toContain('http://192.168.10.5:8000')
    expect(dialog.get('button[type="submit"]').element.disabled).toBe(true)
    await dialog.get('[data-test="confirm-lan-origin-checkbox"]').setValue(true)

    await dialog.get('[data-test="provider-manager-add-form"]').trigger('submit')
    await flushPromises()
    expect(api.createAiProvider).toHaveBeenCalledWith({
      url: 'http://192.168.10.5:8000/v1',
      confirm_lan_origin: 'http://192.168.10.5:8000'
    })
    expect(dialog.findAll('.ai-provider-item').at(-1).text()).toContain('HTTP · unencrypted')
    await dialog.get('[data-test="close-provider-manager"]').trigger('click')
    await flushPromises()
    const selectedWarning = wrapper.get('[data-test="http-provider-warning"]')
    expect(selectedWarning.text()).toMatch(/Unencrypted HTTP provider selected/i)
    expect(selectedWarning.text()).toContain('model provider API key')
    expect(selectedWarning.text()).toContain('lab context')
    expect(selectedWarning.text()).toContain('read or modified in transit')

    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-http-unsaved')
    await wrapper.get('[data-test="load-models"]').trigger('click')
    await flushPromises()
    expect(api.discoverAiModels).toHaveBeenCalledWith({
      provider: HTTP_CREATED.id,
      api_key: 'sk-http-unsaved'
    })
    expect(wrapper.get('[data-test="discovery-message"]').text()).toContain('Loaded 1 model')
    await wrapper.findAll('#ai-model-listbox [role="option"]')[0].trigger('click')
    await wrapper.get('.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings.mock.calls[0][0]).toMatchObject({
      provider: HTTP_CREATED.id,
      endpoint: HTTP_CREATED.url,
      model: 'http-discovered',
      provider_api_key: 'sk-http-unsaved'
    })
    wrapper.unmount()

    // A config/env HTTP provider selected directly also shows the warning.
    session.user = { id: 'editor1', username: 'editor', role: 'editor' }
    api.aiSettings.mockResolvedValue(settingsState({
      providers: [HTTP_LAN],
      settings: {
        provider: HTTP_LAN.id,
        endpoint: HTTP_LAN.url,
        model: 'lan-static-model'
      }
    }))
    const selected = mount(AiSettingsPanel)
    await flushPromises()
    expect(selected.find('[data-test="add-http-warning"]').exists()).toBe(false)
    expect(selected.get('[data-test="http-provider-warning"]').text()).toContain('Unencrypted HTTP provider selected')
    expect(selected.text()).not.toContain('Only public HTTPS')
    selected.unmount()
  })

  it('keeps MCP and model connection tests separate from discovery', async () => {
    api.discoverAiModels.mockResolvedValue({ data: { provider: 'local', models: ['m'], truncated: false } })
    api.aiTest.mockImplementation(({ target }) => Promise.resolve({
      data: { ok: true, target, message: target === 'mcp' ? 'MCP connection succeeded.' : 'Model connection succeeded.' }
    }))
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    await wrapper.get('[data-test="load-models"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).not.toHaveBeenCalled()

    await wrapper.get('[data-test="test-mcp"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenCalledTimes(1)
    expect(api.aiTest).toHaveBeenLastCalledWith({ target: 'mcp' })
    await wrapper.get('[data-test="test-model"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenCalledTimes(2)
    expect(api.aiTest).toHaveBeenLastCalledWith({ target: 'model' })
  })
})
