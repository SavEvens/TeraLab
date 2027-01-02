<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div class="ai-settings-panel" :class="{ embedded }">
    <p v-if="loadError" class="error" role="alert">{{ loadError }}</p>
    <p v-else-if="loading && !state" class="hint" role="status">Loading AI &amp; MCP settings…</p>
    <template v-else-if="state">
      <section
        v-if="showRuntimeHeader"
        class="ai-runtime-panel"
        data-test="ai-runtime-panel"
        aria-label="AI Assistant status"
      >
        <div class="row ai-runtime-row">
          <div>
            <h3>AI Assistant: <span data-test="ai-runtime-state">{{ state.ai_enabled ? 'On' : 'Off' }}</span></h3>
            <p class="hint">
              Server-wide runtime setting. A saved choice overrides the config/environment default
              ({{ state.ai_enabled_default === true ? 'currently enabled' : 'currently disabled' }}) and applies
              immediately across sessions without reloading the service.
            </p>
          </div>
          <label v-if="canAdmin" class="check-inline ai-runtime-switch">
            <input
              ref="runtimeToggleRef"
              type="checkbox"
              role="switch"
              aria-label="Enable AI Assistant"
              data-test="ai-runtime-toggle"
              :checked="state.ai_enabled"
              :disabled="runtimeSaving"
              @change="toggleRuntime"
            />
            <span>{{ runtimeSaving ? 'Saving…' : (state.ai_enabled ? 'Enabled' : 'Disabled') }}</span>
          </label>
        </div>
        <p v-if="!state.ai_enabled" class="error" role="alert" data-test="ai-runtime-disabled-message">
          <template v-if="canAdmin">The AI assistant is disabled. Use the switch above to enable it; model and MCP calls fail closed until then.</template>
          <template v-else>The AI assistant is disabled. Ask an administrator to enable it in System &rarr; AI &amp; MCP.</template>
        </p>
        <p
          v-if="runtimeError"
          ref="runtimeErrorRef"
          class="error"
          role="alert"
          tabindex="-1"
          data-test="ai-runtime-error"
        >{{ runtimeError }}</p>
      </section>

      <div class="ai-status">
        <p v-if="!showRuntimeHeader && !state.ai_enabled" class="error" role="alert">
          The AI assistant is disabled by an administrator.
        </p>
        <p v-if="!state.mcp_enabled" class="error" role="alert">
          MCP is disabled on this server. An administrator must enable it before the assistant can call lab tools.
        </p>
        <p v-if="state.providers.length === 0" class="warn">
          No model endpoints have been administrator-approved. Ask an administrator to configure approved endpoints.
        </p>
        <p v-if="!state.settings.mcp_server_approved" class="warn">
          The selected MCP server is no longer approved. Choose an approved server.
        </p>
        <p v-if="state.settings.endpoint && !state.settings.provider_endpoint_approved" class="warn">
          The selected model endpoint is no longer approved. Choose an approved provider.
        </p>
      </div>

      <form class="ai-settings-form" @submit.prevent="save">
        <fieldset>
          <legend>MCP server</legend>
          <label>
            MCP server
            <select v-model="form.mcp_server" aria-label="MCP server" @change="onMcpServerChange">
              <option v-for="server in state.mcp_servers" :key="server.id" :value="server.id">
                {{ server.label }} — {{ server.url }}
              </option>
            </select>
          </label>
          <p class="hint">
            {{ selectedMcpServer?.builtin
              ? 'Built-in server: this installation\'s /mcp endpoint, dispatched in-process through the MCP protocol.'
              : 'Approved remote MCP server connection info: ' + (selectedMcpServer?.url || 'not available') }}
          </p>
          <p
            v-if="selectedMcpServer?.builtin"
            class="hint ai-mcp-auto-status"
            data-test="mcp-automatic-status"
          >
            <template v-if="builtinAutomaticEligible">
              <template v-if="!automaticReadOnlyAvailable">
                {{ automaticDisabledCopy }}
                <template v-if="manualMcpConfigured">
                  Your manual session token remains configured for this session.
                </template>
              </template>
              <template v-else-if="manualMcpConfigured">
                Automatic read-only fallback is available: a manual session token is configured and will be used first;
                clearing it falls back to the automatic read-only credential for basic assistant and MCP test use.
              </template>
              <template v-else>
                Automatic read-only credential: basic assistant chat and Test MCP connection work without creating a
                token. Generate a Lab and Inject a Fault still require a manual user-owned read+write token.
              </template>
            </template>
            <template v-else-if="manualMcpConfigured">
              Guest session: a manual MCP token is configured; automatic read-only credentials are not available for
              guest sessions.
            </template>
            <template v-else>
              Automatic read-only credentials are not available for guest sessions; enter a manual MCP token.
            </template>
          </p>
          <p v-if="selectedMcpServer?.builtin" class="hint ai-token-shortcut">
            Manual read+write token for Generate a Lab / Inject a Fault:
            <a :href="tokenSettingsUrl" data-test="mcp-token-shortcut">Create or manage an API token</a>
          </p>
          <p v-if="selectedMcpServer && !selectedMcpServer.builtin" class="hint" data-test="mcp-remote-token-note">
            Remote MCP servers require their own manually supplied token; automatic read-only credentials apply only
            to the built-in server.
          </p>
          <label>
            MCP API token (write-only)
            <input
              v-model="mcpToken"
              type="password"
              autocomplete="off"
              spellcheck="false"
              aria-label="MCP API token"
              placeholder="Built-in: optional read+write token for generation/faults; remote: bearer token"
            />
          </label>
          <div class="secret-meta" data-test="mcp-credential-status">
            <span :class="['badge', { live: manualMcpConfigured || automaticReadOnlyActive }]">
              {{ mcpCredentialStatus }}
            </span>
            <label v-if="state.configured.mcp_token" class="check-inline">
              <input v-model="clearMcpToken" type="checkbox" aria-label="Clear MCP API token" />
              Clear on save
            </label>
          </div>
          <p class="hint">
            Write-only and session-scoped: it is never returned, stored in browser storage, written to chat or logged.
            The built-in server uses an automatic read-only credential for basic assistant chat and MCP connection
            tests when signed in; guest sessions need a manual token. A manually entered built-in token is honored for
            this session and remains required with read+write scope for Generate a Lab and Inject a Fault. An approved
            remote server accepts its own manually supplied token, sent only to that server, and never uses the
            automatic credential. Changing the selected server clears a stored token unless a new token is saved in the
            same request.
          </p>
        </fieldset>

        <fieldset>
          <legend>Model provider</legend>
          <div v-if="canAdmin && providerManagement" class="row ai-provider-manage-row">
            <button
              ref="providerManagerTrigger"
              type="button"
              class="ghost"
              data-test="open-provider-manager"
              @click="openProviderManager"
            >Manage providers</button>
            <span class="hint">Add or remove shared model endpoints in a dedicated dialog.</span>
          </div>
          <label>
            Approved provider endpoint
            <select v-model="form.provider" aria-label="Model provider" @change="onProviderChange">
              <option value="">Not configured</option>
              <option v-for="provider in state.providers" :key="provider.id" :value="provider.id">
                {{ provider.label }} — {{ provider.url }}
              </option>
            </select>
          </label>
          <p class="hint">Endpoint: {{ selectedProvider?.url || form.endpoint || 'not configured' }}</p>
          <p v-if="selectedEndpointUsesHttp" class="warn ai-http-warning" role="alert" data-test="http-provider-warning">
            Unencrypted HTTP provider selected: the model provider API key and lab context sent to this endpoint can be
            read or modified in transit. Use HTTP only for a trusted LAN endpoint explicitly approved by your
            administrator.
          </p>
          <label>
            Provider API key (write-only; bound to the selected endpoint; may be blank for self-hosted endpoints)
            <input
              v-model="providerApiKey"
              type="password"
              autocomplete="off"
              spellcheck="false"
              aria-label="Provider API key"
              placeholder="Enter a key for the selected provider endpoint"
            />
          </label>
          <div class="secret-meta">
            <span :class="['badge', { live: providerKeyConfigured }]">
              {{ providerKeyConfigured ? 'Configured for this session' : 'Not configured' }}
            </span>
            <label v-if="providerKeyConfigured" class="check-inline">
              <input v-model="clearProviderApiKey" type="checkbox" aria-label="Clear provider API key" />
              Clear on save
            </label>
          </div>
          <p class="hint">
            Provider keys are bound to the selected provider endpoint. Switching providers or endpoints clears a stored
            key unless a new key is saved in the same request. Switching also clears any unsaved key typed here.
          </p>
          <p
            v-if="providerKeylessWarning"
            class="warn ai-keyless-warning"
            role="status"
            data-test="provider-keyless-warning"
          >
            No API key will be sent to this provider. This is fine for keyless self-hosted providers; authenticated
            providers will require an API key.
          </p>

          <div class="row ai-model-load-row">
            <button
              type="button"
              class="ghost"
              data-test="load-models"
              :disabled="!form.provider || discoveryLoading"
              @click="loadModels"
            >{{ discoveryLoading ? 'Loading models…' : 'Load models' }}</button>
            <span class="hint">
              Loads suggestions on demand with a bounded GET <code>&lt;base&gt;/models</code> without saving settings or
              the model. If the key field above is filled, that transient key is used only for this request; otherwise
              a session key saved for this exact provider is used, or the request is keyless.
            </span>
          </div>
          <p v-if="discoveryError" class="error" role="alert" data-test="discovery-error">{{ discoveryError }}</p>
          <p v-if="discoveryMessage" class="ok" role="status" data-test="discovery-message">{{ discoveryMessage }}</p>

          <div class="ai-model-combobox">
            <label>
              Model
              <span class="ai-combobox">
                <input
                  v-model="form.model"
                  type="text"
                  maxlength="128"
                  autocomplete="off"
                  role="combobox"
                  aria-label="Model"
                  aria-autocomplete="list"
                  aria-controls="ai-model-listbox"
                  :aria-expanded="modelDropdownOpen"
                  :aria-activedescendant="activeModelOptionId"
                  @input="openModelDropdown"
                  @click="openModelDropdown"
                  @keydown.down.prevent="moveModelActive(1)"
                  @keydown.up.prevent="moveModelActive(-1)"
                  @keydown.enter="onModelEnter"
                  @keydown.escape.prevent="closeModelDropdown"
                />
                <button
                  type="button"
                  class="ghost ai-combobox-toggle"
                  aria-label="Show model suggestions"
                  :aria-expanded="modelDropdownOpen"
                  @click="toggleModelDropdown"
                >▾</button>
              </span>
            </label>
            <div v-if="modelDropdownOpen" class="ai-combobox-menu">
              <ul v-if="modelOptions.length" id="ai-model-listbox" role="listbox" aria-label="Model suggestions">
                <li
                  v-for="(option, index) in modelOptions"
                  :id="`ai-model-option-${index}`"
                  :key="option"
                  role="option"
                  :aria-selected="form.model === option"
                  :class="{ active: index === activeModelIndex }"
                  @mousedown.prevent
                  @click="chooseModel(option)"
                >{{ option }}</li>
              </ul>
              <p v-else id="ai-model-listbox" class="hint" role="status">
                No suggested models yet. Type any model name manually or use Load models.
              </p>
            </div>
          </div>
        </fieldset>

        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <p v-if="savedMessage" class="ok" role="status">{{ savedMessage }}</p>
        <div class="row">
          <button type="submit" :disabled="saving || loading">{{ saving ? 'Saving…' : 'Save AI settings' }}</button>
          <button
            type="button"
            class="ghost"
            data-test="test-mcp"
            :disabled="testing.mcp"
            @click="testConnection('mcp')"
          >{{ testing.mcp ? 'Testing MCP…' : 'Test MCP connection' }}</button>
          <button
            type="button"
            class="ghost"
            data-test="test-model"
            :disabled="testing.model"
            @click="testConnection('model')"
          >{{ testing.model ? 'Testing model…' : 'Test model connection' }}</button>
        </div>
        <p class="hint">
          Save settings and credentials before testing; the two connection tests run independently. Load models only
          fetches suggestions and never changes saved settings or this model field.
        </p>
        <div class="ai-test-results">
          <p v-if="testResults.mcp" :class="testResults.mcp.ok ? 'ok' : 'error'" role="status">
            MCP: {{ testResults.mcp.message }}
          </p>
          <p v-if="testResults.model" :class="testResults.model.ok ? 'ok' : 'error'" role="status">
            Model: {{ testResults.model.message }}
          </p>
        </div>
      </form>

      <section class="ai-context-notice">
        <h2>What is sent to the external model</h2>
        <p class="hint">{{ state.context_notice }}</p>
        <ul class="hint">
          <li>For the saved lab revision, bounded topology and runtime/node status summaries fetched through read-only MCP tools.</li>
          <li>Never: node configurations, console output, API tokens, provider keys, other labs or browser storage.</li>
          <li>Model answers cannot change the lab; this release exposes read-only MCP tools only.</li>
        </ul>
      </section>

      <AiProviderManager
        v-if="providerManagerOpen"
        :initial-providers="state.providers"
        @close="closeProviderManager"
        @synced="onProviderManagerSynced"
        @created="onProviderCreated"
        @removed="onProviderRemoved"
      />
    </template>
    <button v-if="loadError" type="button" class="ghost" @click="load">Retry</button>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { api } from '../api'
