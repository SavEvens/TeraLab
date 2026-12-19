<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div
    v-if="open"
    class="modal-backdrop fault-challenge-backdrop"
    @click.self="cancel"
    @keydown.esc.stop.prevent="cancel"
  >
    <div
      class="modal fault-challenge-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="fault-challenge-title"
      tabindex="-1"
      data-test="fault-challenge-dialog"
    >
      <div class="fault-head">
        <div>
          <h2 id="fault-challenge-title">Inject a Fault</h2>
          <p class="hint">
            Create a separate stopped practice copy of {{ labName || 'this lab' }} (saved revision {{ revision }}) with
            one deterministic, allowlisted fault recipe. The saved source lab is never modified.
          </p>
        </div>
        <button
          type="button"
          class="ghost icon"
          aria-label="Close Inject a Fault"
          :disabled="confirming || discarding || sending || revealing"
          @click="cancel"
        >✕</button>
      </div>

      <p v-if="optionsLoading" class="hint" role="status" data-test="fault-options-loading">Loading supported scenarios…</p>
      <p v-if="optionsError" class="error" role="alert" data-test="fault-options-error">{{ optionsError }}</p>
      <p v-if="error" class="error" role="alert" data-test="fault-error">{{ error }}</p>

      <template v-if="!proposal">
        <div v-if="options" class="fault-form" :class="{ disabled: !canStart }" data-test="fault-form">
          <div class="fault-form-grid">
            <label>
              Category
              <select
                ref="categorySelect"
                v-model="form.category"
                aria-label="Fault category"
                :disabled="!canStart"
                data-test="fault-category"
              >
                <option v-for="category in options.categories || []" :key="category.id" :value="category.id">
                  {{ category.label }}
                </option>
              </select>
            </label>
            <label>
              Difficulty
              <select
                v-model="form.difficulty"
                aria-label="Fault difficulty"
                :disabled="!canStart"
                data-test="fault-difficulty"
              >
                <option v-for="level in options.difficulties || []" :key="level" :value="level">{{ level }}</option>
              </select>
            </label>
            <label>
              Preview mode
              <select
                v-model="form.mode"
                aria-label="Fault preview mode"
                :disabled="!canStart"
                data-test="fault-mode"
              >
                <option v-for="modeOption in options.modes || []" :key="modeOption.id" :value="modeOption.id">
                  {{ modeOption.label }}
                </option>
              </select>
            </label>
          </div>
          <label>
            Target (optional)
            <select
              v-model="form.target"
              aria-label="Fault target"
              :disabled="!canStart || !targets.length"
              data-test="fault-target"
            >
              <option value="">Any supported target (model suggests)</option>
              <option v-for="target in targets" :key="target.id" :value="target.id">{{ target.label }}</option>
            </select>
          </label>
          <p v-if="!targets.length" class="hint" data-test="fault-no-targets">
            No supported {{ form.category }} target is exposed for this lab at {{ form.difficulty }} difficulty.
          </p>
          <label>
            Learning goal (optional)
            <textarea
              v-model="form.learningGoal"
              rows="2"
              maxlength="1000"
              aria-label="Fault learning goal"
              placeholder="e.g. Diagnose why remote prefixes are unreachable"
              :disabled="!canStart"
              data-test="fault-learning-goal"
            ></textarea>
          </label>
          <p class="hint">
            The model chooses one scenario from the allowlisted recipes and targets. The server applies fixed code
            transformations; arbitrary model-written edits, commands or files are ignored. Previewing creates no lab.
          </p>
          <div class="row">
            <button
              type="button"
              data-test="fault-preview-submit"
              :disabled="!canStart || !form.category || !form.difficulty || !form.mode"
              @click="previewFault"
            >{{ sending ? 'Preparing preview…' : 'Preview fault challenge' }}</button>
          </div>
        </div>
      </template>

      <template v-else>
        <div class="fault-proposal" data-test="fault-proposal">
          <div class="fault-proposal-head">
            <div>
              <h3>{{ proposal.mode === 'surprise' ? 'Surprise me' : 'Show changes' }}</h3>
              <p class="hint">
                <span class="badge">{{ proposal.status }}</span>
                revision {{ proposal.revision }} ·
                {{ proposal.mode === 'surprise' ? 'exact fault hidden until reveal' : 'exact changes shown' }}
              </p>
            </div>
            <button
              type="button"
              class="ghost"
              data-test="fault-start-over"
              :disabled="sending || confirming || discarding || revealing"
              @click="startOver"
            >Start over</button>
          </div>

          <dl class="fault-scope" data-test="fault-scope">
            <div>
              <dt>Category</dt>
              <dd>{{ proposal.scope?.category || proposal.category }} · {{ proposal.scope?.difficulty || proposal.difficulty }}</dd>
            </div>
            <div>
              <dt>Source lab</dt>
              <dd>{{ labName || proposal.scope?.source_lab_id }} · project revision {{ proposal.scope?.source_project_revision }}</dd>
            </div>
            <div>
              <dt>Practice copy</dt>
              <dd>separate, stopped</dd>
            </div>
            <div>
              <dt>Mode</dt>
              <dd>{{ proposal.mode }}</dd>
            </div>
          </dl>

          <p class="hint" data-test="fault-expected-symptom">Expected symptom: {{ proposal.expected_symptom }}</p>
          <p v-if="proposal.preview_notice" class="fault-notice" role="status" data-test="fault-preview-notice">
            {{ proposal.preview_notice }}
          </p>

          <div v-if="!showDetails && !proposal.revealed" class="fault-reveal-gate">
            <p class="hint">
              The exact recipe, target and file change are hidden until you explicitly reveal them.
            </p>
            <button
              type="button"
              class="ghost"
              data-test="fault-reveal"
              :disabled="revealing || confirming || discarding"
              @click="revealFault"
            >{{ revealing ? 'Revealing…' : 'Reveal fault' }}</button>
          </div>
          <p v-if="proposalError" class="error" role="alert" data-test="fault-reveal-error">{{ proposalError }}</p>

          <template v-if="showDetails && proposal.reveal">
            <div class="fault-reveal" data-test="fault-reveal-details">
              <h4>Model-selected scenario</h4>
              <p class="hint">
                <strong>{{ proposal.reveal.recipe?.label }}</strong>
                (<code>{{ proposal.reveal.recipe?.id }}</code>) on target
                <strong>{{ proposal.reveal.target?.label }}</strong>
              </p>
              <p v-if="proposal.reveal.narrative" class="fault-narrative">{{ proposal.reveal.narrative }}</p>
              <p v-if="proposal.reveal.teaching_objective" class="hint">
                Objective: {{ proposal.reveal.teaching_objective }}
              </p>
              <div class="fault-changes" data-test="fault-changes">
                <h4>Exact changes</h4>
                <article v-for="change in proposal.reveal.changes || []" :key="change.path" class="fault-change">
                  <p>
                    <code>{{ change.path }}</code>
                    · {{ change.before_bytes }} → {{ change.after_bytes }} bytes
                    <span v-if="change.truncated" class="badge missing">diff truncated</span>
                  </p>
                  <pre class="fault-diff">{{ change.diff }}</pre>
                </article>
              </div>
            </div>
          </template>

          <p v-if="importError" class="error" role="alert" data-test="fault-import-error">{{ importError }}</p>
          <p v-if="discardError" class="error" role="alert" data-test="fault-discard-error">{{ discardError }}</p>
          <p v-if="importUncertain" class="fault-uncertain" role="status" data-test="fault-uncertain">
            The creation outcome is uncertain. Retrying reconciles the server-side result and will not create a
            duplicate practice lab.
          </p>
          <p v-if="discardUncertain" class="fault-uncertain" role="status" data-test="fault-discard-uncertain">
            This proposal cannot be discarded while an import is pending or uncertain. Retry creation to reconcile,
            then discard or open the resulting practice lab.
          </p>

          <div v-if="proposal.status === 'valid' || proposal.status === 'importing'" class="row fault-confirm-row">
            <button
              v-if="proposal.status === 'valid'"
              type="button"
              data-test="fault-confirm"
              :disabled="!canConfirm || confirming"
              @click="confirmImport"
            >{{ confirming ? 'Creating practice lab…' : 'Create practice lab' }}</button>
            <button
              v-if="(importUncertain || proposal.status === 'importing') && !confirming"
              type="button"
              class="ghost"
              data-test="fault-retry-import"
              @click="confirmImport"
            >Retry creation</button>
            <span v-if="proposal.status === 'valid' && !canConfirm && !confirming" class="hint" data-test="fault-block-reason">{{ blockReason }}</span>
          </div>
          <p v-else-if="proposal.status === 'invalid'" class="hint" data-test="fault-invalid-reason">
            {{ blockReason }}
          </p>

          <div v-if="proposal.status === 'imported' || importedResult" class="fault-imported" data-test="fault-imported">
            <h4>Practice lab created</h4>
            <p class="ok">
              {{ importedResult?.name || proposal.lab?.name || 'Practice lab' }} ·
              lab id <code>{{ importedResult?.lab_id || proposal.lab_id }}</code> ·
              revision {{ importedResult?.revision || proposal.lab?.revision || 1 }}
            </p>
            <p class="hint">
              The practice lab is stopped and keeps its editable YAML project working copy. The source lab remains
              unchanged and open behind this dialog.
            </p>
            <button type="button" data-test="fault-open-lab" @click="openImportedLab">Open lab</button>
          </div>

          <div class="row fault-footer">
            <button
              type="button"
              class="ghost"
              data-test="fault-cancel"
              :disabled="confirming || discarding || sending || revealing"
              @click="cancel"
            >{{ proposal && proposal.status !== 'imported' ? 'Discard' : 'Close' }}</button>
            <span class="hint">
              Fault preview and creation never modify the source lab. Only structured allowlisted scenario IDs and
              your optional learning goal are sent to the model; secrets, tokens, full files, diffs and other labs
              are excluded.
            </span>
          </div>
        </div>
      </template>

      <p v-if="sending || revealing || confirming || discarding" class="fault-busy" role="status" data-test="fault-busy">
        {{
          confirming ? 'Creating the stopped practice lab through MCP…'
            : (revealing ? 'Revealing the selected fault…'
              : (sending ? 'Preparing a deterministic fault preview…' : 'Cleaning up the temporary fault proposal…'))
        }}
      </p>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { api } from '../api'
