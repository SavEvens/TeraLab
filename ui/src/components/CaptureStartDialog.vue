<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="modal-backdrop" @click.self="emit('close')" @keydown.esc.stop.prevent="emit('close')">
    <div class="modal capture-start" role="dialog" aria-modal="true" aria-label="Start packet capture">
      <h2>Start packet capture</h2>
      <p class="hint">
        {{ node?.data?.name || 'Node' }} · {{ label || index }} — one running, connected interface.
        Captured traffic may contain passwords or other sensitive data; handle the export carefully.
      </p>

      <form class="capture-form" @submit.prevent="startBrowser">
        <label>
          BPF capture filter
          <input ref="filterInput" v-model="filter" type="text" maxlength="1024" aria-label="Capture filter" placeholder="icmp" />
          <small>Optional. Examples: <code>icmp</code>, <code>tcp port 443</code>, <code>host 192.0.2.10</code>. Use numeric addresses.</small>
        </label>
        <label>
          Snap length (bytes, 0 = full packet)
          <input v-model.number="snaplen" type="number" min="0" aria-label="Snap length" />
        </label>
        <label>
          Max packets
          <input v-model.number="maxPackets" type="number" min="1" max="100000" aria-label="Max packets" />
        </label>
        <label>
          Max bytes (MiB)
          <input v-model.number="maxBytesMiB" type="number" min="1" max="64" aria-label="Max bytes in MiB" />
        </label>
        <label>
          Max seconds
          <input v-model.number="maxSeconds" type="number" min="1" max="3600" aria-label="Max seconds" />
        </label>
      </form>

      <p v-if="validationError" class="capture-validation error" role="alert" data-test="capture-validation">{{ validationError }}</p>

      <div class="capture-actions">
        <button class="capture-browser" :disabled="!valid || busy" data-test="capture-view-browser" @click="startBrowser">View in browser</button>
        <button
          class="capture-desktop"
          :disabled="!desktopReady || !valid || busy"
          :title="desktopHint"
          data-test="capture-open-desktop"
          @click="startDesktop"
        >Open in desktop Wireshark</button>
        <button class="ghost" :disabled="busy" @click="emit('close')">Cancel</button>
      </div>

      <p class="capture-desktop-status" data-test="desktop-status">{{ desktopStatusText }}</p>
      <p v-if="desktopHint && !desktopReady" class="capture-guidance" data-test="desktop-guidance">{{ desktopHint }}</p>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import {
  HELPER_GUIDANCE,
  desktopState,
  launchDesktopCapture,
  probeDesktopHelper
} from '../desktopCapture'
import { notify } from '../stores/toasts'

const filterInput = ref(null)
const props = defineProps({
  labId: { type: String, required: true },
  node: { type: Object, default: null },
  index: { type: Number, required: true },
  label: { type: String, default: '' }
})
const emit = defineEmits(['start', 'close'])

const filter = ref('')
const snaplen = ref(0)
const maxPackets = ref(100000)
const maxBytesMiB = ref(16)
const maxSeconds = ref(300)
const busy = ref(false)
const desktopError = ref('')

const validationError = computed(() => {
  if (filter.value.length > 1024) return 'The BPF filter must be at most 1024 bytes.'
  if (/[\u0000-\u001f\u007f]/.test(filter.value)) return 'The BPF filter must not contain control characters.'
  const snap = Number(snaplen.value)
  if (!Number.isInteger(snap) || (snap !== 0 && (snap < 64 || snap > 262144))) {
    return 'Snap length must be 0 (full packets) or between 64 and 262144 bytes.'
  }
  const packets = Number(maxPackets.value)
  if (!Number.isInteger(packets) || packets < 1 || packets > 100000) return 'Max packets must be between 1 and 100000.'
  const bytes = Number(maxBytesMiB.value)
  if (!Number.isInteger(bytes) || bytes < 1 || bytes > 64) return 'Max bytes must be between 1 and 64 MiB.'
  const seconds = Number(maxSeconds.value)
  if (!Number.isInteger(seconds) || seconds < 1 || seconds > 3600) return 'Max seconds must be between 1 and 3600.'
  return ''
})
const valid = computed(() => validationError.value === '')

const options = computed(() => ({
  capture_filter: filter.value.trim(),
  snaplen: Number(snaplen.value),
  max_packets: Number(maxPackets.value),
  max_bytes: Number(maxBytesMiB.value) * 1048576,
  max_seconds: Number(maxSeconds.value)
}))

const desktopReady = computed(() => desktopState.status === 'ready' && !desktopError.value)
const desktopHint = computed(() => {
  if (desktopError.value) return desktopError.value
  if (desktopState.status === 'wireshark_missing') return HELPER_GUIDANCE.wireshark_missing
  if (desktopState.status && desktopState.status !== 'ready') {
    return HELPER_GUIDANCE[desktopState.status] || HELPER_GUIDANCE.helper_missing
  }
  return 'Uses the optional local TeraLab Capture Helper; no credentials are sent to it.'
})
const desktopStatusText = computed(() => {
  if (busy.value) {
    const labels = {
      detecting: 'Detecting helper and Wireshark…',
      authorizing: 'Authorizing capture…',
      launching: 'Launching Wireshark…',
      launched: 'Wireshark launched.'
    }
    return labels[desktopState.progress] || 'Working…'
  }
  if (desktopState.status === 'ready') return 'Helper and Wireshark detected.'
  return desktopState.hint || 'Checking the local helper…'
})

function startBrowser() {
  if (!valid.value || busy.value) return
  emit('start', { ...options.value })
}

async function startDesktop() {
  if (!valid.value || !desktopReady.value || busy.value) return
  busy.value = true
  desktopError.value = ''
  try {
    await launchDesktopCapture({
      labId: props.labId,
      nodeId: String(props.node?.data?.id ?? props.node?.id ?? ''),
      index: props.index,
      options: options.value
    })
    notify('success', 'Wireshark launched with the authenticated live capture.')
    // A desktop launch never opens a browser analyzer tab.
    emit('close')
  } catch (error) {
    desktopError.value = error?.message || HELPER_GUIDANCE.helper_error
  } finally {
    busy.value = false
  }
}

onMounted(() => {
  nextTick(() => filterInput.value?.focus?.())
  // A dialog open is one bounded detection, never a poll. A fresh probe makes
  // a helper installed since the last dialog visible without a page reload.
  probeDesktopHelper({ force: true }).catch(() => {})
})
</script>
