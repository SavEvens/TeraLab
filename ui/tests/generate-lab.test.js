// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.mock('../src/api', () => ({
  api: {
    labs: vi.fn(),
    trash: vi.fn(),
    moveLab: vi.fn(),
    deleteLab: vi.fn(),
    duplicateLab: vi.fn(),
    importLab: vi.fn(),
    createLab: vi.fn(),
    createProjectUpload: vi.fn(),
    restoreLab: vi.fn(),
    purgeLab: vi.fn(),
    aiSettings: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    aiGenerateChat: vi.fn(),
    aiGenerateProposal: vi.fn(),
    aiGenerateFile: vi.fn(),
    aiGenerateRevise: vi.fn(),
    aiGenerateImport: vi.fn(),
    aiGenerateDiscard: vi.fn()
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
import LabsView from '../src/views/LabsView.vue'
import { session } from '../src/stores/session'

function settingsState({
  aiEnabled = true,
  mcpEnabled = true,
  mcpToken = true,
  providers = [{ id: 'local', label: 'Local model', url: 'https://model.example/v1', models: ['test-model'] }],
  settings = {}
} = {}) {
  return {
    data: {
      ai_enabled: aiEnabled,
      mcp_enabled: mcpEnabled,
      configured: { mcp_token: mcpToken, provider_api_key: true },
      settings: {
        mcp_server: 'builtin',
        mcp_server_url: '/mcp',
        mcp_server_approved: true,
        provider: 'local',
        model: 'test-model',
        endpoint: 'https://model.example/v1',
        provider_endpoint_approved: true,
        ...settings
      },
      providers,
      mcp_servers: [{ id: 'builtin', label: 'This server', url: '/mcp', builtin: true }]
    }
  }
}

function proposal(overrides = {}) {
  return {
    id: 'a'.repeat(32),
    revision: 1,
    status: 'valid',
    request: 'Topic: routing lab',
    requested: {
      name: 'Generated Routing Lab',
      description: 'A small generated lab.',
      learning_objectives: ['Explain topology']
    },
    summary: 'Proposal summary.',
    root: 'lab.yaml',
    topology: { nodes: 2, networks: 1, links: 2, node_names: ['R1', 'R2'] },
    files: [
      { path: 'lab.yaml', bytes: 120, sha256: 'a'.repeat(64) },
      { path: 'topologies/root.yaml', bytes: 200, sha256: 'b'.repeat(64) }
    ],
    file_count: 2,
    total_bytes: 320,
    required_images: [],
    images_ready: true,
    diagnostics: [],
    hashes: {
      proposal_hash: 'c'.repeat(64),
      manifest_hash: 'd'.repeat(64)
    },
    commit_allowed: true,
    block_reason: '',
    uncertain: false,
    ...overrides
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  session.ready = true
  session.user = { id: 'user1', username: 'admin', role: 'admin' }
  api.labs.mockResolvedValue({ data: [] })
  api.trash.mockResolvedValue({ data: [] })
  api.aiSettings.mockResolvedValue(settingsState())
  api.aiGenerateChat.mockResolvedValue({
    data: { type: 'question', question: 'Should the lab use OSPF or static routes?' }
  })
  api.aiGenerateFile.mockResolvedValue({
    data: { path: 'lab.yaml', content: 'apiVersion: teralab.io/v2\nkind: Lab\n', bytes: 32, bounded: true }
  })
  api.aiGenerateRevise.mockResolvedValue({ data: { type: 'proposal', proposal: proposal({ revision: 2 }) } })
  api.aiGenerateImport.mockResolvedValue({
    data: {
      proposal_id: 'a'.repeat(32),
      status: 'imported',
      reused: false,
      lab_id: 'generated1',
      name: 'Generated Routing Lab',
      revision: 1,
      lab: { id: 'generated1', name: 'Generated Routing Lab', revision: 1, stopped: true, working_copy: true }
    }
  })
  api.aiGenerateDiscard.mockResolvedValue({
    data: { proposal_id: 'a'.repeat(32), discarded: true, upload_cleaned: true }
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function mountLabs() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: LabsView },
      { path: '/labs/:id', name: 'editor', component: { template: '<div class="editor-stub">Editor</div>' } },
      { path: '/system', name: 'system', component: { template: '<div class="system-settings-stub">System Settings</div>' } },
      {
        path: '/ai-settings',
        name: 'ai-settings',
        redirect: (to) => ({ name: 'system', query: { ...to.query, tab: 'Settings' }, hash: '#ai-mcp' })
      }
    ]
  })
  await router.push('/labs')
  await router.isReady()
  const wrapper = mount(LabsView, {
    global: {
      plugins: [router],
      stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
    }
  })
  await flushPromises()
  return { wrapper, router }
}

