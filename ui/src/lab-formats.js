// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Centralized user-facing labels for lab import formats and list provenance.
export const SIMPLE_YAML_FORMAT_LABEL = 'Simple Teralab YAML'
export const COMPOSED_YAML_FORMAT_LABEL = 'Composed Teralab YAML'
export const UNL_FORMAT_LABEL = '.unl lab file'

export function detectLabYamlKind(text) {
  const value = String(text || '').replace(/^\uFEFF/, '')
  if (/^apiVersion:[ \t]*["']?teralab\.io\/v2["']?[ \t]*(?:#.*)?\r?$/m.test(value)) return 'composed'
  if (/^schema:[ \t]*["']?1["']?[ \t]*(?:#.*)?\r?$/m.test(value)) return 'simple'
  return ''
}

export function singleLabFileFormatLabel(file, text = '') {
  if (/\.unl$/i.test(String(file?.name || ''))) return UNL_FORMAT_LABEL
  const kind = detectLabYamlKind(text)
  if (kind === 'simple') return SIMPLE_YAML_FORMAT_LABEL
  if (kind === 'composed') return COMPOSED_YAML_FORMAT_LABEL
  return 'YAML lab file'
}

export function labFormatLabel(format) {
  if (format === 'eve-ng') return 'EVE-NG'
  if (format === 'legacy') return 'legacy'
  if (format === 'teralab-2') return 'v2'
  return 'v2'
}

// List rows expose yaml_kind from the API: simple for schema-1 extensions.source
// provenance and composed for extensions.compose project/working-copy
// provenance. Keep the legacy `composed` boolean as a fallback for older rows.
export function labYamlProvenance(lab) {
  if (lab?.yaml_kind === 'simple') return 'simple'
  if (lab?.yaml_kind === 'composed' || lab?.composed === true) return 'composed'
  return ''
}

export function labYamlBadge(lab) {
  const kind = labYamlProvenance(lab)
  if (kind === 'simple') {
    return { label: 'Simple YAML', title: 'Simple Teralab YAML provenance' }
  }
  if (kind === 'composed') {
    return { label: 'Composed YAML', title: 'Composed Teralab YAML project or working-copy provenance' }
  }
  return null
}
