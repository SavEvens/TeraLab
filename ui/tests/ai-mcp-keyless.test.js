// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('../src/api', () => ({
  api: {
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    setAiEnabled: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    aiAssistant: vi.fn(),
    aiContext: vi.fn()
  },
  setCsrf: vi.fn(),
  ApiError: class ApiError extends Error {}
}))

import { api } from '../src/api'
import AiAssistantDrawer from '../src/components/AiAssistantDrawer.vue'
import AiSettingsPanel from '../src/components/AiSettingsPanel.vue'
import { session } from '../src/stores/session'

const LOCAL = {
  id: 'local',
  label: 'Local self-hosted model',
  url: 'https://model.example/v1',
  models: ['test-model'],
  source: 'config',
  read_only: true
}
const REMOTE = {
  id: 'remote',
  label: 'Authenticated provider',
  url: 'https://remote.example/v1',
  models: [],
  source: 'database',
  read_only: false
}

function settingsState({
  providers = [LOCAL, REMOTE],
  settings = {},
  configured = { mcp_token: false, provider_api_key: false },
  mcpServers = [
    { id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true },
    { id: 'peer', label: 'Peer server', url: 'https://peer.example/mcp', builtin: false }
  ],
  mcpAuth = null,
  mcpEnabled = true,
  aiEnabled = true
} = {}) {
  const selectedServer = settings.mcp_server || 'builtin'
  const builtin = selectedServer === 'builtin'
  const eligible = builtin && !session.user?.guest
  const automatic = eligible && aiEnabled && mcpEnabled
  return {
    data: {
      ai_enabled: aiEnabled,
      ai_enabled_default: aiEnabled,
      ai_enabled_override: null,
      mcp_enabled: mcpEnabled,
      configured,
      settings: {
        mcp_server: 'builtin',
        mcp_server_url: '/mcp',
        mcp_server_approved: true,
        provider: 'local',
        model: 'test-model',
        endpoint: 'https://model.example/v1',
        provider_endpoint_approved: true,
        updated_at: 1,
        ...settings
      },
      mcp_auth: mcpAuth || {
        builtin_read_only_eligible: eligible,
        builtin_read_only_automatic: automatic,
        automatic_read_only_active: automatic && !configured.mcp_token,
        manual_token_configured: configured.mcp_token === true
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

beforeEach(() => {
  vi.resetAllMocks()
  session.ready = true
  session.user = { id: 'user1', username: 'editor', role: 'editor', guest: false }
  api.aiSettings.mockResolvedValue(settingsState())
  api.saveAiSettings.mockResolvedValue(settingsState())
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'mcp', message: 'MCP connection succeeded.' } })
})

afterEach(() => {
  document.body.innerHTML = ''
})

describe('Keyless model provider and automatic built-in MCP credentials', () => {
  it('warns only when the selected provider actually sends no API key', async () => {
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    const warning = wrapper.get('[data-test="provider-keyless-warning"]')
    expect(warning.text()).toContain('No API key will be sent to this provider')
    expect(warning.text()).toContain('fine for keyless self-hosted providers')
    expect(warning.text()).toContain('authenticated providers will require an API key')
    expect(wrapper.get('button[type="submit"]').element.disabled).toBe(false)

    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-typed-key')
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(false)
    await wrapper.get('input[aria-label="Provider API key"]').setValue('')
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(true)

    // Switching to another provider while a key is stored elsewhere also warns.
    await wrapper.get('select[aria-label="Model provider"]').setValue(REMOTE.id)
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(true)
    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-remote-key')
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(false)
  })

  it('hides the keyless warning for a bound stored key and shows it again after explicit clear', async () => {
    api.aiSettings.mockResolvedValue(settingsState({
      configured: { mcp_token: false, provider_api_key: true }
    }))
    const saved = settingsState({
      configured: { mcp_token: false, provider_api_key: true }
    })
    api.saveAiSettings.mockResolvedValue(saved)
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(false)

    await wrapper.get('input[aria-label="Clear provider API key"]').setValue(true)
    expect(wrapper.get('[data-test="provider-keyless-warning"]').text())
      .toContain('No API key will be sent')

    api.saveAiSettings.mockResolvedValue(settingsState({
      configured: { mcp_token: false, provider_api_key: false }
    }))
    await wrapper.get('form.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings.mock.calls[0][0]).toMatchObject({ clear_provider_api_key: true })
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows automatic built-in read-only status without requiring a manual token', async () => {
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    const automatic = wrapper.get('[data-test="mcp-automatic-status"]')
    expect(automatic.text()).toContain('Automatic read-only')
    expect(automatic.text()).toContain('without creating a token')
    expect(wrapper.get('[data-test="mcp-credential-status"]').text())
      .toContain('Automatic read-only')
    const manualHint = wrapper.get('[data-test="mcp-token-shortcut"]').element.parentElement?.textContent || ''
    expect(manualHint).toContain('Generate a Lab')
    expect(manualHint).toContain('read+write')
    expect(wrapper.get('input[aria-label="MCP API token"]').attributes('placeholder'))
      .toContain('read+write')
  })

  it('distinguishes manual-builtin, remote-manual and guest states', async () => {
    api.aiSettings.mockResolvedValue(settingsState({
      configured: { mcp_token: true, provider_api_key: false },
      mcpAuth: {
        builtin_read_only_automatic: true,
        automatic_read_only_active: false,
        manual_token_configured: true
      }
    }))
    const manual = mount(AiSettingsPanel)
    await flushPromises()
    expect(manual.get('[data-test="mcp-automatic-status"]').text())
      .toContain('manual session token is configured')
    expect(manual.get('[data-test="mcp-credential-status"]').text())
      .toContain('Configured for this session')
    manual.unmount()

    api.aiSettings.mockResolvedValue(settingsState({
      settings: { mcp_server: 'peer', mcp_server_url: 'https://peer.example/mcp' },
      mcpAuth: {
        builtin_read_only_automatic: false,
        automatic_read_only_active: false,
        manual_token_configured: false
      }
    }))
    const remote = mount(AiSettingsPanel)
    await flushPromises()
    expect(remote.find('[data-test="mcp-automatic-status"]').exists()).toBe(false)
    expect(remote.get('[data-test="mcp-remote-token-note"]').text())
      .toContain('Remote MCP servers require their own manually supplied token')
    expect(remote.find('[data-test="mcp-token-shortcut"]').exists()).toBe(false)
    remote.unmount()

    session.user = { id: 'guest1', username: 'guest', role: 'editor', guest: true }
    api.aiSettings.mockResolvedValue(settingsState({
      mcpAuth: {
        builtin_read_only_automatic: false,
        automatic_read_only_active: false,
        manual_token_configured: false
      }
    }))
    const guest = mount(AiSettingsPanel)
    await flushPromises()
    expect(guest.get('[data-test="mcp-automatic-status"]').text())
      .toContain('not available for guest sessions')
    guest.unmount()
  })

  it('shows truthful unavailable non-guest copy while AI is disabled and updates live on runtime toggle without losing drafts', async () => {
    session.user = { id: 'admin1', username: 'admin', role: 'admin', guest: false }
    api.aiSettings.mockResolvedValue(settingsState({ aiEnabled: false, mcpEnabled: true }))
    const wrapper = mount(AiSettingsPanel, { props: { embedded: true, providerManagement: true } })
    await flushPromises()
    expect(wrapper.get('[data-test="ai-runtime-state"]').text()).toBe('Off')
    expect(wrapper.get('[data-test="mcp-credential-status"]').text()).toContain('Unavailable')
    expect(wrapper.get('[data-test="mcp-credential-status"] .badge').classes()).not.toContain('live')
    let automatic = wrapper.get('[data-test="mcp-automatic-status"]').text()
    expect(automatic).toContain('AI assistant is disabled')
    expect(automatic).not.toContain('guest sessions')
    expect(automatic).not.toContain('without creating a token')

    await wrapper.get('input[aria-label="Model"]').setValue('draft-model')
    await wrapper.get('input[aria-label="Provider API key"]').setValue('sk-draft-key')
    expect(wrapper.find('[data-test="provider-keyless-warning"]').exists()).toBe(false)

    api.setAiEnabled.mockResolvedValueOnce({
      data: { ai_enabled: true, ai_enabled_default: true, ai_enabled_override: true }
    })
    const toggle = wrapper.get('[data-test="ai-runtime-toggle"]')
    await toggle.setValue(true)
    await flushPromises()
    expect(wrapper.get('[data-test="ai-runtime-state"]').text()).toBe('On')
    expect(wrapper.get('[data-test="mcp-credential-status"]').text()).toContain('Automatic read-only')
    expect(wrapper.get('[data-test="mcp-credential-status"] .badge').classes()).toContain('live')
    automatic = wrapper.get('[data-test="mcp-automatic-status"]').text()
    expect(automatic).toContain('without creating a token')
    expect(automatic).not.toContain('guest sessions')
    expect(wrapper.get('input[aria-label="Model"]').element.value).toBe('draft-model')
    expect(wrapper.get('input[aria-label="Provider API key"]').element.value).toBe('sk-draft-key')

    api.setAiEnabled.mockResolvedValueOnce({
      data: { ai_enabled: false, ai_enabled_default: true, ai_enabled_override: false }
    })
    await toggle.setValue(false)
    await flushPromises()
    expect(wrapper.get('[data-test="ai-runtime-state"]').text()).toBe('Off')
    expect(wrapper.get('[data-test="mcp-credential-status"]').text()).toContain('Unavailable')
    expect(wrapper.get('[data-test="mcp-credential-status"] .badge').classes()).not.toContain('live')
    automatic = wrapper.get('[data-test="mcp-automatic-status"]').text()
    expect(automatic).toContain('AI assistant is disabled')
    expect(automatic).not.toContain('guest sessions')
    expect(automatic).not.toContain('without creating a token')
    expect(wrapper.get('input[aria-label="Model"]').element.value).toBe('draft-model')
    expect(wrapper.get('input[aria-label="Provider API key"]').element.value).toBe('sk-draft-key')
    wrapper.unmount()
  })

  it('shows MCP-disabled non-guest status rather than guest copy or ready claim', async () => {
    api.aiSettings.mockResolvedValue(settingsState({ aiEnabled: true, mcpEnabled: false }))
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    expect(wrapper.get('[data-test="mcp-credential-status"]').text()).toContain('Unavailable')
    expect(wrapper.get('[data-test="mcp-credential-status"] .badge').classes()).not.toContain('live')
    const automatic = wrapper.get('[data-test="mcp-automatic-status"]').text()
    expect(automatic).toContain('MCP is disabled')
    expect(automatic).not.toContain('guest sessions')
    expect(automatic).not.toContain('without creating a token')
    wrapper.unmount()
  })

  it('lets the assistant drawer run with the automatic built-in credential without a token warning', async () => {
    api.aiSettings.mockResolvedValue(settingsState({
      configured: { mcp_token: false, provider_api_key: false },
      settings: { endpoint: 'https://model.example/v1', model: 'test-model', provider: 'local' }
    }))
    const wrapper = mount(AiAssistantDrawer, {
      props: { labId: 'lab1', labName: 'Lab', revision: 1 }
    })
    await flushPromises()
    expect(wrapper.text()).not.toContain('No MCP API token is configured')
    wrapper.unmount()
  })
})
