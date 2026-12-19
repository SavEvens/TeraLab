<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div
    v-if="open"
    class="modal-backdrop generate-lab-backdrop"
    @click.self="cancel"
    @keydown.esc.stop.prevent="cancel"
  >
    <div
      class="modal generate-lab-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="generate-lab-title"
      tabindex="-1"
      data-test="generate-lab-dialog"
    >
      <div class="generate-head">
        <div>
          <h2 id="generate-lab-title">Generate a Lab</h2>
          <p class="hint">
            Discuss a topic, type, difficulty and scale. Nothing is created until you validate a proposal and
            press <strong>Create lab</strong>.
          </p>
        </div>
        <button
          type="button"
          class="ghost icon"
          aria-label="Close Generate a Lab"
          :disabled="confirming || discarding || sending || revising"
          @click="cancel"
        >✕</button>
      </div>

      <p v-if="statusError" class="error" role="alert">{{ statusError }}</p>
      <div v-if="setupWarnings.length" class="generate-setup-warnings">
        <p v-for="warning in setupWarnings" :key="warning" class="error" role="status">{{ warning }}</p>
        <button type="button" class="button ghost" data-test="generate-open-settings" @click="goSettings">
          AI &amp; MCP settings
        </button>
      </div>
      <p v-else-if="settingsState" class="hint">
        A write-capable user-owned MCP token (read+write) and an approved model provider are required for lab creation.
      </p>
      <p v-if="error" class="error" role="alert" data-test="generate-error">{{ error }}</p>

      <template v-if="!proposal">
        <div class="generate-form" :class="{ disabled: !canStart }">
          <label>Topic
            <input
              ref="topicInput"
              v-model="form.topic"
              aria-label="Lab topic"
              placeholder="e.g. OSPF routing between three branch offices"
              maxlength="240"
              autocomplete="off"
              :disabled="!canStart"
            />
          </label>
          <div class="generate-form-grid">
            <label>Type
              <input
                v-model="form.type"
                aria-label="Lab type"
                placeholder="routing, switching, security…"
                maxlength="80"
                autocomplete="off"
                :disabled="!canStart"
              />
            </label>
            <label>Difficulty
              <select v-model="form.difficulty" aria-label="Lab difficulty" :disabled="!canStart">
                <option value="beginner">beginner</option>
                <option value="intermediate">intermediate</option>
                <option value="advanced">advanced</option>
              </select>
            </label>
            <label>Scale
              <input
                v-model="form.scale"
                aria-label="Lab scale"
                placeholder="e.g. 4 nodes, 2 networks"
                maxlength="80"
                autocomplete="off"
                :disabled="!canStart"
              />
            </label>
          </div>
          <label>Extra requirements (optional)
            <textarea
              v-model="form.details"
              rows="2"
              aria-label="Extra requirements"
              maxlength="1000"
              placeholder="Protocols, appliances, learning goals…"
              :disabled="!canStart"
            ></textarea>
          </label>
          <div class="row">
            <button
              type="button"
              data-test="generate-start"
              :disabled="!canStart || sending || !form.topic.trim()"
              @click="startDiscussion"
            >{{ sending ? 'Thinking…' : 'Start generation chat' }}</button>
            <span v-if="!settingsState && statusError" class="hint">Retry loading AI settings first.</span>
          </div>
        </div>

        <div v-if="conversation.length" class="generate-messages" aria-live="polite" data-test="generate-messages">
          <article v-for="(message, index) in conversation" :key="index" :class="['generate-message', message.role]">
            <header><strong>{{ message.role === 'user' ? 'You' : 'Assistant' }}</strong></header>
            <p>{{ message.content }}</p>
          </article>
        </div>

        <form v-if="awaitingAnswer" class="generate-answer" @submit.prevent="sendAnswer">
          <label>
            Your answer
            <textarea
              v-model="answer"
              rows="2"
              aria-label="Answer follow-up question"
              placeholder="Answer the assistant's question"
              maxlength="2000"
              :disabled="sending"
            ></textarea>
          </label>
          <button type="submit" data-test="generate-answer-submit" :disabled="sending || !answer.trim()">
            {{ sending ? 'Thinking…' : 'Send answer' }}
          </button>
        </form>
      </template>

      <template v-else>
        <div class="generate-proposal" data-test="generate-proposal">
          <div class="generate-proposal-head">
            <div>
              <h3>{{ proposal.requested?.name || 'Untitled proposal' }}</h3>
              <p class="hint">
                <span class="badge" :class="proposal.status === 'valid' ? 'live' : ''">{{ proposal.status }}</span>
                revision {{ proposal.revision }} · root <code>{{ proposal.root || '—' }}</code>
              </p>
            </div>
            <button
              type="button"
              class="ghost"
              :disabled="sending || revising || confirming || discarding"
              @click="startOver"
            >Start over</button>
          </div>
          <p v-if="proposal.requested?.description" class="hint">{{ proposal.requested.description }}</p>
          <p v-if="proposal.summary" class="hint">{{ proposal.summary }}</p>
          <div v-if="proposal.requested?.learning_objectives?.length" class="generate-objectives">
            <h4>Learning objectives</h4>
            <ul>
              <li v-for="objective in proposal.requested.learning_objectives" :key="objective">{{ objective }}</li>
            </ul>
          </div>
          <dl class="generate-summary">
            <div><dt>Nodes</dt><dd>{{ proposal.topology?.nodes ?? 0 }}</dd></div>
            <div><dt>Networks</dt><dd>{{ proposal.topology?.networks ?? 0 }}</dd></div>
            <div><dt>Links</dt><dd>{{ proposal.topology?.links ?? 0 }}</dd></div>
            <div><dt>Files / bytes</dt><dd>{{ proposal.file_count }} / {{ proposal.total_bytes }}</dd></div>
          </dl>
          <div class="generate-images">
            <h4>Required images</h4>
            <p v-if="!proposal.required_images?.length" class="hint">No external images required.</p>
            <ul v-else>
              <li v-for="(image, index) in proposal.required_images" :key="index">
                <code>{{ image.reference || 'not specified' }}</code>
                <span class="badge" :class="image.available === true ? 'live' : (image.available === false ? 'missing' : '')">
                  {{ image.available === true ? 'available' : (image.available === false ? 'missing' : 'template-configured') }}
                </span>
                <small v-if="image.template">template {{ image.template }}</small>
              </li>
            </ul>
          </div>
          <div v-if="proposal.diagnostics?.length" class="generate-diagnostics" data-test="generate-diagnostics">
            <h4>Validation diagnostics</h4>
            <ul>
              <li v-for="(diagnostic, index) in proposal.diagnostics" :key="index" :class="`diag-${diagnostic.severity}`">
                <strong>{{ diagnostic.severity }}</strong>
                <code>{{ diagnostic.code }}</code>
                <span>{{ diagnostic.message }}</span>
                <small v-if="diagnostic.sourceFile || diagnostic.fieldPath">
                  {{ diagnostic.sourceFile || '' }}<template v-if="diagnostic.fieldPath">:{{ diagnostic.fieldPath }}</template>
                </small>
              </li>
            </ul>
          </div>
          <div class="generate-files">
            <h4>Proposal files</h4>
            <ul>
              <li v-for="file in proposal.files || []" :key="file.path">
                <code>{{ file.path }}</code>
                <small>{{ file.bytes }} B</small>
                <button
                  type="button"
                  class="ghost"
                  :aria-expanded="sourcePath === file.path"
                  :data-test="'generate-source-' + file.path"
                  @click="openSource(file.path)"
                >View source</button>
              </li>
            </ul>
            <p v-if="sourceError" class="error" role="alert">{{ sourceError }}</p>
            <pre v-if="sourcePath" class="generate-source" :aria-label="'Proposal source ' + sourcePath" data-test="generate-source-view">{{ sourceContent }}</pre>
          </div>
          <p v-if="importError" class="error" role="alert" data-test="generate-import-error">{{ importError }}</p>
          <p v-if="discardError" class="error" role="alert" data-test="generate-discard-error">{{ discardError }}</p>
          <p v-if="importUncertain" class="generate-uncertain" role="status" data-test="generate-uncertain">
            The import outcome is uncertain. Retrying reconciles the server-side proposal and will not create a duplicate lab.
          </p>
          <p v-if="discardUncertain" class="generate-uncertain" role="status" data-test="generate-discard-uncertain">
            This proposal cannot be discarded while an import is pending or uncertain. Retry import to reconcile,
            then discard or open the resulting lab.
          </p>
          <div v-if="proposal.status === 'valid' || proposal.status === 'importing'" class="row generate-confirm-row">
            <button
              v-if="proposal.status === 'valid'"
              type="button"
              data-test="generate-confirm"
              :disabled="!canConfirm || confirming"
              @click="confirmImport"
            >{{ confirming ? 'Creating lab…' : 'Create lab' }}</button>
            <button
              v-if="(importUncertain || proposal.status === 'importing') && !confirming"
              type="button"
              class="ghost"
              data-test="generate-retry-import"
              @click="confirmImport"
            >Retry import</button>
            <span v-if="proposal.status === 'valid' && !canConfirm" class="hint" data-test="generate-block-reason">{{ blockReason }}</span>
          </div>
          <p v-else-if="proposal.status === 'invalid'" class="generate-block-reason" data-test="generate-invalid-reason">
            {{ proposal.block_reason || blockReason }}
          </p>

          <div v-if="proposal.status !== 'imported' && proposal.status !== 'importing'" class="generate-revise">
            <label>
              Request a correction
              <textarea
                v-model="correction"
                rows="2"
                aria-label="Correction request"
                maxlength="2000"
                placeholder="Describe what should change in the proposal"
                :disabled="revising || confirming"
              ></textarea>
            </label>
            <button
              type="button"
              class="ghost"
              data-test="generate-revise"
              :disabled="revising || confirming || !correction.trim()"
              @click="requestCorrection"
            >{{ revising ? 'Revising…' : 'Request correction' }}</button>
          </div>

          <div v-if="proposal.status === 'imported' || importedResult" class="generate-imported" data-test="generate-imported">
            <h4>Lab created</h4>
            <p class="ok">
              {{ importedResult?.name || proposal.lab?.name || proposal.requested?.name }} ·
              lab id <code>{{ importedResult?.lab_id || proposal.lab_id }}</code> ·
              revision {{ importedResult?.revision || proposal.lab?.revision || 1 }}
            </p>
            <p class="hint">The new lab is stopped and keeps its editable YAML project working copy.</p>
            <button
              type="button"
              data-test="generate-open-lab"
              @click="openImportedLab"
            >Open lab</button>
          </div>
        </div>
      </template>

      <p v-if="sending || revising || confirming" class="generate-busy" role="status">
        {{ confirming ? 'Importing the frozen proposal through MCP…' : (revising ? 'Requesting a corrected proposal…' : 'Generating…') }}
      </p>

      <div class="row generate-footer">
        <button
          type="button"
          class="ghost"
          :disabled="confirming || discarding || sending || revising"
          data-test="generate-cancel"
          @click="cancel"
        >
          {{ proposal && proposal.status !== 'imported' ? 'Discard' : 'Close' }}
        </button>
        <span class="hint">
          Only the approved saved proposal is sent to the approved model and MCP boundary. Node configs, console output,
          tokens and host paths are never logged or included.
        </span>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import { notify } from '../stores/toasts'

