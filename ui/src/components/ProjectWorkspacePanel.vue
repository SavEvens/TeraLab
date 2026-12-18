<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div v-if="open" class="modal-backdrop" @click.self="close" @keydown.esc="close">
    <div class="modal project-workspace" role="dialog" aria-modal="true" aria-labelledby="project-workspace-title" data-test="project-workspace">
      <h2 id="project-workspace-title">Project source</h2>
      <p class="hint">
        Stored source for this composed lab. Draft edits do not change the compiled lab until you validate and apply the saved revision.
        No project archive download or upload fallback is provided.
      </p>
      <p v-if="loading" class="hint" role="status">Loading project…</p>
      <p v-if="error" class="error project-workspace-error" role="alert" data-test="project-workspace-error">{{ error }}</p>

      <template v-if="project">
        <p class="project-workspace-meta" data-test="project-workspace-meta">
          root <strong>{{ project.root || '—' }}</strong>
          · saved rev <strong data-test="project-saved-revision">{{ project.projectRevision }}</strong>
          <span v-if="project.projectHash" class="mono"> · saved sha256:{{ short(project.projectHash) }}</span>
          · applied project rev <strong data-test="project-applied-revision">{{ project.applied?.project_revision ?? '—' }}</strong>
          <span v-if="project.applied?.project_hash" class="mono"> · applied sha256:{{ short(project.applied.project_hash) }}</span>
          · lab rev <strong>{{ revision }}</strong>
          <span v-if="project.applied?.lab_revision != null"> (applied at {{ project.applied.lab_revision }})</span>
        </p>
        <p
          class="project-staleness"
          :class="`staleness-${staleness.state}`"
          data-test="project-staleness"
          :data-state="staleness.state"
          role="status"
        >{{ stalenessMessage }}</p>

        <div class="project-workspace-grid">
          <section class="project-files-pane" aria-label="Project files">
            <h3>Files</h3>
            <ul v-if="!project.files?.length" class="hint"><li>No files.</li></ul>
            <ProjectFileTree
              v-else
              :nodes="project.fileTree || []"
              :selected="selectedPath"
              @select="openFile"
            />
            <div v-if="canEdit" class="project-file-add">
              <button type="button" class="ghost" data-test="project-add-file-toggle" @click="adding = !adding">
                {{ adding ? 'Cancel add' : 'Add file…' }}
              </button>
              <form v-if="adding" class="project-add-form" @submit.prevent="addFile">
                <input v-model="newPath" aria-label="New file path" placeholder="configs/new.cfg" data-test="project-new-file-path" required />
                <textarea v-model="newContent" aria-label="New file content" rows="3" data-test="project-new-file-content"></textarea>
                <button type="submit" data-test="project-add-file-save" :disabled="busy || !newPath.trim()">Add file</button>
              </form>
            </div>
          </section>

          <section class="project-editor-pane" aria-label="Project file editor">
            <template v-if="selectedPath">
              <h3>
                <code data-test="project-selected-path">{{ selectedPath }}</code>
                <span v-if="dirtyFile" class="warn" data-test="project-file-dirty">unsaved draft</span>
              </h3>
              <textarea
                v-model="fileContent"
                class="project-file-text"
                aria-label="Project file content"
                data-test="project-file-content"
                spellcheck="false"
                :readonly="!canEdit"
              ></textarea>
              <div class="row project-file-actions">
                <button
                  v-if="canEdit"
                  type="button"
                  class="project-save-draft"
                  data-test="project-save-draft"
                  :disabled="busy || !dirtyFile"
                  @click="saveDraft"
                >Save draft</button>
                <button
                  v-if="canEdit"
                  type="button"
                  class="ghost project-delete-file"
                  data-test="project-delete-file"
                  :disabled="busy"
                  @click="deleteSelected"
                >Delete file</button>
                <button type="button" class="ghost" :disabled="busy" @click="reloadProject">Reload project</button>
              </div>
            </template>
            <p v-else class="hint">Select a file to view its source.</p>
          </section>
        </div>

        <div class="row project-workspace-actions">
          <button type="button" class="ghost" :disabled="busy" data-test="project-workspace-close" @click="close">Close</button>
          <button
            v-if="canEdit"
            type="button"
            class="ghost project-replace"
            data-test="project-replace-folder"
            :disabled="busy"
            @click="requestReplace"
          >Replace with folder…</button>
          <button
            v-if="canEdit"
            type="button"
            class="project-validate-saved"
            data-test="project-validate-saved"
            :disabled="busy || !project.projectRevision"
            @click="validateSaved"
          >{{ validating ? 'Validating…' : 'Validate saved revision' }}</button>
          <button
            v-if="canEdit"
            type="button"
            class="project-apply-saved"
            data-test="project-apply-saved"
            :disabled="!canApplySaved"
            :title="canApplyReason"
            @click="applySaved"
          >{{ applying ? 'Applying…' : 'Apply saved revision' }}</button>
          <a
            class="button ghost project-export-link"
            :href="exportUrl"
            download
            data-test="project-export-lab"
          >Download lab (.unl)</a>
        </div>

        <section v-if="validation" class="project-workspace-validation" aria-live="polite" data-test="project-workspace-validation">
          <h3>Saved revision validation</h3>
          <ul v-if="diagnostics.length" class="project-diagnostics" aria-label="Project diagnostics">
            <li v-for="(diagnostic, index) in diagnostics" :key="index" :class="`diag-${diagnostic.severity}`" data-test="project-diagnostic">
              <strong>{{ diagnostic.severity }}</strong>
              <code>{{ diagnostic.code }}</code>
              <span>{{ diagnostic.message }}</span>
              <small v-if="diagnosticLocation(diagnostic)">{{ diagnosticLocation(diagnostic) }}</small>
            </li>
          </ul>
          <p v-else-if="validation.valid" class="ok">Saved revision is valid.</p>
          <p v-else class="error">Saved revision is not valid.</p>
          <p v-if="validation.counts" class="project-counts">
            {{ validation.counts.nodes }} nodes · {{ validation.counts.networks }} networks · {{ validation.counts.links }} links
          </p>
          <p v-if="resolvedYaml && canEdit" class="row">
            <button type="button" class="ghost" data-test="download-resolved-yaml" @click="downloadResolved">Download resolved YAML</button>
          </p>
          <div v-if="resolvedYaml" class="project-resolved-preview" data-test="resolved-preview">
            <h4>Resolved preview (read-only)</h4>
            <pre aria-label="Resolved YAML preview">{{ resolvedYaml }}</pre>
          </div>
        </section>

        <section v-if="composition" class="project-composition-section" data-test="project-composition">
          <h3>Composition</h3>
          <p>
            {{ composition.kind || 'Project' }} · definition <code>{{ composition.definition_id || '—' }}</code>
            · applied manifest {{ Array.isArray(composition.manifest) ? composition.manifest.length : 0 }} files
            · {{ Object.keys(composition.node_ids || {}).length }} device IDs
            · {{ Array.isArray(composition.allocations) ? composition.allocations.length : 0 }} allocations
            · instance tree {{ instanceCount }} node(s)
          </p>
          <p v-if="compositionCounts" class="project-composition-counts" data-test="project-composition-counts">
            {{ compositionCounts }}
          </p>
          <div class="project-composition-columns">
            <div>
              <h4>Instance tree</h4>
              <ul v-if="instanceRows.length" class="project-instance-tree" data-test="project-instance-tree">
                <li v-for="row in instanceRows" :key="row.path || 'root'">
                  <span :style="{ paddingLeft: `${row.depth * 12}px` }">
                    <strong>{{ row.definitionId || 'Topology' }}</strong>
                    <code>{{ row.path || '(root)' }}</code>
                  </span>
                </li>
              </ul>
              <p v-else class="hint">No stored instance tree.</p>
            </div>
            <div>
              <h4>Allocation ledger</h4>
              <table v-if="composition.allocations?.length" class="lab-table project-allocation-ledger" data-test="project-allocation-ledger">
                <thead><tr><th>Scope</th><th>Name</th><th>Pool</th><th>CIDR</th></tr></thead>
                <tbody>
                  <tr v-for="allocation in composition.allocations" :key="`${allocation.scope_segments?.join('.') || ''}.${allocation.name}`">
                    <td><code>{{ allocation.scope_segments?.length ? allocation.scope_segments.join('.') : '(root)' }}</code></td>
                    <td><code>{{ allocation.name }}</code></td>
                    <td><code>{{ allocation.pool_name }}</code></td>
                    <td><code>{{ allocation.cidr }}</code></td>
                  </tr>
                </tbody>
              </table>
              <p v-else class="hint">No allocations.</p>
            </div>
          </div>
        </section>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { api } from '../api'
