<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div
    v-if="open"
    class="modal-backdrop"
    @click.self="close"
    @keydown.esc="close"
    @dragenter.prevent="dragging = true"
    @dragover.prevent="dragging = true"
    @dragleave.prevent="dragging = false"
    @drop.prevent="onDrop"
  >
    <div class="modal project-import" :class="{ dragging }" role="dialog" aria-modal="true" aria-labelledby="project-import-title" data-test="project-import-dialog">
      <h2 id="project-import-title">{{ dialogTitle }}</h2>
      <p class="hint">
        Choose a project folder, or select a single `.unl` lab file, Simple Teralab YAML file,
        or Composed Teralab YAML file. Folder files upload individually to a temporary staged session;
        nothing is validated until every file has uploaded and you choose Validate.
        Project archives (ZIP/TAR/etc.) are not supported.
      </p>
      <p class="hint project-drop-hint" data-test="project-drop-hint">You can also drop a project folder or a single lab file here.</p>
      <p v-if="dragging" class="drop-hint" data-test="project-drop-hint-active">Drop the project folder or lab file to upload it.</p>

      <div class="project-pickers">
        <button type="button" class="ghost project-folder-button" :disabled="busy" data-test="choose-project-folder" @click="chooseFolder">
          Choose folder…
        </button>
        <input
          ref="folderInput"
          type="file"
          webkitdirectory
          multiple
          hidden
          aria-label="Project folder"
          data-test="project-folder-input"
          :disabled="busy"
          @change="onFolderChange"
        />
        <label v-if="mode !== 'replace'" class="button project-single-label">
          Single lab file
          <input
            ref="singleInput"
            type="file"
            accept=".unl,.yaml,.yml,application/xml,application/yaml,text/yaml"
            hidden
            aria-label="Single lab file"
            data-test="project-single-input"
            :disabled="busy"
            @change="onSingleChange"
          />
        </label>
      </div>

      <p v-if="detectedFormat" class="detected-format" data-test="detected-format">Detected format: {{ detectedFormat }}</p>
      <p v-if="error" class="error project-error" role="alert">{{ error }}</p>

      <div v-if="selectedFiles.length" class="project-summary" aria-live="polite">
        <p class="project-counts">
          {{ progress.uploadedFiles }} / {{ selectedFiles.length }} files
          · {{ formatBytes(progress.loadedBytes) }} / {{ formatBytes(progress.totalBytes) }}
          <span v-if="limits">(limits: {{ limits.maxFiles }} files, {{ formatBytes(limits.maxTotalBytes) }})</span>
        </p>
        <div class="project-progress" role="progressbar" :aria-valuenow="progressPercent" aria-valuemin="0" aria-valuemax="100">
          <span :style="{ width: `${progressPercent}%` }"></span>
        </div>
        <ul class="project-file-list">
          <li
            v-for="entry in selectedFiles"
            :key="entry.path"
            :class="{ failed: failedPaths.has(entry.path) }"
            :data-file-status="fileStates[entry.path]?.status || 'pending'"
          >
            <code>{{ entry.path }}</code>
            <span>{{ formatBytes(entry.file.size) }}</span>
            <span
              v-if="fileStates[entry.path]?.status === 'uploading'"
              class="project-file-progress"
              data-test="project-file-progress"
              :data-file-path="entry.path"
            >{{ fileProgressPercent(entry.path) }}%</span>
            <span
              v-else-if="fileStates[entry.path]?.status === 'done'"
              class="ok project-file-done"
              data-test="project-file-done"
            >uploaded</span>
            <span v-if="failedPaths.has(entry.path)" class="err">failed</span>
          </li>
        </ul>
      </div>

      <p v-if="failedFiles.length" class="error project-failed" role="status">
        {{ failedFiles.length }} file(s) failed to upload. Retry uploads only those files, or abort.
      </p>

      <div v-if="completed" class="project-completed" role="status">
        <p class="ok">Project upload complete and frozen ({{ selectedFiles.length }} files).</p>
        <div v-if="rootOptions.length && needsRoot" class="project-root">
          <label>Project root file
            <select v-model="root" aria-label="Project root" data-test="project-root-select" @change="onRootChange">
              <option value="">Choose root…</option>
              <option v-for="candidate in rootOptions" :key="candidate" :value="candidate">{{ candidate }}</option>
            </select>
          </label>
          <p v-if="rootCandidates.length === 0" class="hint">No unique Lab document was detected; choose the root YAML file.</p>
          <p v-else-if="rootCandidates.length > 1" class="hint">Several Lab documents were detected; choose the project root.</p>
        </div>
        <p v-else-if="needsRoot && !rootOptions.length" class="hint">No YAML files were found; choose a valid project root.</p>
      </div>

      <div v-if="validation" class="project-validation" aria-live="polite">
        <ul v-if="diagnostics.length" class="project-diagnostics" aria-label="Project diagnostics">
          <li v-for="(diagnostic, index) in diagnostics" :key="index" :class="`diag-${diagnostic.severity}`">
            <strong>{{ diagnostic.severity }}</strong>
            <code>{{ diagnostic.code }}</code>
            <span>{{ diagnostic.message }}</span>
            <small v-if="diagnosticLocation(diagnostic)">{{ diagnosticLocation(diagnostic) }}</small>
          </li>
        </ul>
        <p v-else-if="validation.valid" class="ok">Valid project</p>
        <p v-else class="error">The project is not valid.</p>
        <p v-if="countsLabel" class="project-counts">{{ countsLabel }}</p>
        <p v-if="compositionLabel" class="project-composition">{{ compositionLabel }}</p>
        <p v-if="allocationWarning" class="project-composition" data-test="allocation-warning">{{ allocationWarning }}</p>
        <div v-if="validation.valid" class="row project-resolved-actions">
          <button
            type="button"
            class="ghost"
            data-test="project-resolved-preview-button"
            :disabled="previewing || busy"
            @click="previewResolved"
          >{{ previewing ? 'Loading…' : 'Preview resolved' }}</button>
          <button
            v-if="resolvedYaml"
            type="button"
            class="ghost"
            data-test="project-download-resolved"
            @click="downloadResolved"
          >Download resolved YAML</button>
          <a
            v-if="mode === 'apply' && labId"
            class="button ghost"
            :href="exportUrl"
            download
            data-test="project-export-lab"
          >Download lab (.unl)</a>
        </div>
        <div v-if="resolvedYaml" class="project-resolved-preview" data-test="resolved-preview">
          <h3>Resolved preview (read-only)</h3>
          <pre aria-label="Resolved YAML preview">{{ resolvedYaml }}</pre>
        </div>
      </div>

      <p v-if="busyText" class="project-busy" role="status">{{ busyText }}</p>

      <div class="row">
        <button type="button" class="ghost" :disabled="busy" data-test="project-close" @click="close">Close</button>
        <button
          v-if="sessionId"
          type="button"
          class="ghost project-abort"
          :disabled="committing"
          data-test="project-abort"
          @click="abort"
        >Abort</button>
        <button
          v-if="failedFiles.length"
          type="button"
          class="ghost project-retry"
          data-test="project-retry"
          :disabled="busy"
          @click="retryFailed"
        >Retry failed files</button>
        <button
          type="button"
          class="ghost project-validate"
          data-test="project-validate"
          :disabled="!canValidate || validating || committing"
          @click="validateProject"
        >{{ validating ? 'Validating…' : 'Validate' }}</button>
        <button
          type="button"
          class="project-commit"
          data-test="project-commit"
          :disabled="!canCommit || committing"
          @click="commitProject"
        >{{ committing ? (mode === 'apply' ? 'Applying…' : (mode === 'replace' ? 'Replacing…' : 'Importing…')) : (mode === 'apply' ? 'Apply project' : (mode === 'replace' ? 'Replace source' : 'Import lab')) }}</button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { api } from '../api'