const props = defineProps({ open: { type: Boolean, default: false } })
const emit = defineEmits(['close', 'imported', 'open-lab'])
const router = useRouter()

const settingsState = ref(null)
const statusError = ref('')
const error = ref('')
const sending = ref(false)
const revising = ref(false)
const confirming = ref(false)
const discarding = ref(false)
const topicInput = ref(null)
const form = reactive({ topic: '', type: '', difficulty: 'intermediate', scale: '', details: '' })
const conversation = ref([])
const awaitingAnswer = ref(false)
const answer = ref('')
const proposal = ref(null)
const correction = ref('')
const sourcePath = ref('')
const sourceContent = ref('')
const sourceError = ref('')
const importError = ref('')
const importUncertain = ref(false)
const discardError = ref('')
const discardUncertain = ref(false)
const importedResult = ref(null)

const setupWarnings = computed(() => {
  const state = settingsState.value
  if (!state) return []
  const warnings = []
  if (!state.ai_enabled) warnings.push('AI assistant is disabled by an administrator.')
  if (!state.mcp_enabled) warnings.push('MCP is disabled on this server.')
  if (!state.configured?.mcp_token) {
    warnings.push('No MCP API token is configured for this session. Generation needs a user-owned read+write token.')
  }
  if (!state.providers?.length) warnings.push('No model endpoints have been administrator-approved.')
  if (!state.settings?.endpoint || !state.settings?.provider_endpoint_approved) {
    warnings.push('Select an administrator-approved model provider endpoint in AI & MCP settings.')
  }
  if (!state.settings?.model) warnings.push('Set a model name in AI & MCP settings.')
  return warnings
})
const canStart = computed(() => Boolean(settingsState.value) && setupWarnings.value.length === 0 && !sending.value)
const canConfirm = computed(() => (
  !confirming.value &&
  !revising.value &&
  !importUncertain.value &&
  proposal.value?.status === 'valid' &&
  proposal.value?.commit_allowed === true &&
  proposal.value?.images_ready === true
))
const blockReason = computed(() => (
  proposal.value?.block_reason ||
  (!proposal.value?.images_ready ? 'Required images are missing or unavailable.' : '') ||
  (proposal.value?.status !== 'valid' ? 'The proposal must validate before it can be created.' : '')
))