import { session } from '../stores/session'
import AiProviderManager from './AiProviderManager.vue'

const props = defineProps({
  embedded: { type: Boolean, default: false },
  providerManagement: { type: Boolean, default: false }
})

const tokenSettingsUrl = '/ui/system?tab=Tokens'

const state = ref(null)
const loading = ref(true)
const loadError = ref('')
const saving = ref(false)
const error = ref('')
const savedMessage = ref('')
const mcpToken = ref('')
const providerApiKey = ref('')
const clearMcpToken = ref(false)
const clearProviderApiKey = ref(false)
const form = reactive({ mcp_server: 'builtin', provider: '', model: '', endpoint: '' })
const testing = reactive({ mcp: false, model: false })
const testResults = reactive({ mcp: null, model: null })

const canAdmin = computed(() => session.user?.role === 'admin')
const showRuntimeHeader = computed(() => props.embedded && props.providerManagement)
const runtimeSaving = ref(false)
const runtimeError = ref('')
const runtimeToggleRef = ref(null)
const runtimeErrorRef = ref(null)
const providerManagerOpen = ref(false)
const providerManagerTrigger = ref(null)

const discoveredModels = ref({})
const discoveryLoading = ref(false)
const discoveryError = ref('')
const discoveryMessage = ref('')
let discoverySequence = 0
let lastProviderId = ''
let lastMcpServerId = ''