import { notify } from '../stores/toasts'
import {
  COMPOSED_YAML_FORMAT_LABEL,
  singleLabFileFormatLabel
} from '../lab-formats'
import {
  collectDroppedProjectEntries,
  formatProjectBytes,
  isArchiveProjectPath,
  PROJECT_UPLOAD_CONCURRENCY,
  relativeProjectPath,
  uploadProjectEntries
} from '../project-upload'

const props = defineProps({
  open: { type: Boolean, default: false },
  mode: { type: String, default: 'import' },
  labId: { type: String, default: '' },
  revision: { type: Number, default: 0 },
  projectRevision: { type: Number, default: 0 },
  initialFiles: { type: Array, default: () => [] },
  initialSingleFile: { type: Object, default: null }
})
const emit = defineEmits(['close', 'imported', 'applied', 'replaced'])

const folderInput = ref(null)
const singleInput = ref(null)
const sessionId = ref('')
const selectedFiles = ref([])
const limits = ref(null)
const uploading = ref(false)
const completed = ref(false)
const validating = ref(false)
const previewing = ref(false)
const committing = ref(false)
const resolvedYaml = ref('')
const error = ref('')
const rootCandidates = ref([])
const root = ref('')
const validation = ref(null)
const failedFiles = ref([])
const detectedFormat = ref('')
const dragging = ref(false)
const fileStates = ref({})
const uploadController = ref(null)
let uploadGeneration = 0
let aborted = false
const progress = ref({ uploadedFiles: 0, totalFiles: 0, loadedBytes: 0, totalBytes: 0 })