async function loadSettings() {
  statusError.value = ''
  try {
    settingsState.value = (await api.aiSettings()).data
  } catch (exception) {
    statusError.value = exception?.message || 'Could not load AI & MCP settings.'
  }
}

function resetFlow() {
  error.value = ''
  conversation.value = []
  awaitingAnswer.value = false
  answer.value = ''
  proposal.value = null
  correction.value = ''
  sourcePath.value = ''
  sourceContent.value = ''
  sourceError.value = ''
  importError.value = ''
  importUncertain.value = false
  discardError.value = ''
  discardUncertain.value = false
  importedResult.value = null
  sending.value = false
  revising.value = false
  confirming.value = false
  form.topic = ''
  form.type = ''
  form.difficulty = 'intermediate'
  form.scale = ''
  form.details = ''
}

function closeLocal() {
  resetFlow()
  emit('close')
}

async function goSettings() {
  if (sending.value || revising.value || confirming.value || discarding.value) return
  if (!(await cancel())) return
  await router.push({ name: 'ai-settings' })
}

watch(() => props.open, async (isOpen) => {
  if (!isOpen) return
  resetFlow()
  statusError.value = ''
  await loadSettings()
  await nextTick()
  topicInput.value?.focus()
}, { immediate: true })

function initialMessage() {
  const lines = [
    `Topic: ${form.topic.trim()}`,
    `Type: ${form.type.trim() || 'general networking'}`,
    `Difficulty: ${form.difficulty}`,
    `Scale: ${form.scale.trim() || 'small'}`
  ]
  if (form.details.trim()) lines.push(`Extra requirements: ${form.details.trim()}`)
  return lines.join('\n')
}

