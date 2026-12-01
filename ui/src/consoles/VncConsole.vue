<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="vnc-wrap">
    <div class="console-actions">
      <button class="ghost" :disabled="reconnecting" @click="manualReconnect">{{ reconnecting ? 'Reconnecting...' : 'Reconnect' }}</button>
      <button class="ghost" @click="pasteClipboard">Clipboard</button>
      <button class="ghost" @click="fullscreen">Fullscreen</button>
      <span class="console-status" :class="statusKind">{{ statusLabel }}</span>
    </div>
    <div ref="host" class="vnc" aria-label="VNC console"></div>
    <p v-if="error" class="error">{{ error }}</p>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { wsUrl, consoleSubprotocol } from '../api'
import { notify } from '../stores/toasts'

const props = defineProps({
  wsPath: { type: String, required: true },
  token: { type: String, default: '' },
  password: { type: String, default: '' },
  // Incremented by the store after a fresh capability has been applied.
  generation: { type: Number, default: 0 },
  // Store operation that replaces the capability including the VNC password.
  reconnect: { type: Function, default: null }
})
const host = ref(null)
const error = ref('')
const status = ref('connecting')
const reconnecting = ref(false)
const refreshError = ref('')
let rfb
let disposed = false
let attempts = 0
let reconnectTimer = null
// Invalidates a dynamic import that resolves after a newer connect() started.
let connectSeq = 0

const statusLabel = computed(() => status.value)
const statusKind = computed(() => {
  if (status.value === 'connected') return 'ok'
  if (status.value === 'refreshing' || status.value.startsWith('reconnecting')) return 'warn'
  return 'err'
})

const RECONNECT_HINT = 'Reconnect for a new token; verify the allowed origin if a refreshed handshake is still rejected.'

function scheduleReconnect() {
  if (disposed) return
  const delay = Math.min(15000, 1000 * 2 ** attempts)
  attempts += 1
  status.value = `reconnecting in ${Math.max(1, Math.round(delay / 1000))}s`
  clearTimeout(reconnectTimer)
  reconnectTimer = window.setTimeout(connect, delay)
}

// Detach before disconnecting so the resulting `disconnect` event is treated as
// intentional and cannot schedule another retry.
function closeRfb() {
  if (!rfb) return
  const current = rfb
  rfb = null
  try { current.disconnect() } catch {}
}

async function connect() {
  if (disposed) return
  clearTimeout(reconnectTimer)
  const seq = ++connectSeq
  closeRfb()
  error.value = ''
  const protocol = consoleSubprotocol(props.token)
  if (!protocol) {
    status.value = 'token unavailable'
    error.value = 'Console token unavailable. Reconnect for a new token.'
    notify('error', 'Console token unavailable. Reconnect for a new token.')
    return
  }
  status.value = reconnecting.value ? 'refreshing' : 'connecting'
  let opened = false
  try {
    const { default: RFB } = await import('@novnc/novnc')
    if (disposed || seq !== connectSeq) return
    // noVNC opens the socket itself; wsProtocols is forwarded to the
    // WebSocket constructor so the capability never enters the URL.
    const instance = new RFB(host.value, wsUrl(props.wsPath), {
      credentials: { password: props.password },
      wsProtocols: [protocol]
    })
    rfb = instance
    instance.scaleViewport = true
    instance.background = '#050810'
    instance.addEventListener('connect', () => {
      if (disposed || rfb !== instance) return
      opened = true
      attempts = 0
      reconnecting.value = false
      refreshError.value = ''
      status.value = 'connected'
      notify('info', 'VNC connected')
    })
    instance.addEventListener('disconnect', (event) => {
      if (disposed || rfb !== instance) return
      rfb = null
      if (!opened) {
        status.value = 'handshake rejected'
        error.value = `VNC handshake rejected: the token expired or the origin is not allowed. ${RECONNECT_HINT}`
        notify('error', `VNC handshake rejected; ${RECONNECT_HINT}`)
        return
      }
      status.value = 'disconnected'
      if (!event.detail.clean) error.value = 'VNC disconnected'
      scheduleReconnect()
    })
    instance.addEventListener('credentialsrequired', () => instance.sendCredentials({ password: props.password }))
  } catch {
    if (disposed || seq !== connectSeq) return
    error.value = 'VNC failed to start'
    status.value = 'error'
    notify('error', 'VNC failed to start')
    scheduleReconnect()
  }
}

async function manualReconnect() {
  if (disposed || reconnecting.value) return
  if (!props.reconnect) {
    attempts = 0
    connect()
    return
  }
  // An explicit Reconnect always refreshes. Close the current session and
  // cancel a pending dynamic import so a failed request cannot leave a socket
  // (or a new RFB session) using the old capability.
  clearTimeout(reconnectTimer)
  connectSeq += 1
  closeRfb()
  reconnecting.value = true
  refreshError.value = ''
  error.value = ''
  status.value = 'refreshing'
  try {
    await props.reconnect()
    // The generation watcher establishes the session with the new capability.
  } catch (exception) {
    reconnecting.value = false
    refreshError.value = exception?.message || 'Console capability request failed'
    status.value = 'reconnect failed'
    error.value = `Reconnect failed: ${refreshError.value}`
    notify('error', `VNC reconnect failed: ${refreshError.value}`)
  }
}

async function pasteClipboard() {
  try {
    const text = await navigator.clipboard.readText()
    if (text) rfb?.clipboardPasteFrom(text)
  } catch {
    notify('error', 'Clipboard unavailable')
  }
}

function fullscreen() {
  host.value?.requestFullscreen?.().catch(() => notify('error', 'Fullscreen unavailable'))
}

watch(() => props.generation, (value, previous) => {
  if (disposed || value === previous) return
  attempts = 0
  reconnecting.value = false
  refreshError.value = ''
  connect()
}, { flush: 'post' })

onMounted(connect)
onBeforeUnmount(() => {
  disposed = true
  connectSeq += 1
  clearTimeout(reconnectTimer)
  closeRfb()
})
</script>