const dialogTitle = computed(() => (
  props.mode === 'apply'
    ? 'Apply project'
    : (props.mode === 'replace' ? 'Replace project source' : 'Import lab')
))
const failedPaths = computed(() => new Set(failedFiles.value.map((entry) => entry.path)))
const totalBytes = computed(() => selectedFiles.value.reduce((sum, entry) => sum + entry.file.size, 0))
const progressPercent = computed(() => {
  if (!progress.value.totalBytes) return 0
  return Math.min(100, Math.round((progress.value.loadedBytes / progress.value.totalBytes) * 100))
})
const yamlPaths = computed(() => selectedFiles.value
  .map((entry) => entry.path)
  .filter((path) => /\.ya?ml$/i.test(path)))
const rootOptions = computed(() => rootCandidates.value.length ? rootCandidates.value : yamlPaths.value)
const needsRoot = computed(() => completed.value && rootCandidates.value.length !== 1)
const canValidate = computed(() => (
  completed.value &&
  selectedFiles.value.length > 0 &&
  failedFiles.value.length === 0 &&
  !uploading.value &&
  !validating.value &&
  !committing.value &&
  (!needsRoot.value || (root.value !== '' && rootOptions.value.includes(root.value)))
))
const canCommit = computed(() => {
  if (committing.value || validating.value || uploading.value) return false
  if (props.mode === 'replace') {
    return completed.value &&
      selectedFiles.value.length > 0 &&
      failedFiles.value.length === 0 &&
      (!needsRoot.value || (root.value !== '' && rootOptions.value.includes(root.value)))
  }
  return validation.value?.valid === true
})
const busy = computed(() => uploading.value || validating.value || committing.value)
const busyText = computed(() => {
  if (uploading.value) return 'Uploading project files…'
  if (validating.value) return 'Validating project…'
  if (committing.value) return props.mode === 'apply' ? 'Applying project…' : (props.mode === 'replace' ? 'Replacing project source…' : 'Importing project…')
  return ''
})
const diagnostics = computed(() => Array.isArray(validation.value?.diagnostics) ? validation.value.diagnostics : [])
const countsLabel = computed(() => {
  const counts = validation.value?.counts
  if (!counts) return ''
  return `${Number(counts.nodes) || 0} nodes · ${Number(counts.networks) || 0} networks · ${Number(counts.links) || 0} links`
})
const compositionLabel = computed(() => {
  const composition = validation.value?.composition
  if (!composition || typeof composition !== 'object') return ''
  const parts = []
  if (composition.kind) parts.push(`${composition.kind} project`)
  if (composition.definition_id) parts.push(`id ${composition.definition_id}`)
  if (composition.project_revision) parts.push(`project rev ${composition.project_revision}`)
  if (Array.isArray(validation.value?.allocations) && validation.value.allocations.length) {
    parts.push(`${validation.value.allocations.length} allocations`)
  }
  return parts.length ? `Composition: ${parts.join(' · ')}` : ''
})
const allocationWarning = computed(() => {
  const allocations = validation.value?.allocations
  if (!Array.isArray(allocations) || allocations.length === 0) return ''
  return 'EVE-NG exports strip allocation history; save the plan lock output as teralab.lock.yaml to restore exact allocations.'
})
const exportUrl = computed(() => `/api/v2/labs/${encodeURIComponent(props.labId)}/export`)

