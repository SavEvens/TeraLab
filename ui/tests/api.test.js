// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  api,
  captureSubprotocol,
  captureWsPath,
  consoleSubprotocol,
  consoleWsPath,
  setCsrf,
  setCsrfRefreshHandler,
  setUnauthorizedHandler,
  uploadImageWithProgress
} from '../src/api'

const jsonResponse = (payload, status = 200) => ({
  ok: status >= 200 && status < 300,
  status,
  text: () => Promise.resolve(JSON.stringify(payload))
})

const apiErrorResponse = (status, message, extra = {}) => jsonResponse({ message, ...extra }, status)

beforeEach(() => {
  setCsrf('')
  setCsrfRefreshHandler(null)
  setUnauthorizedHandler(null)
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('console capability transport', () => {
  it('formats the documented subprotocol and refuses malformed tokens', () => {
    expect(consoleSubprotocol('0123abcd')).toBe('teralab.console.0123abcd')
    expect(consoleSubprotocol('')).toBe('')
    expect(consoleSubprotocol(undefined)).toBe('')
    expect(consoleSubprotocol('bad token')).toBe('')
    expect(consoleSubprotocol('bad;token')).toBe('')
    expect(consoleSubprotocol('bad/token=')).toBe('')
  })

  it('strips token query parameters from ws_path and keeps routing parameters', () => {
    expect(consoleWsPath('/ws/console?token=abc&lab=lab1&node=2'))
      .toBe('/ws/console?lab=lab1&node=2')
    expect(consoleWsPath('/ws/console?lab=lab1&access_token=abc')).toBe('/ws/console?lab=lab1')
    expect(consoleWsPath('/ws/console?auth_token=abc')).toBe('/ws/console')
    expect(consoleWsPath('/ws/console?port=1234&token=abc')).toBe('/ws/console?port=1234')
    expect(consoleWsPath('/ws/console')).toBe('/ws/console')
    expect(consoleWsPath('')).toBe('')
  })

  it('keeps absolute WebSocket URLs absolute after stripping', () => {
    expect(consoleWsPath('wss://example.test/ws/console?token=abc&node=2'))
      .toBe('wss://example.test/ws/console?node=2')
  })
})

describe('capture capability transport', () => {
  it('formats the documented capture subprotocol and refuses malformed capabilities', () => {
    expect(captureSubprotocol('cap-_ABC123')).toBe('teralab.capture.cap-_ABC123')
    expect(captureSubprotocol('')).toBe('')
    expect(captureSubprotocol(undefined)).toBe('')
    expect(captureSubprotocol('bad token')).toBe('')
    expect(captureSubprotocol('bad;token')).toBe('')
    expect(captureSubprotocol('bad/token=')).toBe('')
  })

  it('never lets a token query parameter reach the capture WebSocket URL', () => {
    expect(captureWsPath('/ws/capture')).toBe('/ws/capture')
    expect(captureWsPath('/ws/capture?token=cap123&lab=lab1')).toBe('/ws/capture?lab=lab1')
    expect(captureWsPath('/ws/capture?access_token=cap123')).toBe('/ws/capture')
    expect(captureWsPath('wss://example.test/ws/capture?token=cap123&node=2'))
      .toBe('wss://example.test/ws/capture?node=2')
    expect(captureWsPath('')).toBe('')
  })
})

describe('capture API wrappers', () => {
  const capability = (data = {}) => jsonResponse({
    data: {
      id: '0123456789abcdef0123456789abcdef',
      token: 'cap-_ABC123',
      expires_in: 60,
      format: 'pcapng',
      ws_path: '/ws/capture',
      subprotocol: 'teralab.capture.cap-_ABC123',
      limits: { max_packets: 100000, max_bytes: 16777216, max_seconds: 300, snaplen: 0 },
      ...data
    }
  }, 201)

  it('encodes lab/node/index, sends options and keeps the returned token out of the URL', async () => {
    const fetchMock = vi.fn().mockResolvedValue(capability())
    vi.stubGlobal('fetch', fetchMock)

    const result = await api.createCapture('lab 1', 'node/2', 3, { capture_filter: 'icmp', snaplen: 0 })

    const [url, options] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/v2/labs/lab%201/nodes/node%2F2/interfaces/3/captures')
    expect(url).not.toContain('cap-_ABC123')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body)).toEqual({ capture_filter: 'icmp', snaplen: 0 })
    expect(result.data.token).toBe('cap-_ABC123')
  })

  it('replays a stale CSRF rejection with the original capture body once', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(apiErrorResponse(403, 'Invalid CSRF token.'))
      .mockResolvedValueOnce(capability())
    vi.stubGlobal('fetch', fetchMock)

    const options = { capture_filter: 'tcp port 443', max_packets: 500 }
    await api.createCapture('lab1', '2', 0, options)

    expect(refresh).toHaveBeenCalledTimes(1)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    const [firstUrl, firstOptions] = fetchMock.mock.calls[0]
    const [secondUrl, secondOptions] = fetchMock.mock.calls[1]
    expect(firstUrl).toBe(secondUrl)
    expect(firstOptions.headers['X-CSRF-Token']).toBe('stale-token')
    expect(secondOptions.headers['X-CSRF-Token']).toBe('fresh-token')
    expect(secondOptions.body).toBe(firstOptions.body)
    expect(JSON.parse(secondOptions.body)).toEqual(options)
  })

  it('notifies a 401 once without refreshing or replaying', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn()
    const unauthorized = vi.fn()
    setCsrfRefreshHandler(refresh)
    setUnauthorizedHandler(unauthorized)
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(apiErrorResponse(401, 'Authentication required.')))

    await expect(api.createCapture('lab1', '2', 0, {})).rejects.toMatchObject({ status: 401 })
    expect(unauthorized).toHaveBeenCalledTimes(1)
    expect(refresh).not.toHaveBeenCalled()
    expect(fetch).toHaveBeenCalledTimes(1)
  })

  it('encodes the capture id in the DELETE path and never in a query', async () => {
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse({ status: 'success' }))
    vi.stubGlobal('fetch', fetchMock)

    await api.deleteCapture('lab 1', 'node/2', 1, 'capture/id')

    const [url, options] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/v2/labs/lab%201/nodes/node%2F2/interfaces/1/captures/capture%2Fid')
    expect(url).not.toContain('?')
    expect(options.method).toBe('DELETE')
  })
})

