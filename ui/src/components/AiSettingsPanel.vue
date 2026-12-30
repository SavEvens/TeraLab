<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div class="ai-settings-panel" :class="{ embedded }">
    <p v-if="loadError" class="error" role="alert">{{ loadError }}</p>
    <p v-else-if="loading && !state" class="hint" role="status">Loading AI &amp; MCP settings…</p>
    <template v-else-if="state">
      <div class="ai-status">
        <p v-if="!state.ai_enabled" class="error" role="alert">
          The AI assistant is disabled by an administrator (<code>TERALAB_AI_ENABLED</code>).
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

      <section
        v-if="canAdmin"
        class="ai-provider-manager"
        data-test="ai-provider-manager"
        aria-labelledby="ai-provider-manager-title"
      >
        <h3 id="ai-provider-manager-title">Shared model providers</h3>
        <p class="hint">
          Administrator-created providers are shared by every user. HTTP and HTTPS are accepted for public destinations;
          private LAN IP literals require an exact server-approved origin allowlist (scheme, literal and port). DNS and
          destination policy are enforced on each discovery and model request; HTTP is unencrypted. Entries from
          config/environment are read-only here. Removing a provider revokes new calls immediately and never retargets
          saved selections or stored keys.
        </p>
        <ul class="ai-provider-list" aria-label="Configured model providers">
          <li v-for="provider in state.providers" :key="provider.id" class="ai-provider-item">
            <div class="ai-provider-item-main">
              <strong>{{ provider.label }}</strong>
              <code>{{ provider.url }}</code>
              <span v-if="isReadOnlyProvider(provider)" class="badge">config/env · read-only</span>
              <span v-if="providerUsesHttp(provider)" class="badge insecure-badge">HTTP · unencrypted</span>
            </div>
            <div v-if="!isReadOnlyProvider(provider)" class="row ai-provider-item-actions">
              <template v-if="removingProviderId === provider.id">
                <button
                  type="button"
                  class="danger"
                  data-test="confirm-remove-provider"
                  :disabled="removing"
                  @click="removeProvider(provider)"
                >{{ removing ? 'Removing…' : 'Confirm remove' }}</button>
                <button
                  type="button"
                  class="ghost"
                  data-test="cancel-remove-provider"
                  :disabled="removing"
                  @click="cancelRemoveProvider"
                >Cancel</button>
              </template>
              <button
                v-else
                type="button"
                class="ghost"
                data-test="remove-provider"
                :aria-label="`Remove provider ${provider.label}`"
                @click="askRemoveProvider(provider)"
              >Remove</button>
            </div>
          </li>
        </ul>
        <p v-if="removalError" class="error" role="alert">{{ removalError }}</p>
        <form class="ai-provider-add" data-test="add-provider-form" @submit.prevent="addProvider">
          <label>
            Provider URL
            <input
              v-model="addProviderForm.url"
              aria-label="New provider URL"
              maxlength="512"
              autocomplete="off"
              spellcheck="false"
              placeholder="https://api.example.com/v1 or http://192.168.10.5:8000/v1"
            />
          </label>
          <label>
            Display label (optional)
            <input
              v-model="addProviderForm.label"
              aria-label="New provider label"
              maxlength="120"
              autocomplete="off"
              placeholder="Defaults to the hostname"
            />
          </label>
          <button type="submit" :disabled="addingProvider">{{ addingProvider ? 'Adding…' : 'Add provider' }}</button>
        </form>
        <p v-if="addProviderUsesHttp" class="warn ai-http-warning" role="alert" data-test="add-http-warning">
          Unencrypted HTTP provider: model provider API keys and lab context would be sent without transport
          encryption. Use HTTP only for a trusted public endpoint or an exact LAN origin approved by the server
          operator.
        </p>
        <p v-if="providerError" class="error" role="alert">{{ providerError }}</p>
        <p v-if="providerMessage" class="ok" role="status" data-test="provider-message">{{ providerMessage }}</p>
      </section>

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
          <p v-if="selectedMcpServer?.builtin" class="hint ai-token-shortcut">
            Need a read-scoped token for the built-in server?
            <a :href="tokenSettingsUrl" data-test="mcp-token-shortcut">Create or manage an API token</a>
          </p>
          <label>
            MCP API token (write-only)
            <input
              v-model="mcpToken"
              type="password"
              autocomplete="off"
              spellcheck="false"
              aria-label="MCP API token"
              placeholder="Built-in: read token (read+write for generation/faults); remote: bearer token"
            />
          </label>
          <div class="secret-meta">
            <span :class="['badge', { live: state.configured.mcp_token }]">
              {{ state.configured.mcp_token ? 'Configured for this session' : 'Not configured' }}
            </span>
            <label v-if="state.configured.mcp_token" class="check-inline">
              <input v-model="clearMcpToken" type="checkbox" aria-label="Clear MCP API token" />
              Clear on save
            </label>
          </div>
          <p class="hint">
            Write-only and session-scoped: it is never returned, stored in browser storage, written to chat or logged.
            The built-in server uses a user-owned token: read scope is enough for assistant chat, while Generate a Lab
            and Inject a Fault require read+write. An approved remote server accepts its own bearer token, sent only to
            that server. Changing the selected server clears a stored token unless a new token is saved in the same request.
          </p>
        </fieldset>

        <fieldset>
          <legend>Model provider</legend>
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
    </template>
    <button v-if="loadError" type="button" class="ghost" @click="load">Retry</button>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { api } from '../api'