function reset() {
  uploadGeneration += 1
  if (uploadController.value) {
    try { uploadController.value.abort() } catch {}
  }
  uploadController.value = null
  sessionId.value = ''
  selectedFiles.value = []
  limits.value = null
  uploading.value = false
  completed.value = false
  validating.value = false
  previewing.value = false
  committing.value = false
  resolvedYaml.value = ''
  error.value = ''
  rootCandidates.value = []
  root.value = ''
  validation.value = null
  failedFiles.value = []
  detectedFormat.value = ''
  dragging.value = false
  fileStates.value = {}
  progress.value = { uploadedFiles: 0, totalFiles: 0, loadedBytes: 0, totalBytes: 0 }
  aborted = false
}

watch(() => props.open, async (open) => {
  if (!open) return
  reset()
  await nextTick()
  if (props.initialSingleFile) await handleSingleFile(props.initialSingleFile)
  else if (props.initialFiles.length) await startEntries(props.initialFiles)
}, { immediate: true })

function formatBytes(bytes) {
  return formatProjectBytes(bytes)
}

function relativePath(file) {
  return relativeProjectPath(file)
}

function isArchivePath(path) {
  return isArchiveProjectPath(path)
}

function setFileState(path, patch) {
  const previous = fileStates.value[path] || {}
  fileStates.value = {
    ...fileStates.value,
    [path]: { ...previous, ...patch }
  }
}

function fileProgressPercent(path) {
  const state = fileStates.value[path]
  const total = Number(state?.total) || 0
  const loaded = Number(state?.loaded) || 0
  if (total <= 0) return state?.status === 'done' ? 100 : 0
  return Math.min(100, Math.round((loaded / total) * 100))
}

function refreshProgress() {
  let uploadedFiles = 0
  let loadedBytes = 0
  for (const entry of selectedFiles.value) {
    const state = fileStates.value[entry.path]
    const size = Number(entry.file?.size) || 0
    if (!state) continue
    loadedBytes += Math.min(size, Math.max(0, Number(state.loaded) || 0))
    if (state.status === 'done') uploadedFiles += 1
  }
  progress.value = {
    uploadedFiles,
    totalFiles: selectedFiles.value.length,
    loadedBytes,
    totalBytes: totalBytes.value
  }
}

function chooseFolder() {
  if (busy.value) return
  folderInput.value?.click()
}

async function onFolderChange(event) {
  const files = Array.from(event.target.files || [])
  event.target.value = ''
  if (!files.length || busy.value) return
  if (files.some((file) => isArchivePath(file.name))) {
    error.value = 'Project archives are not accepted; select a folder of regular project files.'
    detectedFormat.value = 'Unsupported archive'
    return
  }
  detectedFormat.value = `Project folder (${files.length} files)`
  await startEntries(files.map((file) => ({ file, path: relativePath(file) })))
}

async function onSingleChange(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file || busy.value) return
  await handleSingleFile(file)
}

function readFileText(file) {
  if (typeof file?.text === 'function') return file.text()
  if (typeof file?.arrayBuffer === 'function') {
    return file.arrayBuffer().then((buffer) => new TextDecoder().decode(buffer))
  }
  return Promise.resolve('')
}