import { notify } from '../stores/toasts'
import ProjectFileTree from './ProjectFileTree.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  labId: { type: String, default: '' },
  revision: { type: Number, default: 0 },
  nodeStates: { type: Object, default: () => ({}) },
  refreshKey: { type: Number, default: 0 }
})
const emit = defineEmits(['close', 'applied', 'replace'])

const project = ref(null)
const composition = ref(null)
const selectedPath = ref('')
const fileContent = ref('')
const originalContent = ref('')
const validation = ref(null)
const validatedRevision = ref(null)
const resolvedYaml = ref('')
const loading = ref(false)
const validating = ref(false)
const applying = ref(false)
const busy = ref(false)
const error = ref('')
const adding = ref(false)
const newPath = ref('')
const newContent = ref('')

const canEdit = computed(() => Boolean(project.value?.canEdit ?? project.value?.permissions?.canEdit))
const dirtyFile = computed(() => Boolean(selectedPath.value && fileContent.value !== originalContent.value))
const staleness = computed(() => project.value?.staleness || { state: 'current' })
const stalenessMessage = computed(() => {
  switch (staleness.value.state) {
    case 'both': return 'Both the saved source draft and the canvas are newer than the last applied project.'
    case 'source_newer': return 'The saved source draft is newer than the applied project revision.'
    case 'canvas_newer': return 'The canvas has changed since this composed project was applied; applying uses the conservative runtime-ID rule.'
    default: return 'Saved source and canvas match the last applied project.'
  }
})
const running = computed(() => Object.values(props.nodeStates || {}).some((state) => ['running', 'starting', 'stopping'].includes(String(state))))
const hasCurrentValidation = computed(() => (
  validation.value?.valid === true &&
  validatedRevision.value === project.value?.projectRevision
))
const canApplySaved = computed(() => canEdit.value && !busy.value && !validating.value && !applying.value && !running.value && hasCurrentValidation.value)
const canApplyReason = computed(() => {
  if (running.value) return 'Stop the lab before applying the saved revision.'
  if (!hasCurrentValidation.value) return 'Validate the current saved project revision before applying.'
  if (!canEdit.value) return 'Read-only view.'
  return ''
})
const diagnostics = computed(() => Array.isArray(validation.value?.diagnostics) ? validation.value.diagnostics : [])
const exportUrl = computed(() => `/api/v2/labs/${encodeURIComponent(props.labId)}/export`)