import { session } from '../stores/session'

defineProps({ embedded: { type: Boolean, default: false } })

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
const addProviderForm = reactive({ url: '', label: '' })
const addingProvider = ref(false)
const providerError = ref('')
const providerMessage = ref('')
const removingProviderId = ref('')
const removing = ref(false)
const removalError = ref('')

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
const addProviderUsesHttp = computed(() => /^http:\/\//i.test(addProviderForm.url.trim()))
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

function providerUsesHttp(provider) {
  return typeof provider?.url === 'string' && /^http:\/\//i.test(provider.url)
}

function isReadOnlyProvider(provider) {
  if (!provider || typeof provider !== 'object') return true
  if (provider.read_only === true || provider.source === 'config') return true
  if (provider.read_only === false || provider.source === 'database') return false
  // Older payloads/fixtures without provenance are configuration entries.
  return true
}

function resetDiscoveryState() {
  discoverySequence += 1
  discoveryLoading.value = false
  discoveryError.value = ''
  discoveryMessage.value = ''
  closeModelDropdown()
}

function applyState(next) {
  state.value = next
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

async function addProvider() {
  if (addingProvider.value) return
  providerError.value = ''
  providerMessage.value = ''
  const url = addProviderForm.url.trim()
  if (url === '') {
    providerError.value = 'Provider URL is required.'
    return
  }
  const payload = { url }
  const label = addProviderForm.label.trim()
  if (label !== '') payload.label = label
  addingProvider.value = true
  try {
    const provider = (await api.createAiProvider(payload)).data?.provider
    if (!provider || typeof provider.id !== 'string' || typeof provider.url !== 'string') {
      throw new Error('The provider response was invalid.')
    }
    const providers = Array.isArray(state.value?.providers) ? [...state.value.providers, provider] : [provider]
    state.value = { ...(state.value || {}), providers }
    addProviderForm.url = ''
    addProviderForm.label = ''
    form.provider = provider.id
    onProviderChange()
    providerMessage.value = `Added "${provider.label}". It is now selected; load models or enter a model name.`
  } catch (exception) {
    providerError.value = exception?.message || 'Could not add provider.'
  } finally {
    addingProvider.value = false
  }
}

function askRemoveProvider(provider) {
  removalError.value = ''
  removingProviderId.value = provider?.id || ''
}

function cancelRemoveProvider() {
  removalError.value = ''
  removingProviderId.value = ''
}

async function removeProvider(provider) {
  if (removing.value || !provider?.id) return
  removing.value = true
  removalError.value = ''
  providerError.value = ''
  const wasSelected = form.provider === provider.id
  try {
    await api.deleteAiProvider(provider.id)
    if (removingProviderId.value === provider.id) removingProviderId.value = ''
    await load()
    if (wasSelected) {
      providerApiKey.value = ''
      clearProviderApiKey.value = false
    }
    providerMessage.value = `Removed "${provider.label}". Existing selections are now unapproved and stored keys cannot be reused.`
  } catch (exception) {
    removalError.value = exception?.message || 'Could not remove provider.'
  } finally {
    removing.value = false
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