async function handleSingleFile(file) {
  if (!file) return
  const name = file.name || 'lab.yaml'
  const isUnl = /\.unl$/i.test(name)
  if (props.mode === 'replace') {
    error.value = 'Replace source requires a project folder; single lab files are import/apply only.'
    return
  }
  if (isArchivePath(name)) {
    error.value = 'Project archives are not accepted.'
    return
  }
  if (!isUnl && !/\.ya?ml$/i.test(name)) {
    error.value = 'Select a .unl file, a YAML lab file, or a project folder.'
    return
  }
  reset()
  const generation = uploadGeneration
  committing.value = true
  error.value = ''
  try {
    const text = isUnl ? '' : await readFileText(file)
    if (generation !== uploadGeneration) return
    detectedFormat.value = singleLabFileFormatLabel(file, text)
    if (props.mode === 'apply') {
      if (isUnl) {
        throw new Error('Apply requires a YAML file; .unl files are import-only.')
      }
      const response = await api.applyLabYaml(props.labId, {
        yaml: text,
        filename: name,
        revision: Number(props.revision)
      })
      if (generation !== uploadGeneration) return
      const warnings = Array.isArray(response?.meta?.warnings) ? response.meta.warnings : []
      notify('success', warnings.length ? `Project applied with ${warnings.length} warning(s)` : 'Project applied')
      emit('applied', response?.data || null)
      emit('close')
    } else {
      const response = await api.importLab(file)
      if (generation !== uploadGeneration) return
      const warnings = Array.isArray(response?.meta?.warnings) ? response.meta.warnings : []
      notify('success', warnings.length ? `Lab imported with ${warnings.length} warning(s)` : 'Lab imported')
      emit('imported', response)
      emit('close')
    }
  } catch (exception) {
    if (generation !== uploadGeneration) return
    error.value = exception.message
  } finally {
    if (generation === uploadGeneration) committing.value = false
  }
}

async function onDrop(event) {
  dragging.value = false
  if (busy.value) return
  error.value = ''
  const generation = uploadGeneration
  try {
    const dropped = await collectDroppedProjectEntries(event.dataTransfer)
    if (generation !== uploadGeneration) return
    if (!dropped.length) {
      error.value = 'Drop a project folder or project files to upload them.'
      return
    }
    if (dropped.some((entry) => isArchivePath(entry.path))) {
      error.value = 'Project archives are not accepted; select a folder of regular project files.'
      detectedFormat.value = 'Unsupported archive'
      return
    }
    if (dropped.length === 1 && !dropped[0].fromDirectory && !String(dropped[0].path).includes('/')) {
      await handleSingleFile(dropped[0].file)
      return
    }
    await startEntries(dropped)
  } catch (exception) {
    if (generation !== uploadGeneration) return
    error.value = exception.message || 'Could not read the dropped files.'
  }
}

async function startEntries(entries) {
  reset()
  const generation = uploadGeneration
  const files = []
  for (const entry of entries) {
    const file = entry.file || entry
    const path = entry.path || relativePath(file)
    if (!file || typeof file.size !== 'number') continue
    if (!path) {
      error.value = 'A project file path could not be determined.'
      return
    }
    if (isArchivePath(path)) {
      error.value = 'Project archives are not accepted; select a folder of regular project files.'
      detectedFormat.value = 'Unsupported archive'
      return
    }
    files.push({ file, path })
  }
  if (!files.length) return
  selectedFiles.value = files
  fileStates.value = Object.fromEntries(files.map((entry) => [entry.path, {
    status: 'pending',
    loaded: 0,
    total: entry.file.size,
    error: ''
  }]))
  progress.value = {
    uploadedFiles: 0,
    totalFiles: files.length,
    loadedBytes: 0,
    totalBytes: files.reduce((sum, entry) => sum + entry.file.size, 0)
  }
  detectedFormat.value = `Project folder (${files.length} files)`
  uploading.value = true
  error.value = ''
  uploadController.value = typeof AbortController === 'function' ? new AbortController() : null
  try {
    const session = (await api.createProjectUpload())?.data || {}
    if (generation !== uploadGeneration) {
      const orphanId = String(session.id || '')
      if (orphanId) {
        try { await api.abortProjectUpload(orphanId) } catch {}
      }
      return
    }
    sessionId.value = String(session.id || '')
    limits.value = session.limits || null
    if (!sessionId.value) throw new Error('The API did not return an upload session id.')
    await uploadEntries(files, false)
  } catch (exception) {
    if (generation !== uploadGeneration) return
    uploading.value = false
    error.value = exception.message
  }
}

