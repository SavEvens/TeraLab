// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const flowMocks = vi.hoisted(() => ({ selected: null }))

vi.mock('@vue-flow/core', async () => {
  const vue = await import('vue')
  const selected = vue.ref([])
  flowMocks.selected = selected
  return {
    VueFlow: {
      name: 'VueFlow',
      props: ['nodes', 'edges', 'connectionMode', 'connectionRadius', 'connectOnClick', 'isValidConnection'],
      template: '<div class="vflow"><slot /></div>'
    },
    useVueFlow: () => ({
      screenToFlowCoordinate: ({ x, y }) => ({ x, y }),
      fitView: () => {},
      zoomIn: () => {},
      zoomOut: () => {},
      setInteractive: () => {},
      nodesDraggable: vue.ref(true),
      nodesConnectable: vue.ref(true),
      elementsSelectable: vue.ref(true),
      getSelectedNodes: selected,
      getViewport: () => ({ x: 0, y: 0, zoom: 1 }),
      setViewport: () => {},
      viewport: vue.ref({ x: 0, y: 0, zoom: 1 })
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
    aiSettings: vi.fn(),
    saveAiSettings: vi.fn(),
    aiTest: vi.fn(),
    createAiProvider: vi.fn(),
    deleteAiProvider: vi.fn(),
    discoverAiModels: vi.fn(),
    aiAssistant: vi.fn(),
    aiContext: vi.fn(),
    aiFaultOptions: vi.fn(),
    aiFaultPreview: vi.fn(),
    aiFaultProposal: vi.fn(),
    aiFaultReveal: vi.fn(),
    aiFaultFile: vi.fn(),
    aiFaultImport: vi.fn(),
    aiFaultDiscard: vi.fn()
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
import AiFaultChallengeDialog from '../src/components/AiFaultChallengeDialog.vue'
import { session } from '../src/stores/session'

const LAB = {
  name: 'Branch Lab',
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

const LAB_ID = 'lab1'
const PROPOSAL_ID = 'a'.repeat(32)
const HASHES = { proposal_hash: 'c'.repeat(64), manifest_hash: 'd'.repeat(64) }

function optionsData() {
  return {
    data: {
      lab_id: LAB_ID,
      project_revision: 1,
      project_hash: 'e'.repeat(64),
      categories: [
        { id: 'config', label: 'Configuration fault', description: 'Change one startup configuration line.' },
        { id: 'wiring', label: 'Wiring fault', description: 'Disconnect a link or swap interface attachments.' }
      ],
      difficulties: ['beginner', 'intermediate', 'advanced'],
      modes: [
        { id: 'review', label: 'Show changes' },
        { id: 'surprise', label: 'Surprise me' }
      ],
      recipes: [
        { id: 'wrong_gateway', label: 'Wrong default gateway', category: 'config', difficulties: ['beginner', 'intermediate'], description: 'Change one default gateway.' },
        { id: 'wrong_vlan', label: 'Wrong VLAN assignment', category: 'config', difficulties: ['intermediate', 'advanced'], description: 'Change one VLAN.' },
        { id: 'wrong_static_route', label: 'Misconfigured static route', category: 'config', difficulties: ['intermediate', 'advanced'], description: 'Change one static route next hop.' },
        { id: 'disconnect_link', label: 'Disconnected virtual link', category: 'wiring', difficulties: ['beginner', 'intermediate'], description: 'Remove one link.' },
        { id: 'swap_interfaces', label: 'Swapped virtual interface attachments', category: 'wiring', difficulties: ['beginner', 'intermediate', 'advanced'], description: 'Swap two linked interfaces.' }
      ],
      targets: [
        { id: 'config:r1', label: 'Router 1 startup config', category: 'config', recipes: ['wrong_gateway', 'wrong_vlan', 'wrong_static_route'] },
        { id: 'config:r2', label: 'Router 2 startup config', category: 'config', recipes: ['wrong_gateway', 'wrong_vlan', 'wrong_static_route'] },
        { id: 'link:1', label: 'link #1 (R1 eth0 <-> R2 eth0)', category: 'wiring', recipes: ['disconnect_link'] },
        { id: 'device:R1', label: 'R1 link interfaces', category: 'wiring', recipes: ['swap_interfaces'] }
      ]
    }
  }
}

function reviewProposal(overrides = {}) {
  return {
    id: PROPOSAL_ID,
    kind: 'fault',
    status: 'valid',
    revision: 1,
    mode: 'review',
    category: 'config',
    difficulty: 'intermediate',
    expected_symptom: 'Traffic forwards off-subnet to the wrong next hop.',
    source: { lab_id: LAB_ID, project_revision: 1, project_hash: 'e'.repeat(64) },
    scope: {
      category: 'config',
      difficulty: 'intermediate',
      source_lab_id: LAB_ID,
      source_project_revision: 1,
      separate_practice_copy: true
    },
    revealed: false,
    hashes: HASHES,
    commit_allowed: true,
    block_reason: '',
    uncertain: false,
    images_ready: true,
    created_at: 1,
    updated_at: 1,
    expires_at: 9999999999,
    reveal: {
      recipe: {
        id: 'wrong_gateway',
        label: 'Wrong default gateway',
        category: 'config',
        description: 'Change an explicit default-gateway next hop.'
      },
      target: { id: 'config:r1', label: 'Router 1 startup config', category: 'config' },
      expected_symptom: 'Traffic forwards off-subnet to the wrong next hop.',
      narrative: 'A router has the wrong default gateway.',
      teaching_objective: 'Diagnose an incorrect default gateway.',
      learning_goal: 'Practice gateway troubleshooting.',
      changes: [{
        path: 'topologies/root.yaml',
        before_sha256: '1'.repeat(64),
        after_sha256: '2'.repeat(64),
        before_bytes: 500,
        after_bytes: 503,
        diff: '--- a/topologies/root.yaml\n+++ b/topologies/root.yaml\n@@ -1,2 +1,2 @@\n-            ip default-gateway 10.0.12.1\n+            ip default-gateway 10.0.12.254\n',
        truncated: false
      }]
    },
    ...overrides
  }
}

function surpriseProposal(overrides = {}) {
  return {
    id: PROPOSAL_ID,
    kind: 'fault',
    status: 'valid',
    revision: 1,
    mode: 'surprise',
    category: 'config',
    difficulty: 'intermediate',
    expected_symptom: 'Traffic forwards off-subnet to the wrong next hop.',
    source: { lab_id: LAB_ID, project_revision: 1, project_hash: 'e'.repeat(64) },
    scope: {
      category: 'config',
      difficulty: 'intermediate',
      source_lab_id: LAB_ID,
      source_project_revision: 1,
      separate_practice_copy: true
    },
    revealed: false,
    preview_notice: 'Exact fault details remain hidden until you choose Reveal fault.',
    hashes: HASHES,
    commit_allowed: true,
    block_reason: '',
    uncertain: false,
    images_ready: true,
    created_at: 1,
    updated_at: 1,
    expires_at: 9999999999,
    ...overrides
  }
}

function importedResult(overrides = {}) {
  return {
    data: {
      proposal_id: PROPOSAL_ID,
      status: 'imported',
      reused: false,
      reconciled: false,
      kind: 'fault',
      mode: 'review',
      source_lab_id: LAB_ID,
      source_project_revision: 1,
      revealed: false,
      reveal_required: false,
      lab_id: 'practice1',
      name: 'Branch Lab',
      revision: 1,
      lab: {
        id: 'practice1',
        name: 'Branch Lab',
        revision: 1,
        format: 'teralab-2',
        stopped: true,
        working_copy: true
      },
      warnings: [],
      ...overrides
    }
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  flowMocks.selected?.value?.splice?.(0)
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
  api.health.mockResolvedValue({ version: '1.7.0' })
  api.logout.mockResolvedValue({ status: 'success' })
  api.saveLab.mockResolvedValue({ data: { revision: 4 } })
  api.aiSettings.mockResolvedValue({
    data: {
      ai_enabled: true,
      mcp_enabled: true,
      configured: { mcp_token: true, provider_api_key: true },
      settings: {
        mcp_server: 'builtin',
        mcp_server_url: '/mcp',
        mcp_server_approved: true,
        provider: 'local',
        model: 'test-model',
        endpoint: 'https://model.example/v1',
        provider_endpoint_approved: true
      },
      providers: [{ id: 'local', label: 'Local test model', url: 'https://model.example/v1', models: ['test-model'] }],
      mcp_servers: [{ id: 'builtin', label: 'This server', url: '/mcp', builtin: true }],
      starter_actions: [
        { id: 'explain_topology', label: 'Explain the lab topology' },
        { id: 'suggest_improvements', label: 'Suggest improvements to the network' },
        { id: 'troubleshoot_topology', label: 'Troubleshoot the topology' }
      ],
      context_notice: 'Only bounded saved lab data is sent.'
    }
  })
  api.aiContext.mockResolvedValue({
    data: {
      lab_id: LAB_ID,
      revision: 3,
      action: 'explain_topology',
      context: { lab: { id: LAB_ID, name: 'Branch Lab', revision: 3 }, topology: {} },
      bytes: 120,
      truncated: false,
      evidence: [],
      warnings: [],
      model_target: { provider: 'local', provider_label: 'Local test model', model: 'test-model' },
      exclusions: {
        includes_node_configs: false,
        includes_console_output: false,
        includes_api_tokens: false,
        includes_provider_keys: false,
        includes_other_labs: false
      }
    }
  })
  api.aiFaultOptions.mockResolvedValue(optionsData())
  api.aiFaultPreview.mockResolvedValue({ data: { type: 'proposal', proposal: reviewProposal() } })
  api.aiFaultReveal.mockResolvedValue({
    data: surpriseProposal({
      revealed: true,
      preview_notice: 'The fault has been revealed.',
      reveal: reviewProposal().reveal
    })
  })
  api.aiFaultProposal.mockResolvedValue({ data: reviewProposal() })
  api.aiFaultImport.mockResolvedValue(importedResult())
  api.aiFaultDiscard.mockResolvedValue({
    data: { proposal_id: PROPOSAL_ID, discarded: true, upload_cleaned: true, message: 'Proposal discarded and temporary upload cleaned up.' }
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

async function mountDialog() {
  const wrapper = mount(AiFaultChallengeDialog, {
    attachTo: document.body,
    props: { open: true, labId: LAB_ID, labName: 'Branch Lab', revision: 3 }
  })
  await flushPromises()
  return wrapper
}

async function mountEditor() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/labs', name: 'labs', component: { template: '<div>Labs</div>' } },
      { path: '/labs/:id', name: 'editor', component: EditorView, props: true },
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

describe('Editor Inject a Fault entry and form', () => {
  it('opens from the AI Assistant drawer and offers category/difficulty/target/mode options', async () => {
    const { wrapper } = await mountEditor()
    await wrapper.get('[data-test="open-assistant"]').trigger('click')
    await flushPromises()
    const entry = wrapper.get('[data-test="assistant-inject-fault"]')
    expect(entry.text()).toBe('Inject a Fault')
    expect(wrapper.get('[data-test="assistant-fault-entry"]').text()).toContain('separate stopped practice copy')
    expect(entry.element.disabled).toBe(false)

    await entry.trigger('click')
    await flushPromises()
    expect(api.aiFaultOptions).toHaveBeenCalledWith('lab1')
    const dialog = wrapper.get('[data-test="fault-challenge-dialog"]')
    expect(dialog.attributes('role')).toBe('dialog')
    expect(dialog.attributes('aria-modal')).toBe('true')
    expect(dialog.attributes('aria-labelledby')).toBe('fault-challenge-title')
    expect(dialog.text()).toContain('source lab is never modified')
    expect(wrapper.get('select[aria-label="Fault category"]').element.value).toBe('config')
    expect(wrapper.get('select[aria-label="Fault difficulty"]').element.value).toBe('intermediate')
    expect(wrapper.get('select[aria-label="Fault preview mode"]').element.value).toBe('review')
    const configTargets = wrapper.get('select[aria-label="Fault target"]').findAll('option').map((option) => option.text())
    expect(configTargets).toContain('Any supported target (model suggests)')
    expect(configTargets).toContain('Router 1 startup config')
    expect(configTargets).not.toContain('link #1 (R1 eth0 <-> R2 eth0)')

    await wrapper.get('select[aria-label="Fault category"]').setValue('wiring')
    await flushPromises()
    const wiringTargets = wrapper.get('select[aria-label="Fault target"]').findAll('option').map((option) => option.text())
    expect(wiringTargets).toContain('link #1 (R1 eth0 <-> R2 eth0)')
    expect(wiringTargets).toContain('R1 link interfaces')
    expect(wiringTargets).not.toContain('Router 1 startup config')

    await wrapper.get('select[aria-label="Fault category"]').setValue('config')
    await wrapper.get('select[aria-label="Fault difficulty"]').setValue('beginner')
    await flushPromises()
    await wrapper.get('select[aria-label="Fault target"]').setValue('config:r1')
    await wrapper.get('textarea[aria-label="Fault learning goal"]').setValue('Practice gateway troubleshooting')
    await wrapper.get('select[aria-label="Fault preview mode"]').setValue('review')
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultPreview).toHaveBeenCalledWith('lab1', {
      category: 'config',
      difficulty: 'beginner',
      mode: 'review',
      target: 'config:r1',
      learning_goal: 'Practice gateway troubleshooting'
    })
    expect(api.saveLab).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('creates a stopped practice copy from the editor and navigates Open lab without editing the source', async () => {
    const { wrapper, router } = await mountEditor()
    await wrapper.get('[data-test="open-assistant"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="assistant-inject-fault"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="fault-proposal"]').text()).toContain('Show changes')
    await wrapper.get('[data-test="fault-confirm"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultImport).toHaveBeenCalledWith(PROPOSAL_ID, HASHES)
    expect(api.saveLab).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="fault-imported"]').text()).toContain('practice1')
    await wrapper.get('[data-test="fault-open-lab"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('editor')
    expect(router.currentRoute.value.params.id).toBe('practice1')
    expect(api.lab).toHaveBeenCalledWith('practice1')
    expect(api.saveLab).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('disables Inject a Fault while canvas edits are dirty and surfaces setup/scope errors', async () => {
    const { wrapper } = await mountEditor()
    await wrapper.get('[data-test="open-assistant"]').trigger('click')
    await flushPromises()
    await wrapper.find('.lab-name').setValue('Draft Lab')
    expect(wrapper.get('[data-test="assistant-inject-fault"]').element.disabled).toBe(true)
    expect(wrapper.get('[data-test="assistant-inject-fault"]').attributes('title')).toContain('Save before injecting')
    wrapper.unmount()

    api.aiFaultOptions.mockRejectedValueOnce(
      new ApiError(409, 'The source lab project working copy is stale relative to the current compiled topology; refresh or reapply.')
    )
    const stale = await mountDialog()
    let alert = stale.get('[role="alert"]')
    expect(alert.text()).toContain('stale relative to the current compiled topology')
    expect(alert.text()).toContain('refresh or reapply')
    expect(stale.find('[data-test="fault-preview-submit"]').exists()).toBe(false)
    stale.unmount()

    api.aiFaultOptions.mockRejectedValueOnce(
      new ApiError(409, 'No MCP API token is configured for this session.')
    )
    const setup = await mountDialog()
    alert = setup.get('[role="alert"]')
    expect(alert.text()).toContain('No MCP API token')
    setup.unmount()

    const scope = await mountDialog()
    api.aiFaultPreview.mockRejectedValueOnce(
      new ApiError(422, 'No supported target exists for the selected fault category and difficulty in this lab project.')
    )
    await scope.get('select[aria-label="Fault difficulty"]').setValue('beginner')
    await scope.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    expect(scope.get('[data-test="fault-error"]').text()).toContain('No supported target exists')
    expect(scope.find('[data-test="fault-proposal"]').exists()).toBe(false)
    scope.unmount()
  })
})

describe('Inject a Fault preview, reveal and confirmation', () => {
  it('shows model-selected scenario and exact changes in Show changes mode before import', async () => {
    const wrapper = await mountDialog()
    await wrapper.get('[data-test="fault-target"]').setValue('config:r1')
    await wrapper.get('textarea[aria-label="Fault learning goal"]').setValue('Practice gateway troubleshooting')
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()

    const card = wrapper.get('[data-test="fault-proposal"]')
    expect(card.text()).toContain('Show changes')
    expect(card.text()).toContain('config')
    expect(wrapper.get('[data-test="fault-expected-symptom"]').text()).toContain('wrong next hop')
    const details = wrapper.get('[data-test="fault-reveal-details"]')
    expect(details.text()).toContain('Wrong default gateway')
    expect(details.text()).toContain('wrong_gateway')
    expect(details.text()).toContain('Router 1 startup config')
    expect(details.text()).toContain('A router has the wrong default gateway.')
    expect(details.text()).toContain('Diagnose an incorrect default gateway.')
    const diff = wrapper.get('[data-test="fault-changes"]').text()
    expect(diff).toContain('topologies/root.yaml')
    expect(diff).toContain('ip default-gateway 10.0.12.254')
    expect(wrapper.get('[data-test="fault-confirm"]').element.disabled).toBe(false)
    expect(api.aiFaultImport).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('hides surprise fault details until the explicit Reveal fault action, then exposes them', async () => {
    api.aiFaultPreview.mockResolvedValue({ data: { type: 'proposal', proposal: surpriseProposal() } })
    const wrapper = await mountDialog()
    await wrapper.get('select[aria-label="Fault preview mode"]').setValue('surprise')
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()

    expect(api.aiFaultPreview).toHaveBeenLastCalledWith('lab1', expect.objectContaining({ mode: 'surprise' }))
    const card = wrapper.get('[data-test="fault-proposal"]')
    expect(card.text()).toContain('Surprise me')
    expect(card.text()).toContain('Exact fault details remain hidden')
    expect(wrapper.get('[data-test="fault-expected-symptom"]').text()).toContain('wrong next hop')
    expect(wrapper.find('[data-test="fault-reveal-details"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="fault-changes"]').exists()).toBe(false)
    const beforeReveal = card.text()
    expect(beforeReveal).not.toContain('wrong_gateway')
    expect(beforeReveal).not.toContain('Router 1 startup config')
    expect(beforeReveal).not.toContain('10.0.12.254')
    expect(beforeReveal).not.toContain('A router has the wrong default gateway.')
    expect(wrapper.get('[data-test="fault-reveal"]').text()).toBe('Reveal fault')
    expect(api.aiFaultReveal).not.toHaveBeenCalled()

    await wrapper.get('[data-test="fault-reveal"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultReveal).toHaveBeenCalledWith(PROPOSAL_ID)
    expect(wrapper.find('[data-test="fault-reveal"]').exists()).toBe(false)
    const afterReveal = wrapper.get('[data-test="fault-proposal"]').text()
    expect(afterReveal).toContain('wrong_gateway')
    expect(afterReveal).toContain('Router 1 startup config')
    expect(afterReveal).toContain('10.0.12.254')
    expect(afterReveal).toContain('A router has the wrong default gateway.')
    wrapper.unmount()
  })

  it('guards duplicate confirmation, shows uncertain timeout with retry reconciliation, and offers Open lab', async () => {
    let resolveImport
    api.aiFaultImport.mockImplementationOnce(() => new Promise((resolve) => { resolveImport = resolve }))
    const wrapper = await mountDialog()
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()

    const confirm = wrapper.get('[data-test="fault-confirm"]')
    await confirm.trigger('click')
    await confirm.trigger('click')
    expect(api.aiFaultImport).toHaveBeenCalledTimes(1)
    expect(api.aiFaultImport).toHaveBeenCalledWith(PROPOSAL_ID, HASHES)
    expect(wrapper.get('[data-test="fault-confirm"]').element.disabled).toBe(true)
    expect(wrapper.get('[data-test="fault-confirm"]').text()).toBe('Creating practice lab…')

    resolveImport(importedResult())
    await flushPromises()
    expect(wrapper.get('[data-test="fault-imported"]').text()).toContain('Branch Lab')
    expect(wrapper.get('[data-test="fault-imported"]').text()).toContain('practice1')
    expect(wrapper.get('[data-test="fault-imported"]').text()).toContain('stopped')
    expect(wrapper.get('[data-test="fault-imported"]').text()).toContain('editable YAML project working copy')
    expect(wrapper.get('[data-test="fault-imported"]').text()).toContain('source lab remains unchanged')
    expect(wrapper.emitted('imported')).toHaveLength(1)
    expect(api.saveLab).not.toHaveBeenCalled()
    await wrapper.get('[data-test="fault-open-lab"]').trigger('click')
    expect(wrapper.emitted('open-lab')).toEqual([['practice1']])
    wrapper.unmount()

    // Uncertain timeout: duplicate confirm is disabled, retry reconciles in place.
    api.aiFaultImport.mockClear()
    api.aiFaultImport
      .mockRejectedValueOnce(new ApiError(504, 'The import outcome is uncertain. Retry to reconcile; no duplicate lab will be created.', { uncertain: true, retryable: true }))
      .mockResolvedValueOnce(importedResult({ reused: true, reconciled: true }))
    const timeout = await mountDialog()
    await timeout.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    await timeout.get('[data-test="fault-confirm"]').trigger('click')
    await flushPromises()
    expect(timeout.get('[data-test="fault-import-error"]').text()).toContain('uncertain')
    expect(timeout.get('[data-test="fault-uncertain"]').text()).toContain('will not create a duplicate')
    expect(timeout.get('[data-test="fault-confirm"]').element.disabled).toBe(true)
    expect(timeout.find('[data-test="fault-retry-import"]').exists()).toBe(true)
    await timeout.get('[data-test="fault-retry-import"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultImport).toHaveBeenCalledTimes(2)
    expect(timeout.get('[data-test="fault-imported"]').text()).toContain('practice1')
    timeout.unmount()
  })

  it('refreshes a stale/conflicting proposal before retry and reports management errors', async () => {
    const wrapper = await mountDialog()
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    api.aiFaultImport.mockRejectedValueOnce(
      new ApiError(409, 'The source lab project changed since this fault challenge preview; request a new challenge.')
    )
    api.aiFaultProposal.mockResolvedValueOnce({ data: reviewProposal({ commit_allowed: false, block_reason: 'source changed' }) })
    await wrapper.get('[data-test="fault-confirm"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultProposal).toHaveBeenCalledWith(PROPOSAL_ID)
    expect(wrapper.get('[data-test="fault-import-error"]').text()).toContain('source lab project changed')
    expect(wrapper.get('[data-test="fault-block-reason"]').text()).toContain('source changed')
    expect(wrapper.get('[data-test="fault-confirm"]').element.disabled).toBe(true)
    wrapper.unmount()
  })
})

describe('Inject a Fault cancellation, accessibility and responsive styling', () => {
  it('discards an active proposal on cancel and Escape, closes on 404/already-gone, and reports cleanup false responses', async () => {
    const wrapper = await mountDialog()
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    await wrapper.get('.fault-challenge-backdrop').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(api.aiFaultDiscard).toHaveBeenCalledWith(PROPOSAL_ID)
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()

    api.aiFaultDiscard.mockResolvedValueOnce({
      data: {
        proposal_id: PROPOSAL_ID,
        discarded: true,
        upload_cleaned: false,
        message: 'Proposal discarded; the temporary upload could not be removed and will expire automatically.'
      }
    })
    const second = await mountDialog()
    await second.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    await second.get('[data-test="fault-cancel"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultDiscard).toHaveBeenCalledTimes(2)
    expect(second.emitted('close')).toHaveLength(1)
    second.unmount()

    api.aiFaultDiscard.mockRejectedValueOnce(new ApiError(404, 'Fault challenge proposal not found.'))
    const gone = await mountDialog()
    await gone.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    await gone.get('[data-test="fault-cancel"]').trigger('click')
    await flushPromises()
    expect(gone.emitted('close')).toHaveLength(1)
    gone.unmount()
  })

  it('keeps the dialog open with the server error and retry state when discard returns 409 after an uncertain import', async () => {
    const wrapper = await mountDialog()
    api.aiFaultImport.mockRejectedValueOnce(
      new ApiError(504, 'The import outcome is uncertain. Retry to reconcile; no duplicate lab will be created.', { uncertain: true, retryable: true })
    )
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="fault-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="fault-uncertain"]').exists()).toBe(true)

    api.aiFaultDiscard.mockRejectedValueOnce(
      new ApiError(409, 'An import is pending or its outcome is uncertain. Retry the import to reconcile before discarding.', {
        proposal_id: PROPOSAL_ID,
        uncertain: true
      })
    )
    api.aiFaultProposal.mockResolvedValueOnce({
      data: reviewProposal({
        status: 'importing',
        commit_allowed: false,
        block_reason: 'An import is pending reconciliation. Retry to reconcile the existing result.'
      })
    })
    await wrapper.get('[data-test="fault-cancel"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultDiscard).toHaveBeenCalledWith(PROPOSAL_ID)
    expect(api.aiFaultProposal).toHaveBeenCalledWith(PROPOSAL_ID)
    expect(wrapper.emitted('close')).toBeUndefined()
    expect(wrapper.find('[data-test="fault-proposal"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="fault-preview-submit"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="fault-discard-error"]').text()).toContain('pending or its outcome is uncertain')
    expect(wrapper.get('[data-test="fault-discard-uncertain"]').text()).toContain('Retry creation to reconcile')
    expect(wrapper.get('[data-test="fault-proposal"]').text()).toContain('importing')
    expect(wrapper.text()).not.toContain('Fault proposal closed')
    const retry = wrapper.get('[data-test="fault-retry-import"]')
    expect(retry.element.disabled).toBe(false)

    api.aiFaultImport.mockResolvedValueOnce(importedResult({ reused: true, reconciled: true }))
    await retry.trigger('click')
    await flushPromises()
    expect(api.aiFaultImport).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="fault-imported"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps the dialog open on non-404 discard failures', async () => {
    const wrapper = await mountDialog()
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    api.aiFaultDiscard.mockRejectedValueOnce(new ApiError(500, 'Discard request failed on the server.'))
    await wrapper.get('[data-test="fault-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('close')).toBeUndefined()
    expect(wrapper.find('[data-test="fault-proposal"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="fault-discard-error"]').text()).toContain('Discard request failed')
    wrapper.unmount()
  })

  it('blocks close/discard while preview or import requests are in flight', async () => {
    let resolvePreview
    api.aiFaultPreview.mockImplementationOnce(() => new Promise((resolve) => { resolvePreview = resolve }))
    const wrapper = await mountDialog()
    await wrapper.get('[data-test="fault-preview-submit"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('button[aria-label="Close Inject a Fault"]').element.disabled).toBe(true)
    await wrapper.get('.fault-challenge-backdrop').trigger('keydown', { key: 'Escape' })
    await flushPromises()
    expect(api.aiFaultDiscard).not.toHaveBeenCalled()
    expect(wrapper.emitted('close')).toBeUndefined()
    resolvePreview({ data: { type: 'proposal', proposal: reviewProposal() } })
    await flushPromises()

    let resolveImport
    api.aiFaultImport.mockImplementationOnce(() => new Promise((resolve) => { resolveImport = resolve }))
    await wrapper.get('[data-test="fault-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="fault-cancel"]').element.disabled).toBe(true)
    expect(wrapper.get('button[aria-label="Close Inject a Fault"]').element.disabled).toBe(true)
    await wrapper.get('.fault-challenge-backdrop').trigger('keydown', { key: 'Escape' })
    await wrapper.get('[data-test="fault-cancel"]').trigger('click')
    await flushPromises()
    expect(api.aiFaultDiscard).not.toHaveBeenCalled()
    expect(wrapper.emitted('close')).toBeUndefined()
    expect(wrapper.find('[data-test="fault-proposal"]').exists()).toBe(true)
    resolveImport(importedResult())
    await flushPromises()
    expect(wrapper.find('[data-test="fault-imported"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('has accessible dialog controls and narrow-width responsive styling', async () => {
    const { readFileSync } = await import('node:fs')
    const { resolve } = await import('node:path')
    const css = readFileSync(resolve(process.cwd(), 'src/style.css'), 'utf8')
    expect(css).toContain('.fault-challenge-dialog')
    const media = css.slice(css.indexOf('@media (max-width: 640px)', css.indexOf('.fault-challenge-dialog')))
    expect(media).toContain('.fault-challenge-dialog')
    expect(media).toContain('width: calc(100vw - 16px)')
    expect(media).toContain('.fault-form-grid { grid-template-columns: 1fr; }')
    expect(media).toContain('.fault-scope { grid-template-columns: 1fr; }')

    const wrapper = await mountDialog()
    const dialog = wrapper.get('[data-test="fault-challenge-dialog"]')
    expect(dialog.attributes('role')).toBe('dialog')
    expect(dialog.attributes('aria-modal')).toBe('true')
    expect(dialog.attributes('aria-labelledby')).toBe('fault-challenge-title')
    expect(wrapper.get('h2#fault-challenge-title').text()).toBe('Inject a Fault')
    expect(wrapper.get('button[aria-label="Close Inject a Fault"]').exists()).toBe(true)
    expect(wrapper.findAll('label').map((label) => label.text()).join(' ')).toContain('Category')
    expect(wrapper.findAll('label').map((label) => label.text()).join(' ')).toContain('Learning goal')
    expect(document.activeElement?.getAttribute('data-test')).toBe('fault-category')
    wrapper.unmount()

    const drawer = mount(AiAssistantDrawer, {
      props: { labId: LAB_ID, labName: 'Branch Lab', revision: 3, dirty: false, saving: false }
    })
    await flushPromises()
    await drawer.get('[data-test="assistant-inject-fault"]').trigger('click')
    expect(drawer.emitted('open-fault')).toHaveLength(1)
    drawer.unmount()
  })
})