const modelDropdownOpen = ref(false)
const activeModelIndex = ref(-1)

const selectedMcpServer = computed(() => (
  state.value?.mcp_servers?.find((server) => server.id === form.mcp_server) || null
))
const selectedProvider = computed(() => (
  state.value?.providers?.find((provider) => provider.id === form.provider) || null
))
const selectedEndpointUsesHttp = computed(() => {
  const endpoint = selectedProvider.value?.url || form.endpoint || ''
  return /^http:\/\//i.test(endpoint)
})
const providerKeyConfigured = computed(() => {
  const saved = state.value?.settings
  const configured = state.value?.configured?.provider_api_key === true
  if (!configured || !saved || form.provider === '') return false
  return form.provider === saved.provider && form.endpoint === saved.endpoint
})
const providerWillSendApiKey = computed(() => {
  if (clearProviderApiKey.value) return false
  if (providerApiKey.value.trim() !== '') return true
  return providerKeyConfigured.value
})
const providerKeylessWarning = computed(() => (
  form.provider !== '' && form.endpoint !== '' && !providerWillSendApiKey.value
))
const manualMcpConfigured = computed(() => state.value?.configured?.mcp_token === true)
const builtinAutomaticEligible = computed(() => {
  if (!selectedMcpServer.value?.builtin) return false
  const auth = state.value?.mcp_auth
  if (auth && typeof auth.builtin_read_only_eligible === 'boolean') {
    return auth.builtin_read_only_eligible
  }
  return session.user?.guest !== true
})
const automaticReadOnlyAvailable = computed(() => (
  builtinAutomaticEligible.value
  && state.value?.ai_enabled === true
  && state.value?.mcp_enabled === true
))
const automaticDisabledCopy = computed(() => {
  const aiOff = state.value?.ai_enabled !== true
  const mcpOff = state.value?.mcp_enabled !== true
  if (aiOff && mcpOff) {
    return 'Automatic read-only credentials are unavailable while the AI assistant and MCP are disabled.'
  }
  if (aiOff) {
    return 'Automatic read-only credentials are unavailable while the AI assistant is disabled. Enable it above to use the built-in read-only credential.'
  }
  if (mcpOff) {
    return 'Automatic read-only credentials are unavailable while MCP is disabled on this server. An administrator must enable MCP.'
  }
  return ''
})
const automaticReadOnlyActive = computed(() => (
  automaticReadOnlyAvailable.value && !manualMcpConfigured.value
))
const mcpCredentialStatus = computed(() => {
  if (manualMcpConfigured.value) return 'Configured for this session'
  if (automaticReadOnlyActive.value) return 'Automatic read-only'
  if (builtinAutomaticEligible.value && !automaticReadOnlyAvailable.value) return 'Unavailable'
  return 'Not configured'
})
const modelOptions = computed(() => {
  const staticModels = Array.isArray(selectedProvider.value?.models) ? selectedProvider.value.models : []
  const discovered = Array.isArray(discoveredModels.value?.[form.provider])
    ? discoveredModels.value[form.provider]
    : []
  const values = []
  for (const model of [...staticModels, ...discovered]) {
    if (typeof model !== 'string') continue
    const trimmed = model.trim()
    if (trimmed !== '' && !values.includes(trimmed)) values.push(trimmed)
  }
  return values
})
const activeModelOptionId = computed(() => (
  modelDropdownOpen.value && modelOptions.value.length && activeModelIndex.value >= 0
    ? `ai-model-option-${Math.min(activeModelIndex.value, modelOptions.value.length - 1)}`
    : undefined
))