describe('api.setup', () => {
  it('sends the operator token as a header and JSON field', async () => {
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse({ user: { id: 'u1' }, csrf_token: 'csrf' }))
    vi.stubGlobal('fetch', fetchMock)

    await api.setup({ username: 'admin', password: 'S3cret!', email: 'ops@example.test' }, 'token-123')

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, options] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/v2/setup')
    expect(options.method).toBe('POST')
    expect(options.headers['X-TeraLab-Setup-Token']).toBe('token-123')
    expect(JSON.parse(options.body)).toEqual({
      username: 'admin',
      password: 'S3cret!',
      email: 'ops@example.test',
      setup_token: 'token-123'
    })
  })

  it('does not send token material when no token is supplied', async () => {
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse({ user: { id: 'u1' }, csrf_token: 'csrf' }))
    vi.stubGlobal('fetch', fetchMock)

    await api.setup({ username: 'admin', password: 'S3cret!', email: '' })

    const [, options] = fetchMock.mock.calls[0]
    expect(options.headers['X-TeraLab-Setup-Token']).toBeUndefined()
    expect(JSON.parse(options.body)).toEqual({ username: 'admin', password: 'S3cret!', email: '' })
  })
})

describe('stale CSRF recovery', () => {
  it('refreshes once and replays a PUT with the new token and the original request', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(apiErrorResponse(403, 'Invalid CSRF token.'))
      .mockResolvedValueOnce(jsonResponse({ data: { revision: 2 } }))
    vi.stubGlobal('fetch', fetchMock)

    const body = { revision: 1, nodes: [{ id: '1' }], networks: [] }
    const result = await api.saveLab('lab1', body)

    expect(result).toEqual({ data: { revision: 2 } })
    expect(refresh).toHaveBeenCalledTimes(1)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    const [firstUrl, firstOptions] = fetchMock.mock.calls[0]
    const [secondUrl, secondOptions] = fetchMock.mock.calls[1]
    expect(firstUrl).toBe('/api/v2/labs/lab1')
    expect(secondUrl).toBe('/api/v2/labs/lab1')
    expect(firstOptions.method).toBe('PUT')
    expect(secondOptions.method).toBe('PUT')
    expect(firstOptions.headers['X-CSRF-Token']).toBe('stale-token')
    expect(secondOptions.headers['X-CSRF-Token']).toBe('fresh-token')
    expect(secondOptions.headers.Accept).toBe('application/json')
    expect(secondOptions.body).toBe(firstOptions.body)
    expect(JSON.parse(secondOptions.body)).toEqual(body)
  })

  it('recovers a POST /labs/validate so the retry is not editor-only', async () => {
    setCsrf('stale-token')
    setCsrfRefreshHandler(vi.fn().mockResolvedValue('fresh-token'))
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(apiErrorResponse(403, 'Invalid CSRF token.'))
      .mockResolvedValueOnce(jsonResponse({ data: { valid: true } }))
    vi.stubGlobal('fetch', fetchMock)

    const payload = { filename: 'lab.yaml', yaml: 'schema: 1\n' }
    await expect(api.validateLabYaml(payload)).resolves.toEqual({ data: { valid: true } })

    const [firstUrl, firstOptions] = fetchMock.mock.calls[0]
    const [secondUrl, secondOptions] = fetchMock.mock.calls[1]
    expect(firstUrl).toBe('/api/v2/labs/validate')
    expect(secondUrl).toBe('/api/v2/labs/validate')
    expect(firstOptions.method).toBe('POST')
    expect(secondOptions.method).toBe('POST')
    expect(secondOptions.body).toBe(firstOptions.body)
    expect(secondOptions.headers['X-CSRF-Token']).toBe('fresh-token')
  })

  it('does not mutate a caller-owned headers object while replaying', async () => {
    setCsrf('stale-token')
    setCsrfRefreshHandler(vi.fn().mockResolvedValue('fresh-token'))
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(apiErrorResponse(403, 'Invalid CSRF token.'))
      .mockResolvedValueOnce(jsonResponse({ user: { id: 'u1' }, csrf_token: 'fresh-token' }))
    vi.stubGlobal('fetch', fetchMock)

    await api.setup({ username: 'admin', password: 'S3cret!', email: '' }, 'setup-token')

    const [, secondOptions] = fetchMock.mock.calls[1]
    expect(secondOptions.headers['X-TeraLab-Setup-Token']).toBe('setup-token')
    expect(secondOptions.headers['X-CSRF-Token']).toBe('fresh-token')
    expect(secondOptions.body).toBe(fetchMock.mock.calls[0][1].body)
  })

  it('shares one refresh between two concurrent stale requests and replays each once', async () => {
    setCsrf('stale-token')
    let releaseRefresh
    const gate = new Promise((resolve) => { releaseRefresh = resolve })
    const refresh = vi.fn(async () => {
      await gate
      return 'fresh-token'
    })
    setCsrfRefreshHandler(refresh)
    const fetchMock = vi.fn((url, options) => Promise.resolve(
      options.headers['X-CSRF-Token'] === 'fresh-token'
        ? jsonResponse({ data: { ok: true } })
        : apiErrorResponse(403, 'Invalid CSRF token.')
    ))
    vi.stubGlobal('fetch', fetchMock)

    const save = api.saveLab('lab1', { revision: 1 })
    const validate = api.validateLabYaml({ yaml: 'schema: 1\n' })
    await vi.waitFor(() => {
      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(refresh).toHaveBeenCalledTimes(1)
    })
    // Let the second rejection join the still-pending single-flight refresh.
    await new Promise((resolve) => setTimeout(resolve, 0))
    releaseRefresh()
    await Promise.all([save, validate])

    expect(refresh).toHaveBeenCalledTimes(1)
    expect(fetchMock).toHaveBeenCalledTimes(4)
    const replays = fetchMock.mock.calls.filter(([, options]) => options.headers['X-CSRF-Token'] === 'fresh-token')
    expect(replays).toHaveLength(2)
    expect(replays.map(([url]) => url).sort()).toEqual(['/api/v2/labs/lab1', '/api/v2/labs/validate'])
  })

  it('throws after exactly two attempts when the replay is rejected again', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const fetchMock = vi.fn().mockResolvedValue(apiErrorResponse(403, 'Invalid CSRF token.'))
    vi.stubGlobal('fetch', fetchMock)

    await expect(api.saveLab('lab1', { revision: 1 })).rejects.toMatchObject({
      status: 403,
      message: 'Invalid CSRF token.'
    })

    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(refresh).toHaveBeenCalledTimes(1)
  })

  it('does not refresh or replay a permission-denied 403', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const fetchMock = vi.fn().mockResolvedValue(apiErrorResponse(403, 'Administrator role required.'))
    vi.stubGlobal('fetch', fetchMock)

    await expect(api.dockerImages()).rejects.toMatchObject({ status: 403, message: 'Administrator role required.' })

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(refresh).not.toHaveBeenCalled()
  })
})

