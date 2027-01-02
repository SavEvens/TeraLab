// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.mock('@vue-flow/core', async () => {
  const { ref } = await import('vue')
  return {
    VueFlow: { name: 'VueFlow', props: ['nodes', 'edges'], template: '<div class="vflow" />' },
    useVueFlow: () => ({
      screenToFlowCoordinate: ({ x, y }) => ({ x, y }),
      fitView: () => {},
      getSelectedNodes: ref([]),
      getViewport: () => ({ x: 0, y: 0, zoom: 1 }),
      setViewport: () => {},
      viewport: ref({ x: 0, y: 0, zoom: 1 })
    })
  }
})

vi.mock('../src/api', () => ({
  api: {
    labs: vi.fn(),
    trash: vi.fn(),
    importLab: vi.fn(),
    moveLab: vi.fn(),
    validateLabYaml: vi.fn(),
    applyLabYaml: vi.fn(),
    createLab: vi.fn(),
    deleteLab: vi.fn(),
    duplicateLab: vi.fn(),
    exportLab: vi.fn(),
    restoreLab: vi.fn(),
    purgeLab: vi.fn(),
    stopLab: vi.fn(),
    startLab: vi.fn(),
    wipeLab: vi.fn(),
    job: vi.fn(),
    lab: vi.fn(),
    labNodes: vi.fn(),
    saveLab: vi.fn(),
    snapshots: vi.fn(),
    templates: vi.fn(),
    images: vi.fn(),
    dockerImages: vi.fn(),
    engines: vi.fn(),
    snapshots: vi.fn(),
    createSnapshot: vi.fn(),
    restoreSnapshot: vi.fn(),
    deleteSnapshot: vi.fn(),
    host: vi.fn(),
    health: vi.fn(),
    createProjectUpload: vi.fn(),
    projectUpload: vi.fn(),
    uploadProjectFile: vi.fn(),
    completeProjectUpload: vi.fn(),
    abortProjectUpload: vi.fn(),
    planProject: vi.fn(),
    importProjectUpload: vi.fn(),
    applyLabProject: vi.fn(),
    labProject: vi.fn(),
    labProjectFile: vi.fn(),
    saveLabProjectFile: vi.fn(),
    deleteLabProjectFile: vi.fn(),
    replaceLabProject: vi.fn(),
    labComposition: vi.fn()
  },
  setCsrf: vi.fn(),
  ApiError: class ApiError extends Error {
    constructor(status, message, details = {}) {
      super(message)
      this.status = status
      this.details = details
    }
  }
}))

import { api } from '../src/api'
import ProjectImportDialog from '../src/components/ProjectImportDialog.vue'
import ProjectWorkspacePanel from '../src/components/ProjectWorkspacePanel.vue'
import LabsView from '../src/views/LabsView.vue'
import EditorView from '../src/views/EditorView.vue'
import { dismiss, toasts } from '../src/stores/toasts'
import { session } from '../src/stores/session'

function fakeFile(path, contents = 'x') {
  const name = path.split('/').pop()
  return {
    name,
    size: contents.length,
    type: 'text/plain',
    webkitRelativePath: `Project/${path}`,
    text: async () => contents,
    arrayBuffer: async () => new TextEncoder().encode(contents).buffer
  }
}

async function selectSingle(wrapper, file) {
  const input = wrapper.find('input[data-test="project-single-input"]')
  Object.defineProperty(input.element, 'files', {
    configurable: true,
    value: [file]
  })
  await input.trigger('change')
  await flushPromises()
  await flushPromises()
}

async function selectFolder(wrapper, files) {
  const input = wrapper.find('input[data-test="project-folder-input"]')
  Object.defineProperty(input.element, 'files', {
    configurable: true,
    value: files.map(({ path, contents }) => fakeFile(path, contents))
  })
  await input.trigger('change')
  await flushPromises()
  await flushPromises()
}

function defaultUploadMocks() {
  api.createProjectUpload.mockResolvedValue({
    data: { id: 'upload-1', limits: { maxFiles: 256, maxFileBytes: 10485760, maxTotalBytes: 10485760 }, expiresAt: '2026-12-18T00:00:00Z', completed: false }
  })
  api.uploadProjectFile.mockImplementation(async (id, path, file, onProgress) => {
    if (typeof onProgress === 'function') onProgress({ loaded: file.size, total: file.size })
    return { data: { path, sha256: 'a'.repeat(64), bytes: file.size, idempotent: false } }
  })
  api.completeProjectUpload.mockResolvedValue({
    data: {
      id: 'upload-1',
      completed: true,
      frozen: true,
      rootCandidates: ['lab.yaml'],
      limits: { maxFiles: 256, maxFileBytes: 10485760, maxTotalBytes: 10485760 },
      files: [{ path: 'lab.yaml', sha256: 'a'.repeat(64), bytes: 1 }]
    }
  })
  api.planProject.mockResolvedValue({
    data: {
      valid: true,
      diagnostics: [],
      counts: { nodes: 2, networks: 1, links: 1 },
      summary: { kind: 'Lab', id: 'project', nodes: 2, networks: 1, links: 1 },
      composition: { kind: 'Lab', definition_id: 'project', project_revision: 1 }
    }
  })
  api.importProjectUpload.mockResolvedValue({ status: 'success', data: { id: 'newlab', name: 'Imported Project' }, meta: { warnings: [] } })
  api.applyLabProject.mockResolvedValue({ status: 'success', data: { id: 'lab1', revision: 4 }, meta: { warnings: [] } })
  api.replaceLabProject.mockResolvedValue({ status: 'success', data: composerProject({ projectRevision: 3 }) })
  api.abortProjectUpload.mockResolvedValue({ status: 'success' })
  api.labProject.mockResolvedValue({ data: composerProject() })
  api.labComposition.mockResolvedValue({ data: composerComposition() })
  api.labProjectFile.mockImplementation(async (id, filePath) => ({
    data: {
      path: filePath,
      content: filePath === 'lab.yaml' ? 'kind: Lab\nmetadata: {id: project}\n' : 'apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1}\ntemplate: vpcs\n',
      sha256: 'b'.repeat(64),
      bytes: 10,
      projectRevision: 1
    }
  }))
  api.saveLabProjectFile.mockResolvedValue({ data: composerProject({ projectRevision: 2 }) })
  api.deleteLabProjectFile.mockResolvedValue({ data: composerProject({ projectRevision: 2, fileCount: 1, files: [{ path: 'lab.yaml', sha256: 'a'.repeat(64), bytes: 10 }] }) })
  api.planProject.mockResolvedValue({
    data: {
      valid: true,
      diagnostics: [],
      counts: { nodes: 2, networks: 1, links: 1 },
      summary: { kind: 'Lab', id: 'project', nodes: 2, networks: 1, links: 1 },
      composition: { kind: 'Lab', definition_id: 'project', project_revision: 1 }
    }
  })
}

function composerProject(overrides = {}) {
  return {
    schemaVersion: 1,
    version: 1,
    labId: 'lab1',
    root: 'lab.yaml',
    projectRevision: 1,
    projectHash: 'a'.repeat(64),
    hash: 'a'.repeat(64),
    files: [
      { path: 'devices/r1.yaml', sha256: 'b'.repeat(64), bytes: 20 },
      { path: 'lab.yaml', sha256: 'a'.repeat(64), bytes: 10 }
    ],
    fileCount: 2,
    file_count: 2,
    totalBytes: 30,
    fileTree: [
      {
        name: 'devices',
        path: 'devices',
        type: 'directory',
        children: [{
          name: 'r1.yaml',
          path: 'devices/r1.yaml',
          type: 'file',
          sha256: 'b'.repeat(64),
          bytes: 20,
          children: []
        }]
      },
      { name: 'lab.yaml', path: 'lab.yaml', type: 'file', sha256: 'a'.repeat(64), bytes: 10, children: [] }
    ],
    applied: { lab_revision: 1, project_revision: 1, project_hash: 'a'.repeat(64) },
    labRevision: 1,
    staleness: { state: 'current', sourceNewer: false, canvasNewer: false },
    canEdit: true,
    permissions: { role: 'admin', canEdit: true },
    ...overrides
  }
}