function resetDiscoveryState() {
  discoverySequence += 1
  discoveryLoading.value = false
  discoveryError.value = ''
  discoveryMessage.value = ''
  closeModelDropdown()
}

function applyState(next) {
  const previous = state.value
  state.value = {
    ...next,
    ...(previous && typeof previous.ai_enabled_default === 'boolean'
      && typeof next?.ai_enabled_default !== 'boolean'
      ? { ai_enabled_default: previous.ai_enabled_default }
      : {}),
    ...(previous && Object.prototype.hasOwnProperty.call(previous, 'ai_enabled_override')
      && !Object.prototype.hasOwnProperty.call(next || {}, 'ai_enabled_override')
      ? { ai_enabled_override: previous.ai_enabled_override }
      : {})
  }
  const settings = next?.settings || {}
  form.mcp_server = settings.mcp_server || 'builtin'
  lastMcpServerId = form.mcp_server
  const providers = Array.isArray(next?.providers) ? next.providers : []
  const savedProvider = providers.find((provider) => provider.id === settings.provider)
  if (savedProvider) {
    form.provider = savedProvider.id
    form.endpoint = settings.endpoint || savedProvider.url || ''
  } else {
    form.provider = ''
    form.endpoint = ''
  }
  form.model = settings.model || ''
  lastProviderId = form.provider
  resetDiscoveryState()
}