function fakeXhr() {
  const instances = []
  class FakeXHR {
    constructor() {
      this.headers = {}
      this.upload = {}
      this.withCredentials = false
      this.status = 0
      this.responseText = ''
      instances.push(this)
    }
    open(method, url) { this.method = method; this.url = url }
    setRequestHeader(name, value) { this.headers[name] = value }
    send(body) { this.body = body }
    abort() {
      this.aborted = true
      if (typeof this.onabort === 'function') this.onabort()
    }
  }
  vi.stubGlobal('XMLHttpRequest', FakeXHR)
  return instances
}

function settle(instance, status, payload) {
  instance.status = status
  instance.responseText = JSON.stringify(payload)
  instance.onload()
}

describe('uploadImageWithProgress stale CSRF recovery', () => {
  it('refreshes and replays the same FormData exactly once', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const instances = fakeXhr()
    const form = new FormData()
    form.append('file', new Blob(['image-bytes']), 'image.img')
    const progress = vi.fn()

    const upload = uploadImageWithProgress(form, progress)
    expect(instances).toHaveLength(1)
    expect(instances[0].headers['X-CSRF-Token']).toBe('stale-token')
    settle(instances[0], 403, { message: 'Invalid CSRF token.' })
    await vi.waitFor(() => expect(instances).toHaveLength(2))

    expect(refresh).toHaveBeenCalledTimes(1)
    expect(instances[1].headers['X-CSRF-Token']).toBe('fresh-token')
    expect(instances[1].body).toBe(form)
    settle(instances[1], 201, { data: { id: 'img1' } })

    await expect(upload).resolves.toEqual({ data: { id: 'img1' } })
    expect(progress).toHaveBeenCalledWith(100)
  })

  it('does not replay an application-level 403', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const instances = fakeXhr()
    const form = new FormData()
    form.append('file', new Blob(['x']), 'x.img')

    const upload = uploadImageWithProgress(form, vi.fn())
    settle(instances[0], 403, { message: 'Administrator role required.' })

    await expect(upload).rejects.toMatchObject({ status: 403, message: 'Administrator role required.' })
    expect(instances).toHaveLength(1)
    expect(refresh).not.toHaveBeenCalled()
  })

  it('stops after the refreshed token is rejected too', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const instances = fakeXhr()
    const form = new FormData()
    form.append('file', new Blob(['x']), 'x.img')

    const upload = uploadImageWithProgress(form, vi.fn())
    settle(instances[0], 403, { message: 'Invalid CSRF token.' })
    await vi.waitFor(() => expect(instances).toHaveLength(2))
    settle(instances[1], 403, { message: 'Invalid CSRF token.' })

    await expect(upload).rejects.toMatchObject({ status: 403, message: 'Invalid CSRF token.' })
    expect(instances).toHaveLength(2)
    expect(refresh).toHaveBeenCalledTimes(1)
  })

  it('keeps a network error local to the first attempt', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn()
    setCsrfRefreshHandler(refresh)
    const instances = fakeXhr()
    const form = new FormData()
    form.append('file', new Blob(['x']), 'x.img')

    const upload = uploadImageWithProgress(form, vi.fn())
    instances[0].onerror()

    await expect(upload).rejects.toMatchObject({ status: 0, message: 'Network error during upload' })
    expect(instances).toHaveLength(1)
    expect(refresh).not.toHaveBeenCalled()
  })

  it('notifies the unauthorized handler on a final upload 401 without refreshing or replaying', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn()
    setCsrfRefreshHandler(refresh)
    const unauthorized = vi.fn()
    setUnauthorizedHandler(unauthorized)
    const instances = fakeXhr()
    const form = new FormData()
    form.append('file', new Blob(['x']), 'x.img')

    const upload = uploadImageWithProgress(form, vi.fn())
    settle(instances[0], 401, { message: 'Authentication required.' })

    await expect(upload).rejects.toMatchObject({ status: 401, message: 'Authentication required.' })
    expect(unauthorized).toHaveBeenCalledTimes(1)
    expect(refresh).not.toHaveBeenCalled()
    expect(instances).toHaveLength(1)
  })

  it('notifies once when the CSRF replay returns 401', async () => {
    setCsrf('stale-token')
    const refresh = vi.fn().mockResolvedValue('fresh-token')
    setCsrfRefreshHandler(refresh)
    const unauthorized = vi.fn()
    setUnauthorizedHandler(unauthorized)
    const instances = fakeXhr()
    const form = new FormData()
    form.append('file', new Blob(['x']), 'x.img')

    const upload = uploadImageWithProgress(form, vi.fn())
    settle(instances[0], 403, { message: 'Invalid CSRF token.' })
    await vi.waitFor(() => expect(instances).toHaveLength(2))
    settle(instances[1], 401, { message: 'Authentication required.' })

    await expect(upload).rejects.toMatchObject({ status: 401, message: 'Authentication required.' })
    expect(unauthorized).toHaveBeenCalledTimes(1)
    expect(refresh).toHaveBeenCalledTimes(1)
    expect(instances).toHaveLength(2)
  })
})

