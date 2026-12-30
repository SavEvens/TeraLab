// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

let csrfToken = ''
let csrfRefreshHandler = null
let csrfRefreshPromise = null
let unauthorizedHandler = null

const CSRF_ERROR_MESSAGE = 'Invalid CSRF token.'

// Authentication entry points and the unauthenticated bootstrap must keep their
// failures local; a 401 from them is an expected credential/session probe, not
// an expired session in an authenticated page.
const UNAUTHORIZED_EXEMPT_PATHS = new Set(['/auth/login', '/auth/guest', '/auth/me', '/setup'])

export class ApiError extends Error {
  constructor(status, message, details = {}, requestId = '', rawMessage = message) {
    super(message)
    this.status = status
    this.details = details
    this.requestId = requestId
    this.rawMessage = rawMessage
  }
}

export function setCsrfRefreshHandler(handler) {
  csrfRefreshHandler = typeof handler === 'function' ? handler : null
}

export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = typeof handler === 'function' ? handler : null
}

function isCsrfRejection(exception) {
  return exception?.status === 403 && (exception.rawMessage ?? exception.message) === CSRF_ERROR_MESSAGE
}

// One refresh at a time. Concurrent stale requests join the same handler call;
// the in-flight promise is cleared on success and on failure so a later
// rotation can refresh again.
function refreshCsrfToken() {
  if (!csrfRefreshHandler) return Promise.resolve('')
  if (!csrfRefreshPromise) {
    csrfRefreshPromise = Promise.resolve()
      .then(() => csrfRefreshHandler())
      .finally(() => { csrfRefreshPromise = null })
  }
  return csrfRefreshPromise
}

function notifyUnauthorized(path, status) {
  if (status !== 401 || !unauthorizedHandler || UNAUTHORIZED_EXEMPT_PATHS.has(path)) return
  try {
    unauthorizedHandler()
  } catch {}
}

function errorFromResponse(status, text) {
  let error = null
  try { error = text ? JSON.parse(text) : null } catch {}
  const requestId = typeof error?.request_id === 'string' ? error.request_id : ''
  const rawMessage = error?.message || `HTTP ${status}`
  return new ApiError(
    status,
    requestId ? `${rawMessage} (request ${requestId.slice(0, 8)})` : rawMessage,
    error?.details || {},
    requestId,
    rawMessage
  )
}

function uploadAttempt(form, token, onProgress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', '/api/v2/images')
    xhr.withCredentials = true
    if (token) xhr.setRequestHeader('X-CSRF-Token', token)
    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable) onProgress(Math.round((event.loaded / event.total) * 100))
    }
    xhr.onerror = () => reject(new ApiError(0, 'Network error during upload'))
    xhr.onload = () => {
      let data = null
      try { data = xhr.responseText ? JSON.parse(xhr.responseText) : null } catch {}
      if (xhr.status >= 200 && xhr.status < 300) {
        onProgress(100)
        resolve(data)
        return
      }
      reject(errorFromResponse(xhr.status, xhr.responseText))
    }
    xhr.send(form)
  })
}

export async function uploadImageWithProgress(form, onProgress) {
  let token = csrfToken
  for (let attempt = 0; attempt < 2; attempt += 1) {
    try {
      return await uploadAttempt(form, token, onProgress)
    } catch (exception) {
      if (attempt > 0 || !isCsrfRejection(exception)) {
        // An upload can be the request that discovers an expired session. A
        // first-attempt 401 is final (no CSRF refresh/replay) and must enter the
        // same login recovery as any other API 401.
        notifyUnauthorized('/images', exception.status)
        throw exception
      }
      let refreshed = ''
      try {
        refreshed = await refreshCsrfToken()
      } catch {
        throw exception
      }
      if (!refreshed) throw exception
      token = refreshed
    }
  }
}

async function sha256Hex(file) {
  try {
    if (!globalThis.crypto?.subtle || typeof file.arrayBuffer !== 'function') return ''
    const digest = await globalThis.crypto.subtle.digest('SHA-256', await file.arrayBuffer())
    return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('')
  } catch {
    return ''
  }
}