function short(hash) { return String(hash || '').slice(0, 12) }
function diagnosticLocation(diagnostic) {
  const parts = []
  if (diagnostic.sourceFile) parts.push(diagnostic.sourceFile)
  if (diagnostic.fieldPath) parts.push(diagnostic.fieldPath)
  let text = parts.join(':')
  if (diagnostic.line) text += `:${diagnostic.line}`
  return text
}

const instanceRows = computed(() => {
  const rows = []
  const walk = (node, depth) => {
    if (!node || typeof node !== 'object') return
    rows.push({
      depth,
      path: node.path || '',
      definitionId: node.definitionId || node.metadata?.id || ''
    })
    for (const child of Array.isArray(node.children) ? node.children : []) walk(child, depth + 1)
  }
  walk(composition.value?.instance_tree, 0)
  return rows
})
const instanceCount = computed(() => instanceRows.value.length)
const compositionCounts = computed(() => {
  const counts = composition.value?.counts || composition.value?.composition?.counts
  if (!counts || typeof counts !== 'object') return ''
  return `${Number(counts.nodes) || 0} nodes · ${Number(counts.networks) || 0} networks · ${Number(counts.links) || 0} links`
})

function resetState() {
  project.value = null
  composition.value = null
  selectedPath.value = ''
  fileContent.value = ''
  originalContent.value = ''
  validation.value = null
  validatedRevision.value = null
  resolvedYaml.value = ''
  error.value = ''
  adding.value = false
  newPath.value = ''
  newContent.value = ''
  loading.value = false
  validating.value = false
  applying.value = false
  busy.value = false
}