describe('unauthorized notification', () => {
  it('notifies the handler on a 401 and still throws the ApiError', async () => {
    const unauthorized = vi.fn()
    setUnauthorizedHandler(unauthorized)
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(apiErrorResponse(401, 'Authentication required.')))

    await expect(api.labs()).rejects.toMatchObject({ status: 401, message: 'Authentication required.' })
    expect(unauthorized).toHaveBeenCalledTimes(1)
  })

  it.each([
    ['login', () => api.login({ username: 'admin', password: 'wrong' })],
    ['guest', () => api.guest({})],
    ['setup', () => api.setup({ username: 'admin', password: 'S3cret!', email: '' })],
    ['anonymous bootstrap', () => api.me()]
  ])('does not notify for a %s 401', async (_label, call) => {
    const unauthorized = vi.fn()
    setUnauthorizedHandler(unauthorized)
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(apiErrorResponse(401, 'Authentication required.')))

    await expect(call()).rejects.toMatchObject({ status: 401 })
    expect(unauthorized).not.toHaveBeenCalled()
  })
})

describe('project upload and plan API wrappers', () => {
  it('posts staged upload, plan, import and apply payloads to the documented endpoints', async () => {
    const fetchMock = vi.fn().mockImplementation(() => Promise.resolve(jsonResponse({ data: {} })))
    vi.stubGlobal('fetch', fetchMock)

    await api.createProjectUpload()
    await api.completeProjectUpload('a'.repeat(32))
    await api.abortProjectUpload('a'.repeat(32))
    await api.planProject({ uploadId: 'a'.repeat(32), root: 'lab.yaml' })
    await api.importProjectUpload('a'.repeat(32), 'lab.yaml')
    await api.applyLabProject('lab 1', { uploadId: 'a'.repeat(32), revision: 3 })

    expect(fetchMock.mock.calls[0][0]).toBe('/api/v2/project-uploads')
    expect(fetchMock.mock.calls[0][1].method).toBe('POST')
    expect(fetchMock.mock.calls[1][0]).toBe(`/api/v2/project-uploads/${'a'.repeat(32)}/complete`)
    expect(fetchMock.mock.calls[2][0]).toBe(`/api/v2/project-uploads/${'a'.repeat(32)}`)
    expect(fetchMock.mock.calls[2][1].method).toBe('DELETE')
    expect(fetchMock.mock.calls[3][0]).toBe('/api/v2/projects/plan')
    expect(JSON.parse(fetchMock.mock.calls[3][1].body)).toEqual({
      uploadId: 'a'.repeat(32),
      root: 'lab.yaml'
    })
    expect(fetchMock.mock.calls[4][0]).toBe('/api/v2/labs/import')
    expect(JSON.parse(fetchMock.mock.calls[4][1].body)).toEqual({
      uploadId: 'a'.repeat(32),
      root: 'lab.yaml'
    })
    expect(fetchMock.mock.calls[5][0]).toBe('/api/v2/labs/lab%201/apply')
    expect(JSON.parse(fetchMock.mock.calls[5][1].body)).toEqual({
      uploadId: 'a'.repeat(32),
      revision: 3
    })
  })
})