function composerComposition(overrides = {}) {
  return {
    schemaVersion: 1,
    labId: 'lab1',
    kind: 'Lab',
    definition_id: 'project',
    manifest: [{ path: 'laboratory.yaml' }],
    applied_manifest: [{ path: 'laboratory.yaml' }],
    instance_tree: {
      id: 'root',
      path: '',
      definitionId: 'root-topology',
      children: [{ id: 'T1', path: 'T1', definitionId: 'leaf-topology', children: [] }]
    },
    node_ids: { R1: 1 },
    allocations: [{
      scope_segments: [],
      name: 'transit',
      pool_name: 'lan_subnets',
      cidr: '10.0.0.0/24'
    }],
    project_revision: 1,
    project_hash: 'a'.repeat(64),
    applied: { lab_revision: 1, project_revision: 1, project_hash: 'a'.repeat(64) },
    staleness: { state: 'current' },
    counts: { nodes: 1, networks: 1, links: 0 },
    ...overrides
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  for (const item of [...toasts]) dismiss(item.id)
  api.labs.mockResolvedValue({ data: [] })
  api.trash.mockResolvedValue({ data: [] })
  api.lab.mockResolvedValue({ data: { name: 'Lab', revision: 1, node_list: [], network_list: [] } })
  api.labNodes.mockResolvedValue({ data: { nodes: [] } })
  api.templates.mockResolvedValue({ data: [] })
  api.images.mockResolvedValue({ data: [] })
  api.dockerImages.mockResolvedValue({ data: [] })
  api.engines.mockResolvedValue({ data: [] })
  api.host.mockResolvedValue({ data: { host_uplinks: [], interfaces: [] } })
  api.health.mockResolvedValue({ status: 'ok', demo: { enabled: false, landing: 'login', templates: [] } })
  session.user = { id: 'admin1', username: 'admin', role: 'admin' }
  defaultUploadMocks()
})

describe('ProjectImportDialog staged folder upload', () => {
  it('uploads the folder file-by-file, keeps Validate disabled until complete, then validates and imports', async () => {
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    expect(wrapper.find('input[data-test="project-folder-input"]').attributes('webkitdirectory')).toBeDefined()
    expect(wrapper.find('input[data-test="project-single-input"]').attributes('accept')).not.toContain('zip')

    await selectFolder(wrapper, [
      { path: 'lab.yaml', contents: 'lab' },
      { path: 'topologies/root.yaml', contents: 'topo' }
    ])
    expect(api.createProjectUpload).toHaveBeenCalledTimes(1)
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(2)
    expect(api.uploadProjectFile.mock.calls[0][1]).toBe('lab.yaml')
    expect(api.uploadProjectFile.mock.calls[1][1]).toBe('topologies/root.yaml')
    expect(api.completeProjectUpload).toHaveBeenCalledWith('upload-1')
    expect(wrapper.find('.project-completed .ok').text()).toContain('complete and frozen')

    const validate = wrapper.find('[data-test="project-validate"]')
    expect(validate.element.disabled).toBe(false)
    await validate.trigger('click')
    await flushPromises()
    expect(api.planProject).toHaveBeenCalledWith({ uploadId: 'upload-1', root: 'lab.yaml' })
    expect(wrapper.find('.project-validation .ok').text()).toBe('Valid project')
    expect(wrapper.find('.project-validation .project-counts').text()).toContain('2 nodes · 1 networks · 1 links')
    expect(wrapper.find('.project-composition').text()).toContain('Composition: Lab project')

    expect(wrapper.find('[data-test="detected-format"]').text()).toContain('Composed Teralab YAML')
    expect(wrapper.find('[data-test="detected-format"]').text()).toContain('project')
    const commit = wrapper.find('[data-test="project-commit"]')
    expect(commit.text()).toBe('Import lab')
    expect(commit.element.disabled).toBe(false)
    await commit.trigger('click')
    await flushPromises()
    expect(api.importProjectUpload).toHaveBeenCalledWith('upload-1', 'lab.yaml')
    expect(wrapper.emitted('imported')).toHaveLength(1)
    wrapper.unmount()
  })

  it('keeps Validate disabled while an upload is pending and after a partial failure, retries failed files only, and aborts', async () => {
    let resolvePending
    api.uploadProjectFile.mockImplementationOnce((id, path, file, onProgress) => {
      if (typeof onProgress === 'function') onProgress({ loaded: Math.floor(file.size / 2), total: file.size })
      return new Promise((resolve) => { resolvePending = () => resolve({ data: { path } }) })
    })
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    const selecting = selectFolder(wrapper, [{ path: 'lab.yaml', contents: 'lab' }])
    await flushPromises()
    expect(wrapper.find('[data-test="project-validate"]').element.disabled).toBe(true)
    expect(wrapper.find('.project-busy').text()).toContain('Uploading')
    resolvePending()
    await selecting
    expect(api.completeProjectUpload).toHaveBeenCalledTimes(1)

    // A second run with one failed file: Validate stays disabled and Retry
    // uploads only the failed path.
    vi.resetAllMocks()
    defaultUploadMocks()
    api.uploadProjectFile
      .mockImplementationOnce(() => Promise.reject(new Error('network interrupted')))
      .mockImplementation(async (id, path, file) => ({ data: { path } }))
    const retryWrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(retryWrapper, [
      { path: 'a.yaml', contents: 'a' },
      { path: 'b.yaml', contents: 'b' }
    ])
    expect(api.completeProjectUpload).not.toHaveBeenCalled()
    expect(retryWrapper.find('.project-failed').text()).toContain('1 file(s) failed')
    expect(retryWrapper.find('[data-test="project-validate"]').element.disabled).toBe(true)
    api.uploadProjectFile.mockClear()
    await retryWrapper.find('[data-test="project-retry"]').trigger('click')
    await flushPromises()
    await flushPromises()
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(1)
    expect(api.uploadProjectFile.mock.calls[0][1]).toBe('a.yaml')
    expect(api.completeProjectUpload).toHaveBeenCalledTimes(1)
    expect(retryWrapper.find('[data-test="project-validate"]').element.disabled).toBe(false)

    await retryWrapper.find('[data-test="project-abort"]').trigger('click')
    await flushPromises()
    expect(api.abortProjectUpload).toHaveBeenCalledWith('upload-1')
    expect(retryWrapper.find('.project-error').text()).toContain('aborted')
    wrapper.unmount()
    retryWrapper.unmount()
  })

  it('shows a root chooser for ambiguous roots and displays structured diagnostics', async () => {
    api.completeProjectUpload.mockResolvedValue({
      data: {
        id: 'upload-1',
        completed: true,
        frozen: true,
        rootCandidates: ['a.yaml', 'b.yaml'],
        limits: { maxFiles: 256, maxFileBytes: 10485760, maxTotalBytes: 10485760 },
        files: []
      }
    })
    api.planProject.mockResolvedValue({
      data: {
        valid: false,
        diagnostics: [{
          severity: 'error',
          code: 'unknown_field',
          message: 'Topology "root": unknown field "bogus".',
          sourceFile: 'topologies/root.yaml',
          fieldPath: 'devices[0].bogus',
          resourceId: 'R1',
          line: 12
        }],
        counts: { nodes: 0, networks: 0, links: 0 }
      }
    })
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [
      { path: 'a.yaml', contents: 'a' },
      { path: 'b.yaml', contents: 'b' }
    ])
    const select = wrapper.find('[data-test="project-root-select"]')
    expect(select.exists()).toBe(true)
    expect(wrapper.find('[data-test="project-validate"]').element.disabled).toBe(true)
    await select.setValue('b.yaml')
    expect(wrapper.find('[data-test="project-validate"]').element.disabled).toBe(false)
    await wrapper.find('[data-test="project-validate"]').trigger('click')
    await flushPromises()
    expect(api.planProject).toHaveBeenCalledWith({ uploadId: 'upload-1', root: 'b.yaml' })
    const diagnostic = wrapper.find('.project-diagnostics li')
    expect(diagnostic.classes()).toContain('diag-error')
    expect(diagnostic.text()).toContain('unknown_field')
    expect(diagnostic.text()).toContain('topologies/root.yaml')
    expect(diagnostic.text()).toContain('devices[0].bogus')
    expect(diagnostic.text()).toContain('12')
    expect(wrapper.find('[data-test="project-commit"]').element.disabled).toBe(true)
    wrapper.unmount()
  })

  it('rejects archive-looking folder entries before creating an upload session', async () => {
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'archive.zip', contents: 'PK' }])
    expect(api.createProjectUpload).not.toHaveBeenCalled()
    expect(wrapper.find('.project-error').text()).toContain('archives are not accepted')
    wrapper.unmount()
  })

  it('applies a validated upload in apply mode with the lab revision', async () => {
    const wrapper = mount(ProjectImportDialog, {
      props: { open: true, mode: 'apply', labId: 'lab1', revision: 3 }
    })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'lab.yaml', contents: 'lab' }])
    await wrapper.find('[data-test="project-validate"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-test="project-commit"]').trigger('click')
    await flushPromises()
    expect(api.applyLabProject).toHaveBeenCalledWith('lab1', {
      uploadId: 'upload-1',
      revision: 3,
      root: 'lab.yaml'
    })
    expect(wrapper.emitted('applied')).toHaveLength(1)
    wrapper.unmount()
  })
})

