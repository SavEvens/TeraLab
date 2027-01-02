<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <aside class="ai-drawer" id="ai-assistant-drawer" role="dialog" aria-label="AI Assistant">
    <header class="ai-drawer-head">
      <div>
        <h2>AI Assistant</h2>
        <p class="ai-pin" data-test="assistant-pin">
          Pinned to {{ labName || 'this lab' }} · saved revision {{ revision }}
        </p>
      </div>
      <div class="ai-drawer-head-actions">
        <button type="button" class="ghost" data-test="assistant-open-settings" @click="$emit('open-settings')">
          AI &amp; MCP settings
        </button>
        <button type="button" class="ghost icon" aria-label="Close AI Assistant" title="Close AI Assistant" @click="$emit('close')"><EditorIcon name="close" /></button>
      </div>
    </header>

    <div class="ai-drawer-body">
      <p v-if="dirty" class="ai-dirty" data-test="assistant-dirty" role="status">
        Unsaved canvas edits are not part of this context. Save before asking so the assistant uses the exact saved revision.
        <button
          type="button"
          data-test="assistant-save-refresh"
          :disabled="saving"
          @click="$emit('save-and-refresh')"
        >{{ saving ? 'Saving…' : 'Save and refresh context' }}</button>
      </p>
      <p v-if="refreshNotice" class="ai-notice" role="status" data-test="assistant-refresh-notice">{{ refreshNotice }}</p>

      <div v-if="statusError" class="ai-status-error error" role="alert">{{ statusError }}</div>
      <div v-if="setupWarnings.length" class="ai-setup-warnings">
        <p v-for="warning in setupWarnings" :key="warning" class="warn" role="status">{{ warning }}</p>
        <button type="button" class="ghost" @click="$emit('open-settings')">Open AI &amp; MCP settings</button>
      </div>

      <div class="ai-fault-entry" data-test="assistant-fault-entry">
        <button
          type="button"
          class="ghost"
          data-test="assistant-inject-fault"
          :disabled="dirty"
          :title="dirty ? 'Save before injecting a fault' : 'Create a separate stopped practice copy with a fault'"
          @click="$emit('open-fault')"
        >Inject a Fault</button>
        <p class="hint">
          Create a separate stopped practice copy with a deterministic scenario; the saved lab and source working copy
          are never changed.
        </p>
      </div>

      <p class="hint ai-context-note">
        Only saved lab name, revision, bounded topology summaries and runtime/node status fetched through read-only MCP
        tools are sent to the external model. Node configs, console output, API tokens, provider keys and other labs are
        never sent.
      </p>

      <details class="ai-context-preview">
        <summary>Context preview and exclusions</summary>
        <div class="row">
          <button
            type="button"
            class="ghost"
            data-test="assistant-preview-context"
            :disabled="dirty || previewing"
            @click="previewContext"
          >{{ previewing ? 'Loading context…' : 'Preview context' }}</button>
        </div>
        <p v-if="previewError" class="error" role="alert">{{ previewError }}</p>
        <div v-if="preview" class="ai-preview-result" data-test="assistant-preview-result">
          <p class="hint">
            Revision {{ preview.revision }} · {{ preview.bytes }} bytes
            <template v-if="preview.truncated"> · truncated</template>
            · configs included: {{ preview.exclusions?.includes_node_configs ? 'yes' : 'no' }}
            · console output included: {{ preview.exclusions?.includes_console_output ? 'yes' : 'no' }}
          </p>
          <p class="hint">
            Model target: {{ preview.model_target?.provider_label }} · {{ preview.model_target?.model }}
          </p>
          <pre class="ai-preview-json">{{ JSON.stringify(preview.context, null, 2) }}</pre>
        </div>
      </details>

      <div class="ai-starters" role="group" aria-label="Starter actions">
        <button
          v-for="action in actions"
          :key="action.id"
          type="button"
          class="ghost ai-starter"
          :data-test="'assistant-action-' + action.id"
          :disabled="dirty || sending"
          @click="askAction(action)"
        >{{ action.label }}</button>
      </div>

      <div class="ai-messages" aria-live="polite" data-test="assistant-messages">
        <p v-if="!messages.length" class="empty">
          Ask about the saved lab revision using the starter actions or a free-form follow-up.
        </p>
        <article v-for="message in messages" :key="message.id" :class="['ai-message', message.role]">
          <header>
            <strong>{{ message.role === 'user' ? 'You' : 'Assistant' }}</strong>
            <span v-if="message.revision" class="badge">rev {{ message.revision }}</span>
          </header>
          <AiMarkdown v-if="message.role === 'assistant'" :source="message.text" />
          <p v-else class="ai-message-text">{{ message.text }}</p>
          <p
            v-if="message.role === 'assistant' && message.truncated"
            class="warn ai-message-truncated-note"
            role="status"
            data-test="assistant-truncated-note"
            :data-reason="message.truncationReason || 'unknown'"
          >{{ truncationNote(message) }}</p>
          <div v-if="message.evidence?.length" class="ai-evidence" data-test="assistant-evidence">
            <h3>Source &amp; evidence</h3>
            <ul>
              <li v-for="(item, index) in message.evidence" :key="index">
                <code>{{ item.tool }}</code> — {{ item.summary }}
                <span v-if="item.revision"> (revision {{ item.revision }})</span>
              </li>
            </ul>
          </div>
          <p v-if="message.meta" class="hint ai-message-meta">{{ message.meta }}</p>
        </article>
      </div>

      <p v-if="error" class="error ai-error" role="alert" data-test="assistant-error">{{ error }}</p>

      <form class="ai-followup" @submit.prevent="askFollowup">
        <label>
          Follow-up question
          <textarea
            v-model="followup"
            rows="2"
            maxlength="4096"
            aria-label="Follow-up question"
            placeholder="Ask a question about this saved revision"
            :disabled="dirty || sending"
          ></textarea>
        </label>
        <button type="submit" :disabled="dirty || sending || !followup.trim()">
          {{ sending ? 'Thinking…' : 'Send' }}
        </button>
      </form>
    </div>
  </aside>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { api } from '../api'
