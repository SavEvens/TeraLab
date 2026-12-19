<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div v-if="open" class="modal-backdrop" @click.self="close" @keydown.esc="close">
    <div
      class="modal yaml-panel"
      role="dialog"
      aria-modal="true"
      aria-labelledby="yaml-panel-title"
      data-test="yaml-panel"
      tabindex="-1"
      @keydown.esc.stop.prevent="close"
    >
      <h2 id="yaml-panel-title">Simple Teralab YAML source</h2>
      <p class="hint">This lab was created from a Simple Teralab YAML file. Applying replaces the canvas topology and configs with this source.</p>

      <div class="yaml-panel-grid" data-test="yaml-panel-grid">
        <aside class="yaml-panel-sidebar" data-test="yaml-panel-sidebar">
          <section class="yaml-meta-panel" aria-label="Simple Teralab YAML metadata" data-test="yaml-meta-panel">
            <h3>Source</h3>
            <p class="yaml-marker">
              <strong>{{ filename || 'lab.yaml' }}</strong>
              <span v-if="sha256" class="mono">sha256:{{ shaShort }}</span>
              <span>applied at revision {{ markerRevision }}</span>
            </p>

            <p v-if="stale" class="yaml-stale" role="status">
              The canvas has changed since this YAML was applied; applying replaces those changes.
            </p>
            <p v-if="stale && unchanged" class="yaml-reapply" role="status">
              Applying the stored YAML will replace the canvas changes made since it was applied.
            </p>
            <p v-if="running" class="error yaml-running" role="status">
              Stop and wipe the lab before applying YAML.
            </p>
            <p v-if="hostNetworkAdminOnly" class="error yaml-host-hint" data-test="yaml-host-hint" role="status">
              This lab contains a host network. Applying YAML requires an administrator; the server also enforces this rule.
            </p>
          </section>
        </aside>

        <div class="yaml-panel-editor-column" data-test="yaml-panel-editor-column">
          <section class="yaml-editor-pane" aria-label="Simple Teralab YAML editor" data-test="yaml-editor-pane">
            <h3>YAML source</h3>
            <label>
              <span class="yaml-editor-label">Source text</span>
              <textarea
                ref="sourceInput"
                v-model="text"
                class="yaml-source-text"
                aria-label="Lab YAML source"
                spellcheck="false"
                @keydown.ctrl.enter.prevent="apply"
                @keydown.meta.enter.prevent="apply"
              ></textarea>
            </label>
            <p class="yaml-stats">
              {{ charCount }} characters · {{ lineCount }} lines
              <span v-if="unchanged">· unchanged</span>
            </p>
          </section>

          <div v-if="validation" class="yaml-validation" aria-live="polite">
            <ul v-if="validation.errors.length" class="error yaml-errors" role="alert">
              <li v-for="(entry, index) in validation.errors" :key="index">{{ entry }}</li>
            </ul>
            <p v-else-if="validation.valid" class="ok">Valid YAML</p>
            <p v-else class="error" role="alert">The YAML is not valid.</p>
            <ul v-if="validation.warnings.length" class="yaml-warnings" aria-label="YAML warnings">
              <li v-for="(warning, index) in validation.warnings" :key="index">
                <strong>{{ warning.type }}</strong>
                <span>{{ warning.node ? `${warning.node}: ` : '' }}{{ warning.message }}</span>
              </li>
            </ul>
            <p v-if="countsLabel" class="yaml-counts">{{ countsLabel }}</p>
          </div>

          <p v-if="validateError" class="error" role="alert">{{ validateError }}</p>
          <p v-if="applyError" class="error yaml-apply-error" role="alert">{{ applyError }}</p>

          <div class="row yaml-panel-actions" data-test="yaml-panel-actions">
            <button type="button" class="ghost yaml-panel-close" :disabled="busy" @click="close">Close</button>
            <button
              type="button"
              class="ghost yaml-validate"
              :disabled="!text.trim() || validating || busy"
              @click="validate"
            >{{ validating ? 'Validating…' : 'Validate' }}</button>
            <button
              type="button"
              class="yaml-apply"
              :disabled="applyDisabled"
              :title="applyDisabledReason"
              @click="apply"
            >{{ busy ? 'Applying…' : 'Apply' }}</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { api } from '../api'