async function loadProjectData() {
  loading.value = true
  error.value = ''
  try {
    project.value = (await api.labProject(props.labId)).data
    try {
      composition.value = (await api.labComposition(props.labId)).data
    } catch (exception) {
      if (exception?.status === 404) composition.value = null
      else throw exception
    }
    if (!selectedPath.value || !project.value.files?.some((file) => file.path === selectedPath.value)) {
      selectedPath.value = project.value.root && project.value.files?.some((file) => file.path === project.value.root)
        ? project.value.root
        : (project.value.files?.[0]?.path || '')
    }
    if (selectedPath.value) await loadFile(selectedPath.value)
  } catch (exception) {
    error.value = exception.message
  } finally {
    loading.value = false
  }
}

async function openFile(path) {
  if (!path || busy.value) return
  await loadFile(path)
}

async function loadFile(path) {
  busy.value = true
  error.value = ''
  try {
    const data = (await api.labProjectFile(props.labId, path)).data
    selectedPath.value = data.path || path
    fileContent.value = String(data.content ?? '')
    originalContent.value = fileContent.value
  } catch (exception) {
    error.value = exception.message
  } finally {
    busy.value = false
  }
}

async function reloadProject() {
  if (!props.open || busy.value) return
  const path = selectedPath.value
  if (path) selectedPath.value = path
  await loadProjectData()
}

async function saveDraft() {
  if (!canEdit.value || !selectedPath.value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const response = (await api.saveLabProjectFile(props.labId, selectedPath.value, {
      content: fileContent.value,
      projectRevision: project.value.projectRevision
    })).data
    project.value = response
    originalContent.value = fileContent.value
    validation.value = null
    validatedRevision.value = null
    resolvedYaml.value = ''
    notify('success', 'Project draft saved')
  } catch (exception) {
    error.value = exception.status === 409
      ? 'The stored project changed in another session; reload before saving again.'
      : exception.message
  } finally {
    busy.value = false
  }
}

async function addFile() {
  const path = newPath.value.trim()
  if (!canEdit.value || !path || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const response = (await api.saveLabProjectFile(props.labId, path, {
      content: newContent.value,
      projectRevision: project.value.projectRevision
    })).data
    project.value = response
    adding.value = false
    newPath.value = ''
    newContent.value = ''
    selectedPath.value = response.file?.path || path
    await loadFile(selectedPath.value)
    validation.value = null
    validatedRevision.value = null
    resolvedYaml.value = ''
    notify('success', 'Project file added')
  } catch (exception) {
    error.value = exception.status === 409
      ? 'The stored project changed in another session; reload before adding files.'
      : exception.message
  } finally {
    busy.value = false
  }
}

async function deleteSelected() {
  if (!canEdit.value || !selectedPath.value || busy.value) return
  const deleting = selectedPath.value
  busy.value = true
  error.value = ''
  try {
    const response = (await api.deleteLabProjectFile(props.labId, deleting, project.value.projectRevision)).data
    project.value = response
    selectedPath.value = ''
    fileContent.value = ''
    originalContent.value = ''
    validation.value = null
    validatedRevision.value = null
    resolvedYaml.value = ''
    if (project.value.files?.length) {
      await loadFile(project.value.root && project.value.files.some((file) => file.path === project.value.root)
        ? project.value.root
        : project.value.files[0].path)
    }
    notify('success', 'Project file deleted')
  } catch (exception) {
    error.value = exception.status === 409
      ? 'The stored project changed in another session; reload before deleting files.'
      : exception.message
  } finally {
    busy.value = false
  }
}