async function openGenerate(wrapper) {
  await wrapper.get('[data-test="open-generate-lab"]').trigger('click')
  await flushPromises()
}

async function createProposalThroughChat(wrapper) {
  await wrapper.get('input[aria-label="Lab topic"]').setValue('OSPF routing lab')
  await wrapper.get('input[aria-label="Lab type"]').setValue('routing')
  await wrapper.get('select[aria-label="Lab difficulty"]').setValue('advanced')
  await wrapper.get('input[aria-label="Lab scale"]').setValue('4 nodes')
  await wrapper.get('[data-test="generate-start"]').trigger('click')
  await flushPromises()
  expect(wrapper.find('textarea[aria-label="Answer follow-up question"]').exists()).toBe(true)
  await wrapper.get('textarea[aria-label="Answer follow-up question"]').setValue('Use OSPF with area 0')
  await wrapper.get('[data-test="generate-answer-submit"]').trigger('click')
  await flushPromises()
}

describe('Labs Generate a Lab chat and proposal preview', () => {
  it('opens from the Labs toolbar, asks topic/type/difficulty/scale, handles follow-up and previews a proposal without creating a lab', async () => {
    api.aiGenerateChat
      .mockResolvedValueOnce({ data: { type: 'question', question: 'Should the lab use OSPF or static routes?' } })
      .mockResolvedValueOnce({ data: { type: 'proposal', proposal: proposal() } })
    const { wrapper } = await mountLabs()
    const entry = wrapper.get('[data-test="open-generate-lab"]')
    expect(entry.text()).toBe('Generate a Lab')

    await openGenerate(wrapper)
    const dialog = wrapper.get('[data-test="generate-lab-dialog"]')
    expect(dialog.attributes('role')).toBe('dialog')
    expect(dialog.attributes('aria-modal')).toBe('true')
    expect(dialog.text()).toContain('Nothing is created until you validate a proposal')
    expect(dialog.find('input[aria-label="Lab topic"]').exists()).toBe(true)
    expect(dialog.find('input[aria-label="Lab type"]').exists()).toBe(true)
    expect(dialog.find('select[aria-label="Lab difficulty"]').exists()).toBe(true)
    expect(dialog.find('input[aria-label="Lab scale"]').exists()).toBe(true)
    expect(api.aiSettings).toHaveBeenCalledTimes(1)

    await wrapper.get('input[aria-label="Lab topic"]').setValue('OSPF routing lab')
    await wrapper.get('input[aria-label="Lab type"]').setValue('routing')
    await wrapper.get('select[aria-label="Lab difficulty"]').setValue('advanced')
    await wrapper.get('input[aria-label="Lab scale"]').setValue('4 nodes')
    await wrapper.get('textarea[aria-label="Extra requirements"]').setValue('Include two areas')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()

    expect(api.aiGenerateChat).toHaveBeenCalledTimes(1)
    const firstMessages = api.aiGenerateChat.mock.calls[0][0].messages
    expect(firstMessages).toEqual([expect.objectContaining({ role: 'user' })])
    expect(firstMessages[0].content).toContain('Topic: OSPF routing lab')
    expect(firstMessages[0].content).toContain('Type: routing')
    expect(firstMessages[0].content).toContain('Difficulty: advanced')
    expect(firstMessages[0].content).toContain('Scale: 4 nodes')
    expect(firstMessages[0].content).toContain('Include two areas')
    expect(wrapper.get('[data-test="generate-messages"]').text()).toContain('Should the lab use OSPF or static routes?')
    expect(wrapper.find('[data-test="generate-proposal"]').exists()).toBe(false)
    expect(api.aiGenerateImport).not.toHaveBeenCalled()
    expect(api.labs).toHaveBeenCalledTimes(1)

    await wrapper.get('textarea[aria-label="Answer follow-up question"]').setValue('Use OSPF with area 0')
    await wrapper.get('form.generate-answer').trigger('submit')
    await flushPromises()
    const secondMessages = api.aiGenerateChat.mock.calls[1][0].messages
    expect(secondMessages).toHaveLength(3)
    expect(secondMessages[1]).toEqual({ role: 'assistant', content: 'Should the lab use OSPF or static routes?' })
    expect(secondMessages[2]).toEqual({ role: 'user', content: 'Use OSPF with area 0' })

    const card = wrapper.get('[data-test="generate-proposal"]')
    expect(card.text()).toContain('Generated Routing Lab')
    expect(card.text()).toContain('A small generated lab.')
    expect(card.text()).toContain('Explain topology')
    expect(card.text()).toContain('root lab.yaml')
    expect(card.text()).toContain('2')
    expect(card.text()).toContain('No external images required.')
    expect(card.find('[data-test="generate-confirm"]').exists()).toBe(true)
    expect(card.get('[data-test="generate-confirm"]').element.disabled).toBe(false)
    expect(api.aiGenerateFile).not.toHaveBeenCalled()
    expect(api.aiGenerateImport).not.toHaveBeenCalled()

    await wrapper.get('[data-test="generate-source-lab.yaml"]').trigger('click')
    await flushPromises()
    expect(api.aiGenerateFile).toHaveBeenCalledWith('a'.repeat(32), 'lab.yaml')
    expect(wrapper.get('[data-test="generate-source-view"]').text()).toContain('apiVersion: teralab.io/v2')
    wrapper.unmount()
  })

  it('shows an invalid proposal with diagnostics and corrects it before enabling confirmation', async () => {
    const invalid = proposal({
      status: 'invalid',
      commit_allowed: false,
      images_ready: false,
      block_reason: 'Required images are missing or unavailable; request a correction.',
      diagnostics: [
        { severity: 'error', code: 'missing_image', message: 'Template iol requires an image.', sourceFile: 'topologies/root.yaml', fieldPath: 'devices[1].template' }
      ],
      required_images: [{ reference: 'missing.qcow2', kind: 'iol', available: false, template: 'iol' }]
    })
    const valid = proposal({ revision: 2 })
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: invalid } })
    api.aiGenerateRevise.mockResolvedValue({ data: { type: 'proposal', proposal: valid } })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('IOL lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()

    const card = wrapper.get('[data-test="generate-proposal"]')
    expect(card.text()).toContain('invalid')
    expect(card.find('[data-test="generate-confirm"]').exists()).toBe(false)
    expect(card.get('[data-test="generate-diagnostics"]').text()).toContain('missing_image')
    expect(card.get('[data-test="generate-diagnostics"]').text()).toContain('Template iol requires an image.')
    expect(card.text()).toContain('missing.qcow2')
    expect(card.text()).toContain('missing')
    expect(card.get('[data-test="generate-invalid-reason"]').text()).toContain('correction')
    expect(api.aiGenerateImport).not.toHaveBeenCalled()

    await wrapper.get('textarea[aria-label="Correction request"]').setValue('Use vpcs without an image.')
    await wrapper.get('[data-test="generate-revise"]').trigger('click')
    await flushPromises()
    expect(api.aiGenerateRevise).toHaveBeenCalledWith('a'.repeat(32), { message: 'Use vpcs without an image.' })
    expect(wrapper.get('[data-test="generate-proposal"]').text()).toContain('revision 2')
    expect(wrapper.get('[data-test="generate-confirm"]').element.disabled).toBe(false)
    wrapper.unmount()
  })
})

