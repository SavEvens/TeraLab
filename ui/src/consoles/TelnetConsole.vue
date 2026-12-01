<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="terminal-wrap">
    <div class="console-actions">
      <button class="ghost" :disabled="reconnecting" @click="manualReconnect">{{ reconnecting ? 'Reconnecting...' : 'Reconnect' }}</button>
      <button class="ghost" @click="copySelection">Copy</button>
      <button class="ghost" @click="pasteClipboard">Paste</button>
      <span class="console-status" :class="statusKind">{{ statusLabel }}</span>
    </div>
    <div ref="host" class="terminal" aria-label="Telnet console"></div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Terminal } from '@xterm/xterm'
import { FitAddon } from '@xterm/addon-fit'
import { wsUrl, consoleSubprotocol } from '../api'
import { notify } from '../stores/toasts'

const props = defineProps({
  wsPath: { type: String, required: true },
  token: { type: String, default: '' },
  // Incremented by the store after a fresh capability has been applied.
  generation: { type: Number, default: 0 },
  // Store operation that replaces the capability. The component never asks
  // for a token itself; ConsoleDock wires this to the consoles store.
  reconnect: { type: Function, default: null }
})
const host = ref(null)
const status = ref('connecting')
const reconnecting = ref(false)
const refreshError = ref('')
let terminal
let fit
let socket
let observer
let disposed = false
let attempts = 0
let reconnectTimer = null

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

// Closing with the handlers detached marks the close as intentional: it can no
// longer schedule an automatic retry or report a stale handshake failure.
function closeSocket() {
  if (!socket) return
  const current = socket
  socket = null
  current.onopen = null
  current.onmessage = null
  current.onclose = null
  current.onerror = null
  try { current.close() } catch {}
}

function connect() {
  if (disposed) return
  clearTimeout(reconnectTimer)
  closeSocket()
  const protocol = consoleSubprotocol(props.token)
  if (!protocol) {
    // Never fall back to a query token: a missing or malformed capability is a
    // hard failure the user resolves with Reconnect, which requests a new one.
    status.value = 'token unavailable'
    notify('error', 'Console token unavailable. Reconnect for a new token.')
    return
  }
  status.value = reconnecting.value ? 'refreshing' : 'connecting'
  let opened = false
  let current
  try {
    current = new WebSocket(wsUrl(props.wsPath), [protocol])
  } catch {
    status.value = 'connection failed'
    notify('error', 'Console connection failed')
    return
  }
  socket = current
  current.binaryType = 'arraybuffer'
  current.onopen = () => {
    if (disposed || socket !== current) return
    opened = true
    attempts = 0
    reconnecting.value = false
    refreshError.value = ''
    status.value = 'connected'
    terminal.writeln('\x1b[32m[connected]\x1b[0m')
    fit.fit()
  }
  current.onmessage = (event) => {
    if (socket !== current) return
    terminal.write(typeof event.data === 'string' ? event.data : new Uint8Array(event.data))
  }
  current.onclose = () => {
    if (disposed || socket !== current) return
    socket = null
    if (!opened) {
      // The handshake itself was refused (expired capability or blocked
      // origin). Retrying the same token cannot succeed, so stop the automatic
      // loop and let the explicit Reconnect request a fresh capability.
      status.value = 'handshake rejected'
      terminal.writeln('\r\n\x1b[31m[handshake rejected: expired token or blocked origin]\x1b[0m')
      terminal.writeln(`\x1b[33m[${RECONNECT_HINT}]\x1b[0m`)
      notify('error', `Console handshake rejected: the token expired or the origin is not allowed. ${RECONNECT_HINT}`)
      return
    }
    status.value = 'disconnected'
    terminal.writeln('\r\n\x1b[33m[disconnected]\x1b[0m')
    // Tokens are not consumed by a successful handshake, so retrying the same
    // capability is safe while it is still within its TTL.
    scheduleReconnect()
  }
  current.onerror = () => {
    if (socket === current) status.value = 'error'
  }
}

async function manualReconnect() {
  if (disposed || reconnecting.value) return
  if (!props.reconnect) {
    // Direct mounts without a store still get the old retry behaviour.
    attempts = 0
    connect()
    return
  }
  // An explicit Reconnect always refreshes. Drop the current socket first so a
  // failed capability request leaves a disconnected tab with no socket still
  // using the old token.
  clearTimeout(reconnectTimer)
  closeSocket()
  reconnecting.value = true
  refreshError.value = ''
  status.value = 'refreshing'
  try {
    await props.reconnect()
    // The store incremented the generation; the watcher below connects once
    // with the new capability and resets the backoff counters.
  } catch (error) {
    reconnecting.value = false
    refreshError.value = error?.message || 'Console capability request failed'
    status.value = 'reconnect failed'
    terminal.writeln(`\r\n\x1b[31m[reconnect failed: ${refreshError.value}]\x1b[0m`)
    notify('error', `Console reconnect failed: ${refreshError.value}`)
  }
}

async function copySelection() {
  const text = terminal?.getSelection() || ''
  if (!text) {
    notify('info', 'Select console text first')
    return
  }
  try {
    await navigator.clipboard.writeText(text)
    notify('success', 'Copied')
  } catch {
    notify('error', 'Clipboard unavailable')
  }
}

async function pasteClipboard() {
  try {
    const text = await navigator.clipboard.readText()
    if (text && socket?.readyState === WebSocket.OPEN) terminal.paste(text)
  } catch {
    notify('error', 'Clipboard unavailable')
  }
}

// A refresh replaces props.wsPath/token and increments generation in the same
// tick. Watch only the generation so the connection is rebuilt exactly once;
// the watcher is not immediate, which avoids a second connection at mount.
watch(() => props.generation, (value, previous) => {
  if (disposed || value === previous) return
  attempts = 0
  reconnecting.value = false
  refreshError.value = ''
  connect()
}, { flush: 'post' })

onMounted(() => {
  terminal = new Terminal({
    cursorBlink: true,
    fontFamily: 'JetBrains Mono, ui-monospace, SFMono-Regular, Menlo, monospace',
    fontSize: 13,
    theme: { background: '#050810', foreground: '#d7e0ff', cursor: '#3df3ff', selectionBackground: 'rgba(61,243,255,.25)' }
  })
  fit = new FitAddon()
  terminal.loadAddon(fit)
  terminal.open(host.value)
  fit.fit()
  terminal.attachCustomKeyEventHandler((event) => {
    if (event.ctrlKey && event.shiftKey && event.key.toLowerCase() === 'c') {
      copySelection()
      return false
    }
    if (event.ctrlKey && event.shiftKey && event.key.toLowerCase() === 'v') {
      pasteClipboard()
      return false
    }
    return true
  })
  terminal.onData((data) => {
    if (socket?.readyState === WebSocket.OPEN) socket.send(data)
  })
  observer = new ResizeObserver(() => fit?.fit())
  observer.observe(host.value)
  connect()
})

onBeforeUnmount(() => {
  disposed = true
  clearTimeout(reconnectTimer)
  observer?.disconnect()
  closeSocket()
  terminal?.dispose()
})
</script>
