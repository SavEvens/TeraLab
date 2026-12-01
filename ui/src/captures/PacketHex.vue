<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="packet-hex" role="group" aria-label="Packet bytes">
    <div v-for="row in rows" :key="row.offset" class="hex-row">
      <code class="hex-offset">{{ row.offset }}</code>
      <code class="hex-bytes">{{ row.bytes }}</code>
      <code class="hex-ascii">{{ row.ascii }}</code>
    </div>
    <p v-if="!rows.length" class="empty">No frame bytes for this packet.</p>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  hex: { type: String, default: '' }
})

const MAX_BYTES = 2048

const rows = computed(() => {
  const clean = String(props.hex || '').replace(/[^0-9a-fA-F]/g, '').toUpperCase().slice(0, MAX_BYTES * 2)
  const lines = []
  for (let offset = 0; offset < clean.length; offset += 32) {
    const chunk = clean.slice(offset, offset + 32)
    let bytes = ''
    let ascii = ''
    for (let index = 0; index < chunk.length; index += 2) {
      const byte = chunk.slice(index, index + 2)
      bytes += `${byte} `
      const code = Number.parseInt(byte, 16)
      ascii += code >= 32 && code < 127 ? String.fromCharCode(code) : '.'
    }
    lines.push({
      offset: (offset / 2).toString(16).padStart(8, '0'),
      bytes: bytes.trimEnd(),
      ascii
    })
  }
  return lines
})
</script>