import { notify } from '../stores/toasts'

const props = defineProps({
  open: { type: Boolean, default: false },
  labId: { type: String, required: true },
  labName: { type: String, default: '' },
  revision: { type: Number, required: true }
})
const emit = defineEmits(['close', 'imported', 'open-lab'])

const options = ref(null)
const optionsLoading = ref(false)
const optionsError = ref('')
const error = ref('')
const proposalError = ref('')
const sending = ref(false)
const revealing = ref(false)
const confirming = ref(false)
const discarding = ref(false)
const proposal = ref(null)
const importedResult = ref(null)
const importError = ref('')
const importUncertain = ref(false)
const discardError = ref('')
const discardUncertain = ref(false)
const categorySelect = ref(null)
const form = reactive({
  category: 'config',
  difficulty: 'intermediate',
  mode: 'review',
  target: '',
  learningGoal: ''
})

const allowedRecipeIds = computed(() => {
  const list = options.value?.recipes || []
  const ids = new Set()
  for (const recipe of list) {
    if (recipe.category !== form.category) continue
    if (!(recipe.difficulties || []).includes(form.difficulty)) continue
    ids.add(recipe.id)
  }
  return ids
})
const targets = computed(() => {
  const ids = allowedRecipeIds.value
  const list = options.value?.targets || []
  return list.filter((target) => (
    target.category === form.category
    && (target.recipes || []).some((recipeId) => ids.has(recipeId))
  ))
})
const canStart = computed(() => Boolean(options.value) && !optionsLoading.value && !sending.value && !discarding.value)
const showDetails = computed(() => Boolean(
  proposal.value && (proposal.value.mode === 'review' || proposal.value.revealed)
))
const canConfirm = computed(() => (
  !confirming.value
  && !discarding.value
  && !importUncertain.value
  && proposal.value?.status === 'valid'
  && proposal.value?.commit_allowed === true
  && proposal.value?.images_ready !== false
))
const blockReason = computed(() => (
  proposal.value?.block_reason
  || (proposal.value?.status !== 'valid' ? 'The fault challenge must validate before a practice lab can be created.' : '')
))