function openModelDropdown() {
  modelDropdownOpen.value = true
  if (activeModelIndex.value >= modelOptions.value.length) activeModelIndex.value = -1
}

function closeModelDropdown() {
  modelDropdownOpen.value = false
  activeModelIndex.value = -1
}

function toggleModelDropdown() {
  if (modelDropdownOpen.value) closeModelDropdown()
  else openModelDropdown()
}

function moveModelActive(step) {
  const count = modelOptions.value.length
  if (count === 0) {
    openModelDropdown()
    return
  }
  if (!modelDropdownOpen.value) {
    modelDropdownOpen.value = true
    activeModelIndex.value = step > 0 ? 0 : count - 1
    return
  }
  if (activeModelIndex.value < 0) {
    activeModelIndex.value = step > 0 ? 0 : count - 1
    return
  }
  activeModelIndex.value = (activeModelIndex.value + step + count) % count
}

function chooseModel(option) {
  if (typeof option !== 'string') return
  form.model = option
  closeModelDropdown()
}

function onModelEnter(event) {
  if (!modelDropdownOpen.value || modelOptions.value.length === 0) return
  if (activeModelIndex.value < 0) {
    closeModelDropdown()
    return
  }
  event.preventDefault()
  const option = modelOptions.value[Math.min(activeModelIndex.value, modelOptions.value.length - 1)]
  chooseModel(option)
}