async function sendChat(content, { initial = false } = {}) {
  if (!canStart.value || sending.value) return
  const pending = [...conversation.value, { role: 'user', content }]
  sending.value = true
  error.value = ''
  try {
    const data = (await api.aiGenerateChat({ messages: pending })).data
    if (data.type === 'question') {
      conversation.value = [...pending, { role: 'assistant', content: data.question }]
      awaitingAnswer.value = true
      answer.value = ''
    } else if (data.type === 'proposal') {
      conversation.value = pending
      awaitingAnswer.value = false
      proposal.value = data.proposal
      if (initial) {
        form.topic = ''
        form.details = ''
      }
    } else {
      error.value = 'The server returned an unexpected generation response.'
    }
  } catch (exception) {
    error.value = exception?.message || 'Generation request failed.'
  } finally {
    sending.value = false
  }
}

async function startDiscussion() {
  if (!form.topic.trim()) return
  await sendChat(initialMessage(), { initial: true })
}

async function sendAnswer() {
  const content = answer.value.trim()
  if (!content) return
  await sendChat(content)
}

async function openSource(path) {
  sourceError.value = ''
  if (sourcePath.value === path) {
    sourcePath.value = ''
    sourceContent.value = ''
    return
  }
  if (!proposal.value) return
  try {
    const data = (await api.aiGenerateFile(proposal.value.id, path)).data
    sourcePath.value = data.path || path
    sourceContent.value = data.content || ''
  } catch (exception) {
    sourceError.value = exception?.message || 'Could not load the proposal source.'
  }
}

async function requestCorrection() {
  const message = correction.value.trim()
  if (!message || !proposal.value || revising.value || confirming.value) return
  revising.value = true
  error.value = ''
  sourcePath.value = ''
  sourceContent.value = ''
  sourceError.value = ''
  importError.value = ''
  importUncertain.value = false
  try {
    const data = (await api.aiGenerateRevise(proposal.value.id, { message })).data
    proposal.value = data.proposal
    correction.value = ''
  } catch (exception) {
    error.value = exception?.message || 'Correction request failed.'
  } finally {
    revising.value = false
  }
}

