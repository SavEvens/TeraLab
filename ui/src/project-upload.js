// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

export const PROJECT_ARCHIVE_EXTENSIONS = [
  'zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz2', 'xz', 'txz', '7z', 'rar',
  'jar', 'war', 'ear', 'iso', 'cab', 'zst', 'lz4', 'lzma'
]

export const PROJECT_UPLOAD_CONCURRENCY = 3

export function formatProjectBytes(bytes) {
  const value = Number(bytes) || 0
  if (value >= 1048576) return `${(value / 1048576).toFixed(1)} MB`
  if (value >= 1024) return `${Math.round(value / 1024)} KB`
  return `${value} B`
}

export function relativeProjectPath(file) {
  const raw = String(file?.webkitRelativePath || file?.relativePath || file?.name || '')
  const segments = raw.split('/').filter(Boolean)
  if (segments.length > 1) segments.shift()
  return segments.join('/')
}

export function isArchiveProjectPath(path) {
  const extension = String(path).toLowerCase().split('.').pop() || ''
  return PROJECT_ARCHIVE_EXTENSIONS.includes(extension)
}

function readEntryFile(entry) {
  return new Promise((resolve, reject) => {
    entry.file((file) => resolve(file), (error) => reject(error))
  })
}

async function readEntryDirectory(entry, prefix = '') {
  const reader = entry.createReader()
  const children = []
  const readBatch = () => new Promise((resolve, reject) => {
    reader.readEntries((batch) => resolve(batch), (error) => reject(error))
  })
  while (true) {
    const batch = await readBatch()
    if (!batch.length) break
    children.push(...batch)
  }
  const files = []
  for (const child of children) {
    if (child.isDirectory) {
      files.push(...await readEntryDirectory(child, `${prefix}${child.name}/`))
    } else if (child.isFile) {
      const file = await readEntryFile(child)
      files.push({ file, path: `${prefix}${file.name}`, fromDirectory: true })
    }
  }
  return files
}

/**
 * Collect a dropped folder (recursively) or loose files into logical project
 * entries. Directory drops keep paths relative to the dropped folder so they
 * match the folder picker's webkitRelativePath handling.
 */
export async function collectDroppedProjectEntries(dataTransfer) {
  const items = Array.from(dataTransfer?.items || [])
  const entries = []
  if (items.some((item) => typeof item.webkitGetAsEntry === 'function')) {
    for (const item of items) {
      if (item.kind !== 'file') continue
      const entry = item.webkitGetAsEntry()
      if (!entry) continue
      if (entry.isDirectory) {
        entries.push(...await readEntryDirectory(entry))
      } else if (entry.isFile) {
        const file = await readEntryFile(entry)
        entries.push({ file, path: file.name, fromDirectory: false })
      }
    }
    if (entries.length) return entries
  }
  const files = Array.from(dataTransfer?.files || [])
  return files.map((file) => ({
    file,
    path: relativeProjectPath(file),
    fromDirectory: Boolean(file.webkitRelativePath || file.relativePath)
  }))
}

/**
 * Upload entries with bounded concurrency. Each worker owns one entry at a
 * time and reports per-file state through onState; failures do not stop other
 * workers so the UI can offer retry for only the failed paths.
 */
export async function uploadProjectEntries({
  entries,
  concurrency = PROJECT_UPLOAD_CONCURRENCY,
  uploadFile,
  onState,
  isAborted,
  signal
}) {
  const aborted = () => Boolean(isAborted?.() || signal?.aborted)
  const failures = []
  let cursor = 0
  const worker = async () => {
    while (!aborted()) {
      const index = cursor
      cursor += 1
      if (index >= entries.length) return
      const entry = entries[index]
      const size = Number(entry.file?.size) || 0
      onState?.(entry.path, { status: 'uploading', loaded: 0, total: size, error: '' })
      try {
        await uploadFile(entry, ({ loaded, total } = {}) => {
          if (aborted()) return
          const loadedBytes = Math.min(size, Math.max(0, Number(loaded) || 0))
          onState?.(entry.path, {
            status: 'uploading',
            loaded: loadedBytes,
            total: Number(total) || size,
            error: ''
          })
        })
        if (aborted()) return
        onState?.(entry.path, { status: 'done', loaded: size, total: size, error: '' })
      } catch (error) {
        if (aborted()) return
        onState?.(entry.path, {
          status: 'failed',
          loaded: 0,
          total: size,
          error: error?.message || 'Upload failed'
        })
        failures.push({ entry, error })
      }
    }
  }
  const workers = Math.max(1, Math.min(Number(concurrency) || 1, entries.length || 1))
  await Promise.all(Array.from({ length: workers }, () => worker()))
  return failures
}