function uploadProjectAttempt(id, filePath, file, token, sha, onProgress, signal) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('PUT', `/api/v2/project-uploads/${encodeURIComponent(id)}/files?path=${encodeURIComponent(filePath)}`)
    xhr.withCredentials = true
    xhr.setRequestHeader('Accept', 'application/json')
    xhr.setRequestHeader('Content-Type', 'application/octet-stream')
    if (token) xhr.setRequestHeader('X-CSRF-Token', token)
    if (sha) xhr.setRequestHeader('X-Content-SHA256', sha)
    if (xhr.upload) {
      xhr.upload.onprogress = (event) => {
        if (typeof onProgress === 'function') {
          onProgress({ loaded: event.loaded, total: event.lengthComputable ? event.total : file.size })
        }
      }
    }
    let abortHandler = null
    const cleanup = () => {
      if (abortHandler && signal) signal.removeEventListener('abort', abortHandler)
      abortHandler = null
    }
    if (signal) {
      if (signal.aborted) {
        reject(new ApiError(0, 'Project upload aborted'))
        return
      }
      abortHandler = () => xhr.abort()
      signal.addEventListener('abort', abortHandler, { once: true })
    }
    const fail = (error) => {
      cleanup()
      reject(error)
    }
    xhr.onerror = () => fail(new ApiError(0, 'Network error during project file upload'))
    xhr.onabort = () => fail(new ApiError(0, 'Project upload aborted'))
    xhr.onload = () => {
      cleanup()
      let data = null
      try { data = xhr.responseText ? JSON.parse(xhr.responseText) : null } catch {}
      if (xhr.status >= 200 && xhr.status < 300) {
        if (typeof onProgress === 'function') onProgress({ loaded: file.size, total: file.size })
        resolve(data)
        return
      }
      reject(errorFromResponse(xhr.status, xhr.responseText))
    }
    xhr.send(file)
  })
}

async function uploadProjectFile(id, filePath, file, onProgress, signal) {
  const sha = await sha256Hex(file)
  let token = csrfToken
  for (let attempt = 0; attempt < 2; attempt += 1) {
    if (signal?.aborted) throw new ApiError(0, 'Project upload aborted')
    try {
      return await uploadProjectAttempt(id, filePath, file, token, sha, onProgress, signal)
    } catch (exception) {
      if (signal?.aborted) throw exception
      if (attempt > 0 || !isCsrfRejection(exception)) {
        notifyUnauthorized('/project-uploads', exception.status)
        throw exception
      }
      let refreshed = ''
      try {
        refreshed = await refreshCsrfToken()
      } catch {
        throw exception
      }
      if (!refreshed) throw exception
      token = refreshed
    }
  }
}

export function setCsrf(token) {
  csrfToken = token || ''
}

function preparePayload(body, extraHeaders) {
  const headers = { Accept: 'application/json', ...(extraHeaders || {}) }
  const token = csrfToken
  if (token) headers['X-CSRF-Token'] = token
  let payload = body
  if (body !== undefined && !(body instanceof FormData)) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  return { headers, payload }
}

async function performRequest(path, { method, raw }, prepared, token) {
  // Build a fresh header object per attempt: a caller-owned `headers` object
  // must never be mutated by the refresh/replay path.
  const headers = { ...prepared.headers }
  if (token) headers['X-CSRF-Token'] = token
  else delete headers['X-CSRF-Token']
  const response = await fetch(`/api/v2${path}`, {
    method,
    credentials: 'same-origin',
    headers,
    body: prepared.payload
  })
  const text = await response.text()
  if (!response.ok) {
    return { ok: false, status: response.status, error: errorFromResponse(response.status, text) }
  }
  if (raw) return { ok: true, text }
  try {
    return { ok: true, data: text ? JSON.parse(text) : null }
  } catch {
    throw new ApiError(response.status, 'Invalid server response')
  }
}

