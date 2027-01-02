<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div ref="rootRef" class="editor-menu">
    <button
      ref="triggerRef"
      type="button"
      class="ghost editor-menu-trigger"
      :class="buttonClass"
      :aria-label="ariaLabel || `${label} menu`"
      :title="title || `${label} menu`"
      aria-haspopup="menu"
      :aria-expanded="open ? 'true' : 'false'"
      :aria-controls="panelId"
      :data-test="dataTest"
      @click="toggle"
      @keydown.down.prevent="openWithKeyboard"
      @keydown.up.prevent="openWithKeyboard"
      @keydown.esc.stop.prevent="close({ restoreFocus: true })"
    >
      <EditorIcon v-if="icon" :name="icon" />
      <span class="editor-menu-label">{{ label }}</span>
      <EditorIcon name="chevron-down" class="editor-menu-chevron" />
    </button>
    <div
      v-if="open"
      :id="panelId"
      ref="panelRef"
      class="editor-menu-panel"
      role="menu"
      :aria-label="ariaLabel || `${label} menu`"
      :style="panelStyle"
      @keydown="onKeydown"
    >
      <template v-for="(item, index) in items" :key="`${item.label || 'sep'}-${index}`">
        <div v-if="item.separator" class="editor-menu-separator" role="separator"></div>
        <div
          v-else-if="item.info"
          class="editor-menu-info"
          :class="item.class"
          role="note"
          :data-test="item.dataTest"
          :title="item.title"
        >
          <EditorIcon v-if="item.icon" :name="item.icon" />
          <div class="editor-menu-info-copy">
            <span class="editor-menu-info-label">{{ item.label }}</span>
            <strong v-if="item.value" class="editor-menu-info-value">{{ item.value }}</strong>
            <span v-if="item.detail" class="editor-menu-info-detail">{{ item.detail }}</span>
            <span
              v-if="item.notice"
              class="composed-notice"
              data-test="composed-notice"
              :title="item.noticeTitle"
            >{{ item.notice }}</span>
            <slot v-if="item.slot" :name="item.slot"></slot>
          </div>
        </div>
        <button
          v-else
          :ref="(element) => setItemRef(index, element)"
          type="button"
          class="editor-menu-item"
          :class="{
            danger: item.danger,
            disabled: item.disabled,
            checked: item.checked === true,
            [item.class || '']: item.class
          }"
          :role="item.radio ? 'menuitemradio' : (item.checked !== undefined ? 'menuitemcheckbox' : 'menuitem')"
          :aria-checked="item.radio || item.checked !== undefined ? (item.checked ? 'true' : 'false') : undefined"
          :aria-disabled="item.disabled ? 'true' : 'false'"
          :disabled="item.disabled ? true : undefined"
          tabindex="-1"
          :data-test="item.dataTest"
          :title="item.title || item.hint"
          @click="choose(item)"
          @keydown="onItemKeydown"
        >
          <span class="editor-menu-check" aria-hidden="true">
            <EditorIcon v-if="item.checked === true" name="check" />
          </span>
          <EditorIcon v-if="item.icon" :name="item.icon" />
          <span class="editor-menu-copy">
            <span class="editor-menu-item-label">{{ item.label }}</span>
            <small v-if="item.hint" class="editor-menu-hint">{{ item.hint }}</small>
          </span>
          <kbd v-if="item.shortcut" class="editor-menu-shortcut">{{ item.shortcut }}</kbd>
        </button>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import EditorIcon from './EditorIcon.vue'

const props = defineProps({
  label: { type: String, required: true },
  ariaLabel: { type: String, default: '' },
  title: { type: String, default: '' },
  icon: { type: String, default: '' },
  buttonClass: { type: String, default: '' },
  dataTest: { type: String, default: '' },
  items: { type: Array, default: () => [] },
  align: { type: String, default: 'right' }
})

const rootRef = ref(null)
const triggerRef = ref(null)
const panelRef = ref(null)
const open = ref(false)
const panelId = `editor-menu-${Math.random().toString(36).slice(2, 9)}`
const panelPosition = ref({ left: 8, top: 8 })
const itemRefs = new Map()

const panelStyle = computed(() => ({
  position: 'fixed',
  left: `${Math.round(panelPosition.value.left)}px`,
  top: `${Math.round(panelPosition.value.top)}px`
}))

