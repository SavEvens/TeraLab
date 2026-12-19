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

      <form class="ai-settings-form" @submit.prevent="save">
        <fieldset>
          <legend>MCP server</legend>
          <label>
            MCP server
            <select v-model="form.mcp_server" aria-label="MCP server">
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
          <label>
            Model
            <input
              v-model="form.model"
              list="ai-model-suggestions"
              maxlength="128"
              autocomplete="off"
              aria-label="Model"
              placeholder="Model name"
            />
            <datalist id="ai-model-suggestions">
              <option v-for="model in selectedProvider?.models || []" :key="model" :value="model" />
            </datalist>
          </label>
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
            <span :class="['badge', { live: state.configured.provider_api_key }]">
              {{ state.configured.provider_api_key ? 'Configured for this session' : 'Not configured' }}
            </span>
            <label v-if="state.configured.provider_api_key" class="check-inline">
              <input v-model="clearProviderApiKey" type="checkbox" aria-label="Clear provider API key" />
              Clear on save
            </label>
          </div>
          <p class="hint">
            Provider keys are bound to the selected provider endpoint. Switching providers or endpoints clears a stored
            key unless a new key is saved in the same request.
          </p>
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
        <p class="hint">Save settings and credentials before testing; the two connection tests run independently.</p>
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

defineProps({ embedded: { type: Boolean, default: false } })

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

const selectedMcpServer = computed(() => (
  state.value?.mcp_servers?.find((server) => server.id === form.mcp_server) || null
))
const selectedProvider = computed(() => (
  state.value?.providers?.find((provider) => provider.id === form.provider) || null
))

function applyState(next) {
  state.value = next
  const settings = next?.settings || {}
  form.mcp_server = settings.mcp_server || 'builtin'
  form.provider = settings.provider || ''
  form.model = settings.model || ''
  form.endpoint = settings.endpoint || ''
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

function onProviderChange() {
  form.endpoint = selectedProvider.value?.url || ''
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