async function confirmImport() {
  if (confirming.value || !proposal.value) return
  const current = proposal.value
  const valid = current.status === 'valid'
    && current.commit_allowed === true
    && current.images_ready === true
  const retryableImporting = current.status === 'importing'
    && typeof current.hashes?.proposal_hash === 'string'
    && current.hashes.proposal_hash !== ''
    && typeof current.hashes?.manifest_hash === 'string'
    && current.hashes.manifest_hash !== ''
  if (!valid && !retryableImporting) return
  confirming.value = true
  importError.value = ''
  importUncertain.value = false
  discardError.value = ''
  discardUncertain.value = false
  try {
    const data = (await api.aiGenerateImport(current.id, {
      proposal_hash: current.hashes.proposal_hash,
      manifest_hash: current.hashes.manifest_hash
    })).data
    importedResult.value = data
    proposal.value = {
      ...proposal.value,
      status: 'imported',
      lab_id: data.lab_id,
      lab: data.lab,
      commit_allowed: false,
      block_reason: 'The proposal was imported.'
    }
    emit('imported', data)
    notify('success', `Lab created: ${data.name || data.lab?.name || data.lab_id}`)
  } catch (exception) {
    importError.value = exception?.message || 'Import failed.'
    importUncertain.value = exception?.details?.uncertain === true || exception?.status === 504
    if (exception?.status === 409 && exception?.details?.uncertain !== true && proposal.value?.id) {
      try {
        proposal.value = (await api.aiGenerateProposal(proposal.value.id)).data
      } catch {}
    }
  } finally {
    confirming.value = false
  }
}

function openImportedLab() {
  const labId = importedResult.value?.lab_id || proposal.value?.lab_id || proposal.value?.lab?.id
  if (!labId) return
  emit('open-lab', labId)
}

async function discardCurrent() {
  if (!proposal.value || proposal.value.status === 'imported') return true
  if (confirming.value || sending.value || revising.value) return false
  discardError.value = ''
  discardUncertain.value = false
  try {
    const result = await api.aiGenerateDiscard(proposal.value.id)
    if (result?.data?.upload_cleaned === false && result?.data?.message) {
      notify('info', result.data.message)
    }
    return true
  } catch (exception) {
    if (exception?.status === 404) {
      return true
    }
    discardError.value = exception?.message || 'Could not discard the proposal.'
    const details = exception?.details || {}
    const statusHint = typeof details.status === 'string' ? details.status : ''
    if (proposal.value && ['valid', 'invalid', 'importing', 'imported'].includes(statusHint)) {
      proposal.value = {
        ...proposal.value,
        status: statusHint,
        ...(typeof details.lab_id === 'string' && details.lab_id !== '' ? { lab_id: details.lab_id } : {})
      }
    }
    discardUncertain.value = details.uncertain === true
      || /pending|uncertain/i.test(discardError.value)
      || proposal.value?.status === 'importing'
    if (proposal.value?.id
      && (exception?.status === 409 || exception?.status === 504 || details.uncertain === true)
    ) {
      try {
        const refreshed = (await api.aiGenerateProposal(proposal.value.id)).data
        if (refreshed && typeof refreshed === 'object') {
          proposal.value = refreshed
        }
      } catch (refreshException) {
        if (refreshException?.status === 404) {
          return true
        }
      }
    }
    if (proposal.value?.status === 'importing') {
      discardUncertain.value = true
    }
    if (discardUncertain.value || proposal.value?.status === 'importing') {
      importUncertain.value = true
    }
    return false
  }
}

async function cancel() {
  if (confirming.value || discarding.value || sending.value || revising.value) return false
  if (!proposal.value || proposal.value.status === 'imported') {
    closeLocal()
    return true
  }
  discarding.value = true
  try {
    const discarded = await discardCurrent()
    if (!discarded) return false
    closeLocal()
    return true
  } finally {
    discarding.value = false
  }
}

async function startOver() {
  if (confirming.value || revising.value || sending.value || discarding.value) return
  discarding.value = true
  try {
    const discarded = await discardCurrent()
    if (!discarded) return
    resetFlow()
  } finally {
    discarding.value = false
  }
}
</script>