import { session } from '../stores/session'
import AiMarkdown from './AiMarkdown.vue'
import EditorIcon from './EditorIcon.vue'

const props = defineProps({
  labId: { type: String, required: true },
  labName: { type: String, default: '' },
  revision: { type: Number, required: true },
  dirty: { type: Boolean, default: false },
  saving: { type: Boolean, default: false }
})
defineEmits(['close', 'open-settings', 'save-and-refresh', 'open-fault'])

const DEFAULT_ACTIONS = [
  { id: 'explain_topology', label: 'Explain the lab topology' },
  { id: 'suggest_improvements', label: 'Suggest improvements to the network' },
  { id: 'troubleshoot_topology', label: 'Troubleshoot the topology' }
]

const settingsState = ref(null)
const statusError = ref('')
const error = ref('')
const previewError = ref('')
const previewing = ref(false)
const preview = ref(null)
const sending = ref(false)
const followup = ref('')
const messages = ref([])
const refreshNotice = ref('')
const actions = computed(() => settingsState.value?.starter_actions?.length
  ? settingsState.value.starter_actions
  : DEFAULT_ACTIONS)
const mcpCredentialAvailable = computed(() => {
  const state = settingsState.value
  if (!state) return false
  if (state.configured?.mcp_token === true) return true
  const auth = state.mcp_auth
  let eligible = state.settings?.mcp_server === 'builtin' && session.user?.guest !== true
  if (auth && typeof auth.builtin_read_only_eligible === 'boolean') {
    eligible = auth.builtin_read_only_eligible
  } else if (auth && typeof auth.builtin_read_only_automatic === 'boolean') {
    eligible = auth.builtin_read_only_automatic
  }
  return eligible && state.mcp_enabled === true && state.ai_enabled === true
})

const setupWarnings = computed(() => {
  const state = settingsState.value
  if (!state) return []
  const warnings = []
  if (!state.ai_enabled) warnings.push('AI assistant is disabled by an administrator.')
  if (!state.mcp_enabled) warnings.push('MCP is disabled on this server.')
  if (!mcpCredentialAvailable.value) warnings.push('No MCP API token is configured for this session.')
  if (!state.configured?.provider_api_key && !state.settings?.endpoint) {
    warnings.push('Select an approved model provider and model in AI & MCP settings.')
  }
  if (state.settings?.endpoint && !state.settings?.provider_endpoint_approved) {
    warnings.push('The selected model endpoint is not administrator-approved.')
  }
  if (!state.settings?.model) warnings.push('Set a model name in AI & MCP settings.')
  return warnings
})

let nextMessageId = 1

function clearConversation() {
  messages.value = []
  preview.value = null
  previewError.value = ''
  error.value = ''
}

async function loadSettings() {
  statusError.value = ''
  try {
    settingsState.value = (await api.aiSettings()).data
  } catch (exception) {
    statusError.value = exception?.message || 'Could not load AI settings.'
  }
}

watch(() => props.labId, () => {
  clearConversation()
  refreshNotice.value = ''
  loadSettings()
})

watch(() => props.revision, (next, previous) => {
  if (previous !== undefined && next !== previous) {
    clearConversation()
    refreshNotice.value = `Context refreshed for saved revision ${next}.`
  }
})

loadSettings()

function pushMessage(role, text, extra = {}) {
  messages.value.push({ id: nextMessageId++, role, text, ...extra })
}

function truncationNote(message) {
  if (message.truncationReason === 'provider_length') {
    return 'The model stopped at its output length limit; the answer may be incomplete.'
  }
  if (message.truncationReason === 'server_byte_limit') {
    return 'The answer was shortened to the server byte limit and may be incomplete.'
  }
  return 'The answer may be truncated and incomplete.'
}

async function sendRequest(payload, userText) {
  if (props.dirty || sending.value) return
  error.value = ''
  sending.value = true
  if (userText !== null) pushMessage('user', userText, { revision: props.revision })
  try {
    const data = (await api.aiAssistant(props.labId, { ...payload, revision: props.revision })).data
    pushMessage('assistant', data.answer, {
      revision: data.revision,
      evidence: data.evidence || [],
      truncated: data.truncated === true,
      truncationReason: typeof data.truncation_reason === 'string' ? data.truncation_reason : '',
      meta: `Source: saved revision ${data.revision} · ${data.provider_label || data.provider} · ${data.model}`
    })
  } catch (exception) {
    error.value = exception?.message || 'The assistant request failed.'
  } finally {
    sending.value = false
  }
}

async function askAction(action) {
  await sendRequest({ action: action.id }, action.label)
}

async function askFollowup() {
  const message = followup.value.trim()
  if (!message) return
  await sendRequest({ action: 'followup', message }, message)
  if (!error.value) followup.value = ''
}

async function previewContext() {
  if (props.dirty || previewing.value) return
  previewing.value = true
  previewError.value = ''
  try {
    preview.value = (await api.aiContext(props.labId, {
      revision: props.revision,
      action: 'explain_topology'
    })).data
  } catch (exception) {
    previewError.value = exception?.message || 'Could not load context preview.'
  } finally {
    previewing.value = false
  }
}
</script>