async function uploadEntries(entries, isRetry) {
  if (!sessionId.value) return
  const generation = uploadGeneration
  const activeSessionId = sessionId.value
  const current = () => generation === uploadGeneration && activeSessionId === sessionId.value
  uploading.value = true
  error.value = ''
  if (!isRetry) {
    failedFiles.value = []
    for (const entry of selectedFiles.value) {
      setFileState(entry.path, { status: 'pending', loaded: 0, total: entry.file.size, error: '' })
    }
  } else {
    failedFiles.value = []
    for (const entry of entries) {
      setFileState(entry.path, { status: 'pending', loaded: 0, total: entry.file.size, error: '' })
    }
  }
  refreshProgress()
  if (!uploadController.value && typeof AbortController === 'function') {
    uploadController.value = new AbortController()
  }
  const controller = uploadController.value
  const failures = await uploadProjectEntries({
    entries,
    concurrency: PROJECT_UPLOAD_CONCURRENCY,
    signal: controller?.signal,
    isAborted: () => aborted || !current(),
    onState: (path, state) => {
      if (aborted || !current()) return
      setFileState(path, state)
      refreshProgress()
    },
    uploadFile: (entry, onProgress) => api.uploadProjectFile(
      activeSessionId,
      entry.path,
      entry.file,
      onProgress,
      controller?.signal
    )
  })
  if (aborted || !current()) return
  failedFiles.value = failures.map(({ entry, error: failure }) => ({
    ...entry,
    error: failure?.message || 'Upload failed'
  }))
  refreshProgress()
  if (failedFiles.value.length) {
    uploading.value = false
    error.value = `${failedFiles.value.length} file(s) failed to upload. Retry or abort.`
    return
  }
  await completeUpload(generation, activeSessionId)
}

async function completeUpload(generation, activeSessionId) {
  const current = () => generation === uploadGeneration && activeSessionId === sessionId.value
  try {
    const response = await api.completeProjectUpload(activeSessionId)
    if (!current()) return
    const data = response?.data || {}
    completed.value = true
    rootCandidates.value = Array.isArray(data.rootCandidates)
      ? data.rootCandidates.map(String)
      : []
    limits.value = data.limits || limits.value
    root.value = rootCandidates.value.length === 1 ? rootCandidates.value[0] : ''
    progress.value.uploadedFiles = selectedFiles.value.length
    progress.value.loadedBytes = totalBytes.value
    detectedFormat.value = `${COMPOSED_YAML_FORMAT_LABEL} project`
    validation.value = null
    uploading.value = false
  } catch (exception) {
    if (!current()) return
    uploading.value = false
    error.value = exception.message
  }
}

async function retryFailed() {
  if (!failedFiles.value.length || busy.value) return
  const entries = failedFiles.value.map(({ file, path }) => ({ file, path }))
  await uploadEntries(entries, true)
}

function onRootChange() {
  validation.value = null
}

async function validateProject() {
  if (!canValidate.value) return
  const generation = uploadGeneration
  const activeSessionId = sessionId.value
  const current = () => generation === uploadGeneration && activeSessionId === sessionId.value
  validating.value = true
  error.value = ''
  validation.value = null
  resolvedYaml.value = ''
  try {
    const payload = { uploadId: activeSessionId }
    if (root.value) payload.root = root.value
    const response = await api.planProject(payload)
    if (!current()) return
    const data = response?.data || {}
    validation.value = {
      valid: data.valid === true,
      diagnostics: Array.isArray(data.diagnostics) ? data.diagnostics : [],
      counts: data.counts && typeof data.counts === 'object' ? data.counts : null,
      composition: data.composition && typeof data.composition === 'object' ? data.composition : null,
      allocations: Array.isArray(data.allocations) ? data.allocations : []
    }
    if (data.valid === true) {
      const kind = validation.value.composition?.kind
      detectedFormat.value = kind
        ? `${COMPOSED_YAML_FORMAT_LABEL} ${kind} project`
        : `${COMPOSED_YAML_FORMAT_LABEL} project`
    }
  } catch (exception) {
    if (!current()) return
    error.value = exception.message
    validation.value = null
  } finally {
    if (current()) validating.value = false
  }
}