import { notify } from '../stores/toasts'

const props = defineProps({
  open: { type: Boolean, default: false },
  labId: { type: String, default: '' },
  source: { type: String, default: '' },
  filename: { type: String, default: 'lab.yaml' },
  sha256: { type: String, default: '' },
  markerRevision: { type: Number, default: 0 },
  revision: { type: Number, default: 0 },
  nodeStates: { type: Object, default: () => ({}) },
  running: { type: Boolean, default: false },
  // A non-admin may open the source but may not apply a document over an
  // admin-created host network. The API is still the authority.
  hostNetworkAdminOnly: { type: Boolean, default: false }
})
const emit = defineEmits(['applied', 'close'])

const text = ref('')
const validation = ref(null)
const validating = ref(false)
const busy = ref(false)
const validateError = ref('')
const applyError = ref('')
const sourceInput = ref(null)
let previouslyFocused = null

const charCount = computed(() => text.value.length)
const lineCount = computed(() => (text.value ? text.value.split('\n').length : 0))
const unchanged = computed(() => text.value === props.source)
const running = computed(() => props.running || Object.values(props.nodeStates || {}).some((state) => state === 'running'))
const stale = computed(() => Number(props.markerRevision) < Number(props.revision))
const shaShort = computed(() => String(props.sha256 || '').slice(0, 12))
const countsLabel = computed(() => {
  const counts = validation.value?.counts
  if (!counts) return ''
  const nodes = Number.isFinite(Number(counts.nodes)) ? Number(counts.nodes) : 0
  const networks = Number.isFinite(Number(counts.networks)) ? Number(counts.networks) : 0
  const links = Number.isFinite(Number(counts.links)) ? Number(counts.links) : 0
  return `${nodes} nodes · ${networks} networks · ${links} links`
})
const applyDisabled = computed(() => (
  busy.value ||
  !text.value.trim() ||
  running.value ||
  validation.value?.valid === false ||
  (unchanged.value && !stale.value) ||
  props.hostNetworkAdminOnly
))
const applyDisabledReason = computed(() => {
  if (props.hostNetworkAdminOnly) return 'Applying YAML over a host network requires an administrator.'
  if (running.value) return 'Stop and wipe the lab before applying YAML.'
  if (!text.value.trim()) return 'The YAML source is empty.'
  if (unchanged.value && !stale.value) return 'The YAML source has not changed.'
  if (validation.value?.valid === false) return 'Fix the validation errors before applying.'
  return ''
})

watch(() => props.open, async (open) => {
  if (!open) {
    if (previouslyFocused && typeof previouslyFocused.focus === 'function' && document.contains(previouslyFocused)) {
      previouslyFocused.focus()
    }
    previouslyFocused = null
    return
  }
  previouslyFocused = typeof document !== 'undefined' ? document.activeElement : null
  text.value = props.source
  validation.value = null
  validateError.value = ''
  applyError.value = ''
  await nextTick()
  sourceInput.value?.focus()
}, { immediate: true })

watch(text, () => {
  validation.value = null
  validateError.value = ''
  applyError.value = ''
})

function close() {
  if (busy.value) return
  emit('close')
}

function normalizeValidation(response) {
  const data = response?.data || {}
  return {
    valid: data.valid === true,
    errors: Array.isArray(data.errors) ? data.errors : [],
    warnings: Array.isArray(data.warnings) ? data.warnings : [],
    counts: data.counts && typeof data.counts === 'object' ? data.counts : null
  }
}

async function validate() {
  if (!text.value.trim() || validating.value || busy.value) return
  validating.value = true
  validateError.value = ''
  try {
    const response = await api.validateLabYaml({ yaml: text.value, filename: props.filename || 'lab.yaml' })
    validation.value = normalizeValidation(response)
  } catch (exception) {
    validateError.value = exception.message
    validation.value = null
  } finally {
    validating.value = false
  }
}

