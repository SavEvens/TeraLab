<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <section v-if="dockTabs.length" class="console-dock">
    <div
      class="console-resize"
      role="separator"
      aria-orientation="horizontal"
      aria-label="Resize console"
      tabindex="0"
      title="Drag to resize the console"
      @pointerdown="startResize"
      @keydown.up.prevent="resizeBy(20)"
      @keydown.down.prevent="resizeBy(-20)"
      @dblclick="resetHeight"
    ></div>
    <div class="tabs" role="tablist">
      <button
        v-for="tab in dockTabs"
        :key="tab.key"
        role="tab"
        :aria-selected="tab.key === activeDock"
        :class="{ active: tab.key === activeDock, capture: tab.capture, 'capture-tab': tab.capture }"
        :data-capture="tab.capture ? (tab.key === activeDock ? 'active' : 'inactive') : undefined"
        :title="`${tab.name} · ${tab.kind}`"
        @click="activateDock(tab)"
      >
        <span class="led" :class="tab.kind" aria-hidden="true"></span>
        <EditorIcon :name="tab.capture ? 'capture' : (tab.kind === 'vnc' ? 'monitor' : 'terminal')" />
        <span class="dock-tab-label">{{ tab.name }}</span> <span class="kind">{{ tab.kind }}</span>
      </button>
      <button class="ghost dock-toggle" :aria-label="collapsed ? 'Show consoles' : 'Hide consoles'" @click="collapsed = !collapsed">
        {{ collapsed ? 'Show' : 'Hide' }}
      </button>
      <button class="ghost dock-close-all" aria-label="Close all consoles" @click="closeAll">Close all</button>
    </div>
    <div v-show="!collapsed" class="console-body">
      <template v-for="tab in dockTabs" :key="tab.key">
        <div
          v-show="tab.key === activeDock"
          class="console-pane"
          :data-capture="tab.capture ? (tab.key === activeDock ? 'active' : 'inactive') : undefined"
        >
          <button class="ghost icon close" :aria-label="tab.capture ? 'Close capture' : 'Close console'" :title="tab.capture ? 'Close capture' : 'Close console'" @click="closeDock(tab)"><EditorIcon name="close" /></button>
          <CaptureView v-if="tab.capture" :tab="tab.record" />
          <TelnetConsole
            v-else-if="tab.record.kind !== 'vnc'"
            :key="`telnet-${tab.record.id}`"
            :ws-path="tab.record.wsPath"
            :token="tab.record.token"
            :generation="tab.record.generation"
            :reconnect="() => reconnectConsole(tab.record)"
          />
          <VncConsole
            v-else
            :key="`vnc-${tab.record.id}`"
            :ws-path="tab.record.wsPath"
            :token="tab.record.token"
            :password="tab.record.password"
            :generation="tab.record.generation"
            :reconnect="() => reconnectConsole(tab.record)"
          />
        </div>
      </template>
    </div>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { consoleState, closeConsole, activateConsole, refreshConsole } from '../stores/consoles'
import { captureState, activateCapture, removeCapture } from '../stores/captures'
import { session } from '../stores/session'
import TelnetConsole from '../consoles/TelnetConsole.vue'
import VncConsole from '../consoles/VncConsole.vue'
import CaptureView from '../captures/CaptureView.vue'
import EditorIcon from './EditorIcon.vue'

const DEFAULT_HEIGHT = 332
const MIN_HEIGHT = 140
const MAX_RATIO = 0.75
const state = consoleState
const collapsed = ref(false)
// Console and capture panes share one dock and one resizer. Ids are namespaced
// so a console and a capture can never select the same tab.
const dockTabs = computed(() => [
  ...consoleState.tabs.map((tab) => ({
    key: `console-${tab.id}`, id: tab.id, name: tab.name, kind: tab.kind, capture: false, record: tab
  })),
  ...captureState.tabs.map((tab) => ({
    key: `capture-${tab.id}`, id: tab.id, name: tab.name, kind: 'capture', capture: true, record: tab
  }))
])
const activeDock = ref(dockTabs.value[0]?.key ?? null)
let dragging = false
let startY = 0
let startHeight = DEFAULT_HEIGHT

function clampHeight(value) {
  const max = Math.max(MIN_HEIGHT, Math.round(window.innerHeight * MAX_RATIO))
  return Math.min(max, Math.max(MIN_HEIGHT, Math.round(Number(value) || DEFAULT_HEIGHT)))
}

function currentHeight() {
  const raw = getComputedStyle(document.documentElement).getPropertyValue('--console-h')
  const parsed = Number.parseFloat(raw)
  return Number.isFinite(parsed) ? parsed : DEFAULT_HEIGHT
}

function applyHeight(value) {
  document.documentElement.style.setProperty('--console-h', `${clampHeight(value)}px`)
}

function storageKey() {
  const id = session.user?.id || session.user?.username || 'anon'
  return `teralab.console-h.${id}`
}

function persistHeight() {
  try {
    localStorage.setItem(storageKey(), String(Math.round(currentHeight())))
  } catch {}
}

function restoreHeight() {
  try {
    const parsed = Number.parseFloat(localStorage.getItem(storageKey()))
    applyHeight(Number.isFinite(parsed) ? parsed : DEFAULT_HEIGHT)
  } catch {
    applyHeight(DEFAULT_HEIGHT)
  }
}

function startResize(event) {
  if (event.pointerType === 'mouse' && event.button !== 0) return
  dragging = true
  startY = event.clientY
  startHeight = currentHeight()
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', endResize)
  window.addEventListener('pointercancel', endResize)
  event.preventDefault()
}

function onPointerMove(event) {
  if (!dragging) return
  applyHeight(startHeight + (startY - event.clientY))
}

function endResize() {
  if (!dragging) return
  dragging = false
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', endResize)
  window.removeEventListener('pointercancel', endResize)
  persistHeight()
}

function resizeBy(delta) {
  applyHeight(currentHeight() + delta)
  persistHeight()
}

function resetHeight() {
  applyHeight(DEFAULT_HEIGHT)
  persistHeight()
}

function onViewportResize() {
  applyHeight(currentHeight())
}

function closeAll() {
  for (const tab of [...state.tabs]) closeConsole(tab.id)
  for (const tab of [...captureState.tabs]) removeCapture(tab.id)
}

function activateDock(tab) {
  activeDock.value = tab.key
  if (tab.capture) activateCapture(tab.id)
  else activateConsole(tab.id)
}

function closeDock(tab) {
  if (tab.capture) removeCapture(tab.id)
  else closeConsole(tab.id)
}

watch(dockTabs, (tabs) => {
  if (!tabs.some((tab) => tab.key === activeDock.value)) {
    activeDock.value = tabs[0]?.key ?? null
  }
})
watch(() => consoleState.active, (id) => {
  if (id !== null) activeDock.value = `console-${id}`
})
watch(() => captureState.active, (id) => {
  if (id !== null) activeDock.value = `capture-${id}`
})

// The store coalesces overlapping refreshes per tab; the console pane owns the
// visible in-flight/error state and reconnects when the generation changes.
function reconnectConsole(tab) {
  return refreshConsole(tab.id)
}

onMounted(() => {
  restoreHeight()
  window.addEventListener('resize', onViewportResize)
})
onBeforeUnmount(() => {
  endResize()
  window.removeEventListener('resize', onViewportResize)
})
watch(() => session.user?.id, (id) => {
  if (id) restoreHeight()
})
</script>