async function previewResolved() {
  if (previewing.value || busy.value) return
  const generation = uploadGeneration
  const activeSessionId = sessionId.value
  const current = () => generation === uploadGeneration && activeSessionId === sessionId.value
  previewing.value = true
  error.value = ''
  try {
    const payload = { uploadId: activeSessionId, includeResolved: true }
    if (root.value) payload.root = root.value
    const response = await api.planProject(payload)
    if (!current()) return
    const data = response?.data || {}
    resolvedYaml.value = typeof data?.resolved?.yaml === 'string' ? data.resolved.yaml : ''
    if (data.valid === false) {
      validation.value = {
        ...(validation.value || {}),
        valid: false,
        diagnostics: Array.isArray(data.diagnostics) ? data.diagnostics : []
      }
    }
  } catch (exception) {
    if (!current()) return
    error.value = exception.message
  } finally {
    if (current()) previewing.value = false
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

async function commitProject() {
  if (!canCommit.value) return
  const generation = uploadGeneration
  const activeSessionId = sessionId.value
  const current = () => generation === uploadGeneration && activeSessionId === sessionId.value
  committing.value = true
  error.value = ''
  try {
    if (props.mode === 'apply') {
      const payload = {
        uploadId: activeSessionId,
        revision: Number(props.revision)
      }
      if (root.value) payload.root = root.value
      const response = await api.applyLabProject(props.labId, payload)
      if (!current()) return
      const warnings = Array.isArray(response?.meta?.warnings) ? response.meta.warnings : []
      notify('success', warnings.length ? `Project applied with ${warnings.length} warning(s)` : 'Project applied')
      emit('applied', response?.data || null)
    } else if (props.mode === 'replace') {
      const payload = {
        uploadId: activeSessionId,
        projectRevision: Number(props.projectRevision)
      }
      if (root.value) payload.root = root.value
      const response = await api.replaceLabProject(props.labId, payload)
      if (!current()) return
      notify('success', 'Project source replaced')
      emit('replaced', response?.data || null)
    } else {
      const response = await api.importProjectUpload(activeSessionId, root.value || undefined)
      if (!current()) return
      const warnings = Array.isArray(response?.meta?.warnings) ? response.meta.warnings : []
      notify('success', warnings.length ? `Project imported with ${warnings.length} warning(s)` : 'Project imported')
      emit('imported', response)
    }
    emit('close')
  } catch (exception) {
    if (!current()) return
    error.value = exception.message
  } finally {
    if (current()) committing.value = false
  }
}

async function abort() {
  if (committing.value) return
  const id = sessionId.value
  aborted = true
  reset()
  error.value = 'Project upload aborted.'
  if (!id) return
  try {
    await api.abortProjectUpload(id)
  } catch {}
}

async function close() {
  if (busy.value) return
  const id = sessionId.value
  reset()
  emit('close')
  if (!id) return
  try {
    await api.abortProjectUpload(id)
  } catch {}
}

function diagnosticLocation(diagnostic) {
  const parts = []
  if (diagnostic.sourceFile) parts.push(diagnostic.sourceFile)
  if (diagnostic.fieldPath) parts.push(diagnostic.fieldPath)
  let text = parts.join(':')
  if (diagnostic.line) text += `:${diagnostic.line}`
  return text
}
</script>

<style scoped>
.project-resolved-preview pre { max-height: 240px; overflow: auto; padding: 8px; border: 1px solid var(--line); border-radius: 4px; background: var(--bg-deep); font: 11px/1.4 var(--mono); }
.project-resolved-actions { gap: 6px; flex-wrap: wrap; margin-top: 6px; }
.project-import.dragging { outline: 2px dashed var(--cyan); outline-offset: -4px; }
.project-file-progress { color: var(--cyan); font-variant-numeric: tabular-nums; }
.project-file-done { color: var(--ok); }
</style>
