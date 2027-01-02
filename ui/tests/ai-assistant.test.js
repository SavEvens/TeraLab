// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const flowMocks = vi.hoisted(() => ({ selected: null }))

vi.mock('@vue-flow/core', async () => {
  const { ref } = await import('vue')
  const selected = ref([])
  flowMocks.selected = selected
  return {
    VueFlow: {
      name: 'VueFlow',
      props: [
        'nodes', 'edges', 'connectionMode', 'connectionRadius', 'connectOnClick', 'isValidConnection'
      ],
      template: '<div class="vflow"><slot /></div>'
    },
    useVueFlow: () => ({
      screenToFlowCoordinate: ({ x, y }) => ({ x, y }),
      fitView: () => {},
      zoomIn: () => {},
      zoomOut: () => {},
      setInteractive: () => {},
      nodesDraggable: ref(true),
      nodesConnectable: ref(true),
      elementsSelectable: ref(true),
      getSelectedNodes: selected,
      getViewport: () => ({ x: 0, y: 0, zoom: 1 }),
      setViewport: () => {},
      viewport: ref({ x: 0, y: 0, zoom: 1 })
    })
  }
})

vi.mock('@vue-flow/controls', () => ({
  Controls: { name: 'Controls', template: '<div><slot /></div>' },
  ControlButton: { name: 'ControlButton', template: '<button><slot /></button>' }
}))

vi.mock('../src/api', () => ({
  api: {
    lab: vi.fn(),
    labNodes: vi.fn(),
    saveLab: vi.fn(),
    startLab: vi.fn(),
    stopLab: vi.fn(),
    wipeLab: vi.fn(),
    labNodeStart: vi.fn(),
    labNodeStop: vi.fn(),
    labNodeWipe: vi.fn(),
    job: vi.fn(),
    snapshots: vi.fn(),
    createSnapshot: vi.fn(),
    restoreSnapshot: vi.fn(),
    deleteSnapshot: vi.fn(),
    templates: vi.fn(),
    images: vi.fn(),
    engines: vi.fn(),
    dockerImages: vi.fn(),
    host: vi.fn(),
    health: vi.fn(),
    logout: vi.fn(),
    settings: vi.fn(),
    saveSettings: vi.fn(),
    maintenance: vi.fn(),
    logs: vi.fn(),
    tokens: vi.fn(),
    users: vi.fn(),
    version: vi.fn(),
    demoStatus: vi.fn(),
    demoSweep: vi.fn(),
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    aiAssistant: vi.fn(),
    aiContext: vi.fn()
  },
  setCsrf: vi.fn(),
  setCsrfRefreshHandler: vi.fn(),
  setUnauthorizedHandler: vi.fn(),
  ApiError: class ApiError extends Error {
    constructor(status, message, details = {}) {
      super(message)
      this.status = status
      this.details = details
    }
  }
}))

import { api, ApiError } from '../src/api'
import EditorView from '../src/views/EditorView.vue'
import AiAssistantDrawer from '../src/components/AiAssistantDrawer.vue'
import AiSettingsPanel from '../src/components/AiSettingsPanel.vue'
import SystemView from '../src/views/SystemView.vue'
import { session } from '../src/stores/session'

const LAB = {
  name: 'Assistant Lab',
  revision: 3,
  node_list: [{
    id: '1',
    name: 'R1',
    type: 'vpcs',
    template: 'vpcs',
    left: 100,
    top: 100,
    interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '0' }]
  }],
  network_list: [{ id: '0', name: 'Net-1', type: 'bridge', left: 220, top: 100 }]
}