function enabledItems() {
  return [...itemRefs.entries()]
    .sort(([a], [b]) => a - b)
    .map(([, element]) => element)
    .filter((element) => element && !element.disabled)
}

function setItemRef(index, element) {
  if (element) itemRefs.set(index, element)
  else itemRefs.delete(index)
}

function updatePosition() {
  const trigger = triggerRef.value
  const panel = panelRef.value
  if (!trigger) return
  const viewportWidth = window.innerWidth || 1024
  const viewportHeight = window.innerHeight || 768
  const rect = trigger.getBoundingClientRect()
  const panelRect = panel?.getBoundingClientRect?.() || { width: 0, height: 0 }
  const width = panelRect.width || 260
  const estimatedHeight = props.items.reduce((total, item) => (
    total + (item.separator ? 9 : (item.info ? 48 : 36))
  ), 14) + 12
  const height = Math.min(viewportHeight - 16, panelRect.height || estimatedHeight)
  let left = props.align === 'left' ? rect.left : rect.right - width
  left = Math.max(8, Math.min(left, viewportWidth - width - 8))
  let top = rect.bottom + 6
  if (top + height > viewportHeight - 8) {
    top = rect.top - height - 6
  }
  top = Math.max(8, Math.min(top, Math.max(8, viewportHeight - height - 8)))
  panelPosition.value = { left, top }
}

function focusInitial() {
  const first = enabledItems()[0]
  first?.focus?.()
}

function openWithKeyboard() {
  if (!open.value) openMenu()
  nextTick(focusInitial)
}

function openMenu() {
  open.value = true
  nextTick(() => {
    updatePosition()
    nextTick(updatePosition)
  })
}

function toggle() {
  if (open.value) close({ restoreFocus: false })
  else {
    openMenu()
    nextTick(focusInitial)
  }
}

function close({ restoreFocus = false } = {}) {
  if (!open.value) return
  open.value = false
  if (restoreFocus) nextTick(() => triggerRef.value?.focus?.())
}

function choose(item) {
  if (!item || item.disabled) return
  close({ restoreFocus: false })
  // Restore focus after the action settles unless it opened a modal/dialog.
  nextTick(() => {
    if (!document.querySelector('.modal-backdrop, .context-menu, [role="dialog"][aria-modal="true"]')) {
      triggerRef.value?.focus?.()
    }
  })
  item.action?.()
}

function onItemKeydown(event) {
  if (event.key === 'Escape' || event.key === 'Tab') return
  if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
    event.preventDefault()
    event.stopPropagation()
    const items = enabledItems()
    if (!items.length) return
    const current = items.indexOf(document.activeElement)
    let next = current
    if (event.key === 'Home') next = 0
    else if (event.key === 'End') next = items.length - 1
    else if (event.key === 'ArrowDown') next = (current + 1 + items.length) % items.length
    else next = (current - 1 + items.length) % items.length
    items[next]?.focus?.()
  }
}

function onKeydown(event) {
  event.stopPropagation()
  if (event.key === 'Escape') {
    event.preventDefault()
    close({ restoreFocus: true })
    return
  }
  if (event.key === 'Tab') {
    close({ restoreFocus: false })
    return
  }
  if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
    if (event.target?.classList?.contains('editor-menu-item')) return
    event.preventDefault()
    const items = enabledItems()
    if (event.key === 'End') items.at(-1)?.focus?.()
    else items[0]?.focus?.()
  }
}

function onWindowPointerDown(event) {
  if (!open.value) return
  if (rootRef.value?.contains(event.target)) return
  close({ restoreFocus: false })
}

function onWindowKeydown(event) {
  if (!open.value) return
  if (event.key === 'Escape') {
    event.preventDefault()
    close({ restoreFocus: true })
  }
}

function onViewportChange() {
  if (open.value) updatePosition()
}

watch(open, (value) => {
  if (value) {
    window.addEventListener('pointerdown', onWindowPointerDown, true)
    window.addEventListener('keydown', onWindowKeydown, true)
    window.addEventListener('resize', onViewportChange)
  } else {
    window.removeEventListener('pointerdown', onWindowPointerDown, true)
    window.removeEventListener('keydown', onWindowKeydown, true)
    window.removeEventListener('resize', onViewportChange)
  }
})


onBeforeUnmount(() => {
  window.removeEventListener('pointerdown', onWindowPointerDown, true)
  window.removeEventListener('keydown', onWindowKeydown, true)
  window.removeEventListener('resize', onViewportChange)
})
</script>