describe('Labs and editor project integration', () => {
  async function mountLabs(labs = []) {
    api.labs.mockResolvedValue({ data: labs })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/labs', name: 'labs', component: { template: '<div />' } },
        { path: '/labs/:id', name: 'editor', component: { template: '<div />' } }
      ]
    })
    await router.push('/labs')
    await router.isReady()
    const wrapper = mount(LabsView, {
      global: {
        plugins: [router],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    await flushPromises()
    return wrapper
  }

  it('offers one unified Import lab dialog with folder and single-file inputs and no archive option', async () => {
    const wrapper = await mountLabs([{ id: 'c1', name: 'Composed', format: 'teralab-2', composed: true, yaml_kind: 'composed', revision: 2, nodes: 1 }])

    expect(wrapper.find('.composed-badge').exists()).toBe(false)
    expect(wrapper.findAll('.toolbar input[type=file]')).toHaveLength(0)
    const importButtons = wrapper.findAll('.toolbar button').filter((button) => button.text() === 'Import lab')
    expect(importButtons).toHaveLength(1)
    expect(wrapper.text()).not.toContain('Import project')
    await wrapper.find('[data-test="open-project-import"]').trigger('click')
    await flushPromises()
    const dialog = wrapper.find('[data-test="project-import-dialog"]')
    expect(dialog.exists()).toBe(true)
    expect(dialog.find('h2').text()).toBe('Import lab')
    expect(dialog.text()).toContain('Simple Teralab YAML')
    expect(dialog.text()).toContain('Composed Teralab YAML')
    expect(wrapper.find('input[webkitdirectory]').exists()).toBe(true)
    expect(wrapper.find('input[data-test="project-single-input"]').attributes('accept')).not.toContain('zip')
    expect(wrapper.find('input[type=file][accept*="zip"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows Simple YAML and Composed YAML provenance tags without stacking generic badges', async () => {
    const wrapper = await mountLabs([
      { id: 'simple', name: 'Simple Lab', format: 'teralab-2', yaml_kind: 'simple', composed: false, revision: 1, nodes: 1 },
      { id: 'composed', name: 'Composed Lab', format: 'teralab-2', yaml_kind: 'composed', composed: true, revision: 1, nodes: 1 },
      { id: 'canvas', name: 'Canvas Lab', format: 'teralab-2', yaml_kind: null, composed: false, revision: 1, nodes: 1 },
      { id: 'eve', name: 'EVE Lab', format: 'eve-ng', yaml_kind: null, composed: false, revision: 1, nodes: 1 },
      { id: 'legacy', name: 'Legacy Lab', format: 'legacy', yaml_kind: null, composed: false, revision: 1, nodes: 1 }
    ])
    const rowFor = (name) => wrapper.findAll('.lab-table tbody tr').find((row) => row.text().includes(name))
    const badgesFor = (name) => rowFor(name).findAll('.badge.format').map((badge) => badge.text())

    expect(badgesFor('Simple Lab')).toEqual(['Simple YAML'])
    expect(rowFor('Simple Lab').find('.yaml-provenance-badge').attributes('data-yaml-kind')).toBe('simple')
    expect(badgesFor('Composed Lab')).toEqual(['Composed YAML'])
    expect(rowFor('Composed Lab').find('.yaml-provenance-badge').attributes('data-yaml-kind')).toBe('composed')
    expect(badgesFor('Canvas Lab')).toEqual(['v2'])
    expect(badgesFor('EVE Lab')).toEqual(['EVE-NG'])
    expect(badgesFor('Legacy Lab')).toEqual(['legacy'])
    expect(wrapper.find('.composed-badge').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows a composition notice and project apply dialog in the editor', async () => {
    api.lab.mockResolvedValue({
      data: {
        name: 'Composed Lab',
        revision: 3,
        node_list: [],
        network_list: [],
        extensions: {
          compose: {
            kind: 'Lab',
            definition_id: 'composed',
            applied_revision: 3,
            project_revision: 2,
            node_ids: {}
          }
        }
      }
    })
    api.templates.mockResolvedValue({ data: [] })
    api.images.mockResolvedValue({ data: [] })
    api.engines.mockResolvedValue({ data: [] })
    api.dockerImages.mockResolvedValue({ data: [] })
    api.host.mockResolvedValue({ data: { host_uplinks: [], interfaces: [] } })
    api.labNodes.mockResolvedValue({ data: { nodes: [] } })
    api.snapshots.mockResolvedValue({ data: [] })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/labs/:id', name: 'lab', component: { template: '<div />' } }]
    })
    await router.push('/labs/lab1')
    await router.isReady()
    const wrapper = mount(EditorView, {
      props: { id: 'lab1' },
      global: {
        plugins: [router],
        stubs: {
          RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
          Background: true,
          Controls: true,
          MiniMap: true
        }
      }
    })
    await flushPromises()
    await wrapper.find('[data-test="lab-menu"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="composed-notice"]').text()).toContain('Composed YAML project')
    expect(wrapper.find('[data-test="composed-notice"]').text()).toContain('project rev 2')
    expect(wrapper.find('.ed-actions .yaml-source-button').exists()).toBe(false)
    expect(wrapper.find('[data-test="lab-info"]').text()).toContain('Project source')
    expect(wrapper.find('[data-test="lab-info"]').text()).toContain('Project source')
    await wrapper.find('[data-test="open-project-apply"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-import-dialog"]').exists()).toBe(true)
    expect(wrapper.find('input[webkitdirectory]').exists()).toBe(true)
    wrapper.unmount()
  })
})