async function request(path, { method = 'GET', body, raw = false, headers: extraHeaders } = {}) {
  const prepared = preparePayload(body, extraHeaders)
  let token = csrfToken
  for (let attempt = 0; attempt < 2; attempt += 1) {
    const outcome = await performRequest(path, { method, raw }, prepared, token)
    if (outcome.ok) return outcome.text ?? outcome.data
    notifyUnauthorized(path, outcome.status)
    if (attempt === 0 && isCsrfRejection(outcome.error)) {
      let refreshed = ''
      try {
        refreshed = await refreshCsrfToken()
      } catch {
        throw outcome.error
      }
      if (!refreshed) throw outcome.error
      token = refreshed
      continue
    }
    throw outcome.error
  }
}

export const api = {
  health: () => request('/health'),
  version: () => request('/version'),
  // The operator token is sent in the header the API treats as authoritative
  // and repeated in the JSON body so either accepted contract works. It is
  // never persisted by the client.
  setup: (payload, setupToken = '') => request('/setup', {
    method: 'POST',
    body: setupToken ? { ...payload, setup_token: setupToken } : payload,
    headers: setupToken ? { 'X-TeraLab-Setup-Token': setupToken } : {}
  }),
  login: (payload) => request('/auth/login', { method: 'POST', body: payload }),
  guest: (payload) => request('/auth/guest', { method: 'POST', body: payload }),
  logout: () => request('/auth/logout', { method: 'POST' }),
  me: () => request('/auth/me'),
  changePassword: (payload) => request('/auth/password', { method: 'POST', body: payload }),
  users: () => request('/users'),
  createUser: (payload) => request('/users', { method: 'POST', body: payload }),
  updateUser: (id, payload) => request(`/users/${encodeURIComponent(id)}`, { method: 'PATCH', body: payload }),
  resetUserPassword: (id, payload) => request(`/users/${encodeURIComponent(id)}/password`, { method: 'POST', body: payload }),
  revokeUserSessions: (id) => request(`/users/${encodeURIComponent(id)}/sessions/revoke`, { method: 'POST' }),
  deleteUser: (id, payload) => request(`/users/${encodeURIComponent(id)}`, { method: 'DELETE', body: payload }),
  labs: () => request('/labs'),
  lab: (id) => request(`/labs/${encodeURIComponent(id)}`),
  createLab: (payload) => request('/labs', { method: 'POST', body: payload }),
  saveLab: (id, payload) => request(`/labs/${encodeURIComponent(id)}`, { method: 'PUT', body: payload }),
  deleteLab: (id) => request(`/labs/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  duplicateLab: (id) => request(`/labs/${encodeURIComponent(id)}/duplicate`, { method: 'POST' }),
  moveLab: (id, folder) => request(`/labs/${encodeURIComponent(id)}/move`, { method: 'POST', body: { folder } }),
  importLab: (file) => {
    const form = new FormData()
    form.append('file', file)
    return request('/labs/import', { method: 'POST', body: form })
  },
  createProjectUpload: () => request('/project-uploads', { method: 'POST' }),
  projectUpload: (id) => request(`/project-uploads/${encodeURIComponent(id)}`),
  uploadProjectFile: (id, filePath, file, onProgress, signal) => uploadProjectFile(id, filePath, file, onProgress, signal),
  completeProjectUpload: (id) => request(`/project-uploads/${encodeURIComponent(id)}/complete`, { method: 'POST' }),
  abortProjectUpload: (id) => request(`/project-uploads/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  planProject: (payload) => request('/projects/plan', { method: 'POST', body: payload }),
  importProjectUpload: (uploadId, root) => request('/labs/import', {
    method: 'POST',
    body: root ? { uploadId, root } : { uploadId }
  }),
  applyLabProject: (id, payload) => request(`/labs/${encodeURIComponent(id)}/apply`, { method: 'POST', body: payload }),
  labProject: (id) => request(`/labs/${encodeURIComponent(id)}/project`),
  labProjectFile: (id, path) => request(`/labs/${encodeURIComponent(id)}/project/files?path=${encodeURIComponent(path)}`),
  saveLabProjectFile: (id, path, payload) => request(
    `/labs/${encodeURIComponent(id)}/project/files?path=${encodeURIComponent(path)}`,
    { method: 'PUT', body: payload }
  ),
  deleteLabProjectFile: (id, path, projectRevision) => request(
    `/labs/${encodeURIComponent(id)}/project/files?path=${encodeURIComponent(path)}&projectRevision=${encodeURIComponent(projectRevision)}`,
    { method: 'DELETE', body: { projectRevision } }
  ),
  replaceLabProject: (id, payload) => request(`/labs/${encodeURIComponent(id)}/project/replace`, { method: 'POST', body: payload }),
  labComposition: (id) => request(`/labs/${encodeURIComponent(id)}/composition`),
  validateLabYaml: (payload) => request('/labs/validate', { method: 'POST', body: payload }),
  applyLabYaml: (id, payload) => request(`/labs/${encodeURIComponent(id)}/apply`, { method: 'POST', body: payload }),
  exportLab: (id) => request(`/labs/${encodeURIComponent(id)}/export`, { raw: true }),
  startLab: (id) => request(`/labs/${encodeURIComponent(id)}/start`, { method: 'POST' }),
  stopLab: (id) => request(`/labs/${encodeURIComponent(id)}/stop`, { method: 'POST' }),
  wipeLab: (id) => request(`/labs/${encodeURIComponent(id)}/wipe`, { method: 'POST' }),
  labNodes: (id) => request(`/labs/${encodeURIComponent(id)}/nodes`),
  labNodeStart: (id, node) => request(`/labs/${encodeURIComponent(id)}/nodes/${encodeURIComponent(node)}/start`, { method: 'POST' }),
  labNodeStop: (id, node) => request(`/labs/${encodeURIComponent(id)}/nodes/${encodeURIComponent(node)}/stop`, { method: 'POST' }),
  labNodeWipe: (id, node) => request(`/labs/${encodeURIComponent(id)}/nodes/${encodeURIComponent(node)}/wipe`, { method: 'POST' }),
  labNodeConsole: (id, node) => request(`/labs/${encodeURIComponent(id)}/nodes/${encodeURIComponent(node)}/console`, { method: 'POST' }),
  // Capture creation/stop use the same authenticated, CSRF-replaying request
  // path as consoles. The capability returned here is sent only as a WebSocket
  // subprotocol (or, for desktop delivery, handed to the loopback helper in a
  // JSON body); it is never part of a URL.
  createCapture: (labId, nodeId, index, options = {}, delivery = {}) => request(
    `/labs/${encodeURIComponent(labId)}/nodes/${encodeURIComponent(nodeId)}/interfaces/${encodeURIComponent(index)}/captures`,
    { method: 'POST', body: { ...options, ...delivery } }
  ),
  deleteCapture: (labId, nodeId, index, captureId) => request(
    `/labs/${encodeURIComponent(labId)}/nodes/${encodeURIComponent(nodeId)}/interfaces/${encodeURIComponent(index)}/captures/${encodeURIComponent(captureId)}`,
    { method: 'DELETE' }
  ),
  snapshots: (id) => request(`/labs/${encodeURIComponent(id)}/snapshots`),
  createSnapshot: (id, name) => request(`/labs/${encodeURIComponent(id)}/snapshots`, { method: 'POST', body: { name } }),
  restoreSnapshot: (id, snapshot) => request(`/labs/${encodeURIComponent(id)}/snapshots/${encodeURIComponent(snapshot)}/restore`, { method: 'POST' }),
  deleteSnapshot: (id, snapshot) => request(`/labs/${encodeURIComponent(id)}/snapshots/${encodeURIComponent(snapshot)}`, { method: 'DELETE' }),
  host: () => request('/system/host'),
  settings: () => request('/system/settings'),
  saveSettings: (payload) => request('/system/settings', { method: 'PUT', body: payload }),
  demoStatus: () => request('/system/demo/status'),
  demoSweep: () => request('/system/demo/sweep', { method: 'POST' }),
  maintenance: () => request('/system/maintenance', { method: 'POST' }),
  logs: (source) => request(`/system/logs?source=${encodeURIComponent(source)}`),
  tokens: () => request('/system/tokens'),
  createToken: (payload) => request('/system/tokens', { method: 'POST', body: payload }),
  revokeToken: (id) => request(`/system/tokens/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  aiSettings: () => request('/ai/settings'),
  saveAiSettings: (payload) => request('/ai/settings', { method: 'PUT', body: payload }),
  setAiEnabled: (enabled) => request('/ai/enabled', { method: 'PUT', body: { enabled } }),
  aiTest: (payload) => request('/ai/test', { method: 'POST', body: payload }),
  createAiProvider: (payload) => request('/ai/providers', { method: 'POST', body: payload }),
  deleteAiProvider: (id) => request(`/ai/providers/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  discoverAiModels: (payload) => request('/ai/models', { method: 'POST', body: payload }),
  aiAssistant: (labId, payload) => request(`/labs/${encodeURIComponent(labId)}/ai/assistant`, { method: 'POST', body: payload }),
  aiContext: (labId, payload) => request(`/labs/${encodeURIComponent(labId)}/ai/context`, { method: 'POST', body: payload }),
  aiGenerateChat: (payload) => request('/ai/generate/chat', { method: 'POST', body: payload }),
  aiGenerateProposal: (id) => request(`/ai/generate/proposals/${encodeURIComponent(id)}`),
  aiGenerateFile: (id, path) => request(`/ai/generate/proposals/${encodeURIComponent(id)}/files?path=${encodeURIComponent(path)}`),
  aiGenerateRevise: (id, payload) => request(`/ai/generate/proposals/${encodeURIComponent(id)}/revise`, { method: 'POST', body: payload }),
  aiGenerateImport: (id, payload) => request(`/ai/generate/proposals/${encodeURIComponent(id)}/import`, { method: 'POST', body: payload }),
  aiGenerateDiscard: (id) => request(`/ai/generate/proposals/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  aiFaultOptions: (labId) => request(`/labs/${encodeURIComponent(labId)}/ai/faults/options`),
  aiFaultPreview: (labId, payload) => request(`/labs/${encodeURIComponent(labId)}/ai/faults/preview`, { method: 'POST', body: payload }),
  aiFaultProposal: (id) => request(`/ai/faults/proposals/${encodeURIComponent(id)}`),
  aiFaultReveal: (id) => request(`/ai/faults/proposals/${encodeURIComponent(id)}/reveal`, { method: 'POST' }),
  aiFaultFile: (id, path) => request(`/ai/faults/proposals/${encodeURIComponent(id)}/files?path=${encodeURIComponent(path)}`),
  aiFaultImport: (id, payload) => request(`/ai/faults/proposals/${encodeURIComponent(id)}/import`, { method: 'POST', body: payload }),
  aiFaultDiscard: (id) => request(`/ai/faults/proposals/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  restoreBackup: (file) => {
    const form = new FormData()
    form.append('file', file)
    return request('/system/restore', { method: 'POST', body: form })
  },
  trash: () => request('/labs/trash'),
  restoreLab: (id) => request(`/labs/${encodeURIComponent(id)}/restore`, { method: 'POST' }),
  purgeLab: (id) => request(`/labs/trash/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  templates: () => request('/templates'),
  template: (id) => request(`/templates/${encodeURIComponent(id)}`),
  saveTemplate: (id, yaml) => request(`/templates/${encodeURIComponent(id)}`, { method: 'PUT', body: { yaml } }),
  deleteTemplate: (id) => request(`/templates/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  exportTemplate: (id) => request(`/templates/${encodeURIComponent(id)}/export`, { raw: true }),
  importTemplate: (file) => {
    const form = new FormData()
    form.append('file', file)
    return request('/templates/import', { method: 'POST', body: form })
  },
  duplicateTemplate: (id) => request(`/templates/${encodeURIComponent(id)}/duplicate`, { method: 'POST' }),
  images: () => request('/images'),
  dockerImages: () => request('/docker/images'),
  importLegacyImages: (payload) => request('/images/import', { method: 'POST', body: payload }),
  uploadImage: (form) => request('/images', { method: 'POST', body: form }),
  deleteImage: (id) => request(`/images/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  renameImage: (id, name) => request(`/images/${encodeURIComponent(id)}`, { method: 'PATCH', body: { name } }),
  setImageReference: (id, reference) => request(`/images/${encodeURIComponent(id)}`, { method: 'PATCH', body: { reference } }),
  mapImageTemplate: (id, template) => request(`/images/${encodeURIComponent(id)}/template`, { method: 'PUT', body: { template } }),
  engines: () => request('/engines'),
  job: (id) => request(`/jobs/${encodeURIComponent(id)}`)
}

export function wsUrl(path) {
  const protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
  if (/^wss?:\/\//.test(path)) return path
  return `${protocol}//${window.location.host}${path}`
}

// Console capabilities travel in the WebSocket subprotocol handshake, never in
// the URL: query strings are written to Apache and agent access logs, while
// the Sec-WebSocket-Protocol header is not. The agent accepts
// `teralab.console.<token>` and rejects a query token.
export const CONSOLE_PROTOCOL_PREFIX = 'teralab.console.'
// A WebSocket subprotocol must be an HTTP token (RFC 6455 / RFC 7230). The
// agent issues hex capabilities; anything else is refused here so a malformed
// value cannot throw inside the WebSocket constructor.
const CONSOLE_TOKEN_PATTERN = /^[!#$%&'*+\-.^_`|~0-9A-Za-z]+$/
const CONSOLE_TOKEN_QUERY = /^(?:access_?|auth_?)?token$/i

export function consoleSubprotocol(token) {
  if (typeof token !== 'string' || token === '' || !CONSOLE_TOKEN_PATTERN.test(token)) return ''
  return `${CONSOLE_PROTOCOL_PREFIX}${token}`
}

// Defensive fallback for an older API that still embeds the capability in
// `ws_path`: drop token query parameters before the path reaches a URL.
export function consoleWsPath(path) {
  if (typeof path !== 'string' || path === '') return ''
  try {
    const base = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    const url = new URL(path, base)
    for (const key of [...url.searchParams.keys()]) {
      if (CONSOLE_TOKEN_QUERY.test(key)) url.searchParams.delete(key)
    }
    if (/^wss?:\/\//i.test(path)) return url.toString()
    return `${url.pathname}${url.search}${url.hash}`
  } catch {
    return path
  }
}

// Capture capabilities travel in Sec-WebSocket-Protocol exactly like console
// capabilities. The same HTTP-token validation prevents a malformed capability
// from throwing inside the WebSocket constructor.
export const CAPTURE_PROTOCOL_PREFIX = 'teralab.capture.'

export function captureSubprotocol(token) {
  if (typeof token !== 'string' || token === '' || !CONSOLE_TOKEN_PATTERN.test(token)) return ''
  return `${CAPTURE_PROTOCOL_PREFIX}${token}`
}

// A server that still put a capability in `ws_path` must not leak it into a
// connection URL. Keep the same defensive stripping as the console helper.
export function captureWsPath(path) {
  if (typeof path !== 'string' || path === '') return ''
  try {
    const base = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    const url = new URL(path, base)
    for (const key of [...url.searchParams.keys()]) {
      if (CONSOLE_TOKEN_QUERY.test(key)) url.searchParams.delete(key)
    }
    if (/^wss?:\/\//i.test(path)) return url.toString()
    return `${url.pathname}${url.search}${url.hash}`
  } catch {
    return path
  }
}
