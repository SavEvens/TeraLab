// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import http from 'node:http'
import { createHash } from 'node:crypto'
import { WebSocketServer } from 'ws'
import { captureEnd, captureError, captureEvents, capturePcapng } from './mock-capture.mjs'

const csrf = 'csrf-token'

function send(response, status, payload, headers = {}) {
  response.writeHead(status, { 'Content-Type': 'application/json', ...headers })
  response.end(payload === undefined ? '' : JSON.stringify(payload))
}

function body(request) {
  return new Promise((resolve) => {
    let data = ''
    request.on('data', (chunk) => { data += chunk })
    request.on('end', () => {
      try { resolve(data ? JSON.parse(data) : {}) } catch { resolve({}) }
    })
  })
}

// Multipart imports are detected from the raw request so the mock can mirror
// the API's extension-then-content routing without a parser dependency.
function rawBody(request) {
  return new Promise((resolve) => {
    let data = ''
    request.on('data', (chunk) => { data += chunk })
    request.on('end', () => resolve(data))
  })
}

const YAML_SOURCE = `schema: 1
name: YAML Source Lab
nodes:
  R1:
    template: iol
  R2:
    template: iol
networks:
  lan-a: {}
links:
  - [R1.e0/0, R2.e0/0]
`

function yamlName(text) {
  const match = /(?:^|\r?\n)name:\s*([^\r\n]+)/.exec(text)
  return match ? match[1].trim().replace(/^["']|["']$/g, '') : ''
}

// Two-space keys are the node/network identities in the published format;
// four-space keys are node fields. Enough to report the same counts as the
// real validator for the generic documents used by the e2e suite.
function yamlCounts(text) {
  const nodes = new Set()
  const networks = new Set()
  let links = 0
  let section = ''
  for (const line of text.split(/\r?\n/)) {
    const top = /^([A-Za-z0-9_.-]+):/.exec(line)
    if (top) {
      section = top[1]
      continue
    }
    if (section === 'nodes') {
      const match = /^  ([A-Za-z0-9_.-]+):/.exec(line)
      if (match) nodes.add(match[1])
    } else if (section === 'networks') {
      const match = /^  ([A-Za-z0-9_.-]+):/.exec(line)
      if (match) networks.add(match[1])
    } else if (section === 'links' && /^  -/.test(line)) {
      links += 1
    }
  }
  return { nodes: nodes.size, networks: networks.size, links }
}

function yamlWarnings(text) {
  if (!/(?:^|\r?\n)\s*image:\s*/m.test(text)) return []
  return [{ type: 'image_unmapped', node: 'R1', message: 'image "base.qcow2" is not mapped to a stored image.' }]
}

const COMPOSED_SOURCE_FILES = {
  'lab.yaml': 'apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: composed\n  name: Composed Workspace Lab\ntopology:\n  source: ./topologies/root.yaml\n',
  'topologies/root.yaml': 'apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ndevices:\n  - id: R1\n    template: vpcs\n',
  'devices/r1.yaml': 'apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1, name: R1}\ntemplate: vpcs\n'
}

function sha256Hex(value) {
  return createHash('sha256').update(String(value)).digest('hex')
}

function composedManifestHash(root, files) {
  const entries = [...files.entries()]
    .sort(([left], [right]) => left.localeCompare(right))
    .map(([path, contents]) => ({ path, sha256: sha256Hex(contents), bytes: Buffer.byteLength(contents) }))
  return sha256Hex(JSON.stringify({ root, files: entries }))
}

function labListRow(entry) {
  const extensions = entry.extensions && typeof entry.extensions === 'object' ? entry.extensions : {}
  const composed = Boolean(extensions.compose)
  const yamlKind = entry.yaml_kind || (composed ? 'composed' : (extensions.source?.kind === 'yaml' ? 'simple' : null))
  const { node_list: _nodeList, network_list: _networkList, extensions: _extensions, ...rest } = entry
  return { ...rest, yaml_kind: yamlKind, composed, node_list: undefined, network_list: undefined }
}

function buildFileTree(files) {
  const root = []
  for (const [path, contents] of [...files.entries()].sort(([left], [right]) => left.localeCompare(right))) {
    const segments = path.split('/')
    let cursor = root
    segments.forEach((segment, index) => {
      const last = index === segments.length - 1
      let node = cursor.find((entry) => entry.name === segment)
      if (!node) {
        node = last
          ? { name: segment, path, type: 'file', sha256: sha256Hex(contents), bytes: Buffer.byteLength(contents), children: [] }
          : { name: segment, path: segments.slice(0, index + 1).join('/'), type: 'directory', children: [] }
        cursor.push(node)
      }
      if (!last) cursor = node.children
    })
  }
  const sortNodes = (nodes) => {
    nodes.sort((left, right) => {
      if (left.type !== right.type) return left.type === 'directory' ? -1 : 1
      return left.name.localeCompare(right.name)
    })
    for (const node of nodes) if (node.type === 'directory') sortNodes(node.children)
    return nodes
  }
  return sortNodes(root)
}

// Mirrors NodeResourcePolicy: omitted/null RAM defaults to 512; integer values
// and trimmed integer-form strings (optional +/- sign, e.g. " 64 ", "+64") are
// accepted. Booleans, fractions, empty/non-integer text, explicit zero,
// negatives and over-max values are rejected with the full 422 envelope.
function ramViolation(nodes) {
  for (const node of Array.isArray(nodes) ? nodes : []) {
    const type = String(node.type ?? '').trim().toLowerCase()
    if (['text', 'picture'].includes(type)) continue
    if (node.ram === undefined || node.ram === null) continue
    const id = String(node.id ?? '')
    const max = type === 'dynamips' ? 8192 : 131072
    const details = { field: 'ram', node: id, min: 64, max, default: 512 }
    const nonInteger = {
      message: `Node "${id}" ram must be an integer number of MiB.`,
      details
    }
    let value
    if (typeof node.ram === 'string') {
      const text = node.ram.trim()
      if (text === '' || !/^[+-]?[0-9]+$/.test(text)) return nonInteger
      value = Number(text)
    } else if (typeof node.ram === 'number') {
      if (!Number.isInteger(node.ram)) return nonInteger
      value = node.ram
    } else {
      // PHP booleans and other non-int/non-string input fail the same check.
      return nonInteger
    }
    if (!Number.isSafeInteger(value) || value < 64 || value > max) {
      return {
        message: `Node "${id}" ram must be between 64 and ${max} MiB; ${value} is not a valid RAM value (omit ram for the 512 MiB default).`,
        details
      }
    }
  }

  return null
}

export function startMockServer(port = 8099) {
  let conflict = false
  let trash = []
  let images = []
  let snapshots = []
  let tokens = []
  const usersNow = Math.floor(Date.now() / 1000)
  let nextUserId = 10
  let generatedCount = 0
  let lastUserAction = null
  let createdLabs = []
  let lastMove = null
  let yamlImportCount = 0
  // Mirrors the API's targetPath() collision counter for .unl imports so a
  // repeated file gets the same numeric suffix in its display name and id.
  const unlImportCounts = new Map()
  let guestCount = 0
  let lastValidate = null
  let lastYamlApply = null
  let projectUploads = new Map()
  let projectUploadCount = 0
  let projectImportCount = 0
  let composedProjects = new Map()
  let projectConflict = false
  let lastComposedApply = null
  let lastProjectSave = null
  let lastDemoSweep = null
  // Host-network fixtures. The allowlist, agent reachability and bridge state
  // are switches so the mock can exercise the picker/start error states without
  // touching host networking.
  let hostUplinks = ['br0', 'pnet0']
  let hostAgentUnreachable = false
  let hostBridgeMissing = false
  let hostRequests = 0
  let hostNonAdminRequests = 0
  let hostPolicyEvents = []
  const hasHostNetworkLab = () => lab.network_list.some((network) => network.type === 'host')
  const hostPolicyDeny = (response, operation, status, message) => {
    hostPolicyEvents.push({ operation, status, message })
    return send(response, status, { status: 'error', message })
  }
  // Count PUTs to lab1 independently of revision so a read-only editor open
  // can prove that no autosave request was sent at all.
  let lab1PutCount = 0
  // Console capabilities are single-use-per-request in this mock: every
  // console-open call issues a new token, and revoking one makes the next
  // WebSocket handshake fail until the UI asks for a fresh capability.
  let consoleRequests = 0
  let consoleConnections = 0
  let consoleRejected = 0
  let consoleIssued = 0
  const consoleTokens = new Map()
  // Capture fixtures: tokens are single-use, deliveries are counted without
  // exposing codes/capabilities, and modes drive limit/error/disconnect paths.
  let captureRequests = 0
  let captureStops = 0
  let captureIssued = 0
  let captureConnections = 0
  let captureBinaryFrames = 0
  let captureEventFrames = 0
  let captureDesktopCreates = 0
  let captureExchanges = 0
  let captureMode = 'normal'
  const captureTokens = new Map()
  const desktopLaunches = new Map()
  const captureWsUrls = []
  const captureWsProtocols = []
  const demo = { lastSweepAt: null, memAvailableMb: 8192, nodesRunning: 1 }
  // When enabled, mutations require the per-session CSRF token just like the
  // real API, and GET /auth/me rotates it. Off by default so the older flows
  // keep their constant-token fixtures.
  // First-run setup flag: configured instances hide the link. E2E toggles it
  // without ever handling a real setup token or user credential.
  let setupRequired = false
  let csrfRotation = false
  let csrfCounter = 0
  const sessionTokens = new Map()
  const nextCsrfToken = () => `csrf-token-${++csrfCounter}`
  let users = [
    { id: 'user1', username: 'admin', email: 'admin@example.test', name: 'Ada Admin', role: 'admin', expiration: -1, created_at: usersNow - 7200, updated_at: usersNow - 3600, session_count: 2, last_seen_at: usersNow - 60, lab_count: 1 },
    { id: 'user2', username: 'editor', email: 'editor@example.test', name: 'Ed Editor', role: 'editor', expiration: Math.floor((Date.now() + 30 * 86400000) / 1000), created_at: usersNow - 6000, updated_at: usersNow - 5000, session_count: 0, last_seen_at: null, lab_count: 2 },
    { id: 'user3', username: 'viewer', email: '', name: 'Vera Viewer', role: 'user', expiration: -1, created_at: usersNow - 4000, updated_at: usersNow - 3000, session_count: 0, last_seen_at: null, lab_count: 0 }
  ]
  const adminCount = () => users.filter((user) => user.role === 'admin').length
  const generatedPassword = () => `Teralab-Gen-${++generatedCount}-2026!`
  const sessionUser = (request) => {
    const match = /(?:^|;\s*)teralab_session=([^;]+)/.exec(String(request.headers.cookie || ''))
    if (!match) return null
    return users.find((user) => user.username === decodeURIComponent(match[1])) || null
  }
  // The API adds a resolved current-owner username next to the raw owner id.
  // Unknown/deleted users stay null; their id is still returned unchanged.
  const ownerUsername = (owner) => users.find((user) => user.id === String(owner))?.username ?? null
  const requireAdmin = (request, response) => {
    const actor = sessionUser(request)
    if (!actor) {
      send(response, 401, { message: 'Authentication required.' })
      return null
    }
    if (actor.role !== 'admin') {
      send(response, 403, { message: 'Administrator role required.' })
      return null
    }
    return actor
  }
  // Per-node runtime state exposed by GET /labs/{id}/nodes. lab1 has one node
  // already running (Start is hidden) and one stopped (Start and Wipe shown).
  const nodeStates = { lab1: { 1: 'running', 2: 'stopped' } }
  const makeComposedProject = (labId, revision, applied) => ({
    labId,
    root: 'lab.yaml',
    files: new Map(Object.entries(COMPOSED_SOURCE_FILES)),
    projectRevision: revision,
    applied: { ...applied }
  })
  const projectStaleness = (project) => {
    const hash = composedManifestHash(project.root, project.files)
    const labRevision = Number(lab.revision)
    const appliedRevision = project.applied.lab_revision
    const appliedProjectRevision = project.applied.project_revision
    const appliedProjectHash = project.applied.project_hash
    const sourceNewer = project.projectRevision !== appliedProjectRevision || hash !== appliedProjectHash
    const canvasNewer = labRevision !== appliedRevision
    const both = sourceNewer && canvasNewer
    const state = both ? 'both' : (sourceNewer ? 'source_newer' : (canvasNewer ? 'canvas_newer' : 'current'))
    return {
      sourceNewer,
      canvasNewer,
      both,
      source_newer: sourceNewer,
      canvas_newer: canvasNewer,
      state,
      labRevision,
      appliedLabRevision: appliedRevision,
      projectRevision: project.projectRevision,
      appliedProjectRevision,
      projectHash: hash,
      appliedProjectHash
    }
  }
  const projectView = (project, canEdit = true) => {
    const files = [...project.files.entries()]
      .sort(([left], [right]) => left.localeCompare(right))
      .map(([path, contents]) => ({
        path,
        sha256: sha256Hex(contents),
        bytes: Buffer.byteLength(contents),
        size: Buffer.byteLength(contents)
      }))
    const hash = composedManifestHash(project.root, project.files)
    const tree = buildFileTree(project.files)
    return {
      schemaVersion: 1,
      version: 1,
      labId: project.labId,
      root: project.root,
      projectRevision: project.projectRevision,
      projectHash: hash,
      hash,
      files,
      fileCount: files.length,
      file_count: files.length,
      totalBytes: files.reduce((sum, file) => sum + file.bytes, 0),
      manifest: {
        version: 1,
        labId: project.labId,
        projectRevision: project.projectRevision,
        root: project.root,
        files: files.map(({ path, sha256, bytes }) => ({ path, sha256, bytes })),
        hash,
        updatedAt: Math.floor(Date.now() / 1000)
      },
      fileTree: tree,
      file_tree: tree,
      applied: { ...project.applied },
      appliedRevision: project.applied.lab_revision,
      appliedLabRevision: project.applied.lab_revision,
      appliedProjectRevision: project.applied.project_revision,
      appliedProjectHash: project.applied.project_hash,
      labRevision: Number(lab.revision),
      staleness: projectStaleness(project),
      canEdit,
      permissions: { role: canEdit ? 'admin' : 'user', canEdit }
    }
  }
  const compositionView = (project) => {
    const compose = lab.extensions && lab.extensions.compose && typeof lab.extensions.compose === 'object'
      ? lab.extensions.compose
      : null
    if (!compose) return null
    const staleness = project ? projectStaleness(project) : { state: 'source_newer' }
    return {
      schemaVersion: 1,
      labId: lab.id,
      version: compose.version || 1,
      kind: compose.kind || 'Lab',
      definition_id: compose.definition_id || null,
      root: compose.root || (project ? project.root : null),
      source: compose.source || null,
      topology_definition_id: compose.topology_definition_id || null,
      topology_source: compose.topology_source || null,
      manifest: compose.manifest || [],
      applied_manifest: compose.manifest || [],
      instance_tree: compose.instance_tree || {},
      node_ids: compose.node_ids || {},
      allocations: compose.allocations || [],
      project_revision: compose.project_revision ?? null,
      project_hash: compose.project_hash ?? null,
      applied_revision: compose.applied_revision ?? null,
      project: project ? projectView(project, true) : null,
      applied: {
        lab_revision: compose.applied_revision ?? null,
        project_revision: compose.project_revision ?? null,
        project_hash: compose.project_hash ?? null
      },
      staleness,
      composition: compose,
      counts: compose.counts || { nodes: 0, networks: 0, links: 0 }
    }
  }
  // E2E switch for the "status request failed" case: Table must show unknown.
  let statusUnavailable = false
  // Mirrors SystemController::ADMIN_ONLY_SETTINGS: the real GET omits these
  // operational limits for every non-admin role.
  const ADMIN_ONLY_SETTINGS = [
    'session_ttl',
    'max_upload_bytes',
    'retention_login_attempts_days',
    'retention_audit_log_days',
    'retention_jobs_days',
    'retention_jobs_max_rows',
    'maintenance_interval_seconds',
    'backup_max_archive_bytes',
    'backup_max_entries',
    'backup_max_uncompressed_bytes',
    'backup_max_database_bytes'
  ]
  let settings = {
    timezone: 'UTC',
    session_ttl: 3600,
    max_upload_bytes: 33554432,
    console_default: 'telnet',
    demo_enabled: 0,
    demo_landing: 'login',
    demo_max_guests: 50,
    demo_guest_ttl_hours: 48,
    demo_guest_idle_hours: 6,
    demo_max_nodes_per_lab: 5,
    demo_allowed_templates: 'vpcs',
    demo_max_ram_per_node: 1024,
    demo_memory_floor_mb: 2048,
    demo_idle_wipe_minutes: 120,
    demo_sweep_interval: 300,
    demo_max_labs_per_guest: 3,
    demo_max_lab_bytes_per_guest: 20971520,
    demo_max_snapshots_per_lab: 3,
    demo_max_tokens_per_user: 5,
    retention_login_attempts_days: 30,
    retention_audit_log_days: 90,
    retention_jobs_days: 30,
    retention_jobs_max_rows: 1000,
    maintenance_interval_seconds: 3600,
    backup_max_archive_bytes: 2147483648,
    backup_max_entries: 10000,
    backup_max_uncompressed_bytes: 4294967296,
    backup_max_database_bytes: 1073741824,
    turnstile_enabled: 0,
    turnstile_site_key: '3x00000000000000000000FF',
    turnstile_hostname: '',
    turnstile_secret_key: '1x0000000000000000000000000000000AA'
  }
  // Synthetic per-user AI/MCP settings fixture. Credentials are tracked only
  // as configured booleans: secret values are never stored, logged or echoed.
  let aiSettingsPuts = 0
  let systemSettingsPuts = 0
  let aiTestRequests = []
  let aiFailLoad = false
  let aiDiscoverFail = false
  let aiDiscoverEmpty = false
  let aiDiscoverDelayScenario = 'none'
  let aiProviderCreates = 0
  let aiProviderDeletes = 0
  let aiProviderSeq = 0
  let aiCreatedProviders = []
  let aiModelDiscoveries = []
  let aiLastSave = null
  let aiLastProviderAdd = null
  let aiRuntimeUpdates = 0
  let aiLastRuntime = null
  let aiRuntimeFail = false
  let aiAssistantAnswer = ''
  let aiAssistantTruncated = false
  let aiAssistantTruncationReason = null
  const aiAssistantRequests = []
  const aiFeature = { enabled: true, defaultEnabled: true, override: null, mcpEnabled: true }
  const aiConfigProviders = [
    {
      id: 'local',
      label: 'Local approved model',
      url: 'https://model.example.test/v1',
      models: ['test-model', 'e2e-model'],
      source: 'config',
      read_only: true
    }
  ]
  // Empty operator allowlist: GUI self-service confirmation is required.
  const aiProviderLanOrigins = []
  const aiAllProviders = () => [...aiConfigProviders, ...aiCreatedProviders]
  const aiSettingsByUser = new Map()
  const aiStateForUser = (username) => {
    if (!aiSettingsByUser.has(username)) {
      aiSettingsByUser.set(username, {
        configured: { mcp_token: false, provider_api_key: false },
        settings: {
          mcp_server: 'builtin',
          mcp_server_url: '/mcp',
          mcp_server_approved: true,
          provider: 'local',
          model: 'test-model',
          endpoint: 'https://model.example.test/v1',
          provider_endpoint_approved: true,
          updated_at: 1
        }
      })
    }
    const stored = aiSettingsByUser.get(username)
    const providers = aiAllProviders()
    const selected = providers.find((provider) => provider.id === stored.settings.provider)
    const approved = !!selected && selected.url === stored.settings.endpoint
    const actor = users.find((user) => user.username === username)
    const builtinSelected = stored.settings.mcp_server === 'builtin'
    const automaticBuiltinEligible = builtinSelected && actor?.guest !== true
    const automaticBuiltinAvailable = automaticBuiltinEligible && aiFeature.enabled && aiFeature.mcpEnabled
    return {
      ai_enabled: aiFeature.enabled,
      ai_enabled_default: aiFeature.defaultEnabled,
      ai_enabled_override: aiFeature.override,
      mcp_enabled: aiFeature.mcpEnabled,
      configured: { ...stored.configured },
      mcp_auth: {
        builtin_read_only_eligible: automaticBuiltinEligible,
        builtin_read_only_automatic: automaticBuiltinAvailable,
        automatic_read_only_active: automaticBuiltinAvailable && !stored.configured.mcp_token,
        manual_token_configured: stored.configured.mcp_token === true
      },
      settings: { ...stored.settings, provider_endpoint_approved: approved },
      providers: providers.map((provider) => ({ ...provider })),
      mcp_servers: [
        { id: 'builtin', label: 'This TeraLab server', url: '/mcp', builtin: true }
      ],
      starter_actions: [
        { id: 'explain_topology', label: 'Explain the lab topology' },
        { id: 'suggest_improvements', label: 'Suggest improvements to the network' },
        { id: 'troubleshoot_topology', label: 'Troubleshoot the topology' }
      ],
      context_notice: 'Only saved lab data is sent; node configurations, console output and secrets are excluded.'
    }
  }
  let lab = {
    id: 'lab1',
    name: 'Editor Lab',
    owner: 'user1',
    path: 'Editor-Lab.unl',
    revision: 1,
    description: '',
    body: '',
    lock: null,
    format: 'legacy',
    running: false,
    running_nodes: 0,
    nodes: 2,
    networks: 1,
    network_list: [{ id: '0', name: 'Net-1', type: 'bridge' }],
    node_list: [
      {
        id: '1', name: 'R1', type: 'qemu', template: 'linux', image: 'base.qcow2',
        console: 'telnet', cpu: 1, ram: 512, uuid: '', platform: '', left: 120, top: 100,
        interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '0' }]
      },
      {
        id: '2', name: 'R2', type: 'qemu', template: 'linux', image: 'base.qcow2',
        console: 'telnet', cpu: 1, ram: 512, uuid: '', platform: '', left: 480, top: 100,
        interfaces: [
          { id: 0, name: 'eth0', type: 'ethernet', network_id: '0' },
          // Free for the link/attach drag tests; eth2 is the third attachment
          // that keeps network 0 visible instead of collapsing it.
          { id: 1, name: 'eth1', type: 'ethernet', network_id: '' },
          { id: 2, name: 'eth2', type: 'ethernet', network_id: '0' }
        ]
      }
    ]
  }

  // A second lab lets the editor route be reused with a different :id, which
  // is the same-record dirty navigation regression path.
  let lab2 = {
    id: 'lab2',
    name: 'Other Lab',
    owner: 'user1',
    path: 'Other-Lab.unl',
    revision: 4,
    description: '',
    body: '',
    lock: null,
    format: 'legacy',
    running: false,
    running_nodes: 0,
    nodes: 1,
    networks: 0,
    network_list: [],
    node_list: [{
      id: '7', name: 'Other Router', type: 'vpcs', template: 'vpcs', image: '',
      console: 'telnet', cpu: 1, ram: 256, uuid: '', platform: '', left: 180, top: 140,
      interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
    }]
  }
  let lab2GetCount = 0
  let lab2PutCount = 0
  let lab2Puts = []

  const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, `http://127.0.0.1:${port}`)
    const path = url.pathname
    if (request.method === 'POST' && path === '/__conflict') {
      conflict = true
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__trash') {
      trash = [{
        id: 'trashed1',
        name: 'Trashed Lab',
        original_path: 'Trashed-Lab.unl',
        deleted_at: Math.floor(Date.now() / 1000),
        deleted_by: 'user1',
        expires_at: Math.floor(Date.now() / 1000) + 2592000,
        trash_token: 'token1'
      }]
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__status-unavailable') {
      statusUnavailable = true
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__status-ok') {
      statusUnavailable = false
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__setup-required') {
      const input = await body(request)
      setupRequired = input.required === true
      return send(response, 200, { ok: true, setup: { required: setupRequired } })
    }
    if (request.method === 'POST' && path === '/__timezone') {
      const input = await body(request)
      settings.timezone = typeof input.timezone === 'string' ? input.timezone : 'UTC'
      return send(response, 200, { ok: true, timezone: settings.timezone })
    }
    if (request.method === 'GET' && path === '/__state') {
      return send(response, 200, {
        lab: {
          name: lab.name,
          revision: lab.revision,
          node_list: lab.node_list,
          network_list: lab.network_list,
          extensions: lab.extensions
        },
        createdLabs: createdLabs.map((created) => ({ id: created.id, name: created.name, path: created.path })),
        project: composedProjects.has('lab1') ? projectView(composedProjects.get('lab1'), true) : null,
        lastComposedApply,
        lastProjectSave,
        lastMove,
        lastValidate,
        lastYamlApply,
        lastDemoSweep,
        aiSettingsPuts,
        systemSettingsPuts,
        aiTestRequests: [...aiTestRequests],
        aiProviderCreates,
        aiProviderDeletes,
        aiProviders: aiAllProviders().map((provider) => ({
          id: provider.id,
          label: provider.label,
          url: provider.url,
          source: provider.source,
          read_only: provider.read_only
        })),
        aiModelDiscoveries: [...aiModelDiscoveries],
        aiLastSave,
        aiLastProviderAdd,
        aiRuntimeUpdates,
        aiLastRuntime,
        aiAssistantRequests: [...aiAssistantRequests],
        labPutCount: lab1PutCount,
        lab2: {
          name: lab2.name,
          revision: lab2.revision,
          node_list: lab2.node_list,
          network_list: lab2.network_list
        },
        lab2GetCount,
        lab2PutCount,
        lab2Puts,
        nodeStates: { ...nodeStates.lab1 },
        host: {
          uplinks: [...hostUplinks],
          unreachable: hostAgentUnreachable,
          bridgeMissing: hostBridgeMissing,
          requests: hostRequests,
          nonAdminRequests: hostNonAdminRequests,
          policyEvents: [...hostPolicyEvents]
        }
      })
    }
    if (request.method === 'POST' && path === '/__composed') {
      const input = await body(request)
      const running = input.running !== false
      const project = makeComposedProject('lab1', 1, { lab_revision: 2, project_revision: 1, project_hash: '' })
      project.applied.project_hash = composedManifestHash(project.root, project.files)
      composedProjects.set('lab1', project)
      const manifest = [...project.files.entries()]
        .sort(([left], [right]) => left.localeCompare(right))
        .map(([filePath, contents]) => ({
          path: filePath,
          sha256: sha256Hex(contents),
          bytes: Buffer.byteLength(contents)
        }))
      lab = {
        ...lab,
        id: 'lab1',
        name: 'Composed Workspace Lab',
        path: 'Composed-Workspace-Lab.unl',
        revision: 2,
        format: 'teralab-2',
        description: '',
        body: '',
        lock: null,
        running: false,
        running_nodes: 0,
        nodes: 1,
        networks: 1,
        network_list: [{ id: '1', name: 'lan-a', type: 'bridge' }],
        node_list: [{
          id: '1', name: 'R1', type: 'vpcs', template: 'vpcs', image: '',
          console: 'telnet', cpu: 1, ram: 256, uuid: '', platform: '', left: 120, top: 100,
          interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '1' }]
        }],
        extensions: {
          compose: {
            version: 1,
            api_version: 'teralab.io/v2',
            kind: 'Lab',
            definition_id: 'composed',
            root: 'lab.yaml',
            topology_definition_id: 'root',
            source: { kind: 'yaml', name: 'lab.yaml', path: 'lab.yaml', sha256: sha256Hex(COMPOSED_SOURCE_FILES['lab.yaml']) },
            manifest,
            node_ids: { R1: 1 },
            allocations: [{
              scope_segments: [], name: 'transit', pool_scope_segments: [], pool_name: 'lan_subnets',
              prefix: 24, cidr: '10.0.0.0/24', retained: false, new: true, changed: false,
              explicit: false, lock: false, status: 'allocated'
            }],
            instance_tree: {
              id: 'root', instanceId: 'root', path: '', pathSegments: [], kind: 'Topology',
              definitionId: 'root', sourceFile: 'topologies/root.yaml',
              sourceSha256: sha256Hex(COMPOSED_SOURCE_FILES['topologies/root.yaml']),
              metadata: { id: 'root' },
              devices: [], networks: [], children: []
            },
            counts: { nodes: 1, networks: 1, links: 0 },
            applied_revision: 2,
            project_revision: 1,
            project_hash: project.applied.project_hash
          }
        }
      }
      nodeStates.lab1 = running ? { 1: 'running' } : {}
      projectConflict = false
      lastComposedApply = null
      lastProjectSave = null
      return send(response, 200, { ok: true, projectRevision: 1, running })
    }
    if (request.method === 'POST' && path === '/__project-conflict') {
      projectConflict = true
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && (path === '/__yaml' || path === '/__yaml-stopped')) {
      lab = {
        ...lab,
        id: 'lab1',
        name: 'YAML Source Lab',
        path: 'YAML-Source-Lab.unl',
        revision: 2,
        format: 'teralab-2',
        description: '',
        body: '',
        lock: null,
        running: false,
        running_nodes: 0,
        nodes: 2,
        networks: 1,
        network_list: [{ id: '1', name: 'lan-a', type: 'bridge' }],
        node_list: [
          {
            id: '1', name: 'R1', type: 'iol', template: 'iol', image: '',
            console: 'telnet', cpu: 1, ram: 256, uuid: '', platform: '', left: 120, top: 100,
            interfaces: [{ id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '1' }]
          },
          {
            id: '2', name: 'R2', type: 'iol', template: 'iol', image: '',
            console: 'telnet', cpu: 1, ram: 256, uuid: '', platform: '', left: 480, top: 100,
            interfaces: [{ id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '1' }]
          }
        ],
        extensions: {
          source: {
            kind: 'yaml',
            name: 'triangle.yaml',
            sha256: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            revision: 2,
            text: YAML_SOURCE
          }
        }
      }
      nodeStates.lab1 = path === '/__yaml' ? { 1: 'running', 2: 'stopped' } : {}
      return send(response, 200, { ok: true })
    }
    if (request.method === 'GET' && path === '/__users-state') {
      return send(response, 200, { users, lastUserAction })
    }
    // Demo/Turnstile test switch. Turnstile stays off in the mock: the real
    // Cloudflare widget is covered by a component test with a stubbed widget.
    if (request.method === 'POST' && path === '/__demo') {
      const input = await body(request)
      if (input.enabled !== undefined) settings.demo_enabled = input.enabled ? 1 : 0
      if (input.landing !== undefined) settings.demo_landing = input.landing === 'demo' ? 'demo' : 'login'
      if (input.max_guests !== undefined) settings.demo_max_guests = Number(input.max_guests)
      if (input.turnstile !== undefined) settings.turnstile_enabled = input.turnstile ? 1 : 0
      return send(response, 200, {
        ok: true,
        demo: { enabled: !!settings.demo_enabled, landing: settings.demo_landing, max_guests: settings.demo_max_guests },
        turnstile: { enabled: !!settings.turnstile_enabled }
      })
    }
    if (request.method === 'POST' && path === '/__ai') {
      const input = await body(request)
      if (input.fail_load !== undefined) aiFailLoad = input.fail_load === true
      if (input.ai_runtime_fail !== undefined) aiRuntimeFail = input.ai_runtime_fail === true
      if (input.ai_enabled !== undefined) {
        aiFeature.defaultEnabled = input.ai_enabled === true
        aiFeature.enabled = aiFeature.defaultEnabled
        aiFeature.override = null
      }
      if (input.mcp_enabled !== undefined) aiFeature.mcpEnabled = input.mcp_enabled === true
      if (input.discover_fail !== undefined) aiDiscoverFail = input.discover_fail === true
      if (input.discover_empty !== undefined) aiDiscoverEmpty = input.discover_empty === true
      // Explicit test-only latency scenario; raw numeric delays are never
      // accepted as timer durations. Unknown/malformed values mean no delay.
      if (input.discover_delay_scenario !== undefined) {
        aiDiscoverDelayScenario = input.discover_delay_scenario === 'slow' ? 'slow' : 'none'
      }
      if (typeof input.assistant_answer === 'string') aiAssistantAnswer = input.assistant_answer
      if (input.assistant_truncated !== undefined) aiAssistantTruncated = input.assistant_truncated === true
      if (input.assistant_truncation_reason !== undefined) {
        aiAssistantTruncationReason = typeof input.assistant_truncation_reason === 'string'
          ? input.assistant_truncation_reason
          : null
      }
      if (input.reset_users === true) {
        aiSettingsByUser.clear()
        aiSettingsPuts = 0
        aiTestRequests = []
        aiProviderCreates = 0
        aiProviderDeletes = 0
        aiProviderSeq = 0
        aiCreatedProviders = []
        aiModelDiscoveries = []
        aiLastSave = null
        aiLastProviderAdd = null
        aiRuntimeUpdates = 0
        aiLastRuntime = null
        aiRuntimeFail = false
        aiDiscoverFail = false
        aiDiscoverEmpty = false
        aiDiscoverDelayScenario = 'none'
      }
      return send(response, 200, {
        ok: true,
        fail_load: aiFailLoad,
        ai_enabled: aiFeature.enabled,
        ai_enabled_default: aiFeature.defaultEnabled,
        ai_enabled_override: aiFeature.override,
        ai_runtime_fail: aiRuntimeFail,
        mcp_enabled: aiFeature.mcpEnabled,
        discover_fail: aiDiscoverFail,
        discover_empty: aiDiscoverEmpty,
        discover_delay_scenario: aiDiscoverDelayScenario
      })
    }
    if (request.method === 'POST' && path === '/__user-fixture') {
      const input = await body(request)
      const username = typeof input.username === 'string' ? input.username.trim() : ''
      if (input.action === 'remove') {
        users = users.filter((user) => user.username !== username)
        return send(response, 200, { ok: true, users: users.length })
      }
      if (!username || users.some((user) => user.username === username)) {
        return send(response, 422, { message: 'A synthetic fixture username is required.' })
      }
      users = [...users, {
        id: `fixture-${users.length + 1}`,
        username,
        email: '',
        name: '',
        role: input.role === 'admin' ? 'admin' : (input.role === 'editor' ? 'editor' : 'user'),
        expiration: -1,
        created_at: usersNow,
        updated_at: usersNow,
        session_count: 0,
        last_seen_at: null,
        lab_count: 0
      }]
      return send(response, 201, { ok: true, user: { username, role: input.role || 'user' } })
    }
    // Enable real-API CSRF rotation for the session-recovery scenario. Tokens
    // are issued by login/guest and rotated by GET /auth/me while this is on.
    if (request.method === 'POST' && path === '/__csrf') {
      const input = await body(request)
      csrfRotation = input.rotation !== false
      sessionTokens.clear()
      return send(response, 200, { ok: true, rotation: csrfRotation })
    }
    // Reconnect fixtures. The state response never returns a capability so the
    // E2E evidence cannot leak one; it only reports counters and safety checks.
    if (request.method === 'GET' && path === '/__console-state') {
      const records = [...consoleTokens.values()]
      return send(response, 200, {
        data: {
          requests: consoleRequests,
          connections: consoleConnections,
          rejected: consoleRejected,
          issued: consoleIssued,
          revoked: records.filter((record) => record.revoked).length,
          distinct: consoleTokens.size > 1,
          urlsHaveToken: wsUrls.some((url) => /[?&](?:access_?|auth_?)?token=/i.test(url)),
          protocolsValid: wsProtocols.every((protocol) => /^teralab\.console\.[A-Za-z0-9._~!#$%&'*+\-^`|]+$/.test(protocol || ''))
        }
      })
    }
    if (request.method === 'POST' && (path === '/__revoke-console' || path === '/__expire-console')) {
      for (const record of consoleTokens.values()) record.revoked = true
      return send(response, 200, { ok: true, revoked: consoleTokens.size })
    }
    // Capture evidence contains only counters and safety booleans: never a
    // capability, launch code, challenge, filter, packet field or pcapng byte.
    if (request.method === 'GET' && path === '/__capture-state') {
      return send(response, 200, {
        data: {
          requests: captureRequests,
          stops: captureStops,
          issued: captureIssued,
          connections: captureConnections,
          binaryFrames: captureBinaryFrames,
          eventFrames: captureEventFrames,
          desktopCreates: captureDesktopCreates,
          exchanges: captureExchanges,
          urlsHaveToken: captureWsUrls.some((url) => /[?&](?:access_?|auth_?)?token=/i.test(url)),
          protocolsValid: captureWsProtocols.every((protocol) => /^teralab\.capture\.[A-Za-z0-9._~!#$%&'*+\-^`|]+$/.test(protocol || '')),
          connectionCount: captureWsUrls.length
        }
      })
    }
    if (request.method === 'POST' && path === '/__capture-mode') {
      const input = await body(request)
      captureMode = ['normal', 'limit', 'error', 'disconnect'].includes(input.mode) ? input.mode : 'normal'
      return send(response, 200, { ok: true, mode: captureMode })
    }
    if (request.method === 'POST' && path === '/__capture-reset') {
      captureRequests = 0
      captureStops = 0
      captureIssued = 0
      captureConnections = 0
      captureBinaryFrames = 0
      captureEventFrames = 0
      captureDesktopCreates = 0
      captureExchanges = 0
      captureTokens.clear()
      desktopLaunches.clear()
      captureWsUrls.length = 0
      captureWsProtocols.length = 0
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__node-state') {
      const input = await body(request)
      const states = nodeStates[input.lab] || (nodeStates[input.lab] = {})
      states[String(input.node)] = String(input.state || 'stopped')
      return send(response, 200, { ok: true })
    }
    // Host-network fixture: an administrator-created uplink plus a YAML source
    // marker so the editor's admin-only hints can be exercised.
    if (request.method === 'POST' && path === '/__host-network') {
      lab = {
        ...lab,
        name: 'Host Lab',
        revision: 10,
        networks: 1,
        nodes: 1,
        network_list: [{
          id: '0', name: 'WAN', type: 'host', uplink: 'br0', left: 320, top: 100,
          attributes: { icon: 'cloud.png', visibility: '0' }
        }],
        node_list: [{
          id: '1', name: 'R1', type: 'vpcs', template: 'vpcs', image: '',
          console: 'telnet', cpu: 1, ram: 512, left: 120, top: 100,
          interfaces: [
            { id: 0, name: 'eth0', type: 'ethernet', network_id: '' },
            { id: 1, name: 'eth1', type: 'ethernet', network_id: '' }
          ]
        }],
        extensions: {
          source: {
            kind: 'yaml', name: 'host-lab.yaml', sha256: 'b'.repeat(64), revision: 10,
            text: YAML_SOURCE
          }
        }
      }
      nodeStates.lab1 = {}
      hostUplinks = ['br0', 'pnet0']
      hostAgentUnreachable = false
      hostBridgeMissing = false
      hostPolicyEvents = []
      snapshots = [{ id: 'snap1', lab_id: 'lab1', name: 'Host snapshot', revision: 10, created_at: 0 }]
      return send(response, 200, { ok: true, lab: lab.name })
    }
    if (request.method === 'POST' && path === '/__host-uplinks') {
      const input = await body(request)
      if (Array.isArray(input.uplinks)) hostUplinks = input.uplinks.map(String)
      hostAgentUnreachable = input.unreachable === true
      hostBridgeMissing = input.bridgeMissing === true
      return send(response, 200, { ok: true, uplinks: hostUplinks })
    }
    // Give the running R1 one connected and one disconnected interface so the
    // UI gating can be checked without relying on earlier link-drag mutations.
    if (request.method === 'POST' && path === '/__capture-disconnected') {
      const node = lab.node_list.find((candidate) => String(candidate.id) === '1')
      if (node) {
        const iface = node.interfaces.find((candidate) => Number(candidate.id) === 1)
        if (iface) iface.network_id = ''
        else node.interfaces.push({ id: 1, name: 'eth1', type: 'ethernet', network_id: '' })
      }
      nodeStates.lab1['1'] = 'running'
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__fifty') {
      const nodeList = Array.from({ length: 50 }, (_, index) => ({
        id: String(index + 1),
        name: `N${index + 1}`,
        type: 'qemu',
        template: 'linux',
        image: 'base.qcow2',
        console: 'telnet',
        cpu: 1,
        ram: 512,
        uuid: '',
        platform: '',
        left: 60 + (index % 10) * 180,
        top: 60 + Math.floor(index / 10) * 110,
        interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: String(index % 10) }]
      }))
      lab.node_list = nodeList
      lab.network_list = Array.from({ length: 10 }, (_, index) => ({ id: String(index), name: `Net-${index}`, type: 'bridge' }))
      lab.nodes = 50
      lab.networks = 10
      nodeStates.lab1 = {}
      return send(response, 200, { ok: true })
    }
    if (request.method === 'POST' && path === '/__large') {
      const nodeList = Array.from({ length: 100 }, (_, index) => ({
        id: String(index + 1),
        name: `N${index + 1}`,
        type: 'qemu',
        template: 'linux',
        image: 'base.qcow2',
        console: 'telnet',
        cpu: 1,
        ram: 512,
        uuid: '',
        platform: '',
        left: 60 + (index % 10) * 180,
        top: 60 + Math.floor(index / 10) * 110,
        interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: String(index % 10) }]
      }))
      lab.node_list = nodeList
      lab.network_list = Array.from({ length: 10 }, (_, index) => ({ id: String(index), name: `Net-${index}`, type: 'bridge' }))
      lab.nodes = 100
      lab.networks = 10
      nodeStates.lab1 = {}
      return send(response, 200, { ok: true })
    }
    // Two IOL nodes linked by a single cable network. The two endpoints render
    // as one direct link; deleting a node detaches its own interfaces only, so
    // the peer stays attached and the network becomes visible with one spoke.
    // The standalone network object remains until it is explicitly deleted.
    if (request.method === 'POST' && path === '/__linked') {
      lab = {
        ...lab,
        name: 'Linked Lab',
        revision: 1,
        running: false,
        running_nodes: 0,
        nodes: 2,
        networks: 1,
        network_list: [{ id: '1', name: 'Net-1', type: 'bridge' }],
        node_list: [
          {
            id: '1', name: 'IOL_1', type: 'iol', template: 'iol', image: '',
            console: 'telnet', cpu: 1, ram: 256, uuid: '', platform: '', left: 120, top: 100,
            interfaces: [{ id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '1' }]
          },
          {
            id: '2', name: 'IOL_2', type: 'iol', template: 'iol', image: '',
            console: 'telnet', cpu: 1, ram: 256, uuid: '', platform: '', left: 480, top: 100,
            interfaces: [{ id: 0, name: 'Ethernet0/0', type: 'ethernet', network_id: '1' }]
          }
        ]
      }
      nodeStates.lab1 = {}
      return send(response, 200, { ok: true })
    }
    // A lab with one standalone bridge network (lan-a) and two vpcs nodes used
    // by the network-object flow: add, attach, delete link, delete device,
    // delete network, and collapse/expand at one, two and three endpoints.
    if (request.method === 'POST' && path === '/__network-lab') {
      lab = {
        ...lab,
        name: 'Network Objects Lab',
        revision: 1,
        running: false,
        running_nodes: 0,
        nodes: 2,
        networks: 1,
        network_list: [{
          id: '1',
          name: 'lan-a',
          type: 'bridge',
          left: 300,
          top: 100,
          attributes: { icon: 'lan.png', visibility: '0' }
        }],
        node_list: [
          {
            id: '1', name: 'PC1', type: 'vpcs', template: 'vpcs', image: '',
            console: 'telnet', cpu: 1, ram: 128, uuid: '', platform: '', left: 60, top: 100,
            interfaces: [
              { id: 0, name: 'eth0', type: 'ethernet', network_id: '1' },
              { id: 1, name: 'eth1', type: 'ethernet', network_id: '' }
            ]
          },
          {
            id: '2', name: 'PC2', type: 'vpcs', template: 'vpcs', image: '',
            console: 'telnet', cpu: 1, ram: 128, uuid: '', platform: '', left: 60, top: 300,
            interfaces: [{ id: 0, name: 'eth0', type: 'ethernet', network_id: '' }]
          }
        ]
      }
      nodeStates.lab1 = {}
      return send(response, 200, { ok: true })
    }
    // Real CSRF middleware behavior in rotation mode: a missing session is 401
    // before the route, and a stale token is a definite 403 rejection.
    if (csrfRotation && path.startsWith('/api/v2/') && !['GET', 'HEAD', 'OPTIONS'].includes(request.method)) {
      const entryPoint = ['/api/v2/auth/login', '/api/v2/auth/guest', '/api/v2/setup'].includes(path)
      if (!entryPoint) {
        const actor = sessionUser(request)
        if (!actor) return send(response, 401, { message: 'Authentication required.' })
        const expected = sessionTokens.get(actor.username)
        const provided = String(request.headers['x-csrf-token'] || '')
        if (!expected || provided !== expected) {
          return send(response, 403, { message: 'Invalid CSRF token.' })
        }
      }
    }
    if (path === '/api/v2/health') {
      return send(response, 200, {
        status: 'ok',
        version: '1.7-dev',
        setup: { required: setupRequired },
        demo: {
          enabled: !!settings.demo_enabled,
          landing: settings.demo_landing,
          // The picker groups catalogue templates by this allowlist for guests.
          templates: String(settings.demo_allowed_templates || '')
            .split(',')
            .map((id) => id.trim())
            .filter(Boolean)
        },
        turnstile: { enabled: !!settings.turnstile_enabled, site_key: settings.turnstile_site_key, test_keys: false }
      })
    }
    if (path === '/api/v2/version') return send(response, 200, { product: 'TeraLab', version: '1.7-dev', license: 'AGPL-3.0-or-later', source: 'https://github.com/SavEvens/TeraLab', components: [{ name: 'TeraLab', license: 'AGPL-3.0-or-later', separate: false }, { name: 'QEMU', license: 'GPL-2.0', separate: true }] })
    if (path === '/api/v2/setup') return send(response, 409, { message: 'Setup has already been completed.' })
    if (path === '/api/v2/auth/guest' && request.method === 'POST') {
      if (!settings.demo_enabled) return send(response, 404, { message: 'Demo mode is disabled.' })
      const activeGuests = users.filter((user) => user.guest).length
      if (activeGuests >= Number(settings.demo_max_guests)) {
        return send(response, 403, { message: 'The demo is full.' })
      }
      const input = await body(request)
      if (settings.turnstile_enabled && !input['cf-turnstile-response']) {
        return send(response, 422, { message: 'Captcha verification is required.' })
      }
      const username = `g-${String(++guestCount).padStart(16, '0')}`
      const user = {
        id: `guest${guestCount}`,
        username,
        email: '',
        name: '',
        role: 'editor',
        guest: true,
        expiration: Math.floor(Date.now() / 1000) + 48 * 3600,
        created_at: Math.floor(Date.now() / 1000),
        updated_at: Math.floor(Date.now() / 1000),
        session_count: 1,
        last_seen_at: Math.floor(Date.now() / 1000),
        lab_count: 0
      }
      users = [...users, user]
      const csrfToken = csrfRotation ? nextCsrfToken() : csrf
      if (csrfRotation) sessionTokens.set(user.username, csrfToken)
      return send(response, 200, {
        status: 'success',
        user: { id: user.id, username: user.username, role: user.role, guest: true },
        csrf_token: csrfToken,
        expires_in: 3600
      }, { 'Set-Cookie': `teralab_session=${encodeURIComponent(user.username)}; Path=/; HttpOnly; SameSite=Lax` })
    }
    if (path === '/api/v2/auth/login' && request.method === 'POST') {
      const input = await body(request)
      const user = users.find((candidate) => candidate.username === input.username)
      if (!user) return send(response, 401, { message: 'Invalid username or password.' })
      const csrfToken = csrfRotation ? nextCsrfToken() : csrf
      if (csrfRotation) sessionTokens.set(user.username, csrfToken)
      return send(response, 200, {
        status: 'success',
        user: { id: user.id, username: user.username, role: user.role },
        csrf_token: csrfToken,
        expires_in: 3600
      }, { 'Set-Cookie': `teralab_session=${encodeURIComponent(user.username)}; Path=/; HttpOnly; SameSite=Lax` })
    }
    if (path === '/api/v2/auth/me') {
      const user = sessionUser(request)
      if (!user) return send(response, 401, { message: 'Authentication required.' })
      const csrfToken = csrfRotation ? nextCsrfToken() : csrf
      if (csrfRotation) sessionTokens.set(user.username, csrfToken)
      return send(response, 200, { user: { id: user.id, username: user.username, role: user.role, guest: !!user.guest }, csrf_token: csrfToken })
    }
    if (path === '/api/v2/auth/logout') {
      const actor = sessionUser(request)
      if (actor) sessionTokens.delete(actor.username)
      return send(response, 200, { status: 'success' }, { 'Set-Cookie': 'teralab_session=; Path=/; Max-Age=0; HttpOnly; SameSite=Lax' })
    }
    if (path === '/api/v2/auth/password' && request.method === 'POST') {
      const input = await body(request)
      if (!input.current_password) return send(response, 422, { message: 'current_password and new_password are required.' })
      return send(response, 200, { status: 'success' })
    }
    if (path === '/api/v2/users' && request.method === 'GET') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      return send(response, 200, { data: users })
    }
    if (path === '/api/v2/users' && request.method === 'POST') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const input = await body(request)
      const username = String(input.username || '').trim()
      if (!/^[A-Za-z0-9][A-Za-z0-9_.-]{2,31}$/.test(username)) {
        return send(response, 422, { message: 'username must be 3-32 characters and start with a letter or digit.' })
      }
      if (users.some((user) => user.username === username)) {
        return send(response, 422, { message: 'That username is already taken.' })
      }
      if (!['admin', 'editor', 'user'].includes(input.role)) {
        return send(response, 422, { message: 'role must be admin, editor, or user.' })
      }
      const generated = input.password ? null : generatedPassword()
      const user = {
        id: `user${nextUserId++}`,
        username,
        email: typeof input.email === 'string' ? input.email : '',
        name: typeof input.name === 'string' ? input.name : '',
        role: input.role,
        expiration: Number.isInteger(input.expiration) ? input.expiration : -1,
        created_at: Math.floor(Date.now() / 1000),
        updated_at: Math.floor(Date.now() / 1000),
        session_count: 0,
        last_seen_at: null,
        lab_count: 0
      }
      users = [...users, user]
      lastUserAction = { type: 'create', username, password_generated: !!generated }
      return send(response, 201, { data: { user, ...(generated ? { password: generated } : {}) } })
    }
    const userMatch = /^\/api\/v2\/users\/([^/]+)$/.exec(path)
    if (request.method === 'PATCH' && userMatch) {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const id = decodeURIComponent(userMatch[1])
      const target = users.find((user) => user.id === id)
      if (!target) return send(response, 404, { message: 'User not found.' })
      const input = await body(request)
      if (input.role !== undefined && input.role !== target.role) {
        if (!['admin', 'editor', 'user'].includes(input.role)) {
          return send(response, 422, { message: 'role must be admin, editor, or user.' })
        }
        if (target.id === actor.id) {
          return send(response, 409, { message: 'You cannot change your own role.' })
        }
        if (target.role === 'admin' && input.role !== 'admin' && adminCount() <= 1) {
          return send(response, 409, { message: 'The last administrator cannot be demoted.' })
        }
      }
      users = users.map((user) => user.id === id
        ? {
            ...user,
            email: typeof input.email === 'string' ? input.email : user.email,
            name: typeof input.name === 'string' ? input.name : user.name,
            expiration: Number.isInteger(input.expiration) ? input.expiration : user.expiration,
            role: input.role !== undefined ? input.role : user.role,
            updated_at: Math.floor(Date.now() / 1000)
          }
        : user)
      lastUserAction = { type: 'update', username: target.username }
      return send(response, 200, { data: users.find((user) => user.id === id) })
    }
    if (request.method === 'DELETE' && userMatch) {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const id = decodeURIComponent(userMatch[1])
      const target = users.find((user) => user.id === id)
      if (!target) return send(response, 404, { message: 'User not found.' })
      const input = await body(request)
      if (target.id === actor.id) {
        return send(response, 409, { message: 'You cannot delete your own account.' })
      }
      if (target.role === 'admin' && adminCount() <= 1) {
        return send(response, 409, { message: 'The last administrator cannot be deleted.' })
      }
      if (input.delete_labs && lab.owner === target.username && lab.running) {
        return send(response, 409, { message: 'One or more labs have running nodes; stop them before deleting the user.' })
      }
      const labsTrashed = input.delete_labs ? target.lab_count : 0
      users = users.filter((user) => user.id !== id)
      lastUserAction = { type: 'delete', username: target.username, delete_labs: !!input.delete_labs, labs_trashed: labsTrashed }
      return send(response, 200, { data: { deleted: true, labs_trashed: labsTrashed } })
    }
    const userPasswordMatch = /^\/api\/v2\/users\/([^/]+)\/password$/.exec(path)
    if (request.method === 'POST' && userPasswordMatch) {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const id = decodeURIComponent(userPasswordMatch[1])
      const target = users.find((user) => user.id === id)
      if (!target) return send(response, 404, { message: 'User not found.' })
      const input = await body(request)
      const generated = input.password ? null : generatedPassword()
      users = users.map((user) => user.id === id ? { ...user, session_count: 0, updated_at: Math.floor(Date.now() / 1000) } : user)
      lastUserAction = { type: 'password', username: target.username, password_generated: !!generated }
      return send(response, 200, { data: generated ? { password: generated } : {} })
    }
    const userRevokeMatch = /^\/api\/v2\/users\/([^/]+)\/sessions\/revoke$/.exec(path)
    if (request.method === 'POST' && userRevokeMatch) {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const id = decodeURIComponent(userRevokeMatch[1])
      const target = users.find((user) => user.id === id)
      if (!target) return send(response, 404, { message: 'User not found.' })
      const revoked = target.session_count || 0
      users = users.map((user) => user.id === id ? { ...user, session_count: 0, last_seen_at: null } : user)
      lastUserAction = { type: 'revoke', username: target.username, revoked }
      return send(response, 200, { data: { revoked } })
    }
    if (path === '/api/v2/labs' && request.method === 'GET') {
      // Guests get an isolated, initially empty workspace.
      if (sessionUser(request)?.guest) return send(response, 200, { data: [] })
      return send(response, 200, {
        data: [
          labListRow({
            ...lab,
            owner_username: ownerUsername(lab.owner)
          }),
          ...createdLabs.map((created) => labListRow({
            ...created,
            owner_username: ownerUsername(created.owner)
          }))
        ]
      })
    }
    if (path === '/api/v2/labs' && request.method === 'POST') {
      const input = await body(request)
      const name = input.name || 'New Lab'
      const created = {
        id: `newlab${createdLabs.length + 1}`,
        name,
        owner: 'user1',
        path: `${name.replace(/\s+/g, '-')}.unl`,
        revision: 1,
        format: 'teralab-2',
        running: false,
        running_nodes: 0,
        nodes: 0,
        networks: 0,
        node_list: [],
        network_list: []
      }
      createdLabs.push(created)
      return send(response, 201, { status: 'success', data: created })
    }
    const moveMatch = /^\/api\/v2\/labs\/([^/]+)\/move$/.exec(path)
    if (request.method === 'POST' && moveMatch) {
      const input = await body(request)
      const id = decodeURIComponent(moveMatch[1])
      const target = createdLabs.find((created) => created.id === id)
      if (!target) return send(response, 404, { message: 'Lab not found.' })
      const folder = String(input.folder || '').trim()
      target.path = folder ? `${folder}/${target.name}.unl` : `${target.name}.unl`
      lastMove = { id, folder }
      return send(response, 200, { status: 'success', data: target })
    }
    if (path === '/api/v2/project-uploads' && request.method === 'POST') {
      const id = (++projectUploadCount).toString(16).padStart(32, 'a')
      projectUploads.set(id, { id, files: new Map(), completed: false, expiresAt: Math.floor(Date.now() / 1000) + 3600 })
      return send(response, 201, {
        status: 'success',
        data: {
          id,
          completed: false,
          frozen: false,
          created_at: Math.floor(Date.now() / 1000),
          expires_at: Math.floor(Date.now() / 1000) + 3600,
          expiresAt: new Date((Math.floor(Date.now() / 1000) + 3600) * 1000).toISOString(),
          limits: { maxFiles: 256, maxFileBytes: 10485760, maxTotalBytes: 10485760 },
          files: [],
          file_count: 0,
          bytes: 0,
          rootCandidates: [],
          manifest_hash: null
        }
      })
    }
    const uploadFilesMatch = /^\/api\/v2\/project-uploads\/([^/]+)\/files$/.exec(path)
    if (request.method === 'PUT' && uploadFilesMatch) {
      const id = decodeURIComponent(uploadFilesMatch[1])
      const session = projectUploads.get(id)
      if (!session) return send(response, 404, { message: 'Project upload not found.' })
      if (session.completed) return send(response, 409, { message: 'The project upload is complete and frozen.' })
      const filePath = url.searchParams.get('path') || ''
      const raw = await rawBody(request)
      const bytes = Buffer.byteLength(raw)
      session.files.set(filePath, raw)
      return send(response, 200, {
        status: 'success',
        data: {
          path: filePath,
          sha256: 'a'.repeat(64),
          bytes,
          file_count: session.files.size,
          total_bytes: [...session.files.values()].reduce((sum, value) => sum + Buffer.byteLength(value), 0),
          idempotent: false
        }
      })
    }
    const uploadCompleteMatch = /^\/api\/v2\/project-uploads\/([^/]+)\/complete$/.exec(path)
    if (request.method === 'POST' && uploadCompleteMatch) {
      const id = decodeURIComponent(uploadCompleteMatch[1])
      const session = projectUploads.get(id)
      if (!session) return send(response, 404, { message: 'Project upload not found.' })
      session.completed = true
      const files = [...session.files.entries()].map(([filePath, contents]) => ({
        path: filePath, sha256: 'a'.repeat(64), bytes: Buffer.byteLength(contents)
      }))
      const rootCandidates = [...session.files.entries()]
        .filter(([filePath, contents]) => /\.ya?ml$/i.test(filePath) && /^kind:\s*Lab\s*$/m.test(contents))
        .map(([filePath]) => filePath)
      return send(response, 200, {
        status: 'success',
        data: {
          id,
          completed: true,
          frozen: true,
          created_at: Math.floor(Date.now() / 1000),
          expires_at: session.expiresAt,
          expiresAt: new Date(session.expiresAt * 1000).toISOString(),
          completed_at: Math.floor(Date.now() / 1000),
          limits: { maxFiles: 256, maxFileBytes: 10485760, maxTotalBytes: 10485760 },
          files,
          file_count: files.length,
          bytes: files.reduce((sum, file) => sum + file.bytes, 0),
          rootCandidates,
          manifest_hash: 'b'.repeat(64)
        }
      })
    }
    const uploadMatch = /^\/api\/v2\/project-uploads\/([^/]+)$/.exec(path)
    if (uploadMatch) {
      const id = decodeURIComponent(uploadMatch[1])
      const session = projectUploads.get(id)
      if (!session) return send(response, 404, { message: 'Project upload not found.' })
      if (request.method === 'DELETE') {
        projectUploads.delete(id)
        return send(response, 200, { status: 'success', data: { id, deleted: true } })
      }
      if (request.method === 'GET') {
        const files = [...session.files.entries()].map(([filePath, contents]) => ({
          path: filePath, sha256: 'a'.repeat(64), bytes: Buffer.byteLength(contents)
        }))
        const rootCandidates = session.completed
          ? [...session.files.entries()]
            .filter(([filePath, contents]) => /\.ya?ml$/i.test(filePath) && /^kind:\s*Lab\s*$/m.test(contents))
            .map(([filePath]) => filePath)
          : []
        return send(response, 200, {
          status: 'success',
          data: {
            id,
            completed: session.completed,
            frozen: session.completed,
            created_at: Math.floor(Date.now() / 1000),
            expires_at: session.expiresAt,
            expiresAt: new Date(session.expiresAt * 1000).toISOString(),
            completed_at: session.completed ? Math.floor(Date.now() / 1000) : null,
            limits: { maxFiles: 256, maxFileBytes: 10485760, maxTotalBytes: 10485760 },
            files,
            file_count: files.length,
            bytes: files.reduce((sum, file) => sum + file.bytes, 0),
            rootCandidates,
            manifest_hash: session.completed ? 'b'.repeat(64) : null
          }
        })
      }
    }
    const projectMatch = /^\/api\/v2\/labs\/([^/]+)\/project$/.exec(path)
    if (projectMatch && request.method === 'GET') {
      const id = decodeURIComponent(projectMatch[1])
      const project = composedProjects.get(id)
      if (!project) return send(response, 404, { message: 'No stored project working copy exists for this lab.' })
      return send(response, 200, { status: 'success', data: projectView(project, true) })
    }
    const projectFilesMatch = /^\/api\/v2\/labs\/([^/]+)\/project\/files$/.exec(path)
    if (projectFilesMatch) {
      const id = decodeURIComponent(projectFilesMatch[1])
      const project = composedProjects.get(id)
      if (!project) return send(response, 404, { message: 'No stored project working copy exists for this lab.' })
      const filePath = url.searchParams.get('path') || ''
      if (!filePath || filePath.startsWith('/') || filePath.includes('..') || filePath.includes('\\')) {
        return send(response, 422, { message: 'Invalid project file path.' })
      }
      if (request.method === 'GET') {
        const contents = project.files.get(filePath)
        if (contents === undefined) return send(response, 404, { message: 'Project file not found.' })
        return send(response, 200, {
          status: 'success',
          data: {
            schemaVersion: 1,
            labId: id,
            path: filePath,
            content: contents,
            sha256: sha256Hex(contents),
            bytes: Buffer.byteLength(contents),
            projectRevision: project.projectRevision,
            root: project.root
          }
        })
      }
      if (request.method === 'PUT') {
        const input = await body(request)
        if (projectConflict) {
          projectConflict = false
          return send(response, 409, {
            message: 'The project was modified by another session.',
            details: { projectRevision: project.projectRevision }
          })
        }
        if (Number(input.projectRevision) !== project.projectRevision) {
          return send(response, 409, {
            message: 'The project was modified by another session.',
            details: { projectRevision: project.projectRevision }
          })
        }
        if (typeof input.content !== 'string') return send(response, 422, { message: 'content must be text.' })
        if (/\.(zip|tar|gz|tgz|7z|rar)$/i.test(filePath)) {
          return send(response, 422, { message: 'Project archives are not accepted.' })
        }
        project.files.set(filePath, input.content)
        project.projectRevision += 1
        lastProjectSave = { labId: id, path: filePath, projectRevision: project.projectRevision }
        return send(response, 200, {
          status: 'success',
          data: {
            ...projectView(project, true),
            file: {
              path: filePath,
              sha256: sha256Hex(input.content),
              bytes: Buffer.byteLength(input.content),
              projectRevision: project.projectRevision
            }
          }
        })
      }
      if (request.method === 'DELETE') {
        const input = await body(request)
        const revision = input.projectRevision ?? Number(url.searchParams.get('projectRevision'))
        if (projectConflict) {
          projectConflict = false
          return send(response, 409, {
            message: 'The project was modified by another session.',
            details: { projectRevision: project.projectRevision }
          })
        }
        if (Number(revision) !== project.projectRevision) {
          return send(response, 409, {
            message: 'The project was modified by another session.',
            details: { projectRevision: project.projectRevision }
          })
        }
        if (!project.files.has(filePath)) return send(response, 404, { message: 'Project file not found.' })
        project.files.delete(filePath)
        if (project.files.size === 0) return send(response, 422, { message: 'A project may not be empty.' })
        project.projectRevision += 1
        return send(response, 200, {
          status: 'success',
          data: {
            ...projectView(project, true),
            deleted: { path: filePath }
          }
        })
      }
    }
    const projectReplaceMatch = /^\/api\/v2\/labs\/([^/]+)\/project\/replace$/.exec(path)
    if (projectReplaceMatch && request.method === 'POST') {
      const id = decodeURIComponent(projectReplaceMatch[1])
      const project = composedProjects.get(id)
      if (!project) return send(response, 404, { message: 'No stored project working copy exists for this lab.' })
      const input = await body(request)
      if (projectConflict) {
        projectConflict = false
        return send(response, 409, {
          message: 'The project was modified by another session.',
          details: { projectRevision: project.projectRevision }
        })
      }
      if (Number(input.projectRevision) !== project.projectRevision) {
        return send(response, 409, {
          message: 'The project was modified by another session.',
          details: { projectRevision: project.projectRevision }
        })
      }
      const session = projectUploads.get(String(input.uploadId || ''))
      if (!session || !session.completed) return send(response, 409, { message: 'The project upload is not complete.' })
      const root = input.root || (session.files.has(project.root) ? project.root : null)
      if (input.root && !session.files.has(String(input.root))) {
        return send(response, 422, { message: 'Project root is not present in the uploaded snapshot.' })
      }
      project.files = new Map(session.files)
      project.root = root
      project.projectRevision += 1
      projectUploads.delete(String(input.uploadId))
      lastProjectSave = { labId: id, replaced: true, projectRevision: project.projectRevision }
      return send(response, 200, { status: 'success', data: projectView(project, true) })
    }
    const compositionMatch = /^\/api\/v2\/labs\/([^/]+)\/composition$/.exec(path)
    if (compositionMatch && request.method === 'GET') {
      const id = decodeURIComponent(compositionMatch[1])
      if (lab.id === id && lab.extensions && lab.extensions.compose) {
        const project = composedProjects.get(id) || null
        return send(response, 200, { status: 'success', data: compositionView(project) })
      }
      return send(response, 404, { message: 'This lab has no composition metadata.' })
    }
    if (path === '/api/v2/projects/plan' && request.method === 'POST') {
      const input = await body(request)
      if (input.labId) {
        const project = composedProjects.get(String(input.labId))
        if (!project) return send(response, 404, { message: 'No stored project working copy exists for this lab.' })
        if (Number(input.projectRevision) !== project.projectRevision) {
          return send(response, 409, {
            message: 'The project was modified by another session.',
            details: { projectRevision: project.projectRevision }
          })
        }
        const counts = (lab.extensions?.compose?.counts) || { nodes: 1, networks: 1, links: 0 }
        const data = {
          valid: true,
          diagnostics: [],
          counts,
          summary: { kind: 'Lab', id: 'composed', name: lab.name, ...counts, instances: 1, allocations: 1, variables: 0 },
          composition: lab.extensions?.compose || {},
          instances: [],
          allocations: lab.extensions?.compose?.allocations || [],
          variables: {},
          instance_tree: lab.extensions?.compose?.instance_tree || {},
          lock: {},
          manifest: lab.extensions?.compose?.manifest || []
        }
        if (input.includeResolved) {
          data.resolved = {
            kind: 'Lab',
            resolved: true,
            format: 'teralab-resolved-v1',
            metadata: { id: 'composed', name: lab.name },
            payload: lab,
            nodes: lab.node_list,
            networks: lab.network_list,
            links: [],
            node_ids: lab.extensions?.compose?.node_ids || {},
            instances: [],
            allocations: data.allocations,
            variables: {},
            instance_tree: data.instance_tree,
            lock: {},
            manifest: data.manifest,
            yaml: 'apiVersion: teralab.io/v2\nkind: ResolvedPlan\nresolved: true\nformat: teralab-resolved-v1\nmetadata:\n  id: composed\n  name: Composed Workspace Lab\n'
          }
        }
        return send(response, 200, { status: 'success', data })
      }
      const session = projectUploads.get(String(input.uploadId || ''))
      if (input.uploadId && (!session || !session.completed)) {
        return send(response, 409, { message: 'The project upload is not complete.' })
      }
      const candidates = session
        ? [...session.files.entries()]
          .filter(([filePath, contents]) => /\.ya?ml$/i.test(filePath) && /^kind:\s*Lab\s*$/m.test(contents))
          .map(([filePath]) => filePath)
        : []
      const root = input.root || (candidates.length === 1 ? candidates[0] : '')
      if (!root) {
        return send(response, 200, {
          data: {
            valid: false,
            diagnostics: [{
              severity: 'error', code: candidates.length > 1 ? 'root_ambiguous' : 'root_required',
              message: 'Choose a project root explicitly.', sourceFile: null, fieldPath: null,
              resourceId: null, line: null
            }],
            counts: { nodes: 0, networks: 0, links: 0 }
          }
        })
      }
      const data = {
        valid: true,
        diagnostics: [],
        counts: { nodes: 1, networks: 0, links: 0 },
        summary: { kind: 'Lab', id: 'project', nodes: 1, networks: 0, links: 0 },
        composition: { kind: 'Lab', definition_id: 'project', project_revision: 1, root },
        instances: [],
        allocations: [],
        variables: {},
        instance_tree: {},
        lock: {},
        manifest: []
      }
      if (input.includeResolved) {
        data.resolved = {
          kind: 'Lab',
          resolved: true,
          format: 'teralab-resolved-v1',
          yaml: 'apiVersion: teralab.io/v2\nkind: ResolvedPlan\nresolved: true\nformat: teralab-resolved-v1\n'
        }
      }
      return send(response, 200, { data })
    }
    if (path === '/api/v2/labs/import' && request.method === 'POST') {
      const raw = await rawBody(request)
      if (raw.trim().startsWith('{')) {
        let input = {}
        try { input = JSON.parse(raw) } catch {}
        const session = projectUploads.get(String(input.uploadId || ''))
        if (!session || !session.completed) {
          return send(response, 409, { message: 'The project upload is not complete.' })
        }
        projectUploads.delete(String(input.uploadId))
        const imported = {
          ...lab,
          id: `projectlab${++projectImportCount}`,
          name: 'Imported Project',
          owner: 'user1',
          owner_username: ownerUsername('user1'),
          path: 'Imported-Project.unl',
          revision: 1,
          format: 'teralab-2',
          running: false,
          running_nodes: 0,
          nodes: 1,
          networks: 0,
          node_list: lab.node_list,
          network_list: [],
          yaml_kind: 'composed',
          composed: true,
          extensions: {
            compose: {
              kind: 'Lab', definition_id: 'project', applied_revision: 1,
              project_revision: 1, project_hash: 'c'.repeat(64), node_ids: {}
            }
          }
        }
        createdLabs.push(imported)
        return send(response, 201, { status: 'success', data: imported, meta: { warnings: [] } })
      }
      if (/filename="[^"]+\.ya?ml"/i.test(raw) || /(?:^|\r?\n)schema:\s*1\s*(?:\r?\n|$)/.test(raw)) {
        const name = yamlName(raw) || 'YAML Lab'
        const counts = yamlCounts(raw)
        const imported = {
          id: `yamllab${++yamlImportCount}`,
          name,
          owner: 'user1',
          path: `${name.replace(/\s+/g, '-')}.unl`,
          revision: 1,
          format: 'teralab-2',
          running: false,
          running_nodes: 0,
          nodes: counts.nodes,
          networks: counts.networks,
          node_list: [],
          network_list: [],
          yaml_kind: 'simple',
          composed: false
        }
        createdLabs.push(imported)
        return send(response, 201, {
          status: 'success',
          data: imported,
          meta: { warnings: yamlWarnings(raw) }
        })
      }
      const filenameMatch = /filename="([^"]+\.unl)"/i.exec(raw)
      const filename = filenameMatch ? filenameMatch[1].replace(/^.*[\\/]/, '') : 'Imported-Lab.unl'
      const importCount = (unlImportCounts.get(filename) || 0) + 1
      unlImportCounts.set(filename, importCount)
      const baseName = filename.replace(/\.unl$/i, '') || 'Imported Lab'
      // targetPath() would select filename-2.unl on collision; the real import
      // also suffixes the display name for clarity. Ids remain distinct.
      const displayName = importCount === 1 ? baseName : `${baseName}-${importCount}`
      const imported = {
        ...lab,
        id: `importlab${importCount}`,
        name: displayName,
        owner: lab.owner,
        owner_username: ownerUsername(lab.owner),
        path: `${displayName}.unl`,
        format: 'eve-ng',
        nodes: 0,
        networks: 0,
        node_list: [],
        network_list: [],
        extensions: undefined,
        yaml_kind: null,
        composed: false
      }
      createdLabs.push(imported)
      return send(response, 201, {
        status: 'success',
        data: imported,
        meta: { warnings: [
          { type: 'image_unmapped', node: 'R1', message: 'image "veos" is not mapped to a stored image.' },
          { type: 'network_unsupported', network: '2', message: 'Network "Cloud" uses type "pnet0".' }
        ] }
      })
    }
    if (path === '/api/v2/labs/validate' && request.method === 'POST') {
      const input = await body(request)
      const text = String(input.yaml || '')
      const counts = yamlCounts(text)
      const errors = []
      if (!text.trim()) errors.push('YAML document is empty.')
      const schema = /(?:^|\r?\n)schema:\s*([^\r\n]+)/.exec(text)
      if (text.trim() && (!schema || schema[1].trim() !== '1')) errors.push('schema must be 1.')
      lastValidate = { filename: input.filename || '', valid: errors.length === 0 }
      return send(response, 200, {
        data: {
          valid: errors.length === 0,
          errors,
          warnings: yamlWarnings(text),
          counts
        }
      })
    }
    const applyMatch = /^\/api\/v2\/labs\/([^/]+)\/apply$/.exec(path)
    if (request.method === 'POST' && applyMatch) {
      if (hasHostNetworkLab() && sessionUser(request)?.role !== 'admin') {
        return hostPolicyDeny(response, 'apply-host', 403,
          'Only an administrator may apply YAML to a lab containing a host network.')
      }
      const id = decodeURIComponent(applyMatch[1])
      const input = await body(request)
      const states = nodeStates[id] || {}
      if (Object.values(states).some((state) => state === 'running')) {
        return send(response, 409, { message: 'Stop and wipe the lab before applying YAML.' })
      }
      if (Number(input.revision) !== Number(lab.revision)) {
        return send(response, 409, {
          message: 'The lab was modified by another session.',
          details: { revision: lab.revision }
        })
      }
      if (input.projectRevision !== undefined) {
        const project = composedProjects.get(id)
        if (!project) return send(response, 404, { message: 'No stored project working copy exists for this lab.' })
        if (Number(input.projectRevision) !== project.projectRevision) {
          return send(response, 409, {
            message: 'The project was modified by another session.',
            details: { projectRevision: project.projectRevision }
          })
        }
        const revision = lab.revision + 1
        const hash = composedManifestHash(project.root, project.files)
        project.applied = {
          lab_revision: revision,
          project_revision: project.projectRevision,
          project_hash: hash
        }
        const oldCompose = lab.extensions?.compose || {}
        const composition = {
          ...oldCompose,
          applied_revision: revision,
          project_revision: project.projectRevision,
          project_hash: hash,
          counts: oldCompose.counts || { nodes: 1, networks: 1, links: 0 }
        }
        lab = {
          ...lab,
          name: 'Composed Applied Lab',
          revision,
          nodes: 1,
          networks: 1,
          node_list: lab.node_list.map((node, index) => (
            index === 0 ? { ...node, config: 'composed-applied' } : node
          )),
          extensions: { compose: composition }
        }
        nodeStates[id] = {}
        lastComposedApply = { id, revision, projectRevision: project.projectRevision }
        return send(response, 200, { status: 'success', data: lab, meta: { warnings: [] } })
      }
      if (input.uploadId !== undefined) {
        const project = composedProjects.get(id)
        const session = projectUploads.get(String(input.uploadId || ''))
        if (!project) return send(response, 404, { message: 'No stored project working copy exists for this lab.' })
        if (!session || !session.completed) return send(response, 409, { message: 'The project upload is not complete.' })
        project.files = new Map(session.files)
        project.root = input.root || project.root
        project.projectRevision += 1
        projectUploads.delete(String(input.uploadId))
        const revision = lab.revision + 1
        const hash = composedManifestHash(project.root, project.files)
        project.applied = {
          lab_revision: revision,
          project_revision: project.projectRevision,
          project_hash: hash
        }
        const oldCompose = lab.extensions?.compose || {}
        lab = {
          ...lab,
          name: 'Composed Applied Lab',
          revision,
          extensions: {
            compose: {
              ...oldCompose,
              applied_revision: revision,
              project_revision: project.projectRevision,
              project_hash: hash
            }
          }
        }
        nodeStates[id] = {}
        lastComposedApply = { id, revision, projectRevision: project.projectRevision }
        return send(response, 200, { status: 'success', data: lab, meta: { warnings: [] } })
      }
      const text = String(input.yaml || '')
      const counts = yamlCounts(text)
      const revision = lab.revision + 1
      const networkList = Array.from({ length: Math.max(0, counts.networks) }, (_, index) => ({
        id: String(index + 1),
        name: `net-${index + 1}`,
        type: 'bridge'
      }))
      const nodeList = Array.from({ length: Math.max(0, counts.nodes) }, (_, index) => ({
        id: String(index + 1),
        name: `N${index + 1}`,
        type: 'iol',
        template: 'iol',
        image: '',
        console: 'telnet',
        cpu: 1,
        ram: 256,
        uuid: '',
        platform: '',
        left: 120 + (index % 4) * 180,
        top: 100 + Math.floor(index / 4) * 120,
        interfaces: [{
          id: 0,
          name: 'Ethernet0/0',
          type: 'ethernet',
          network_id: networkList.length ? networkList[index % networkList.length].id : ''
        }]
      }))
      lab = {
        ...lab,
        name: yamlName(text) || lab.name,
        revision,
        nodes: nodeList.length,
        networks: networkList.length,
        node_list: nodeList,
        network_list: networkList,
        extensions: {
          ...lab.extensions,
          source: {
            kind: 'yaml',
            name: input.filename || 'lab.yaml',
            sha256: 'f'.repeat(64),
            revision,
            text
          }
        }
      }
      nodeStates[id] = {}
      lastYamlApply = { id, filename: input.filename || 'lab.yaml', revision, yaml: text }
      return send(response, 200, { status: 'success', data: lab, meta: { warnings: yamlWarnings(text) } })
    }
    if (path === '/api/v2/labs/trash' && request.method === 'GET') {
      return send(response, 200, { data: trash })
    }
    if (path.startsWith('/api/v2/labs/trash/') && request.method === 'DELETE') {
      trash = []
      return send(response, 200, { status: 'success' })
    }
    if (path === '/api/v2/labs/trashed1/restore' && request.method === 'POST') {
      trash = []
      return send(response, 200, { status: 'success', data: { ...lab, id: 'trashed1', name: 'Trashed Lab' } })
    }
    if (path === '/api/v2/labs/lab2' && request.method === 'GET') {
      lab2GetCount += 1
      return send(response, 200, { data: lab2 })
    }
    if (path === '/api/v2/labs/lab2' && request.method === 'PUT') {
      lab2PutCount += 1
      const input = await body(request)
      lab2Puts.push({
        name: input.name || lab2.name,
        revision: input.revision,
        node_ids: (input.nodes || []).map((node) => String(node.id)),
        node_names: (input.nodes || []).map((node) => String(node.name || ''))
      })
      if (input.revision !== lab2.revision) {
        return send(response, 409, { message: 'The lab was modified by another session.', details: { revision: lab2.revision } })
      }
      lab2 = {
        ...lab2,
        name: input.name || lab2.name,
        revision: lab2.revision + 1,
        node_list: input.nodes || lab2.node_list,
        network_list: input.networks || lab2.network_list,
        nodes: (input.nodes || lab2.node_list).length,
        networks: (input.networks || lab2.network_list).length
      }
      return send(response, 200, { status: 'success', data: lab2 })
    }
    if (path === '/api/v2/labs/lab1' && request.method === 'GET') {
      return send(response, 200, { data: lab })
    }
    const createdLabMatch = /^\/api\/v2\/labs\/([^/]+)$/.exec(path)
    if (request.method === 'GET' && createdLabMatch) {
      const createdId = decodeURIComponent(createdLabMatch[1])
      const created = createdLabs.find((candidate) => candidate.id === createdId)
      if (created) {
        return send(response, 200, {
          data: { ...created, node_list: created.node_list || [], network_list: created.network_list || [] }
        })
      }
    }
    const nodesMatch = /^\/api\/v2\/labs\/([^/]+)\/nodes$/.exec(path)
    if (request.method === 'GET' && nodesMatch) {
      if (statusUnavailable) return send(response, 503, { message: 'Node status is temporarily unavailable.' })
      const labId = decodeURIComponent(nodesMatch[1])
      const states = nodeStates[labId] || {}
      const nodeList = labId === 'lab1' ? lab.node_list : (labId === 'lab2' ? lab2.node_list : [])
      return send(response, 200, {
        status: 'success',
        data: {
          lab_id: labId,
          nodes: nodeList.map((node) => ({
            node_id: String(node.id),
            agent_id: `agent-${labId}`,
            name: node.name || String(node.id),
            type: node.type || 'qemu',
            state: states[String(node.id)] || (lab.running ? 'running' : 'stopped')
          }))
        }
      })
    }
    if (path === '/api/v2/labs/lab1' && request.method === 'PUT') {
      lab1PutCount += 1
      const input = await body(request)
      if (conflict) {
        conflict = false
        return send(response, 409, { message: 'The lab was modified by another session.', details: { revision: lab.revision + 9 } })
      }
      if (input.revision !== lab.revision) {
        return send(response, 409, { message: 'The lab was modified by another session.', details: { revision: lab.revision } })
      }
      const violation = ramViolation(input.nodes)
      if (violation) return send(response, 422, {
        code: 422,
        status: 'error',
        message: violation.message,
        details: violation.details,
        request_id: 'req-mock-ram'
      })
      const HOST_CHANGE = 'Only an administrator may add or change a host network.'
      const previousHosts = new Map(lab.network_list
        .filter((network) => network.type === 'host')
        .map((network) => [String(network.id), String(network.uplink || '')]))
      const incoming = Array.isArray(input.networks) ? input.networks : lab.network_list
      const nextHosts = new Map(incoming
        .filter((network) => network.type === 'host')
        .map((network) => [String(network.id), String(network.uplink || '')]))
      const isAdmin = sessionUser(request)?.role === 'admin'
      const hostsChanged = nextHosts.size !== previousHosts.size
        || [...nextHosts].some(([id, uplink]) => previousHosts.get(id) !== uplink)
      if (!isAdmin && hostsChanged) return hostPolicyDeny(response, 'save-host', 403, HOST_CHANGE)
      for (const network of incoming) {
        if (network.type === 'host') {
          // An unchanged binding must remain editable/offline-safe; only a new
          // or re-pointed binding asks the agent for the allowlist.
          if (hostsChanged && hostAgentUnreachable) {
            return hostPolicyDeny(response, 'save-host-agent', 503, 'The agent is unreachable; the host uplink allowlist cannot be checked.')
          }
          if (hostsChanged && !hostUplinks.includes(String(network.uplink || ''))) {
            return hostPolicyDeny(response, 'save-host-uplink', 422,
              `Host uplink "${network.uplink || ''}" is not configured on the agent.`)
          }
        } else if (network.uplink) {
          return hostPolicyDeny(response, 'save-host-uplink', 422,
            'A network may not set an uplink unless its type is "host".')
        }
      }
      lab = {
        ...lab,
        name: input.name || lab.name,
        revision: lab.revision + 1,
        node_list: input.nodes || lab.node_list,
        network_list: input.networks || lab.network_list,
        nodes: (input.nodes || lab.node_list).length,
        networks: (input.networks || lab.network_list).length
      }
      return send(response, 200, { status: 'success', data: lab })
    }
    if (path === '/api/v2/labs/lab1/start' || path === '/api/v2/labs/lab1/stop' || path === '/api/v2/labs/lab1/wipe') {
      const action = path.split('/').pop()
      if (action === 'start') {
        for (const network of lab.network_list.filter((entry) => entry.type === 'host')) {
          if (hostAgentUnreachable || hostBridgeMissing || !hostUplinks.includes(String(network.uplink || ''))) {
            return hostPolicyDeny(response, 'start-host', 422,
              `Network "${network.name}" has host uplink "${network.uplink || ''}" that is not an available Linux bridge on the agent.`)
          }
        }
      }
      lab = {
        ...lab,
        running: action === 'start',
        running_nodes: action === 'start' ? lab.node_list.length : 0
      }
      for (const node of lab.node_list) {
        nodeStates.lab1[String(node.id)] = action === 'start' ? 'running' : 'stopped'
      }
      return send(response, 202, { status: 'success', job_id: 'job1', data: { lab_id: 'lab1', [action]: [] } })
    }
    if (path === '/api/v2/jobs/job1') {
      return send(response, 200, { data: { id: 'job1', state: 'succeeded', progress: 100, type: 'lab.start' } })
    }
    if (path === '/api/v2/jobs') return send(response, 200, { data: [] })
    if (path === '/api/v2/templates') {
      return send(response, 200, { data: [
        { id: 'linux', name: 'Linux', kind: 'qemu', source: 'builtin', defaults: { cpu: 1, ram: 512, ethernet: 4, console: 'telnet' } },
        { id: 'iol', name: 'Cisco IOL', kind: 'iol', source: 'builtin', icon: 'Router.png', defaults: { ethernet: 2, serial: 2, console: 'telnet' } },
        { id: 'vpcs', name: 'VPCS', kind: 'vpcs', source: 'builtin', defaults: { ethernet: 1, console: 'telnet' } },
        { id: 'frr', name: 'FRR Router', kind: 'docker', options: { docker: { image: 'frrouting/frr:v8.4.1' } }, defaults: { cpu: 1, ram: 256, ethernet: 1, console: 'telnet' }, icon: 'Router.png', source: 'builtin' }
      ] })
    }
    // Locally pulled container images; administrator-only and reference-only.
    if (path === '/api/v2/docker/images' && request.method === 'GET') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      return send(response, 200, { data: [
        { reference: 'frrouting/frr:v8.4.1' },
        { reference: 'alpine:3.20' }
      ] })
    }
    if (path === '/api/v2/labs/lab1/snapshots' && request.method === 'GET') return send(response, 200, { data: snapshots })
    if (path === '/api/v2/labs/lab1/snapshots' && request.method === 'POST') {
      const input = await body(request)
      const snapshot = { id: `snap${snapshots.length + 1}`, lab_id: 'lab1', name: input.name || 'Snapshot', revision: lab.revision, created_at: Math.floor(Date.now() / 1000) }
      snapshots = [snapshot, ...snapshots]
      return send(response, 201, { status: 'success', data: snapshot })
    }
    if (path.startsWith('/api/v2/labs/lab1/snapshots/') && path.endsWith('/restore')) {
      if (hasHostNetworkLab() && sessionUser(request)?.role !== 'admin') {
        return hostPolicyDeny(response, 'restore-host', 403,
          'Only an administrator may restore a lab containing a host network.')
      }
      return send(response, 200, { status: 'success', data: lab })
    }
    if (path === '/api/v2/labs/lab1/duplicate' && request.method === 'POST') {
      if (hasHostNetworkLab() && sessionUser(request)?.role !== 'admin') {
        return hostPolicyDeny(response, 'duplicate-host', 403,
          'Only an administrator may duplicate a lab containing a host network.')
      }
      return send(response, 201, { status: 'success', data: { ...lab, id: 'dup1', name: `${lab.name} copy` } })
    }
    if (path.startsWith('/api/v2/labs/lab1/snapshots/') && request.method === 'DELETE') {
      snapshots = []
      return send(response, 200, { status: 'success' })
    }
    const nodeControlMatch = /^\/api\/v2\/labs\/([^/]+)\/nodes\/([^/]+)\/(start|stop|wipe)$/.exec(path)
    if (request.method === 'POST' && nodeControlMatch) {
      const [, labId, nodeId, action] = nodeControlMatch
      const states = nodeStates[labId] || (nodeStates[labId] = {})
      states[decodeURIComponent(nodeId)] = action === 'start' ? 'running' : 'stopped'
      return send(response, 200, { status: 'success', data: { state: 'ok' } })
    }
    const nodeConsoleMatch = /^\/api\/v2\/labs\/([^/]+)\/nodes\/([^/]+)\/console$/.exec(path)
    if (request.method === 'POST' && nodeConsoleMatch) {
      const labId = decodeURIComponent(nodeConsoleMatch[1])
      const nodeId = decodeURIComponent(nodeConsoleMatch[2])
      const node = lab.node_list.find((candidate) => String(candidate.id) === nodeId)
      const kind = node?.console === 'vnc' ? 'vnc' : 'telnet'
      const token = `mock${++consoleIssued}`
      consoleRequests += 1
      consoleTokens.set(token, { labId, nodeId, kind, revoked: false })
      return send(response, 200, {
        data: {
          kind,
          token,
          ws_path: kind === 'vnc'
            ? `/ws/vnc?lab=${encodeURIComponent(labId)}&node=${encodeURIComponent(nodeId)}`
            : `/ws/console?lab=${encodeURIComponent(labId)}&node=${encodeURIComponent(nodeId)}`,
          expires_in: 300,
          ...(kind === 'vnc' ? { password: 'mock-vnc-password' } : {})
        }
      })
    }
    const captureCreateMatch = /^\/api\/v2\/labs\/([^/]+)\/nodes\/([^/]+)\/interfaces\/([^/]+)\/captures$/.exec(path)
    if (request.method === 'POST' && captureCreateMatch) {
      const [, encodedLab, encodedNode, encodedIndex] = captureCreateMatch
      const labId = decodeURIComponent(encodedLab)
      const nodeId = decodeURIComponent(encodedNode)
      const index = Number(decodeURIComponent(encodedIndex))
      const input = await body(request)
      const limits = {
        max_packets: Number(input.max_packets) || 100000,
        max_bytes: Number(input.max_bytes) || 16777216,
        max_seconds: Number(input.max_seconds) || 300,
        snaplen: Number(input.snaplen) || 0
      }
      if (input.delivery === 'desktop') {
        if (input.code_challenge_method !== 'S256' || !/^[A-Za-z0-9_-]{43}$/.test(String(input.code_challenge || ''))) {
          return send(response, 422, { message: 'Invalid desktop PKCE parameters.' })
        }
        const launchId = String(input.launch_id || '')
        const launchCode = `mocklaunch${++captureDesktopCreates}`
        desktopLaunches.set(launchId, { launchCode, used: false, labId, nodeId, index })
        captureRequests += 1
        return send(response, 201, {
          data: {
            id: `cap${captureDesktopCreates}`,
            launch_id: launchId,
            launch_code: launchCode,
            expires_in: 60,
            exchange_path: '/api/v2/capture/desktop/exchange',
            limits
          }
        })
      }
      if (captureMode === 'reject') return send(response, 409, { message: 'Capture is unavailable.' })
      const token = `mockcap${++captureIssued}`
      captureTokens.set(token, { labId, nodeId, index, used: false, mode: captureMode })
      captureRequests += 1
      return send(response, 201, {
        data: {
          id: `cap${captureIssued}`,
          token,
          expires_in: 60,
          format: 'pcapng',
          interface_index: index,
          stream_method: 'POST',
          stream_path: '/capture/stream',
          stream_header: 'X-TeraLab-Capture-Token',
          ws_path: '/ws/capture',
          subprotocol: `teralab.capture.${token}`,
          limits
        }
      })
    }
    const captureStopMatch = /^\/api\/v2\/labs\/([^/]+)\/nodes\/([^/]+)\/interfaces\/([^/]+)\/captures\/([^/]+)$/.exec(path)
    if (request.method === 'DELETE' && captureStopMatch) {
      captureStops += 1
      for (const record of captureTokens.values()) record.used = true
      return send(response, 200, { status: 'success' })
    }
    if (request.method === 'POST' && path === '/api/v2/capture/desktop/exchange') {
      const input = await body(request)
      const launch = desktopLaunches.get(String(input.launch_id || ''))
      if (!launch || launch.used || launch.launchCode !== String(input.launch_code || '') || typeof input.code_verifier !== 'string') {
        return send(response, 400, { message: 'Desktop launch proof was rejected.' })
      }
      launch.used = true
      captureExchanges += 1
      const token = `mockcap${++captureIssued}`
      captureTokens.set(token, { labId: launch.labId, nodeId: launch.nodeId, index: launch.index, used: false, mode: captureMode })
      return send(response, 200, {
        data: {
          id: `cap${captureIssued}`,
          token,
          expires_in: 60,
          format: 'pcapng',
          stream_path: '/capture/stream',
          stream_header: 'X-TeraLab-Capture-Token',
          limits: { max_packets: 100000, max_bytes: 16777216, max_seconds: 300, snaplen: 0 }
        }
      })
    }
    const assistantMatch = /^\/api\/v2\/labs\/([^/]+)\/ai\/assistant$/.exec(path)
    if (assistantMatch && request.method === 'POST') {
      const actor = sessionUser(request)
      if (!actor) return send(response, 401, { message: 'Authentication required.' })
      if (!aiFeature.enabled) {
        return send(response, 409, { message: 'The AI assistant is disabled by an administrator.' })
      }
      const input = await body(request)
      const labId = decodeURIComponent(assistantMatch[1])
      const action = typeof input.action === 'string' && input.action !== '' ? input.action : 'followup'
      const revision = Number.isInteger(input.revision) ? input.revision : 1
      aiAssistantRequests.push({
        lab_id: labId,
        action,
        revision,
        message: typeof input.message === 'string' ? input.message : ''
      })
      return send(response, 200, {
        status: 'success',
        data: {
          lab_id: labId,
          revision,
          action,
          answer: aiAssistantAnswer || 'R1 is connected to Net-1 at the saved revision.',
          truncated: aiAssistantTruncated,
          truncation_reason: aiAssistantTruncated ? aiAssistantTruncationReason : null,
          model: 'test-model',
          provider: 'local',
          provider_label: 'Local approved model',
          evidence: [
            {
              tool: 'get_lab_topology',
              summary: 'Topology: 1 node, 1 network',
              revision,
              counts: { nodes: 1, networks: 1, links: 1 }
            }
          ],
          warnings: [],
          context: {
            bytes: 420,
            truncated: false,
            includes_node_configs: false,
            includes_console_output: false,
            sent_to_external_model: true
          }
        }
      })
    }
    if (path === '/api/v2/ai/enabled' && request.method === 'PUT') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      if (aiRuntimeFail) return send(response, 500, { message: 'AI runtime update failed.' })
      const input = await body(request)
      if (Object.keys(input).some((key) => key !== 'enabled') || typeof input.enabled !== 'boolean') {
        return send(response, 422, { message: 'enabled must be a boolean.' })
      }
      aiFeature.override = input.enabled
      aiFeature.enabled = input.enabled
      aiRuntimeUpdates += 1
      aiLastRuntime = { enabled: input.enabled, default_enabled: aiFeature.defaultEnabled }
      return send(response, 200, {
        status: 'success',
        data: {
          ai_enabled: aiFeature.enabled,
          ai_enabled_default: aiFeature.defaultEnabled,
          ai_enabled_override: aiFeature.override
        }
      })
    }
    if (path === '/api/v2/ai/settings' && request.method === 'GET') {
      const actor = sessionUser(request)
      if (!actor) return send(response, 401, { message: 'Authentication required.' })
      if (aiFailLoad) return send(response, 500, { message: 'AI settings are temporarily unavailable.' })
      return send(response, 200, { data: aiStateForUser(actor.username) })
    }
    if (path === '/api/v2/ai/settings' && request.method === 'PUT') {
      const actor = sessionUser(request)
      if (!actor) return send(response, 401, { message: 'Authentication required.' })
      if (aiFailLoad) return send(response, 500, { message: 'AI settings are temporarily unavailable.' })
      const input = await body(request)
      aiStateForUser(actor.username)
      const stored = aiSettingsByUser.get(actor.username)
      if (typeof input.mcp_server === 'string') {
        stored.settings.mcp_server = input.mcp_server
        stored.settings.mcp_server_url = input.mcp_server === 'builtin' ? '/mcp' : stored.settings.mcp_server_url
        stored.settings.mcp_server_approved = input.mcp_server !== ''
      }
      const previousProvider = stored.settings.provider
      const previousEndpoint = stored.settings.endpoint
      if (typeof input.provider === 'string') {
        const selected = aiAllProviders().find((provider) => provider.id === input.provider)
        stored.settings.provider = input.provider
        stored.settings.endpoint = input.provider
          ? (typeof input.endpoint === 'string' && input.endpoint !== '' ? input.endpoint : (selected?.url || ''))
          : ''
        stored.settings.provider_endpoint_approved = !!selected && selected.url === stored.settings.endpoint
      }
      const targetChanged = stored.settings.provider !== previousProvider
        || stored.settings.endpoint !== previousEndpoint
      if (typeof input.model === 'string') stored.settings.model = input.model
      if (typeof input.mcp_token === 'string' && input.mcp_token !== '') stored.configured.mcp_token = true
      if (input.clear_mcp_token === true) stored.configured.mcp_token = false
      if (targetChanged) {
        stored.configured.provider_api_key = false
      }
      if (typeof input.provider_api_key === 'string' && input.provider_api_key !== '') stored.configured.provider_api_key = true
      if (input.clear_provider_api_key === true) stored.configured.provider_api_key = false
      stored.settings.updated_at = Math.floor(Date.now() / 1000)
      aiSettingsPuts += 1
      aiLastSave = {
        provider: stored.settings.provider,
        endpoint: stored.settings.endpoint,
        model: stored.settings.model,
        has_provider_api_key: typeof input.provider_api_key === 'string' && input.provider_api_key !== '',
        has_mcp_token: typeof input.mcp_token === 'string' && input.mcp_token !== ''
      }
      return send(response, 200, { status: 'success', data: aiStateForUser(actor.username) })
    }
    if (path === '/api/v2/ai/providers' && request.method === 'POST') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const input = await body(request)
      const rawUrl = typeof input.url === 'string' ? input.url.trim() : ''
      if (!/^https?:\/\//i.test(rawUrl)) {
        return send(response, 422, { message: 'Provider URL must use HTTP or HTTPS.' })
      }
      let url = rawUrl.replace(/\/+$/, '')
      try {
        const parsed = new URL(url)
        if (!['http:', 'https:'].includes(parsed.protocol) || parsed.username || parsed.password
          || parsed.search || parsed.hash) {
          return send(response, 422, { message: 'Provider URL is not valid.' })
        }
        const defaultPort = parsed.protocol === 'https:' ? 443 : 80
        const port = parsed.port ? Number(parsed.port) : defaultPort
        const origin = `${parsed.protocol}//${parsed.hostname}:${port}`
        const hostname = parsed.hostname.toLowerCase()
        const ipv4Loopback = /^127\./.test(hostname)
        const ipv4Private = /^(?:10\.|192\.168\.|172\.(?:1[6-9]|2\d|3[01])\.)/.test(hostname)
        const ipv6Private = hostname.startsWith('[') && /^\[f[cd]/i.test(hostname)
        const ipv6Loopback = hostname === '[::1]'
        const ineligible = /^(?:169\.254\.|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|0\.|22[4-9]\.|2[3-5]\d\.)/.test(hostname)
          || hostname.startsWith('[') && /^\[(?:fe80|ff|2001:db8|::ffff)/i.test(hostname)
          || /\.(?:local|localhost|internal|lan|home|home\.arpa)$/i.test(hostname)
        if (ineligible) {
          return send(response, 422, { message: 'Provider URL destination is not eligible for model provider access.' })
        }
        if (ipv4Loopback || ipv6Loopback) {
          if (!aiProviderLanOrigins.includes(origin)) {
            return send(response, 422, {
              message: 'Provider URL host is not public; loopback literals require the operator allowlist or a config/environment provider entry.'
            })
          }
        } else if (ipv4Private || ipv6Private) {
          if (typeof input.confirm_lan_origin === 'string' && input.confirm_lan_origin !== ''
            && input.confirm_lan_origin !== origin) {
            return send(response, 422, { message: `LAN confirmation must exactly match the canonical origin ${origin}.` })
          }
          if (input.confirm_lan_origin !== origin) {
            return send(response, 422, {
              message: `Provider URL is a private LAN endpoint; confirm the exact origin ${origin} to approve this managed provider.`
            })
          }
        }
        if (parsed.pathname === '' || parsed.pathname === '/') {
          url = `${parsed.protocol}//${parsed.host}/v1`
        }
      } catch {
        return send(response, 422, { message: 'Provider URL must be a valid HTTP or HTTPS URL.' })
      }
      if (aiAllProviders().some((provider) => provider.url === url)) {
        return send(response, 422, { message: 'A model provider with this endpoint already exists.' })
      }
      const labelRaw = typeof input.label === 'string' ? input.label.trim() : ''
      let label = labelRaw
      if (label === '') {
        try { label = new URL(url).hostname } catch { label = 'model-provider' }
      }
      if (aiAllProviders().some((provider) => provider.label.toLowerCase() === label.toLowerCase())) {
        return send(response, 422, { message: 'A model provider with this label already exists; choose a distinct label.' })
      }
      const provider = {
        id: `custom-${++aiProviderSeq}`,
        label,
        url,
        models: [],
        source: 'database',
        read_only: false
      }
      aiCreatedProviders.push(provider)
      aiProviderCreates += 1
      aiLastProviderAdd = {
        url,
        label,
        has_lan_confirmation: typeof input.confirm_lan_origin === 'string' && input.confirm_lan_origin !== '',
        confirm_lan_origin: typeof input.confirm_lan_origin === 'string' ? input.confirm_lan_origin : ''
      }
      return send(response, 201, { status: 'success', data: { provider: { ...provider } } })
    }
    if (path.startsWith('/api/v2/ai/providers/') && request.method === 'DELETE') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const id = decodeURIComponent(path.slice('/api/v2/ai/providers/'.length))
      if (aiConfigProviders.some((provider) => provider.id === id)) {
        return send(response, 409, { message: 'Configuration-defined model providers are read-only.' })
      }
      const index = aiCreatedProviders.findIndex((provider) => provider.id === id)
      if (index < 0) return send(response, 404, { message: 'Model provider not found.' })
      aiCreatedProviders.splice(index, 1)
      for (const stored of aiSettingsByUser.values()) {
        if (stored.settings.provider === id) {
          stored.settings.provider_endpoint_approved = false
          stored.configured.provider_api_key = false
        }
      }
      aiProviderDeletes += 1
      return send(response, 200, { status: 'success', data: { removed: id } })
    }
    if (path === '/api/v2/ai/models' && request.method === 'POST') {
      const actor = sessionUser(request)
      if (!actor) return send(response, 401, { message: 'Authentication required.' })
      if (!aiFeature.enabled) {
        return send(response, 409, { message: 'The AI assistant is disabled by an administrator.' })
      }
      const input = await body(request)
      const providerId = typeof input.provider === 'string' ? input.provider.trim() : ''
      const provider = aiAllProviders().find((candidate) => candidate.id === providerId)
      if (!provider) {
        return send(response, 422, { message: 'The selected model provider is not approved by an administrator.' })
      }
      aiModelDiscoveries.push({
        provider: providerId,
        has_api_key: typeof input.api_key === 'string' && input.api_key !== ''
      })
      if (aiDiscoverDelayScenario === 'slow') {
        // Fixed trusted test-only latency; never derived from request input.
        await new Promise((resolve) => setTimeout(resolve, 1000))
      }
      if (aiDiscoverFail) {
        return send(response, 502, { message: 'Model discovery failed (HTTP 500). Check the provider URL and API key.' })
      }
      if (aiDiscoverEmpty) {
        return send(response, 200, {
          status: 'success',
          data: {
            provider: provider.id,
            label: provider.label,
            url: provider.url,
            source: provider.source,
            models: [],
            truncated: false
          }
        })
      }
      const models = provider.source === 'config'
        ? [...provider.models]
        : [`${provider.id}-model`, 'shared-model']
      return send(response, 200, {
        status: 'success',
        data: {
          provider: provider.id,
          label: provider.label,
          url: provider.url,
          source: provider.source,
          models,
          truncated: false
        }
      })
    }
    if (path === '/api/v2/ai/test' && request.method === 'POST') {
      const actor = sessionUser(request)
      if (!actor) return send(response, 401, { message: 'Authentication required.' })
      const input = await body(request)
      const target = input.target === 'model' ? 'model' : 'mcp'
      if (!aiFeature.enabled) {
        return send(response, 409, { message: 'The AI assistant is disabled by an administrator.' })
      }
      aiTestRequests.push(target)
      return send(response, 200, {
        status: 'success',
        data: {
          ok: true,
          target,
          message: target === 'model' ? 'Model connection succeeded.' : 'MCP connection succeeded.'
        }
      })
    }
    if (path === '/api/v2/system/host') {
      if (sessionUser(request)?.role !== 'admin') hostNonAdminRequests += 1
      const actor = requireAdmin(request, response)
      if (!actor) return
      hostRequests += 1
      if (hostAgentUnreachable) {
        return send(response, 503, { message: 'The agent is unreachable.' })
      }
      return send(response, 200, { data: {
        load1: 0.2, load5: 0.1, load15: 0.1, cpu_usage_percent: 12.5,
        disk_free_bytes: 1000000, disk_total_bytes: 2000000, nodes: [],
        engines: [{ name: 'qemu', available: true, version: '10.0' }, { name: 'dynamips', available: false, version: '' }],
        host_uplinks: [...hostUplinks],
        interfaces: [
          { name: 'eth0', up: true, mac: '00:11:22:33:44:55', addresses: ['192.0.2.10'], bridge: false, uplink: false },
          ...hostUplinks.map((name) => ({
            name, up: true, mac: '02:00:00:00:00:01', addresses: [], bridge: !hostBridgeMissing, uplink: true
          }))
        ]
      } })
    }
    if (path === '/api/v2/system/settings' && request.method === 'GET') {
      const actor = sessionUser(request)
      const payload = { ...settings }
      if (actor?.role !== 'admin') {
        delete payload.turnstile_secret_key
        for (const key of ADMIN_ONLY_SETTINGS) delete payload[key]
      }
      return send(response, 200, { data: payload })
    }
    if (path === '/api/v2/system/settings' && request.method === 'PUT') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      settings = { ...settings, ...(await body(request)) }
      systemSettingsPuts += 1
      return send(response, 200, { status: 'success', data: settings })
    }
    if (path === '/api/v2/system/demo/status' && request.method === 'GET') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      return send(response, 200, {
        data: {
          last_sweep_at: demo.lastSweepAt,
          mem_available_mb: demo.memAvailableMb,
          guests_active: users.filter((user) => user.guest).length,
          demo_nodes_running: demo.nodesRunning,
          guest_labs: 2,
          guest_lab_bytes: 1572864,
          guest_snapshots: 1
        }
      })
    }
    if (path === '/api/v2/system/maintenance' && request.method === 'POST') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      return send(response, 200, {
        data: {
          sessions_deleted: 1,
          login_attempts_deleted: 0,
          audit_log_deleted: 2,
          jobs_deleted: 0,
          snapshots_deleted: 1,
          trash_deleted: 0
        }
      })
    }
    if (path === '/api/v2/system/demo/sweep' && request.method === 'POST') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      demo.lastSweepAt = Math.floor(Date.now() / 1000)
      demo.memAvailableMb = 6144
      demo.nodesRunning = 0
      lastDemoSweep = {
        guests_purged: 2, labs_wiped: 3, nodes_reaped: 1, labs_failed: 0,
        mem_available_mb: demo.memAvailableMb, guest_files_removed: 4, snapshots_removed: 2
      }
      return send(response, 200, { data: lastDemoSweep })
    }
    if (path === '/api/v2/system/logs') return send(response, 200, { data: { source: 'api', lines: ['mock log line'], size: 14, modified: 0 } })
    if (path === '/api/v2/system/tokens' && request.method === 'GET') return send(response, 200, { data: tokens })
    if (path === '/api/v2/system/tokens' && request.method === 'POST') {
      const input = await body(request)
      const token = { id: 'tok1', name: input.name || 'token', token: 'tl_mock_token', scopes: input.scopes || ['read'], created_at: Math.floor(Date.now() / 1000), last_used_at: null, expires_at: null }
      tokens = [token, ...tokens]
      return send(response, 201, { status: 'success', data: token })
    }
    if (path.startsWith('/api/v2/system/tokens/') && request.method === 'DELETE') {
      tokens = []
      return send(response, 200, { status: 'success' })
    }
    if (path === '/api/v2/images' && request.method === 'GET') return send(response, 200, { data: images })
    if (path === '/api/v2/images' && request.method === 'POST') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const image = {
        id: 'img1',
        kind: 'qemu',
        name: 'base',
        reference: 'base.qcow2',
        path: '/var/lib/teralab/images/qemu/base.qcow2',
        sha256: 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789',
        size: 1048576,
        virtual_size: 8388608,
        format: 'qcow2',
        backing_file: '',
        notes: null,
        template: null,
        created_at: Math.floor(Date.now() / 1000)
      }
      images = [image]
      return send(response, 201, { status: 'success', data: image })
    }
    if (request.method === 'POST' && path === '/__extra-image') {
      // A second qemu image, mapped to a different template. The Inspector must
      // not offer it for a Linux node once Linux has its own mapping.
      images.push({
        id: 'img2',
        kind: 'qemu',
        name: 'Other image',
        reference: 'other.qcow2',
        path: '/var/lib/teralab/images/qemu/other.qcow2',
        sha256: 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff',
        size: 2097152,
        virtual_size: 8388608,
        format: 'qcow2',
        backing_file: '',
        notes: null,
        template: 'vpcs',
        created_at: Math.floor(Date.now() / 1000)
      })
      return send(response, 200, { ok: true })
    }
    if (path.startsWith('/api/v2/images/') && request.method === 'PATCH') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const input = await body(request)
      const id = decodeURIComponent(path.split('/').pop())
      const current = images.find((image) => image.id === id)
      if (!current) return send(response, 404, { message: 'Image not found.' })
      if (
        typeof input.reference === 'string' &&
        input.reference !== current.reference &&
        images.some((image) => image.id !== id && image.reference === input.reference)
      ) {
        return send(response, 409, { message: 'Another image already uses that reference.' })
      }
      images = images.map((image) => image.id === id
        ? {
            ...image,
            name: typeof input.name === 'string' ? input.name : image.name,
            reference: typeof input.reference === 'string' ? input.reference : image.reference
          }
        : image)
      return send(response, 200, { status: 'success', data: images.find((image) => image.id === id) })
    }
    if (path.startsWith('/api/v2/images/') && path.endsWith('/template') && request.method === 'PUT') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      const input = await body(request)
      images = images.map((image) => ({ ...image, template: input.template }))
      return send(response, 200, { status: 'success', data: images[0] })
    }
    if (path.startsWith('/api/v2/images/') && request.method === 'DELETE') {
      const actor = requireAdmin(request, response)
      if (!actor) return
      images = []
      return send(response, 200, { status: 'success' })
    }
    if (path === '/api/v2/engines') return send(response, 200, { data: [] })
    return send(response, 404, { message: 'not found' })
  })

  const wss = new WebSocketServer({
    noServer: true,
    // The UI sends the console capability as `teralab.console.<token>` in
    // Sec-WebSocket-Protocol. Echo it back: a browser aborts the handshake when
    // it requested a subprotocol and the server selects none.
    handleProtocols: (protocols) => {
      for (const protocol of protocols) {
        if (/^teralab\.console\.[A-Za-z0-9._~!#$%&'*+\-^`|]+$/.test(protocol)) return protocol
      }
      return false
    },
    // Query tokens are rejected so a regression that puts the capability back
    // in the URL fails the E2E instead of silently passing. A capability is
    // accepted only while it is issued and not revoked.
    verifyClient: (info, done) => {
      const url = new URL(info.req.url || '/', 'http://127.0.0.1')
      if (url.searchParams.has('token')) {
        consoleRejected += 1
        done(false, 401, 'query console tokens are not accepted')
        return
      }
      const offered = String(info.req.headers['sec-websocket-protocol'] || '')
        .split(',')
        .map((protocol) => protocol.trim())
        .filter(Boolean)
      const capability = offered.find((protocol) => protocol.startsWith('teralab.console.'))
      const token = capability ? capability.slice('teralab.console.'.length) : ''
      const record = token ? consoleTokens.get(token) : null
      if (!record || record.revoked) {
        consoleRejected += 1
        done(false, 401, 'console capability is expired or revoked')
        return
      }
      done(true)
    }
  })
  // Record the frames each console connection sends so e2e can assert that the
  // telnet console no longer writes resize control JSON into the device stream.
  const wsMessages = []
  const wsUrls = []
  const wsProtocols = []
  wss.on('connection', (socket, request) => {
    const messages = []
    consoleConnections += 1
    wsMessages.push(messages)
    wsUrls.push(request.url)
    wsProtocols.push(request.headers['sec-websocket-protocol'])
    socket.send('hello from mock console\r\n')
    socket.on('message', (message) => {
      messages.push(Buffer.isBuffer(message) ? message.toString('utf8') : String(message))
      socket.send(`echo:${message}`)
    })
  })

  // The browser capture gateway is a separate path so console traffic keeps its
  // own subprotocol and authorization rules. Upgrades are dispatched manually
  // because two noServer WebSocketServers share this one listener.
  const captureWss = new WebSocketServer({
    noServer: true,
    handleProtocols: (protocols) => {
      for (const protocol of protocols) {
        if (/^teralab\.capture\.[A-Za-z0-9._~!#$%&'*+\-^`|]+$/.test(protocol)) return protocol
      }
      return false
    },
    verifyClient: (info, done) => {
      const url = new URL(info.req.url || '/', 'http://127.0.0.1')
      if (url.searchParams.has('token')) {
        done(false, 401, 'query capture tokens are not accepted')
        return
      }
      const offered = String(info.req.headers['sec-websocket-protocol'] || '')
        .split(',').map((protocol) => protocol.trim()).filter(Boolean)
      const capability = offered.find((protocol) => protocol.startsWith('teralab.capture.'))
      const token = capability ? capability.slice('teralab.capture.'.length) : ''
      const record = token ? captureTokens.get(token) : null
      if (!record || record.used) {
        done(false, 401, 'capture capability is expired or already used')
        return
      }
      record.used = true
      done(true)
    }
  })
  server.on('upgrade', (request, socket, head) => {
    const pathname = new URL(request.url || '/', 'http://127.0.0.1').pathname
    const target = pathname === '/capture' ? captureWss : (pathname === '/ws' ? wss : null)
    if (!target) {
      socket.destroy()
      return
    }
    target.handleUpgrade(request, socket, head, (connection) => target.emit('connection', connection, request))
  })
  captureWss.on('connection', (socket, request) => {
    captureConnections += 1
    captureWsUrls.push(request.url)
    captureWsProtocols.push(String(request.headers['sec-websocket-protocol'] || ''))
    const capability = String(request.headers['sec-websocket-protocol'] || '').split(',').map((value) => value.trim())
      .find((value) => value.startsWith('teralab.capture.')) || ''
    const token = capability.slice('teralab.capture.'.length)
    const mode = captureTokens.get(token)?.mode || captureMode
    const pcap = capturePcapng()
    const events = captureEvents()
    const timers = []
    const sendEvent = (value) => {
      if (socket.readyState !== 1) return
      socket.send(JSON.stringify(value))
      captureEventFrames += 1
    }
    const later = (delay, action) => {
      const timer = setTimeout(() => { if (socket.readyState === 1) action() }, delay)
      timers.push(timer)
    }

    for (let offset = 0; offset < pcap.length; offset += 64) {
      if (socket.readyState !== 1) break
      socket.send(pcap.subarray(offset, offset + 64))
      captureBinaryFrames += 1
    }
    later(20, () => { sendEvent(events.ready); sendEvent(events.packets[0]) })
    later(45, () => sendEvent(events.packets[1]))
    later(70, () => { sendEvent(events.packets[2]); sendEvent(events.status) })
    later(95, () => {
      if (mode === 'limit') sendEvent(captureEnd('packet_limit', true))
      else if (mode === 'error') sendEvent(captureError('capture_error'))
      else if (mode === 'disconnect') socket.terminate()
      // Normal mode intentionally stays open until the browser stops/closes.
    })
    socket.on('close', () => { for (const timer of timers) clearTimeout(timer) })
  })

  return new Promise((resolve) => {
    server.listen(port, '127.0.0.1', () => resolve({
      server,
      wss,
      wsMessages,
      wsUrls,
      wsProtocols,
      captureWsUrls,
      captureWsProtocols,
      close: () => {
        for (const client of wss.clients) client.terminate()
        for (const client of captureWss.clients) client.terminate()
        wss.close()
        captureWss.close()
        server.closeAllConnections?.()
        server.close()
      }
    }))
  })
}