describe('project upload abort signal', () => {
  it('forwards the abort signal through api.uploadProjectFile and aborts the XHR', async () => {
    const instances = fakeXhr()
    const controller = new AbortController()
    const file = { name: 'lab.yaml', size: 1, arrayBuffer: async () => new ArrayBuffer(1) }
    const pending = api.uploadProjectFile('upload1', 'lab.yaml', file, vi.fn(), controller.signal)
    await vi.waitFor(() => expect(instances).toHaveLength(1))
    expect(instances[0].method).toBe('PUT')
    expect(instances[0].url).toBe('/api/v2/project-uploads/upload1/files?path=lab.yaml')
    controller.abort()
    await expect(pending).rejects.toMatchObject({ status: 0, message: 'Project upload aborted' })
    expect(instances[0].aborted).toBe(true)
  })

  it('rejects an already-aborted signal without opening an XHR', async () => {
    const instances = fakeXhr()
    const controller = new AbortController()
    controller.abort()
    const file = { name: 'lab.yaml', size: 1, arrayBuffer: async () => new ArrayBuffer(1) }
    await expect(
      api.uploadProjectFile('upload1', 'lab.yaml', file, vi.fn(), controller.signal)
    ).rejects.toMatchObject({ status: 0, message: 'Project upload aborted' })
    expect(instances).toHaveLength(0)
  })
})