async function apply() {
  if (applyDisabled.value || busy.value) return
  busy.value = true
  applyError.value = ''
  try {
    const response = await api.applyLabYaml(props.labId, {
      yaml: text.value,
      filename: props.filename || 'lab.yaml',
      revision: Number(props.revision)
    })
    const warnings = Array.isArray(response?.meta?.warnings) ? response.meta.warnings : []
    notify('success', warnings.length
      ? `YAML applied with ${warnings.length} warning(s)`
      : 'YAML applied')
    emit('applied', response?.data || null)
    emit('close')
  } catch (exception) {
    applyError.value = exception.message
  } finally {
    busy.value = false
  }
}
</script>

<style scoped>
.yaml-panel {
  width: 80%;
  max-width: calc(100vw - 24px);
  max-height: calc(100vh - 24px);
  max-height: calc(100dvh - 24px);
  padding: 16px 18px;
  overflow: auto;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.yaml-panel h2 { margin-bottom: 0; }
.yaml-panel h3 {
  margin: 0 0 6px;
  font: 650 10px/1.2 var(--mono);
  text-transform: uppercase;
  letter-spacing: 0.12em;
  color: var(--muted);
}
.yaml-panel > .hint { margin: 0; font-size: 11px; line-height: 1.45; }
.yaml-panel button {
  padding: 4px 7px;
  min-height: 24px;
  font: 600 9px/1.2 var(--mono);
  letter-spacing: 0.08em;
  white-space: normal;
  text-align: center;
}
.yaml-panel button:focus-visible,
.yaml-panel textarea:focus-visible {
  outline: 2px solid var(--cyan);
  outline-offset: 2px;
}
.yaml-panel-grid {
  display: grid;
  grid-template-columns: minmax(160px, 240px) minmax(0, 1fr);
  gap: 12px;
  align-items: start;
  min-width: 0;
}
.yaml-panel-sidebar { min-width: 0; display: flex; flex-direction: column; gap: 10px; }
.yaml-meta-panel,
.yaml-editor-pane,
.yaml-panel .yaml-validation {
  border: 1px solid var(--line);
  border-radius: 6px;
  padding: 8px 9px;
  min-width: 0;
  background: rgba(7, 10, 24, 0.35);
}
.yaml-meta-panel { background: rgba(18, 26, 56, 0.35); }
.yaml-panel .yaml-marker {
  margin: 0;
  padding: 6px 8px;
  font: 500 9px/1.45 var(--mono);
}
.yaml-panel .yaml-stale,
.yaml-panel .yaml-reapply,
.yaml-panel .yaml-running,
.yaml-panel .yaml-host-hint {
  margin: 6px 0 0;
  font-size: 10px;
  line-height: 1.4;
}
.yaml-panel .yaml-stale { padding: 4px 6px; border-radius: 4px; }
.yaml-panel .yaml-reapply { padding: 2px 0 2px 8px; }
.yaml-panel-editor-column {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.yaml-editor-pane { display: flex; flex-direction: column; gap: 6px; flex: 1 1 auto; }
.yaml-editor-pane h3 { margin: 0; }
.yaml-editor-pane label { display: flex; flex-direction: column; gap: 4px; flex: 1 1 auto; min-width: 0; }
.yaml-editor-label {
  color: var(--muted);
  font: 600 9px/1.2 var(--mono);
  letter-spacing: 0.08em;
  text-transform: uppercase;
}
.yaml-source-text {
  width: 100%;
  min-height: clamp(300px, 48vh, 620px);
  flex: 1 1 auto;
  padding: 8px 10px;
  font: 12px/1.5 var(--mono);
  resize: vertical;
  white-space: pre;
  tab-size: 2;
}
.yaml-panel .yaml-stats { margin: 0; font: 500 9px/1.2 var(--mono); }
.yaml-panel .yaml-validation { max-height: 180px; overflow: auto; }
.yaml-panel .yaml-panel-actions {
  margin-top: 0;
  gap: 5px;
  flex-wrap: wrap;
  justify-content: flex-start;
  align-items: center;
}
.yaml-panel .yaml-panel-actions .yaml-apply { margin-left: auto; }
@media (max-width: 900px) {
  .yaml-panel-grid { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 720px) {
  .yaml-panel {
    width: calc(100vw - 20px);
    max-width: calc(100vw - 20px);
    padding: 12px;
  }
  .yaml-source-text { min-height: 42vh; }
}
</style>