describe('Labs Generate a Lab confirmation and import', () => {
  it('disables duplicate confirmation, imports the exact proposal hashes, refreshes Labs and offers Open lab', async () => {
    let resolveImport
    api.aiGenerateImport.mockImplementationOnce(() => new Promise((resolve) => { resolveImport = resolve }))
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: proposal() } })
    const { wrapper, router } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()

    const confirm = wrapper.get('[data-test="generate-confirm"]')
    expect(confirm.text()).toBe('Create lab')
    await confirm.trigger('click')
    await confirm.trigger('click')
    await flushPromises()
    expect(api.aiGenerateImport).toHaveBeenCalledTimes(1)
    expect(api.aiGenerateImport).toHaveBeenCalledWith('a'.repeat(32), {
      proposal_hash: 'c'.repeat(64),
      manifest_hash: 'd'.repeat(64)
    })
    expect(wrapper.get('[data-test="generate-confirm"]').element.disabled).toBe(true)
    expect(wrapper.get('[data-test="generate-confirm"]').text()).toBe('Creating lab…')

    resolveImport({
      data: {
        proposal_id: 'a'.repeat(32),
        status: 'imported',
        reused: false,
        lab_id: 'generated1',
        name: 'Generated Routing Lab',
        revision: 1,
        lab: { id: 'generated1', name: 'Generated Routing Lab', revision: 1, stopped: true, working_copy: true }
      }
    })
    await flushPromises()
    const imported = wrapper.get('[data-test="generate-imported"]')
    expect(imported.text()).toContain('Generated Routing Lab')
    expect(imported.text()).toContain('generated1')
    expect(imported.text()).toContain('stopped')
    expect(api.labs).toHaveBeenCalledTimes(2)

    await wrapper.get('[data-test="generate-open-lab"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('editor')
    expect(router.currentRoute.value.params.id).toBe('generated1')
    wrapper.unmount()
  })

  it('reports uncertain timeout outcomes before offering retry, then reconciles on retry', async () => {
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: proposal() } })
    api.aiGenerateImport
      .mockRejectedValueOnce(new ApiError(504, 'The import outcome is uncertain. Retry to reconcile; no duplicate lab will be created.', { uncertain: true, retryable: true }))
      .mockResolvedValueOnce({
        data: {
          proposal_id: 'a'.repeat(32),
          status: 'imported',
          reused: true,
          reconciled: true,
          lab_id: 'generated1',
          name: 'Generated Routing Lab',
          revision: 1,
          lab: { id: 'generated1', name: 'Generated Routing Lab', revision: 1, stopped: true, working_copy: true }
        }
      })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="generate-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="generate-import-error"]').text()).toContain('uncertain')
    expect(wrapper.get('[data-test="generate-uncertain"]').text()).toContain('will not create a duplicate lab')
    expect(wrapper.get('[data-test="generate-confirm"]').element.disabled).toBe(true)
    expect(wrapper.find('[data-test="generate-retry-import"]').exists()).toBe(true)
    expect(api.aiGenerateImport).toHaveBeenCalledTimes(1)

    await wrapper.get('[data-test="generate-retry-import"]').trigger('click')
    await flushPromises()
    expect(api.aiGenerateImport).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="generate-imported"]').text()).toContain('generated1')
    wrapper.unmount()
  })

  it('shows clear errors for stale/invalid confirmation and model failures without creating a lab', async () => {
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: proposal() } })
    api.aiGenerateImport.mockRejectedValueOnce(
      new ApiError(409, 'The proposal or upload changed; confirm the current preview before creating the lab.')
    )
    api.aiGenerateProposal.mockResolvedValue({ data: proposal({ status: 'invalid', commit_allowed: false, block_reason: 'stale' }) })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="generate-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="generate-import-error"]').text()).toContain('changed')
    expect(wrapper.get('[data-test="generate-proposal"]').text()).toContain('invalid')
    expect(api.aiGenerateProposal).toHaveBeenCalledWith('a'.repeat(32))
    expect(wrapper.find('[data-test="generate-retry-import"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('Labs Generate a Lab availability, cancellation and accessibility', () => {
  it('explains unavailable setup states and disables starting chat', async () => {
    api.aiSettings.mockResolvedValue(settingsState({
      aiEnabled: false,
      mcpEnabled: false,
      mcpToken: false,
      providers: [],
      settings: { provider: '', endpoint: '', model: '', provider_endpoint_approved: false }
    }))
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    const dialog = wrapper.get('[data-test="generate-lab-dialog"]')
    expect(dialog.text()).toContain('AI assistant is disabled')
    expect(dialog.text()).toContain('MCP is disabled')
    expect(dialog.text()).toContain('No MCP API token')
    expect(dialog.text()).toContain('No model endpoints')
    expect(dialog.text()).toContain('Select an administrator-approved model provider')
    expect(wrapper.get('[data-test="generate-start"]').element.disabled).toBe(true)
    wrapper.unmount()
  })

  it('links to AI & MCP settings from an unavailable setup state through the named route', async () => {
    api.aiSettings.mockResolvedValue(settingsState({ aiEnabled: false, mcpToken: false }))
    const { wrapper, router } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('[data-test="generate-open-settings"]').trigger('click')
    await flushPromises()
    expect(api.aiGenerateDiscard).not.toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('system')
    expect(router.currentRoute.value.path).toBe('/system')
    expect(router.currentRoute.value.query.tab).toBe('Settings')
    expect(router.currentRoute.value.hash).toBe('#ai-mcp')
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows model errors clearly and keeps the chat usable for retry', async () => {
    api.aiGenerateChat.mockRejectedValueOnce(new ApiError(502, 'The model provider connection failed.'))
    api.aiGenerateChat.mockResolvedValueOnce({ data: { type: 'question', question: 'Which protocol?' } })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="generate-error"]').text()).toContain('model provider connection failed')
    expect(wrapper.get('input[aria-label="Lab topic"]').element.value).toBe('Lab')

    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    expect(api.aiGenerateChat).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="generate-messages"]').text()).toContain('Which protocol?')
    wrapper.unmount()
  })

  it('discards an active proposal on cancel/Escape and reports cleanup false responses', async () => {
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: proposal() } })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="generate-lab-dialog"]').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(api.aiGenerateDiscard).toHaveBeenCalledWith('a'.repeat(32))
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(false)

    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Second Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    api.aiGenerateDiscard.mockResolvedValueOnce({
      data: {
        proposal_id: 'a'.repeat(32),
        discarded: true,
        upload_cleaned: false,
        message: 'Proposal discarded; the temporary upload could not be removed and will expire automatically.'
      }
    })
    await wrapper.get('[data-test="generate-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(false)
    expect(api.aiGenerateDiscard).toHaveBeenCalledTimes(2)

    api.aiGenerateDiscard.mockRejectedValueOnce(new ApiError(404, 'Proposal not found.'))
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Gone Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="generate-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps the dialog open with server error and retry state when discard returns 409 after an uncertain import', async () => {
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: proposal() } })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()

    api.aiGenerateImport.mockRejectedValueOnce(
      new ApiError(504, 'The import outcome is uncertain. Retry to reconcile; no duplicate lab will be created.', { uncertain: true, retryable: true })
    )
    await wrapper.get('[data-test="generate-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="generate-uncertain"]').exists()).toBe(true)

    api.aiGenerateDiscard.mockRejectedValueOnce(
      new ApiError(409, 'An import is pending or its outcome is uncertain. Retry the import to reconcile before discarding.', {
        proposal_id: 'a'.repeat(32),
        uncertain: true
      })
    )
    api.aiGenerateProposal.mockResolvedValueOnce({
      data: proposal({
        status: 'importing',
        commit_allowed: false,
        block_reason: 'An import is pending reconciliation. Retry to reconcile the existing result.'
      })
    })
    await wrapper.get('[data-test="generate-cancel"]').trigger('click')
    await flushPromises()
    expect(api.aiGenerateDiscard).toHaveBeenCalledWith('a'.repeat(32))
    expect(api.aiGenerateProposal).toHaveBeenCalledWith('a'.repeat(32))
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="generate-proposal"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="generate-discard-error"]').text()).toContain('pending or its outcome is uncertain')
    expect(wrapper.get('[data-test="generate-discard-uncertain"]').text()).toContain('Retry import to reconcile')
    expect(wrapper.text()).not.toContain('Proposal closed')
    const retry = wrapper.get('[data-test="generate-retry-import"]')
    expect(retry.element.disabled).toBe(false)

    api.aiGenerateImport.mockResolvedValueOnce({
      data: {
        proposal_id: 'a'.repeat(32),
        status: 'imported',
        reused: true,
        reconciled: true,
        lab_id: 'generated1',
        name: 'Generated Routing Lab',
        revision: 1,
        lab: { id: 'generated1', name: 'Generated Routing Lab', revision: 1, stopped: true, working_copy: true }
      }
    })
    await retry.trigger('click')
    await flushPromises()
    expect(api.aiGenerateImport).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="generate-imported"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps the dialog open on non-404 discard failures', async () => {
    api.aiGenerateChat.mockResolvedValue({ data: { type: 'proposal', proposal: proposal() } })
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    api.aiGenerateDiscard.mockRejectedValueOnce(new ApiError(500, 'Discard request failed on the server.'))
    await wrapper.get('[data-test="generate-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="generate-discard-error"]').text()).toContain('Discard request failed')
    wrapper.unmount()
  })

  it('blocks close/discard while generation or import requests are in flight', async () => {
    let resolveChat
    api.aiGenerateChat.mockImplementationOnce(() => new Promise((resolve) => { resolveChat = resolve }))
    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    await wrapper.get('input[aria-label="Lab topic"]').setValue('Lab')
    await wrapper.get('[data-test="generate-start"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('button[aria-label="Close Generate a Lab"]').element.disabled).toBe(true)
    expect(wrapper.get('[data-test="generate-cancel"]').element.disabled).toBe(true)
    await wrapper.get('.generate-lab-backdrop').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(true)
    expect(api.aiGenerateDiscard).not.toHaveBeenCalled()
    resolveChat({ data: { type: 'proposal', proposal: proposal() } })
    await flushPromises()

    let resolveImport
    api.aiGenerateImport.mockImplementationOnce(() => new Promise((resolve) => { resolveImport = resolve }))
    await wrapper.get('[data-test="generate-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="generate-cancel"]').element.disabled).toBe(true)
    expect(wrapper.get('button[aria-label="Close Generate a Lab"]').element.disabled).toBe(true)
    await wrapper.get('.generate-lab-backdrop').trigger('keydown', { key: 'Escape' })
    await wrapper.get('[data-test="generate-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="generate-lab-dialog"]').exists()).toBe(true)
    expect(api.aiGenerateDiscard).not.toHaveBeenCalled()
    resolveImport({
      data: {
        proposal_id: 'a'.repeat(32),
        status: 'imported',
        reused: false,
        lab_id: 'generated1',
        name: 'Generated Routing Lab',
        revision: 1,
        lab: { id: 'generated1', name: 'Generated Routing Lab', revision: 1, stopped: true, working_copy: true }
      }
    })
    await flushPromises()
    expect(wrapper.find('[data-test="generate-imported"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('provides narrow-width modal styling and accessible dialog controls', async () => {
    const { readFileSync } = await import('node:fs')
    const { resolve } = await import('node:path')
    const css = readFileSync(resolve(process.cwd(), 'src/style.css'), 'utf8')
    const media = css.slice(css.indexOf('@media (max-width: 640px)', css.indexOf('.generate-lab-dialog')))
    expect(media).toContain('.generate-lab-dialog')
    expect(media).toContain('width: calc(100vw - 16px)')
    expect(media).toContain('.generate-form-grid { grid-template-columns: 1fr; }')

    const { wrapper } = await mountLabs()
    await openGenerate(wrapper)
    const dialog = wrapper.get('[data-test="generate-lab-dialog"]')
    expect(dialog.attributes('aria-labelledby')).toBe('generate-lab-title')
    expect(wrapper.get('button[aria-label="Close Generate a Lab"]').exists()).toBe(true)
    expect(wrapper.findAll('label').map((label) => label.text()).join(' ')).toContain('Topic')
    wrapper.unmount()
  })
})