function settingsState({
  aiEnabled = true,
  mcpEnabled = true,
  mcpToken = true,
  providerKey = true,
  providers = [{
    id: 'local',
    label: 'Local test model',
    url: 'https://model.example/v1',
    models: ['test-model']
  }],
  mcpServers = [{ id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true }],
  settings = {}
} = {}) {
  return {
    data: {
      ai_enabled: aiEnabled,
      mcp_enabled: mcpEnabled,
      configured: { mcp_token: mcpToken, provider_api_key: providerKey },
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

function assistantResponse(action = 'explain_topology', revision = 3) {
  return {
    data: {
      lab_id: 'lab1',
      revision,
      action,
      answer: 'R1 is linked to Net-1 at saved revision ' + revision + '.',
      model: 'test-model',
      provider: 'local',
      provider_label: 'Local test model',
      evidence: [
        { tool: 'get_lab', summary: 'Lab Assistant Lab is at revision ' + revision, revision },
        { tool: 'get_lab_topology', summary: 'Topology: 1 node, 1 network', revision, counts: { nodes: 1, networks: 1, links: 1 } }
      ],
      warnings: [],
      context: {
        bytes: 420,
        truncated: false,
        includes_node_configs: false,
        includes_console_output: false,
        sent_to_external_model: true
      }
    }
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  flowMocks.selected.value = []
  localStorage.clear()
  sessionStorage.clear()
  session.ready = true
  session.user = { id: 'user1', username: 'editor', role: 'editor' }
  api.lab.mockResolvedValue({ data: LAB })
  api.labNodes.mockResolvedValue({ data: { nodes: [] } })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.engines.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.host.mockResolvedValue({ data: { host_uplinks: [], interfaces: [] } })
  api.health.mockResolvedValue({ version: '1.7-dev' })
  api.logout.mockResolvedValue({ status: 'success' })
  api.saveLab.mockResolvedValue({ data: { revision: 4 } })
  api.aiSettings.mockResolvedValue(settingsState())
  api.saveAiSettings.mockResolvedValue(settingsState())
  api.aiAssistant.mockResolvedValue(assistantResponse())
  api.aiContext.mockResolvedValue({
    data: {
      lab_id: 'lab1',
      revision: 3,
      action: 'explain_topology',
      context: {
        lab: { id: 'lab1', name: 'Assistant Lab', revision: 3 },
        topology: { nodes: [{ id: '1', name: 'R1' }], networks: [{ id: '0', name: 'Net-1' }] }
      },
      bytes: 320,
      truncated: false,
      evidence: [{ tool: 'get_lab_topology', summary: 'Topology: 1 node' }],
      warnings: [],
      model_target: { provider: 'local', provider_label: 'Local test model', model: 'test-model', endpoint: 'https://model.example/v1' },
      exclusions: {
        includes_node_configs: false,
        includes_console_output: false,
        includes_api_tokens: false,
        includes_provider_keys: false,
        includes_other_labs: false
      }
    }
  })
  api.aiTest.mockResolvedValue({ data: { ok: true, target: 'mcp', message: 'MCP connection succeeded.' } })
  api.settings.mockResolvedValue({
    data: {
      timezone: 'UTC',
      console_default: 'telnet',
      session_ttl: 3600,
      max_upload_bytes: 33554432
    }
  })
  api.saveSettings.mockImplementation(async (payload) => ({ data: payload }))
  api.logs.mockResolvedValue({ data: { lines: [] } })
  api.tokens.mockResolvedValue({ data: [] })
  api.users.mockResolvedValue({ data: [] })
  api.version.mockResolvedValue({ product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://example.test', components: [] })
  api.demoStatus.mockResolvedValue({ data: {} })
  api.demoSweep.mockResolvedValue({ data: {} })
  api.maintenance.mockResolvedValue({ data: {} })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function mountEditor() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div>Labs</div>' } },
      { path: '/labs/:id', name: 'lab', component: EditorView, props: true },
      { path: '/login', name: 'login', component: { template: '<div>Login</div>' } }
    ]
  })
  await router.push('/labs/lab1')
  await router.isReady()
  const wrapper = mount({ template: '<router-view />' }, {
    global: {
      plugins: [router],
      stubs: {
        RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
        Background: true,
        MiniMap: true
      }
    }
  })
  await flushPromises()
  return { wrapper, router }
}

async function openAssistant(wrapper) {
  await wrapper.get('[data-test="open-assistant"]').trigger('click')
  await flushPromises()
}

describe('Editor AI Assistant drawer', () => {
  it('opens from the editor without dirtying the lab and sends pinned revision requests', async () => {
    const { wrapper } = await mountEditor()
    expect(wrapper.get('[data-test="open-assistant"]').attributes('aria-expanded')).toBe('false')
    expect(wrapper.find('.save-state').text()).toMatch(/^Saved/)

    await openAssistant(wrapper)

    const button = wrapper.get('[data-test="open-assistant"]')
    expect(button.attributes('aria-expanded')).toBe('true')
    expect(button.attributes('aria-controls')).toBe('ai-assistant-drawer')
    expect(wrapper.find('.save-state').text()).toMatch(/^Saved/)
    expect(api.saveLab).not.toHaveBeenCalled()

    const drawer = wrapper.get('#ai-assistant-drawer')
    expect(drawer.attributes('role')).toBe('dialog')
    expect(drawer.attributes('aria-label')).toBe('AI Assistant')
    expect(wrapper.get('[data-test="assistant-pin"]').text()).toContain('Assistant Lab')
    expect(wrapper.get('[data-test="assistant-pin"]').text()).toContain('saved revision 3')
    expect(wrapper.findAll('.ai-starter').map((item) => item.text())).toEqual([
      'Explain the lab topology',
      'Suggest improvements to the network',
      'Troubleshoot the topology'
    ])
    expect(wrapper.get('[data-test="assistant-action-explain_topology"]').element.disabled).toBe(false)
    expect(api.aiSettings).toHaveBeenCalledTimes(1)

    await wrapper.get('[data-test="assistant-action-explain_topology"]').trigger('click')
    await flushPromises()

    expect(api.aiAssistant).toHaveBeenCalledWith('lab1', {
      action: 'explain_topology',
      revision: 3
    })
    const messages = wrapper.get('[data-test="assistant-messages"]')
    expect(messages.text()).toContain('R1 is linked to Net-1 at saved revision 3.')
    expect(wrapper.get('[data-test="assistant-evidence"]').text()).toContain('get_lab_topology')
    expect(wrapper.get('[data-test="assistant-evidence"]').text()).toContain('Topology: 1 node, 1 network')
    expect(messages.text()).toContain('Source: saved revision 3')
    expect(wrapper.findAll('.ai-message').map((message) => message.classes())).toEqual([
      expect.arrayContaining(['user']),
      expect.arrayContaining(['assistant'])
    ])

    // Follow-up sends free-form text pinned to the same revision.
    await wrapper.get('textarea[aria-label="Follow-up question"]').setValue('Why is R1 only attached to one network?')
    await wrapper.get('.ai-followup').trigger('submit')
    await flushPromises()
    expect(api.aiAssistant).toHaveBeenLastCalledWith('lab1', {
      action: 'followup',
      message: 'Why is R1 only attached to one network?',
      revision: 3
    })
    expect(wrapper.get('textarea[aria-label="Follow-up question"]').element.value).toBe('')

    // Context preview is shown before sending and excludes configs/console.
    await wrapper.get('[data-test="assistant-preview-context"]').trigger('click')
    await flushPromises()
    expect(api.aiContext).toHaveBeenCalledWith('lab1', { revision: 3, action: 'explain_topology' })
    const preview = wrapper.get('[data-test="assistant-preview-result"]')
    expect(preview.text()).toContain('Revision 3')
    expect(preview.text()).toContain('configs included: no')
    expect(preview.text()).toContain('console output included: no')
    expect(preview.text()).toContain('"R1"')
    expect(preview.text()).not.toContain('sk-')
    expect(localStorage.length).toBe(0)
    expect(sessionStorage.length).toBe(0)
    wrapper.unmount()
  })

  it('offers Save and refresh context while dirty and reports the new revision', async () => {
    const { wrapper } = await mountEditor()
    await wrapper.find('.lab-name').setValue('Draft Assistant Lab')
    expect(wrapper.get('.save-state').text()).toBe('Unsaved changes')

    await openAssistant(wrapper)
    expect(wrapper.get('[data-test="assistant-dirty"]').text()).toContain('Unsaved canvas edits')
    expect(wrapper.get('[data-test="assistant-action-explain_topology"]').element.disabled).toBe(true)
    expect(wrapper.get('textarea[aria-label="Follow-up question"]').element.disabled).toBe(true)
    expect(wrapper.get('[data-test="assistant-preview-context"]').element.disabled).toBe(true)
    expect(api.aiAssistant).not.toHaveBeenCalled()

    await wrapper.get('[data-test="assistant-save-refresh"]').trigger('click')
    await flushPromises()

    expect(api.saveLab).toHaveBeenCalledTimes(1)
    expect(api.saveLab.mock.calls[0][0]).toBe('lab1')
    expect(api.saveLab.mock.calls[0][1].name).toBe('Draft Assistant Lab')
    expect(wrapper.get('.save-state').text()).toMatch(/^Saved/)
    expect(wrapper.get('[data-test="assistant-pin"]').text()).toContain('saved revision 4')
    expect(wrapper.get('[data-test="assistant-refresh-notice"]').text()).toContain('saved revision 4')
    expect(wrapper.find('[data-test="assistant-dirty"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="assistant-action-explain_topology"]').element.disabled).toBe(false)
    expect(api.aiAssistant).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('opens the shared AI and MCP settings dialog as a shortcut and closes with Escape', async () => {
    const { wrapper } = await mountEditor()
    await openAssistant(wrapper)
    await wrapper.get('[data-test="assistant-open-settings"]').trigger('click')
    await flushPromises()

    const dialog = wrapper.get('.ai-settings-dialog')
    expect(dialog.attributes('role')).toBe('dialog')
    expect(dialog.text()).toContain('AI & MCP settings')
    expect(dialog.find('select[aria-label="MCP server"]').exists()).toBe(true)
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(true)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(wrapper.find('.ai-settings-dialog').exists()).toBe(false)
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(true)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(wrapper.find('#ai-assistant-drawer').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows setup warnings and assistant errors clearly without echoing credentials', async () => {
    api.aiSettings.mockResolvedValue(settingsState({
      aiEnabled: false,
      mcpEnabled: false,
      mcpToken: false,
      providerKey: false
    }))
    api.aiAssistant.mockRejectedValue(new ApiError(409, 'No MCP API token is configured for this session.'))
    const { wrapper } = await mountEditor()
    await openAssistant(wrapper)

    const drawer = wrapper.get('#ai-assistant-drawer')
    expect(drawer.text()).toContain('AI assistant is disabled by an administrator.')
    expect(drawer.text()).toContain('MCP is disabled on this server.')
    expect(drawer.text()).toContain('No MCP API token is configured for this session.')

    await wrapper.get('[data-test="assistant-action-suggest_improvements"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="assistant-error"]').text()).toContain('No MCP API token is configured')
    wrapper.unmount()
  })
})

describe('AI assistant drawer component', () => {
  it('emits settings shortcut and keeps starter actions accessible', async () => {
    const wrapper = mount(AiAssistantDrawer, {
      props: { labId: 'lab1', labName: 'Assistant Lab', revision: 3, dirty: false, saving: false }
    })
    await flushPromises()
    await wrapper.get('[data-test="assistant-open-settings"]').trigger('click')
    expect(wrapper.emitted('open-settings')).toHaveLength(1)
    expect(wrapper.get('[data-test="assistant-pin"]').text()).toContain('saved revision 3')
    expect(wrapper.get('[role="group"]').attributes('aria-label')).toBe('Starter actions')
    wrapper.unmount()
  })

  it('gives the desktop drawer at least one third viewport width and full narrow-width styling', async () => {
    const { readFileSync } = await import('node:fs')
    const { resolve } = await import('node:path')
    const css = readFileSync(resolve(process.cwd(), 'src/style.css'), 'utf8')
    expect(css).toContain('.ai-drawer')
    const ruleStart = css.indexOf('.ai-drawer {')
    const desktopRule = css.slice(ruleStart, css.indexOf('}', ruleStart))
    expect(desktopRule).toContain('width: max(390px, calc(100vw / 3))')
    expect(desktopRule).toContain('max-width: calc(100vw - 24px)')
    expect(desktopRule).not.toMatch(/max-width:\s*390px/)
    const media = css.slice(css.indexOf('@media (max-width: 640px)', css.indexOf('.ai-drawer')))
    expect(media).toContain('.ai-drawer')
    expect(media).toContain('left: 12px')
    expect(media).toContain('right: 12px')
    expect(media).toContain('width: auto')
    expect(media).toContain('max-height: 60vh')
    expect(media).toContain('.ai-starters { flex-direction: column; }')
  })

  it('renders assistant Markdown, keeps user Markdown plain and reports truncation reasons', async () => {
    const answer = [
      '## Summary',
      '',
      '**R1** is linked to `Net-1`. See [details](https://example.test/lab).',
      '',
      '- observation',
      '',
      '```text',
      'R1 eth0 -> Net-1',
      '```',
      '',
      'Literal <script>alert(1)</script> and [unsafe](javascript:alert(1)) stay text.'
    ].join('\n')
    api.aiAssistant.mockResolvedValueOnce({
      data: {
        ...assistantResponse().data,
        answer,
        truncated: true,
        truncation_reason: 'provider_length'
      }
    })
    api.aiAssistant.mockResolvedValueOnce({
      data: {
        ...assistantResponse('followup').data,
        answer: 'Second answer',
        truncated: true,
        truncation_reason: 'server_byte_limit'
      }
    })
    const wrapper = mount(AiAssistantDrawer, {
      props: { labId: 'lab1', labName: 'Assistant Lab', revision: 3, dirty: false, saving: false }
    })
    await flushPromises()

    await wrapper.get('textarea[aria-label="Follow-up question"]').setValue('Keep **user** [plain](https://example.test)')
    await wrapper.get('.ai-followup').trigger('submit')
    await flushPromises()

    const assistantMessages = wrapper.findAll('.ai-message.assistant')
    expect(assistantMessages).toHaveLength(1)
    const rendered = assistantMessages[0]
    expect(rendered.get('[data-test="assistant-markdown"]').exists()).toBe(true)
    expect(rendered.get('h4').text()).toBe('Summary')
    expect(rendered.get('.ai-message-markdown strong').text()).toBe('R1')
    expect(rendered.get('code.ai-md-inline-code').text()).toBe('Net-1')
    expect(rendered.get('pre.ai-md-code code').text()).toBe('R1 eth0 -> Net-1')
    expect(rendered.get('a').attributes('href')).toBe('https://example.test/lab')
    expect(rendered.find('script').exists()).toBe(false)
    expect(rendered.text()).toContain('Literal <script>alert(1)</script>')
    expect(rendered.text()).toContain('[unsafe](javascript:alert(1))')
    const note = rendered.get('[data-test="assistant-truncated-note"]')
    expect(note.attributes('data-reason')).toBe('provider_length')
    expect(note.text()).toContain('output length limit')
    expect(note.text()).toContain('may be incomplete')
    expect(note.text()).not.toMatch(/\bthe answer is complete\b/i)

    const userMessage = wrapper.get('.ai-message.user')
    expect(userMessage.get('.ai-message-text').text()).toBe('Keep **user** [plain](https://example.test)')
    expect(userMessage.find('[data-test="assistant-markdown"]').exists()).toBe(false)
    expect(userMessage.get('.ai-message-text').findAll('strong, a, code')).toHaveLength(0)

    await wrapper.get('textarea[aria-label="Follow-up question"]').setValue('Second question')
    await wrapper.get('.ai-followup').trigger('submit')
    await flushPromises()
    const second = wrapper.findAll('.ai-message.assistant')[1]
    const secondNote = second.get('[data-test="assistant-truncated-note"]')
    expect(secondNote.attributes('data-reason')).toBe('server_byte_limit')
    expect(secondNote.text()).toContain('server byte limit')
    expect(secondNote.text()).toContain('may be incomplete')
    expect(secondNote.text()).not.toMatch(/\bthe answer is complete\b/i)
    wrapper.unmount()
  })

  it('does not show a truncation note for complete assistant answers', async () => {
    api.aiAssistant.mockResolvedValueOnce({
      data: {
        ...assistantResponse().data,
        answer: 'Complete **answer**.',
        truncated: false,
        truncation_reason: null
      }
    })
    const wrapper = mount(AiAssistantDrawer, {
      props: { labId: 'lab1', labName: 'Assistant Lab', revision: 3, dirty: false, saving: false }
    })
    await flushPromises()
    await wrapper.get('[data-test="assistant-action-explain_topology"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('.ai-message.assistant .ai-message-markdown strong').text()).toBe('answer')
    expect(wrapper.find('[data-test="assistant-truncated-note"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('AI & MCP settings panel', () => {
  it('saves write-only credentials once never echoes them and clears secret inputs', async () => {
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()

    expect(wrapper.get('select[aria-label="MCP server"]').element.value).toBe('builtin')
    expect(wrapper.get('select[aria-label="Model provider"]').element.value).toBe('local')
    expect(wrapper.get('input[aria-label="Model"]').element.value).toBe('test-model')
    expect(wrapper.get('input[aria-label="MCP API token"]').attributes('type')).toBe('password')
    expect(wrapper.get('input[aria-label="MCP API token"]').element.value).toBe('')
    expect(wrapper.get('input[aria-label="Provider API key"]').attributes('type')).toBe('password')
    expect(wrapper.text()).toContain('Write-only and session-scoped')
    expect(wrapper.text()).toContain('read+write')
    expect(wrapper.text()).toContain('remote server')
    expect(wrapper.text()).toContain('Changing the selected server clears')
    expect(wrapper.text()).toContain('Provider keys are bound to the selected provider endpoint')
    expect(wrapper.get('input[aria-label="MCP API token"]').attributes('placeholder')).toContain('read+write')

    const mcpSecret = 'tl_secret-session-token-123'
    const providerSecret = 'sk-secret-provider-key-456'
    await wrapper.get('input[aria-label="MCP API token"]').setValue(mcpSecret)
    await wrapper.get('input[aria-label="Provider API key"]').setValue(providerSecret)
    api.saveAiSettings.mockResolvedValue(settingsState({ mcpToken: true, providerKey: true }))
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(api.saveAiSettings).toHaveBeenCalledTimes(1)
    expect(api.saveAiSettings).toHaveBeenCalledWith({
      mcp_server: 'builtin',
      provider: 'local',
      endpoint: 'https://model.example/v1',
      model: 'test-model',
      mcp_token: mcpSecret,
      provider_api_key: providerSecret
    })
    expect(wrapper.get('input[aria-label="MCP API token"]').element.value).toBe('')
    expect(wrapper.get('input[aria-label="Provider API key"]').element.value).toBe('')
    expect(wrapper.text()).toContain('AI settings saved')
    expect(wrapper.text()).toContain('Configured for this session')
    expect(wrapper.html()).not.toContain(mcpSecret)
    expect(wrapper.html()).not.toContain(providerSecret)
    expect(localStorage.length).toBe(0)
    expect(sessionStorage.length).toBe(0)
    wrapper.unmount()
  })

  it('sends clear flags without requiring secrets to be re-entered', async () => {
    api.aiSettings.mockResolvedValue(settingsState({ mcpToken: true, providerKey: true }))
    api.saveAiSettings.mockResolvedValue(settingsState({ mcpToken: false, providerKey: false }))
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()

    expect(wrapper.text()).toContain('Configured for this session')
    await wrapper.get('input[aria-label="Clear MCP API token"]').setValue(true)
    await wrapper.get('input[aria-label="Clear provider API key"]').setValue(true)
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const payload = api.saveAiSettings.mock.calls[0][0]
    expect(payload.clear_mcp_token).toBe(true)
    expect(payload.clear_provider_api_key).toBe(true)
    expect(payload).not.toHaveProperty('mcp_token')
    expect(payload).not.toHaveProperty('provider_api_key')
    expect(wrapper.text()).toContain('Not configured')
    wrapper.unmount()
  })

  it('tests MCP and model connections independently and shows failures', async () => {
    api.aiTest.mockImplementation(({ target }) => {
      if (target === 'mcp') return Promise.resolve({ data: { ok: true, target: 'mcp', message: 'MCP connection succeeded.' } })
      return Promise.reject(new ApiError(502, 'The model provider rejected the request (HTTP 500).'))
    })
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()

    await wrapper.get('[data-test="test-mcp"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenCalledWith({ target: 'mcp' })
    expect(wrapper.text()).toContain('MCP: MCP connection succeeded.')
    expect(wrapper.text()).not.toContain('Model:')

    await wrapper.get('[data-test="test-model"]').trigger('click')
    await flushPromises()
    expect(api.aiTest).toHaveBeenLastCalledWith({ target: 'model' })
    expect(wrapper.text()).toContain('Model: The model provider rejected the request (HTTP 500).')
    wrapper.unmount()
  })

  it('shows administrator and setup status errors', async () => {
    api.aiSettings.mockResolvedValue(settingsState({
      aiEnabled: false,
      mcpEnabled: false,
      providers: [],
      settings: {
        mcp_server_approved: false,
        provider: '',
        model: '',
        endpoint: '',
        provider_endpoint_approved: false
      }
    }))
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('AI assistant is disabled')
    expect(wrapper.text()).toContain('MCP is disabled on this server.')
    expect(wrapper.text()).toContain('No model endpoints have been administrator-approved.')
    expect(wrapper.text()).toContain('selected MCP server is no longer approved')
    wrapper.unmount()
  })

  it('shows a load error with retry instead of an empty form', async () => {
    api.aiSettings.mockRejectedValueOnce(new ApiError(500, 'settings unavailable'))
    api.aiSettings.mockResolvedValueOnce(settingsState())
    const wrapper = mount(AiSettingsPanel)
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('settings unavailable')
    expect(wrapper.find('form').exists()).toBe(false)

    await wrapper.findAll('button').find((button) => button.text() === 'Retry').trigger('click')
    await flushPromises()
    expect(wrapper.find('form').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('AI & MCP settings in System Settings', () => {
  const systemRoutes = () => [
    { path: '/labs', name: 'labs', component: { template: '<div>Labs</div>' } },
    { path: '/system', name: 'system', component: SystemView },
    {
      path: '/ai-settings',
      name: 'ai-settings',
      redirect: (to) => ({ name: 'system', query: { ...to.query, tab: 'AI & MCP' }, hash: '#ai-mcp' })
    }
  ]

  const mountSettings = async (path = '/system?tab=Settings') => {
    const router = createRouter({ history: createMemoryHistory(), routes: systemRoutes() })
    await router.push(path)
    await router.isReady()
    const wrapper = mount({ template: '<router-view />' }, {
      attachTo: document.body,
      global: {
        plugins: [router],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    await flushPromises()
    return { wrapper, router }
  }

  const clickTab = async (wrapper, name) => {
    const tab = wrapper.findAll('[role="tab"]').find((candidate) => candidate.text() === name)
    expect(tab, `tab "${name}"`).toBeTruthy()
    await tab.trigger('click')
    await flushPromises()
  }

  it('renders the embedded panel in the dedicated AI & MCP tab, saves through its own handler, and drops secrets when leaving the tab', async () => {
    const { wrapper } = await mountSettings('/system?tab=About')
    expect(api.aiSettings).not.toHaveBeenCalled()
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)

    await clickTab(wrapper, 'AI & MCP')
    expect(api.aiSettings).toHaveBeenCalledTimes(1)
    const section = wrapper.get('#ai-mcp')
    expect(section.get('h2').text()).toBe('AI & MCP')
    expect(section.text()).toContain('Configure the read-only editor assistant')
    expect(section.find('.ai-settings-form').exists()).toBe(true)
    expect(section.find('.ai-settings-panel').classes()).toContain('embedded')

    const syntheticSecret = 'tl_synthetic_ui_test_token'
    await section.get('input[aria-label="MCP API token"]').setValue(syntheticSecret)
    await section.get('input[aria-label="Model"]').setValue('settings-model')
    await section.get('form.ai-settings-form').trigger('submit')
    await flushPromises()
    expect(api.saveAiSettings).toHaveBeenCalledTimes(1)
    expect(api.saveAiSettings.mock.calls[0][0]).toMatchObject({ model: 'settings-model', mcp_token: syntheticSecret })
    expect(api.saveSettings).not.toHaveBeenCalled()
    expect(api.maintenance).not.toHaveBeenCalled()
    expect(section.get('input[aria-label="MCP API token"]').element.value).toBe('')
    expect(wrapper.html()).not.toContain(syntheticSecret)

    await section.get('input[aria-label="MCP API token"]').setValue('tl_unsaved_ui_secret')
    await clickTab(wrapper, 'About')
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(false)
    await clickTab(wrapper, 'AI & MCP')
    expect(api.aiSettings).toHaveBeenCalledTimes(2)
    expect(wrapper.get('input[aria-label="MCP API token"]').element.value).toBe('')
    expect(wrapper.html()).not.toContain('tl_unsaved_ui_secret')
    wrapper.unmount()
  })

  it('reaches the dedicated AI & MCP tab from the legacy and named routes', async () => {
    const { wrapper, router } = await mountSettings('/ai-settings?from=bookmark&tab=Host')
    expect(router.currentRoute.value.name).toBe('system')
    expect(router.currentRoute.value.query.tab).toBe('AI & MCP')
    expect(router.currentRoute.value.query.from).toBe('bookmark')
    expect(router.currentRoute.value.hash).toBe('')
    expect(wrapper.get('#ai-mcp h2').text()).toBe('AI & MCP')
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)

    await router.push('/labs')
    await flushPromises()
    await router.push({ name: 'ai-settings', query: { from: 'nav', tab: 'Tokens' } })
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('system')
    expect(router.currentRoute.value.query.tab).toBe('AI & MCP')
    expect(router.currentRoute.value.query.from).toBe('nav')
    expect(router.currentRoute.value.hash).toBe('')
    expect(wrapper.find('#ai-mcp .ai-settings-form').exists()).toBe(true)
    wrapper.unmount()
  })
})