function onMcpServerChange() {
  if (form.mcp_server !== lastMcpServerId) {
    lastMcpServerId = form.mcp_server
    mcpToken.value = ''
    clearMcpToken.value = false
  }
}

function onProviderChange() {
  if (form.provider !== lastProviderId) {
    lastProviderId = form.provider
    providerApiKey.value = ''
    clearProviderApiKey.value = false
    resetDiscoveryState()
  }
  form.endpoint = selectedProvider.value?.url || ''
}

async function toggleRuntime(event) {
  if (!canAdmin.value || runtimeSaving.value || !state.value) {
    if (runtimeToggleRef.value) runtimeToggleRef.value.checked = state.value?.ai_enabled === true
    return
  }
  runtimeSaving.value = true
  runtimeError.value = ''
  try {
    const data = (await api.setAiEnabled(event?.target?.checked === true))?.data || {}
    if (typeof data.ai_enabled !== 'boolean') {
      throw new Error('The AI runtime response was invalid.')
    }
    state.value = {
      ...state.value,
      ai_enabled: data.ai_enabled,
      ...(typeof data.ai_enabled_default === 'boolean'
        ? { ai_enabled_default: data.ai_enabled_default }
        : {}),
      ...(Object.prototype.hasOwnProperty.call(data, 'ai_enabled_override')
        ? { ai_enabled_override: data.ai_enabled_override }
        : {})
    }
  } catch (exception) {
    runtimeError.value = exception?.message || 'Could not update the AI assistant setting.'
    await nextTick()
    runtimeErrorRef.value?.focus()
  } finally {
    runtimeSaving.value = false
    await nextTick()
    if (runtimeToggleRef.value) runtimeToggleRef.value.checked = state.value?.ai_enabled === true
  }
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    applyState((await api.aiSettings()).data)
  } catch (exception) {
    loadError.value = exception?.message || 'Could not load AI settings.'
  } finally {
    loading.value = false
  }
}

function openProviderManager() {
  providerManagerOpen.value = true
}

function closeProviderManager() {
  providerManagerOpen.value = false
  nextTick(() => providerManagerTrigger.value?.focus())
}

function onProviderManagerSynced(providers) {
  if (!state.value) return
  const nextProviders = Array.isArray(providers) ? providers.map((provider) => ({ ...provider })) : []
  const savedProvider = state.value.settings?.provider || ''
  const savedMissing = savedProvider !== '' && !nextProviders.some((provider) => provider.id === savedProvider)
  const nextSettings = savedMissing
    ? { ...state.value.settings, provider_endpoint_approved: false }
    : state.value.settings
  const nextConfigured = savedMissing
    ? { ...state.value.configured, provider_api_key: false }
    : state.value.configured
  state.value = { ...state.value, providers: nextProviders, settings: nextSettings, configured: nextConfigured }
  if (form.provider && !nextProviders.some((provider) => provider.id === form.provider)) {
    form.provider = ''
    form.endpoint = ''
    providerApiKey.value = ''
    clearProviderApiKey.value = false
    resetDiscoveryState()
  }
}