watch([() => form.category, () => form.difficulty], () => {
  if (form.target && !targets.value.some((target) => target.id === form.target)) {
    form.target = ''
  }
})

function resetState() {
  statusReset()
  options.value = null
  optionsLoading.value = false
  optionsError.value = ''
  resetFlow()
}

function statusReset() {
  error.value = ''
  proposalError.value = ''
  importError.value = ''
  importUncertain.value = false
  discardError.value = ''
  discardUncertain.value = false
  proposal.value = null
  importedResult.value = null
  sending.value = false
  revealing.value = false
  confirming.value = false
  discarding.value = false
}

function resetFlow() {
  proposalError.value = ''
  importError.value = ''
  importUncertain.value = false
  discardError.value = ''
  discardUncertain.value = false
  proposal.value = null
  importedResult.value = null
  sending.value = false
  confirming.value = false
  revealing.value = false
  applyFormDefaults()
}

function applyFormDefaults() {
  const data = options.value
  const categories = data?.categories || []
  const levels = data?.difficulties || []
  const modes = data?.modes || []
  form.category = categories.some((category) => category.id === 'config')
    ? 'config'
    : (categories[0]?.id || 'config')
  form.difficulty = levels.includes('intermediate') ? 'intermediate' : (levels[0] || 'intermediate')
  form.mode = modes.some((mode) => mode.id === 'review') ? 'review' : (modes[0]?.id || 'review')
  form.target = ''
  form.learningGoal = ''
}