describe('ProjectWorkspacePanel stored project workspace', () => {
  it('shows project metadata, composition, file tree and saves an edited draft', async () => {
    const wrapper = mount(ProjectWorkspacePanel, {
      props: { open: true, labId: 'lab1', revision: 1, nodeStates: { 1: 'stopped' } }
    })
    await flushPromises()
    expect(api.labProject).toHaveBeenCalledWith('lab1')
    expect(api.labComposition).toHaveBeenCalledWith('lab1')
    const meta = wrapper.find('[data-test="project-workspace-meta"]').text()
    expect(meta).toContain('lab.yaml')
    expect(meta).toContain('saved rev 1')
    expect(meta).toContain('applied project rev 1')
    expect(wrapper.find('[data-test="project-staleness"]').attributes('data-state')).toBe('current')
    expect(wrapper.find('[data-test="project-composition-counts"]').text()).toContain('1 nodes · 1 networks · 0 links')
    expect(wrapper.find('[data-test="project-instance-tree"]').text()).toContain('leaf-topology')
    expect(wrapper.find('[data-test="project-allocation-ledger"]').text()).toContain('10.0.0.0/24')
    expect(wrapper.find('[data-test="project-file-lab.yaml"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="project-file-devices/r1.yaml"]').exists()).toBe(true)
    // Root file is selected initially.
    expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('lab.yaml')
    expect(wrapper.find('[data-test="project-file-content"]').element.value).toContain('kind: Lab')

    // Select device file, edit it and save a draft.
    await wrapper.find('[data-test="project-file-devices/r1.yaml"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('devices/r1.yaml')
    await wrapper.find('[data-test="project-file-content"]').setValue('apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1}\n')
    expect(wrapper.find('[data-test="project-file-dirty"]').exists()).toBe(true)
    api.saveLabProjectFile.mockResolvedValueOnce({
      data: composerProject({
        projectRevision: 2,
        staleness: { state: 'source_newer', sourceNewer: true, canvasNewer: false }
      })
    })
    await wrapper.find('[data-test="project-save-draft"]').trigger('click')
    await flushPromises()
    expect(api.saveLabProjectFile).toHaveBeenCalledWith('lab1', 'devices/r1.yaml', {
      content: 'apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1}\n',
      projectRevision: 1
    })
    expect(wrapper.find('[data-test="project-saved-revision"]').text()).toBe('2')
    expect(wrapper.find('[data-test="project-staleness"]').attributes('data-state')).toBe('source_newer')
    expect(wrapper.find('[data-test="project-staleness"]').text()).toContain('saved source draft is newer')
    expect(wrapper.find('[data-test="project-file-dirty"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('uses an 80% wide editor-dominant workspace with compact controls and tree labels', async () => {
    const wrapper = mount(ProjectWorkspacePanel, {
      props: { open: true, labId: 'lab1', revision: 1, nodeStates: { 1: 'stopped' } }
    })
    await flushPromises()
    const dialog = wrapper.find('[data-test="project-workspace"]')
    expect(dialog.classes()).toEqual(expect.arrayContaining(['modal', 'project-workspace']))
    const grid = wrapper.find('[data-test="project-workspace-grid"]').element
    expect(grid.children).toHaveLength(2)
    const sidebar = grid.children[0]
    const editorColumn = grid.children[1]
    expect(sidebar.classList.contains('project-workspace-sidebar')).toBe(true)
    expect(editorColumn.classList.contains('project-workspace-editor-column')).toBe(true)
    expect(sidebar.querySelector('[data-test="project-meta-panel"]')).not.toBeNull()
    expect(sidebar.querySelector('[data-test="project-workspace-meta"]')).not.toBeNull()
    expect(sidebar.querySelector('[data-test="project-staleness"]')).not.toBeNull()
    expect(sidebar.querySelector('[data-test="project-files-pane"], .project-files-pane')).not.toBeNull()
    expect(sidebar.querySelector('.project-tree-file')).not.toBeNull()
    expect(editorColumn.querySelector('.project-editor-pane')).not.toBeNull()
    const textarea = editorColumn.querySelector('[data-test="project-file-content"]')
    expect(textarea).not.toBeNull()
    expect(textarea.classList.contains('project-file-text')).toBe(true)
    expect(sidebar.contains(textarea)).toBe(false)
    expect(editorColumn.querySelector('[data-test="project-workspace-actions"]')).not.toBeNull()
    expect(editorColumn.querySelector('[data-test="project-composition"]')).not.toBeNull()
    // Primary controls remain real keyboard-accessible buttons/links.
    for (const selector of [
      '[data-test="project-add-file-toggle"]',
      '[data-test="project-save-draft"]',
      '[data-test="project-delete-file"]',
      '[data-test="project-replace-folder"]',
      '[data-test="project-validate-saved"]',
      '[data-test="project-apply-saved"]',
      '[data-test="project-workspace-close"]'
    ]) {
      expect(wrapper.find(selector).element.tagName).toBe('BUTTON')
    }
    expect(wrapper.find('[data-test="project-export-lab"]').element.tagName).toBe('A')

    const panelSource = readFileSync(resolve(process.cwd(), 'src/components/ProjectWorkspacePanel.vue'), 'utf8')
    expect(panelSource).toContain('width: 80%;')
    expect(panelSource).toContain('max-width: calc(100vw - 24px);')
    expect(panelSource).toMatch(/grid-template-columns:\s*minmax\(160px,\s*220px\)\s*minmax\(0,\s*1fr\)/)
    expect(panelSource).toContain('.project-workspace button,')
    expect(panelSource).toContain('.project-workspace .button')
    expect(panelSource).toContain('font: 600 9px/1.2 var(--mono);')
    expect(panelSource).toContain('.project-workspace-editor-column')
    expect(panelSource).toContain('min-height: clamp(300px, 48vh, 620px);')
    expect(panelSource).toContain('@media (max-width: 900px)')
    expect(panelSource).toContain('@media (max-width: 720px)')
    const treeSource = readFileSync(resolve(process.cwd(), 'src/components/ProjectFileTree.vue'), 'utf8')
    expect(treeSource).toContain('font: 500 10px/1.35 var(--mono);')
    expect(treeSource).toContain('text-transform: none;')
    wrapper.unmount()
  })

  it('adds and deletes files with the current revision and handles stale-save conflicts', async () => {
    const wrapper = mount(ProjectWorkspacePanel, {
      props: { open: true, labId: 'lab1', revision: 1, nodeStates: {} }
    })
    await flushPromises()
    await wrapper.find('[data-test="project-add-file-toggle"]').trigger('click')
    await wrapper.find('[data-test="project-new-file-path"]').setValue('configs/new.cfg')
    await wrapper.find('[data-test="project-new-file-content"]').setValue('hostname R1\n')
    api.saveLabProjectFile.mockResolvedValueOnce({
      data: composerProject({
        projectRevision: 2,
        file: { path: 'configs/new.cfg', sha256: 'c'.repeat(64), bytes: 11 },
        files: [
          ...composerProject().files,
          { path: 'configs/new.cfg', sha256: 'c'.repeat(64), bytes: 11 }
        ]
      })
    })
    await wrapper.find('.project-add-form').trigger('submit')
    await flushPromises()
    expect(api.saveLabProjectFile).toHaveBeenCalledWith('lab1', 'configs/new.cfg', {
      content: 'hostname R1\n',
      projectRevision: 1
    })
    expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('configs/new.cfg')

    api.deleteLabProjectFile.mockResolvedValueOnce({
      data: composerProject({ projectRevision: 3 })
    })
    await wrapper.find('[data-test="project-delete-file"]').trigger('click')
    await flushPromises()
    expect(api.deleteLabProjectFile).toHaveBeenCalledWith('lab1', 'configs/new.cfg', 2)
    expect(wrapper.find('[data-test="project-saved-revision"]').text()).toBe('3')

    // Conflict on a subsequent save is shown inline and keeps the draft.
    await wrapper.find('[data-test="project-file-devices/r1.yaml"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-test="project-file-content"]').setValue('changed locally\n')
    api.saveLabProjectFile.mockRejectedValueOnce({ status: 409, message: 'The project was modified by another session.' })
    await wrapper.find('[data-test="project-save-draft"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-workspace-error"]').text()).toContain('changed in another session')
    expect(wrapper.find('[data-test="project-file-dirty"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe('changed locally\n')
    wrapper.unmount()
  })

  it('validates the saved revision, shows diagnostics and resolved preview, and gates apply on stopped state', async () => {
    const wrapper = mount(ProjectWorkspacePanel, {
      props: { open: true, labId: 'lab1', revision: 1, nodeStates: { 1: 'running' } }
    })
    await flushPromises()
    api.planProject.mockResolvedValueOnce({
      data: {
        valid: false,
        diagnostics: [{
          severity: 'error',
          code: 'unknown_template',
          message: 'Template "missing" does not exist.',
          sourceFile: 'devices/r1.yaml',
          fieldPath: 'template',
          resourceId: 'r1',
          line: 4
        }],
        counts: { nodes: 0, networks: 0, links: 0 }
      }
    })
    await wrapper.find('[data-test="project-validate-saved"]').trigger('click')
    await flushPromises()
    expect(api.planProject).toHaveBeenCalledWith({
      labId: 'lab1',
      projectRevision: 1,
      includeResolved: true
    })
    const diagnostic = wrapper.find('[data-test="project-diagnostic"]')
    expect(diagnostic.classes()).toContain('diag-error')
    expect(diagnostic.text()).toContain('unknown_template')
    expect(diagnostic.text()).toContain('devices/r1.yaml')
    expect(diagnostic.text()).toContain('template')
    expect(diagnostic.text()).toContain('4')
    expect(wrapper.find('[data-test="project-apply-saved"]').element.disabled).toBe(true)

    api.planProject.mockResolvedValueOnce({
      data: {
        valid: true,
        diagnostics: [],
        counts: { nodes: 1, networks: 1, links: 0 },
        resolved: { yaml: 'kind: ResolvedPlan\nresolved: true\n' }
      }
    })
    await wrapper.find('[data-test="project-validate-saved"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="resolved-preview"]').text()).toContain('ResolvedPlan')
    expect(wrapper.find('[data-test="download-resolved-yaml"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="project-export-lab"]').attributes('href')).toBe('/api/v2/labs/lab1/export')
    // Running nodes keep Apply disabled.
    expect(wrapper.find('[data-test="project-apply-saved"]').element.disabled).toBe(true)
    expect(wrapper.find('[data-test="project-apply-saved"]').attributes('title')).toContain('Stop the lab')
    await wrapper.setProps({ nodeStates: {} })
    expect(wrapper.find('[data-test="project-apply-saved"]').element.disabled).toBe(false)
    await wrapper.find('[data-test="project-apply-saved"]').trigger('click')
    await flushPromises()
    expect(api.applyLabProject).toHaveBeenCalledWith('lab1', { projectRevision: 1, revision: 1 })
    expect(wrapper.emitted('applied')).toHaveLength(1)
    wrapper.unmount()
  })

  it('shows replace and read-only viewer behavior without mutation controls', async () => {
    const viewer = mount(ProjectWorkspacePanel, {
      props: {
        open: true,
        labId: 'lab1',
        revision: 2,
        nodeStates: {},
        refreshKey: 0
      }
    })
    await viewer.setProps({})
    await flushPromises()
    api.labProject.mockResolvedValueOnce({
      data: composerProject({
        canEdit: false,
        permissions: { role: 'user', canEdit: false },
        staleness: { state: 'canvas_newer', sourceNewer: false, canvasNewer: true }
      })
    })
    await viewer.find('[data-test="project-workspace-close"]').trigger('click')
    await viewer.setProps({ open: true, refreshKey: 1 })
    await flushPromises()
    expect(viewer.find('[data-test="project-staleness"]').attributes('data-state')).toBe('canvas_newer')
    expect(viewer.find('[data-test="project-workspace-editor-column"] .project-editor-pane').exists()).toBe(true)
    expect(viewer.find('[data-test="project-file-content"]').attributes('readonly')).toBeDefined()
    expect(viewer.find('[data-test="project-save-draft"]').exists()).toBe(false)
    expect(viewer.find('[data-test="project-add-file-toggle"]').exists()).toBe(false)
    expect(viewer.find('[data-test="project-delete-file"]').exists()).toBe(false)
    expect(viewer.find('[data-test="project-validate-saved"]').exists()).toBe(false)
    expect(viewer.find('[data-test="project-apply-saved"]').exists()).toBe(false)
    expect(viewer.find('[data-test="project-replace-folder"]').exists()).toBe(false)
    expect(viewer.find('[data-test="project-export-lab"]').exists()).toBe(true)
    expect(viewer.find('[data-test="project-file-devices/r1.yaml"]').exists()).toBe(true)
    viewer.unmount()

    const editor = mount(ProjectWorkspacePanel, {
      props: { open: true, labId: 'lab1', revision: 2, nodeStates: {} }
    })
    await flushPromises()
    await editor.find('[data-test="project-replace-folder"]').trigger('click')
    expect(editor.emitted('replace')[0][0]).toEqual({ projectRevision: 1 })
    editor.unmount()
  })
})

describe('ProjectImportDialog replace and resolved preview flows', () => {
  it('replaces the stored source from a completed folder upload without validation and hides single-file replace', async () => {
    const wrapper = mount(ProjectImportDialog, {
      props: { open: true, mode: 'replace', labId: 'lab1', projectRevision: 2 }
    })
    await flushPromises()
    expect(wrapper.find('input[data-test="project-single-input"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="project-import-dialog"]').text()).toContain('Replace project source')
    expect(api.labProject).not.toHaveBeenCalled()
    await selectFolder(wrapper, [{ path: 'lab.yaml', contents: 'kind: Lab' }])
    expect(wrapper.find('[data-test="project-commit"]').text()).toBe('Replace source')
    expect(wrapper.find('[data-test="project-commit"]').element.disabled).toBe(false)
    await wrapper.find('[data-test="project-commit"]').trigger('click')
    await flushPromises()
    expect(api.replaceLabProject).toHaveBeenCalledWith('lab1', {
      uploadId: 'upload-1',
      projectRevision: 2,
      root: 'lab.yaml'
    })
    expect(wrapper.emitted('replaced')).toHaveLength(1)
    wrapper.unmount()
  })

  it('previews resolved YAML from validate/apply and links the normal lab export', async () => {
    api.planProject.mockImplementation(async (payload) => ({
      data: {
        valid: true,
        diagnostics: [],
        counts: { nodes: 2, networks: 1, links: 1 },
        composition: { kind: 'Lab', definition_id: 'project' },
        allocations: [{ name: 'transit', cidr: '10.0.0.0/24' }],
        resolved: payload.includeResolved ? { yaml: 'kind: ResolvedPlan\nresolved: true\n' } : undefined
      }
    }))
    const wrapper = mount(ProjectImportDialog, {
      props: { open: true, mode: 'apply', labId: 'lab1', revision: 3 }
    })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'lab.yaml', contents: 'kind: Lab' }])
    await wrapper.find('[data-test="project-validate"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="allocation-warning"]').text()).toContain('EVE-NG exports strip allocation history')
    expect(wrapper.find('[data-test="project-export-lab"]').attributes('href')).toBe('/api/v2/labs/lab1/export')
    await wrapper.find('[data-test="project-resolved-preview-button"]').trigger('click')
    await flushPromises()
    expect(api.planProject).toHaveBeenLastCalledWith({
      uploadId: 'upload-1',
      includeResolved: true,
      root: 'lab.yaml'
    })
    expect(wrapper.find('[data-test="resolved-preview"]').text()).toContain('ResolvedPlan')
    expect(wrapper.find('[data-test="project-download-resolved"]').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('EditorView composed project workspace integration', () => {
  it('opens the workspace for composed labs and keeps the schema1 YAML flow unchanged', async () => {
    api.lab.mockResolvedValue({
      data: {
        name: 'Composed Lab',
        revision: 3,
        node_list: [],
        network_list: [],
        extensions: {
          compose: {
            kind: 'Lab',
            definition_id: 'composed',
            applied_revision: 3,
            project_revision: 2,
            node_ids: {}
          }
        }
      }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/labs/:id', name: 'lab', component: { template: '<div />' } }]
    })
    await router.push('/labs/lab1')
    await router.isReady()
    const wrapper = mount(EditorView, {
      props: { id: 'lab1' },
      global: {
        plugins: [router],
        stubs: {
          RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
          Background: true,
          Controls: true,
          MiniMap: true
        }
      }
    })
    await flushPromises()
    await wrapper.find('[data-test="lab-menu"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('.yaml-source-button').exists()).toBe(false)
    expect(wrapper.find('[data-test="open-project-workspace"]').exists()).toBe(true)
    await wrapper.find('[data-test="open-project-workspace"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-workspace"]').exists()).toBe(true)
    // Replace request hands off to the folder dialog instead of mutating directly.
    await wrapper.find('[data-test="project-replace-folder"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-workspace"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="project-import-dialog"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="project-import-dialog"]').text()).toContain('Replace project source')
    wrapper.unmount()

    api.lab.mockResolvedValue({
      data: {
        name: 'Schema One Lab',
        revision: 2,
        node_list: [],
        network_list: [],
        extensions: {
          source: { kind: 'yaml', name: 'one.yaml', sha256: 'a'.repeat(64), revision: 2, text: 'schema: 1\n' }
        }
      }
    })
    const schemaOne = mount(EditorView, {
      props: { id: 'lab1' },
      global: {
        plugins: [router],
        stubs: {
          RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
          Background: true,
          Controls: true,
          MiniMap: true
        }
      }
    })
    await flushPromises()
    await schemaOne.find('[data-test="lab-menu"]').trigger('click')
    await flushPromises()
    expect(schemaOne.find('.yaml-source-button').exists()).toBe(true)
    expect(schemaOne.find('[data-test="open-project-workspace"]').exists()).toBe(false)
    await schemaOne.find('.yaml-source-button').trigger('click')
    await flushPromises()
    expect(schemaOne.find('.yaml-panel').exists()).toBe(true)
    schemaOne.unmount()
  })
})


describe('ProjectImportDialog bounded concurrency, per-file progress and drop', () => {
  it('bounds concurrent uploads, shows per-file progress and completes all files', async () => {
    const pending = new Map()
    let active = 0
    let maxActive = 0
    api.uploadProjectFile.mockImplementation((id, path, file, onProgress) => {
      active += 1
      maxActive = Math.max(maxActive, active)
      if (typeof onProgress === 'function') onProgress({ loaded: 2, total: file.size })
      return new Promise((resolve, reject) => {
        pending.set(path, { resolve, reject })
      }).finally(() => { active -= 1 })
    })
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    const files = [
      { path: 'f1.yaml', contents: 'aaaa' },
      { path: 'f2.yaml', contents: 'bbbb' },
      { path: 'f3.yaml', contents: 'cccc' },
      { path: 'f4.yaml', contents: 'dddd' },
      { path: 'f5.yaml', contents: 'eeee' }
    ]
    const input = wrapper.find('input[data-test="project-folder-input"]')
    Object.defineProperty(input.element, 'files', {
      configurable: true,
      value: files.map(({ path, contents }) => fakeFile(path, contents))
    })
    await input.trigger('change')
    await flushPromises()
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(3)
    expect(active).toBe(3)
    expect(maxActive).toBe(3)
    const progress = wrapper.findAll('[data-test="project-file-progress"]')
    expect(progress.length).toBeGreaterThanOrEqual(1)
    expect(progress.some((node) => node.text() === '50%')).toBe(true)
    expect(wrapper.find('[data-test="project-validate"]').element.disabled).toBe(true)

    pending.get('f1.yaml').resolve({ data: { path: 'f1.yaml' } })
    pending.delete('f1.yaml')
    await flushPromises()
    await flushPromises()
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(4)
    expect(maxActive).toBe(3)

    for (const path of ['f2.yaml', 'f3.yaml', 'f4.yaml']) {
      expect(pending.has(path)).toBe(true)
      pending.get(path).resolve({ data: { path } })
      pending.delete(path)
      await flushPromises()
      await flushPromises()
    }
    expect(pending.has('f5.yaml')).toBe(true)
    pending.get('f5.yaml').resolve({ data: { path: 'f5.yaml' } })
    pending.delete('f5.yaml')
    await flushPromises()
    await flushPromises()
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(5)
    expect(api.completeProjectUpload).toHaveBeenCalledTimes(1)
    expect(wrapper.findAll('[data-test="project-file-done"]')).toHaveLength(5)
    wrapper.unmount()
  })

  it('aborts pending concurrent uploads without completing the session', async () => {
    const pending = []
    api.uploadProjectFile.mockImplementation((id, path, file, onProgress, signal) => new Promise((resolve, reject) => {
      pending.push({ resolve, reject })
      if (signal) signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
    }))
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [
      { path: 'a.yaml', contents: 'a' },
      { path: 'b.yaml', contents: 'b' },
      { path: 'c.yaml', contents: 'c' },
      { path: 'd.yaml', contents: 'd' }
    ])
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(3)
    await wrapper.find('[data-test="project-abort"]').trigger('click')
    await flushPromises()
    expect(api.abortProjectUpload).toHaveBeenCalledWith('upload-1')
    expect(api.completeProjectUpload).not.toHaveBeenCalled()
    expect(wrapper.find('.project-error').text()).toContain('aborted')
    for (const entry of pending) entry.resolve({ data: {} })
    await flushPromises()
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(3)
    wrapper.unmount()
  })

  it('rejects new selections while uploading and aborts the active upload on reset', async () => {
    let capturedSignal = null
    const pending = []
    api.uploadProjectFile.mockImplementation((id, path, file, onProgress, signal) => {
      capturedSignal = signal
      return new Promise((resolve, reject) => {
        pending.push({ resolve, reject })
        if (signal) signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
      })
    })
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    const folderInput = wrapper.find('input[data-test="project-folder-input"]')
    const singleInput = wrapper.find('input[data-test="project-single-input"]')
    Object.defineProperty(folderInput.element, 'files', {
      configurable: true,
      value: [fakeFile('first.yaml', 'aaaa')]
    })
    await folderInput.trigger('change')
    await flushPromises()
    await flushPromises()
    expect(api.createProjectUpload).toHaveBeenCalledTimes(1)
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(1)
    expect(folderInput.attributes('disabled')).toBeDefined()
    expect(singleInput.attributes('disabled')).toBeDefined()
    expect(capturedSignal).toBeTruthy()
    expect(capturedSignal.aborted).toBe(false)

    // Neither folder nor single-file selection is accepted while uploading.
    Object.defineProperty(folderInput.element, 'files', {
      configurable: true,
      value: [fakeFile('second.yaml', 'bbbb')]
    })
    await folderInput.trigger('change')
    await flushPromises()
    Object.defineProperty(singleInput.element, 'files', {
      configurable: true,
      value: [fakeFile('single.yaml', 'kind: Lab')]
    })
    await singleInput.trigger('change')
    await flushPromises()
    expect(api.createProjectUpload).toHaveBeenCalledTimes(1)
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(1)
    expect(api.importLab).not.toHaveBeenCalled()

    // Reset on reopen aborts the previous controller and leaves no completion.
    await wrapper.setProps({ open: false })
    api.createProjectUpload.mockClear()
    await wrapper.setProps({ open: true })
    await flushPromises()
    expect(capturedSignal.aborted).toBe(true)
    expect(api.createProjectUpload).not.toHaveBeenCalled()
    expect(api.completeProjectUpload).not.toHaveBeenCalled()
    for (const entry of pending) entry.resolve({ data: {} })
    await flushPromises()
    wrapper.unmount()
  })

  it('accepts a dropped project folder and rejects archive drops', async () => {
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'apply', labId: 'lab1', revision: 2 } })
    await flushPromises()
    expect(wrapper.find('[data-test="project-drop-hint"]').exists()).toBe(true)
    const drop = async (files) => {
      const event = new Event('drop', { bubbles: true, cancelable: true })
      Object.defineProperty(event, 'dataTransfer', {
        configurable: true,
        value: { files, items: [] }
      })
      wrapper.find('.modal-backdrop').element.dispatchEvent(event)
      await flushPromises()
      await flushPromises()
    }
    await drop([
      fakeFile('lab.yaml', 'kind: Lab'),
      fakeFile('topologies/root.yaml', 'kind: Topology')
    ])
    expect(api.createProjectUpload).toHaveBeenCalledTimes(1)
    expect(api.uploadProjectFile).toHaveBeenCalledTimes(2)
    expect(wrapper.find('.project-completed .ok').text()).toContain('complete and frozen')

    const archiveWrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'apply', labId: 'lab1', revision: 2 } })
    await flushPromises()
    const event = new Event('drop', { bubbles: true, cancelable: true })
    Object.defineProperty(event, 'dataTransfer', {
      configurable: true,
      value: { files: [fakeFile('bundle.zip', 'PK')], items: [] }
    })
    archiveWrapper.find('.modal-backdrop').element.dispatchEvent(event)
    await flushPromises()
    expect(api.createProjectUpload).toHaveBeenCalledTimes(1)
    expect(archiveWrapper.find('.project-error').text()).toContain('archives are not accepted')
    wrapper.unmount()
    archiveWrapper.unmount()
  })
})