function onProviderCreated(provider) {
  if (!provider || typeof provider.id !== 'string' || typeof provider.url !== 'string') return
  if (!state.value) return
  const current = Array.isArray(state.value.providers) ? state.value.providers : []
  const nextProviders = [...current.filter((entry) => entry.id !== provider.id), { ...provider }]
  state.value = { ...state.value, providers: nextProviders }
  form.provider = provider.id
  onProviderChange()
}

function onProviderRemoved(provider) {
  if (!provider || typeof provider.id !== 'string' || !state.value) return
  const selected = form.provider === provider.id
  const nextProviders = (state.value.providers || []).filter((entry) => entry.id !== provider.id)
  const savedMissing = state.value.settings?.provider === provider.id
  state.value = {
    ...state.value,
    providers: nextProviders,
    settings: savedMissing
      ? { ...state.value.settings, provider_endpoint_approved: false }
      : state.value.settings,
    configured: (savedMissing || selected)
      ? { ...state.value.configured, provider_api_key: false }
      : state.value.configured
  }
  if (selected) {
    form.provider = ''
    form.endpoint = ''
    providerApiKey.value = ''
    clearProviderApiKey.value = false
    resetDiscoveryState()
  }
}

async function loadModels() {
  if (!form.provider || discoveryLoading.value) return
  const providerId = form.provider
  const sequence = ++discoverySequence
  discoveryLoading.value = true
  discoveryError.value = ''
  discoveryMessage.value = ''
  closeModelDropdown()
  try {
    const payload = { provider: providerId }
    if (providerApiKey.value !== '') payload.api_key = providerApiKey.value
    const data = (await api.discoverAiModels(payload))?.data || {}
    if (sequence !== discoverySequence || form.provider !== providerId) return
    const models = Array.isArray(data.models)
      ? data.models
        .filter((model) => typeof model === 'string' && model.trim() !== '')
        .map((model) => model.trim())
      : []
    discoveredModels.value = { ...discoveredModels.value, [providerId]: models }
    if (models.length === 0) {
      discoveryMessage.value = 'No models were returned. Type a model name manually.'
    } else {
      discoveryMessage.value = `Loaded ${models.length} model${models.length === 1 ? '' : 's'}${data.truncated ? ' (list truncated)' : ''}.`
      openModelDropdown()
    }
  } catch (exception) {
    if (sequence !== discoverySequence || form.provider !== providerId) return
    discoveredModels.value = { ...discoveredModels.value, [providerId]: [] }
    discoveryError.value = exception?.message || 'Could not load models.'
  } finally {
    if (sequence === discoverySequence) discoveryLoading.value = false
  }
}

async function save() {
  error.value = ''
  savedMessage.value = ''
  saving.value = true
  try {
    const payload = {
      mcp_server: form.mcp_server,
      provider: form.provider,
      endpoint: form.provider ? (selectedProvider.value?.url || form.endpoint) : '',
      model: form.model
    }
    if (mcpToken.value !== '') payload.mcp_token = mcpToken.value
    if (clearMcpToken.value) payload.clear_mcp_token = true
    if (providerApiKey.value !== '') payload.provider_api_key = providerApiKey.value
    if (clearProviderApiKey.value) payload.clear_provider_api_key = true
    const response = await api.saveAiSettings(payload)
    applyState(response.data)
    mcpToken.value = ''
    providerApiKey.value = ''
    clearMcpToken.value = false
    clearProviderApiKey.value = false
    savedMessage.value = 'AI settings saved for this account; credentials are kept for this session only.'
  } catch (exception) {
    error.value = exception?.message || 'Could not save AI settings.'
  } finally {
    saving.value = false
  }
}

async function testConnection(target) {
  if (testing[target]) return
  testing[target] = true
  testResults[target] = null
  try {
    const data = (await api.aiTest({ target })).data
    testResults[target] = { ok: true, message: data?.message || 'Connection succeeded.' }
  } catch (exception) {
    testResults[target] = { ok: false, message: exception?.message || 'Connection failed.' }
  } finally {
    testing[target] = false
  }
}

onMounted(load)
</script>