function requestReplace() {
  if (!canEdit.value || busy.value) return
  emit('replace', { projectRevision: project.value.projectRevision })
}

async function validateSaved() {
  if (!canEdit.value || !project.value || busy.value) return
  validating.value = true
  error.value = ''
  validation.value = null
  resolvedYaml.value = ''
  try {
    const response = (await api.planProject({
      labId: props.labId,
      projectRevision: project.value.projectRevision,
      includeResolved: true
    })).data
    validation.value = {
      valid: response?.valid === true,
      diagnostics: Array.isArray(response?.diagnostics) ? response.diagnostics : [],
      counts: response?.counts && typeof response.counts === 'object' ? response.counts : null,
      composition: response?.composition && typeof response.composition === 'object' ? response.composition : null
    }
    validatedRevision.value = project.value.projectRevision
    resolvedYaml.value = typeof response?.resolved?.yaml === 'string' ? response.resolved.yaml : ''
  } catch (exception) {
    error.value = exception.message
  } finally {
    validating.value = false
  }
}

function downloadResolved() {
  if (!resolvedYaml.value) return
  const blob = new Blob([resolvedYaml.value], { type: 'application/yaml;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'resolved-plan.yaml'
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(url)
}

async function applySaved() {
  if (!canApplySaved.value) return
  applying.value = true
  error.value = ''
  try {
    const response = await api.applyLabProject(props.labId, {
      projectRevision: project.value.projectRevision,
      revision: Number(props.revision)
    })
    const warnings = Array.isArray(response?.meta?.warnings) ? response.meta.warnings : []
    notify('success', warnings.length ? `Project applied with ${warnings.length} warning(s)` : 'Project applied')
    emit('applied', response?.data || null)
  } catch (exception) {
    error.value = exception.status === 409
      ? 'The lab or stored project changed in another session; reload before applying.'
      : exception.message
  } finally {
    applying.value = false
  }
}

function close() {
  if (busy.value) return
  emit('close')
}

watch(() => props.open, async (open) => {
  if (!open) return
  resetState()
  await loadProjectData()
}, { immediate: true })

watch(() => props.refreshKey, async () => {
  if (!props.open) return
  await loadProjectData()
})
</script>

<style scoped>
.project-workspace { width: min(1100px, 96vw); max-height: 92vh; overflow: auto; }
.project-workspace-meta { color: var(--muted); font: 500 11px/1.5 var(--mono); }
.project-staleness { margin: 8px 0; padding: 6px 9px; border: 1px solid var(--line); border-radius: 4px; font-size: 12px; }
.project-staleness.staleness-source_newer,
.project-staleness.staleness-canvas_newer,
.project-staleness.staleness-both { color: var(--amber); border-color: rgba(255, 190, 80, 0.45); }
.project-workspace-grid { display: grid; grid-template-columns: minmax(220px, 1fr) minmax(0, 2.4fr); gap: 14px; margin-top: 10px; }
.project-tree { list-style: none; margin: 0; padding-left: 12px; }
.project-tree > li { margin: 2px 0; }
.project-tree-file { background: none; border: 0; padding: 2px 4px; color: inherit; cursor: pointer; font: 500 11px/1.4 var(--mono); }
.project-tree-file.selected { color: var(--cyan); text-decoration: underline; }
.project-tree-dir { font: 500 11px/1.4 var(--mono); color: var(--muted); }
.project-file-text { width: 100%; min-height: 260px; font: 12px/1.45 var(--mono); resize: vertical; }
.project-file-actions { margin-top: 6px; gap: 6px; flex-wrap: wrap; }
.project-workspace-actions { margin-top: 12px; gap: 8px; flex-wrap: wrap; }
.project-add-form { display: grid; gap: 6px; margin-top: 8px; }
.project-composition-columns { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.project-instance-tree { list-style: none; padding-left: 0; }
.project-instance-tree li { margin: 2px 0; font-size: 11px; }
.project-resolved-preview pre { max-height: 240px; overflow: auto; padding: 8px; border: 1px solid var(--line); border-radius: 4px; background: var(--bg-deep); font: 11px/1.4 var(--mono); }
.project-export-link { text-decoration: none; }
</style>