describe('ProjectImportDialog unified single lab file formats', () => {
  it('imports a .unl lab file through the single-file picker and reports the .unl format', async () => {
    api.importLab.mockResolvedValue({ status: 'success', data: { id: 'unl1', name: 'UNL Lab' }, meta: { warnings: [] } })
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    const file = fakeFile('classic.unl', '<?xml version="1.0"?><lab name="UNL Lab"/>')
    await selectSingle(wrapper, file)
    expect(wrapper.find('[data-test="detected-format"]').text()).toContain('.unl lab file')
    expect(api.importLab).toHaveBeenCalledWith(file)
    expect(wrapper.emitted('imported')).toHaveLength(1)
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('detects Simple Teralab YAML from schema 1 and keeps server importLab dispatch', async () => {
    api.importLab.mockResolvedValue({ status: 'success', data: { id: 'simple1', name: 'Simple Lab' }, meta: { warnings: [] } })
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    const file = fakeFile('generic.yaml', 'schema: 1\nname: Simple Lab\nnodes:\n  R1:\n    template: iol\n')
    await selectSingle(wrapper, file)
    expect(wrapper.find('[data-test="detected-format"]').text()).toContain('Simple Teralab YAML')
    expect(api.importLab).toHaveBeenCalledWith(file)
    expect(api.applyLabYaml).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('detects Composed Teralab YAML from apiVersion v2 for import and apply without changing dispatch', async () => {
    const composed = 'apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: flat}\ndevices:\n  - {id: R1, template: vpcs}\n'
    api.importLab.mockResolvedValue({ status: 'success', data: { id: 'composed1', name: 'Composed Lab' }, meta: { warnings: [] } })
    const importWrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    const importFile = fakeFile('flat.yaml', composed)
    await selectSingle(importWrapper, importFile)
    expect(importWrapper.find('[data-test="detected-format"]').text()).toContain('Composed Teralab YAML')
    expect(api.importLab).toHaveBeenCalledWith(importFile)
    importWrapper.unmount()

    api.applyLabYaml.mockResolvedValue({ status: 'success', data: { id: 'lab1', revision: 4 }, meta: { warnings: [] } })
    const applyWrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'apply', labId: 'lab1', revision: 3 } })
    await flushPromises()
    await selectSingle(applyWrapper, fakeFile('flat.yaml', composed))
    expect(applyWrapper.find('[data-test="detected-format"]').text()).toContain('Composed Teralab YAML')
    expect(api.applyLabYaml).toHaveBeenCalledWith('lab1', {
      yaml: composed,
      filename: 'flat.yaml',
      revision: 3
    })
    expect(applyWrapper.emitted('applied')).toHaveLength(1)
    applyWrapper.unmount()
  })

  it('handles an initial single lab file dropped on the Labs view through the unified dialog', async () => {
    let resolveImport
    api.importLab.mockReturnValue(new Promise((resolve) => { resolveImport = resolve }))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/labs', name: 'labs', component: { template: '<div />' } },
        { path: '/labs/:id', name: 'editor', component: { template: '<div />' } }
      ]
    })
    await router.push('/labs')
    await router.isReady()
    const wrapper = mount(LabsView, {
      global: {
        plugins: [router],
        stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
      }
    })
    await flushPromises()
    const file = { ...fakeFile('dropped.yaml', 'schema: 1\nname: Dropped Lab\nnodes: {}\n'), webkitRelativePath: '' }
    const event = new Event('drop', { bubbles: true, cancelable: true })
    Object.defineProperty(event, 'dataTransfer', { configurable: true, value: { files: [file], items: [] } })
    wrapper.find('.labs').element.dispatchEvent(event)
    await flushPromises()
    await flushPromises()
    expect(wrapper.find('[data-test="project-import-dialog"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="detected-format"]').text()).toContain('Simple Teralab YAML')
    expect(api.importLab).toHaveBeenCalledWith(file)
    resolveImport({ status: 'success', data: { id: 'dropped1', name: 'Dropped Lab' }, meta: { warnings: [] } })
    await flushPromises()
    await flushPromises()
    expect(wrapper.find('[data-test="project-import-dialog"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('D2 MED-13 project import generation guards', () => {
  it('aborts a stalled upload without clearing a new upload started while cleanup is pending', async () => {
    let resolveAbort
    api.createProjectUpload
      .mockResolvedValueOnce({ data: { id: 'upload-1', limits: null } })
      .mockResolvedValueOnce({ data: { id: 'upload-2', limits: null } })
    api.uploadProjectFile
      .mockImplementationOnce((id, path, file, onProgress, signal) => new Promise((resolve, reject) => {
        if (signal) signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true })
      }))
      .mockImplementation(async (id, path, file) => ({ data: { path } }))
    api.completeProjectUpload.mockResolvedValue({
      data: { id: 'upload-2', completed: true, frozen: true, rootCandidates: ['second.yaml'], limits: null }
    })
    api.abortProjectUpload.mockReturnValue(new Promise((resolve) => { resolveAbort = resolve }))

    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'first.yaml', contents: 'a' }])
    expect(api.createProjectUpload).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="project-abort"]').exists()).toBe(true)

    const aborting = wrapper.find('[data-test="project-abort"]').trigger('click')
    await flushPromises()
    expect(api.abortProjectUpload).toHaveBeenCalledWith('upload-1')

    // A new upload begins before the server abort for upload-1 has answered.
    await selectFolder(wrapper, [{ path: 'second.yaml', contents: 'b' }])
    await flushPromises()
    expect(api.createProjectUpload).toHaveBeenCalledTimes(2)
    expect(api.completeProjectUpload).toHaveBeenCalledWith('upload-2')
    expect(wrapper.find('.project-completed').exists()).toBe(true)

    resolveAbort({ status: 'success' })
    await aborting
    await flushPromises()

    expect(wrapper.find('.project-completed').exists()).toBe(true)
    expect(wrapper.find('.project-error').exists()).toBe(false)
    expect(wrapper.find('[data-test="project-validate"]').element.disabled).toBe(false)
    expect(api.abortProjectUpload).not.toHaveBeenCalledWith('upload-2')
    wrapper.unmount()
  })

  it('ignores a stale upload completion that resolves after abort and a newer upload', async () => {
    let resolveStaleComplete
    api.createProjectUpload
      .mockResolvedValueOnce({ data: { id: 'upload-1', limits: null } })
      .mockResolvedValueOnce({ data: { id: 'upload-2', limits: null } })
    api.uploadProjectFile.mockImplementation(async (id, path, file) => ({ data: { path } }))
    api.completeProjectUpload
      .mockImplementationOnce(() => new Promise((resolve) => { resolveStaleComplete = resolve }))
      .mockResolvedValueOnce({
        data: {
          id: 'upload-2',
          completed: true,
          frozen: true,
          rootCandidates: ['fresh.yaml', 'other.yaml'],
          limits: null
        }
      })

    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'stale.yaml', contents: 'old' }])
    expect(api.completeProjectUpload).toHaveBeenCalledWith('upload-1')

    await wrapper.find('[data-test="project-abort"]').trigger('click')
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'fresh.yaml', contents: 'new' }])
    await flushPromises()

    expect(wrapper.find('.project-completed').exists()).toBe(true)
    const rootSelect = wrapper.find('[data-test="project-root-select"]')
    expect(rootSelect.exists()).toBe(true)
    await rootSelect.setValue('fresh.yaml')
    expect(rootSelect.element.value).toBe('fresh.yaml')

    resolveStaleComplete({
      data: { id: 'upload-1', completed: true, frozen: true, rootCandidates: ['stale.yaml'], limits: null }
    })
    await flushPromises()

    expect(wrapper.find('[data-test="project-root-select"]').element.value).toBe('fresh.yaml')
    expect(wrapper.find('[data-test="project-root-select"]').findAll('option').map((option) => option.element.value))
      .toEqual(['', 'fresh.yaml', 'other.yaml'])
    wrapper.unmount()
  })

  it('ignores a stale validation response after abort and a newer upload', async () => {
    let resolveStaleValidation
    api.createProjectUpload
      .mockResolvedValueOnce({ data: { id: 'upload-1', limits: null } })
      .mockResolvedValueOnce({ data: { id: 'upload-2', limits: null } })
    api.uploadProjectFile.mockImplementation(async (id, path, file) => ({ data: { path } }))
    api.completeProjectUpload
      .mockResolvedValueOnce({
        data: { id: 'upload-1', completed: true, frozen: true, rootCandidates: ['old.yaml'], limits: null }
      })
      .mockResolvedValueOnce({
        data: { id: 'upload-2', completed: true, frozen: true, rootCandidates: ['fresh.yaml'], limits: null }
      })
    api.planProject.mockImplementationOnce(() => new Promise((resolve) => { resolveStaleValidation = resolve }))

    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'old.yaml', contents: 'old' }])
    await wrapper.find('[data-test="project-validate"]').trigger('click')
    await flushPromises()
    expect(api.planProject).toHaveBeenCalledWith({ uploadId: 'upload-1', root: 'old.yaml' })

    await wrapper.find('[data-test="project-abort"]').trigger('click')
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'fresh.yaml', contents: 'new' }])
    await flushPromises()
    expect(wrapper.find('.project-completed').exists()).toBe(true)

    resolveStaleValidation({
      data: {
        valid: true,
        diagnostics: [],
        counts: { nodes: 9, networks: 9, links: 9 },
        composition: { kind: 'Lab', definition_id: 'stale' }
      }
    })
    await flushPromises()

    expect(wrapper.find('.project-validation').exists()).toBe(false)
    expect(wrapper.find('[data-test="project-commit"]').element.disabled).toBe(true)
    wrapper.unmount()
  })

  it('keeps the dialog busy across the completion request until it settles', async () => {
    let resolveComplete
    api.completeProjectUpload.mockImplementationOnce(() => new Promise((resolve) => { resolveComplete = resolve }))
    const wrapper = mount(ProjectImportDialog, { props: { open: true, mode: 'import' } })
    await flushPromises()
    await selectFolder(wrapper, [{ path: 'lab.yaml', contents: 'lab' }])
    expect(api.completeProjectUpload).toHaveBeenCalledWith('upload-1')

    expect(wrapper.find('[data-test="project-folder-input"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-test="project-single-input"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('.project-busy').text()).toContain('Uploading')
    await wrapper.find('[data-test="project-validate"]').trigger('click')
    expect(api.planProject).not.toHaveBeenCalled()

    resolveComplete({
      data: { id: 'upload-1', completed: true, frozen: true, rootCandidates: ['lab.yaml'], limits: null }
    })
    await flushPromises()
    expect(wrapper.find('.project-busy').exists()).toBe(false)
    expect(wrapper.find('.project-completed').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('D2 MED-14 project workspace dirty draft protection', () => {
  it('keeps an unsaved draft when switching files, reloading or closing is cancelled', async () => {
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false)
    try {
      const wrapper = mount(ProjectWorkspacePanel, {
        props: { open: true, labId: 'lab1', revision: 1, nodeStates: {} }
      })
      await flushPromises()
      await wrapper.find('[data-test="project-file-devices/r1.yaml"]').trigger('click')
      await flushPromises()
      const draft = 'unsaved draft content\n'
      await wrapper.find('[data-test="project-file-content"]').setValue(draft)
      expect(wrapper.find('[data-test="project-file-dirty"]').exists()).toBe(true)
      const fileCalls = api.labProjectFile.mock.calls.length
      const projectCalls = api.labProject.mock.calls.length

      await wrapper.find('[data-test="project-file-lab.yaml"]').trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('devices/r1.yaml')
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)
      expect(api.labProjectFile).toHaveBeenCalledTimes(fileCalls)

      const reloadButton = wrapper.findAll('button').find((button) => button.text() === 'Reload project')
      await reloadButton.trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(2)
      expect(api.labProject).toHaveBeenCalledTimes(projectCalls)
      expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('devices/r1.yaml')
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)

      await wrapper.setProps({ refreshKey: 1 })
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(3)
      expect(api.labProject).toHaveBeenCalledTimes(projectCalls)
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)

      await wrapper.find('[data-test="project-workspace-close"]').trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(4)
      expect(wrapper.emitted('close')).toBeUndefined()
      expect(wrapper.find('[data-test="project-workspace"]').exists()).toBe(true)
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)
      wrapper.unmount()
    } finally {
      confirmSpy.mockRestore()
    }
  })

  it('discards the draft after confirmation on switch, reload and close', async () => {
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true)
    try {
      const wrapper = mount(ProjectWorkspacePanel, {
        props: { open: true, labId: 'lab1', revision: 1, nodeStates: {} }
      })
      await flushPromises()
      await wrapper.find('[data-test="project-file-devices/r1.yaml"]').trigger('click')
      await flushPromises()
      await wrapper.find('[data-test="project-file-content"]').setValue('discard me\n')

      let resolveSwitch
      api.labProjectFile.mockImplementationOnce((id, filePath) => new Promise((resolve) => {
        resolveSwitch = () => resolve({
          data: {
            path: filePath,
            content: 'kind: Lab\nmetadata: {id: project}\n',
            sha256: 'a'.repeat(64),
            bytes: 10,
            projectRevision: 1
          }
        })
      }))
      await wrapper.find('[data-test="project-file-lab.yaml"]').trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(1)
      expect(resolveSwitch).toBeTypeOf('function')
      resolveSwitch()
      await flushPromises()
      expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('lab.yaml')
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toContain('kind: Lab')
      expect(wrapper.find('[data-test="project-file-dirty"]').exists()).toBe(false)

      await wrapper.find('[data-test="project-file-content"]').setValue('reload discard\n')
      const reloadButton = wrapper.findAll('button').find((button) => button.text() === 'Reload project')
      await reloadButton.trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(2)
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toContain('kind: Lab')
      expect(wrapper.find('[data-test="project-file-dirty"]').exists()).toBe(false)

      await wrapper.find('[data-test="project-file-content"]').setValue('close discard\n')
      await wrapper.find('[data-test="project-workspace-close"]').trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(3)
      expect(wrapper.emitted('close')).toHaveLength(1)
      wrapper.unmount()
    } finally {
      confirmSpy.mockRestore()
    }
  })

  it('keeps an unsaved draft when adding, deleting or replacing is cancelled', async () => {
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false)
    try {
      const wrapper = mount(ProjectWorkspacePanel, {
        props: { open: true, labId: 'lab1', revision: 1, nodeStates: {} }
      })
      await flushPromises()
      await wrapper.find('[data-test="project-file-devices/r1.yaml"]').trigger('click')
      await flushPromises()
      const draft = 'keep this draft\n'
      await wrapper.find('[data-test="project-file-content"]').setValue(draft)

      await wrapper.find('[data-test="project-add-file-toggle"]').trigger('click')
      await wrapper.find('[data-test="project-new-file-path"]').setValue('configs/new.cfg')
      await wrapper.find('[data-test="project-new-file-content"]').setValue('hostname R1\n')
      await wrapper.find('.project-add-form').trigger('submit')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(1)
      expect(api.saveLabProjectFile).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('devices/r1.yaml')
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)

      await wrapper.find('[data-test="project-delete-file"]').trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(2)
      expect(api.deleteLabProjectFile).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="project-selected-path"]').text()).toBe('devices/r1.yaml')
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)

      await wrapper.find('[data-test="project-replace-folder"]').trigger('click')
      await flushPromises()
      expect(confirmSpy).toHaveBeenCalledTimes(3)
      expect(wrapper.emitted('replace')).toBeUndefined()
      expect(wrapper.find('[data-test="project-workspace"]').exists()).toBe(true)
      expect(wrapper.find('[data-test="project-file-content"]').element.value).toBe(draft)
      wrapper.unmount()
    } finally {
      confirmSpy.mockRestore()
    }
  })
})
