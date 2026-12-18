// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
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
    applyLabProject: vi.fn()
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
    arrayBuffer: async () => new TextEncoder().encode(contents).buffer
  }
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
  api.abortProjectUpload.mockResolvedValue({ status: 'success' })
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

    const commit = wrapper.find('[data-test="project-commit"]')
    expect(commit.text()).toBe('Import project')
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
  it('offers project import with a folder input and no archive option while preserving single-file import', async () => {
    api.labs.mockResolvedValue({ data: [{ id: 'c1', name: 'Composed', format: 'teralab-2', composed: true, revision: 2, nodes: 1 }] })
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

    expect(wrapper.find('.composed-badge').text()).toBe('Composed')
    const toolbarInputs = wrapper.findAll('.toolbar input[type=file]')
    expect(toolbarInputs).toHaveLength(1)
    expect(toolbarInputs[0].attributes('accept')).not.toContain('zip')
    await wrapper.find('[data-test="open-project-import"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-import-dialog"]').exists()).toBe(true)
    expect(wrapper.find('input[webkitdirectory]').exists()).toBe(true)
    expect(wrapper.find('input[type=file][accept*="zip"]').exists()).toBe(false)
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
    expect(wrapper.find('[data-test="composed-notice"]').text()).toContain('Composed YAML project')
    expect(wrapper.find('[data-test="composed-notice"]').text()).toContain('project rev 2')
    expect(wrapper.find('.ed-actions .yaml-source-button').exists()).toBe(false)
    await wrapper.find('[data-test="open-project-apply"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="project-import-dialog"]').exists()).toBe(true)
    expect(wrapper.find('input[webkitdirectory]').exists()).toBe(true)
    wrapper.unmount()
  })
})