async function loadOptions() {
  statusReset()
  options.value = null
  optionsError.value = ''
  optionsLoading.value = true
  try {
    const data = (await api.aiFaultOptions(props.labId)).data
    options.value = data
    applyFormDefaults()
  } catch (exception) {
    optionsError.value = exception?.message || 'Could not load supported fault scenarios for this lab.'
  } finally {
    optionsLoading.value = false
  }
}

watch(() => props.open, async (isOpen) => {
  if (!isOpen) return
  resetState()
  await loadOptions()
  await nextTick()
  categorySelect.value?.focus?.()
}, { immediate: true })

async function previewFault() {
  if (!canStart.value || sending.value) return
  sending.value = true
  error.value = ''
  proposalError.value = ''
  try {
    const data = (await api.aiFaultPreview(props.labId, {
      category: form.category,
      difficulty: form.difficulty,
      mode: form.mode,
      target: form.target || null,
      learning_goal: form.learningGoal.trim() || null
    })).data
    if (data?.type !== 'proposal' || !data.proposal) {
      error.value = 'The server returned an unexpected fault preview.'
      return
    }
    proposal.value = data.proposal
    importedResult.value = null
    importUncertain.value = false
    importError.value = ''
    proposalError.value = ''
    discardError.value = ''
    discardUncertain.value = false
  } catch (exception) {
    error.value = exception?.message || 'Fault challenge preview failed.'
  } finally {
    sending.value = false
  }
}

async function revealFault() {
  if (!proposal.value || revealing.value || confirming.value || discarding.value) return
  revealing.value = true
  proposalError.value = ''
  try {
    const data = (await api.aiFaultReveal(proposal.value.id)).data
    proposal.value = data
  } catch (exception) {
    proposalError.value = exception?.message || 'Could not reveal the selected fault.'
  } finally {
    revealing.value = false
  }
}

async function confirmImport() {
  if (confirming.value || !proposal.value) return
  const current = proposal.value
  const valid = current.status === 'valid'
    && current.commit_allowed === true
    && current.images_ready !== false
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
    const data = (await api.aiFaultImport(current.id, {
      proposal_hash: current.hashes?.proposal_hash,
      manifest_hash: current.hashes?.manifest_hash
    })).data
    importedResult.value = data
    proposal.value = {
      ...proposal.value,
      status: 'imported',
      lab_id: data.lab_id,
      lab: data.lab,
      commit_allowed: false,
      block_reason: 'The practice lab was created.'
    }
    importUncertain.value = false
    emit('imported', data)
    notify('success', `Practice lab created: ${data.name || data.lab?.name || data.lab_id}`)
  } catch (exception) {
    importError.value = exception?.message || 'Could not create the practice lab.'
    importUncertain.value = exception?.details?.uncertain === true || exception?.status === 504
    if (exception?.status === 409 && exception?.details?.uncertain !== true && proposal.value?.id) {
      try {
        const refreshed = (await api.aiFaultProposal(proposal.value.id)).data
        proposal.value = refreshed
      } catch {}
    }
  } finally {
    confirming.value = false
  }
}

function openImportedLab() {
  const labId = importedResult.value?.lab_id || proposal.value?.lab_id || proposal.value?.lab?.id
  if (!labId) return
  emit('open-lab', String(labId))
}

async function discardCurrent() {
  if (!proposal.value || proposal.value.status === 'imported') return true
  if (confirming.value || sending.value || revealing.value) return false
  discardError.value = ''
  discardUncertain.value = false
  try {
    const result = await api.aiFaultDiscard(proposal.value.id)
    if (result?.data?.upload_cleaned === false && result?.data?.message) {
      notify('info', result.data.message)
    }
    return true
  } catch (exception) {
    if (exception?.status === 404) {
      return true
    }
    discardError.value = exception?.message || 'Could not discard the fault proposal.'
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
        const refreshed = (await api.aiFaultProposal(proposal.value.id)).data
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

async function startOver() {
  if (confirming.value || revealing.value || sending.value || discarding.value) return
  discarding.value = true
  try {
    const discarded = await discardCurrent()
    if (!discarded) return
    resetFlow()
  } finally {
    discarding.value = false
  }
}

async function cancel() {
  if (confirming.value || discarding.value || sending.value || revealing.value) return
  if (!proposal.value || proposal.value.status === 'imported') {
    resetState()
    emit('close')
    return
  }
  discarding.value = true
  try {
    const discarded = await discardCurrent()
    if (!discarded) return
    resetState()
    emit('close')
  } finally {
    discarding.value = false
  }
}
</script>
