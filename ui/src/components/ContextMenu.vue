<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div
    ref="menuRef"
    class="context-menu"
    :class="{ 'open-left': openLeft, 'open-up': openUp }"
    role="menu"
    aria-label="Context menu"
    aria-orientation="vertical"
    :style="{ left: `${Math.round(position.x)}px`, top: `${Math.round(position.y)}px` }"
    @click.stop
    @contextmenu.prevent
    @keydown="onMenuKeydown"
  >
    <template v-for="(item, index) in items" :key="`${item.label || 'separator'}-${index}`">
      <div v-if="item.separator" class="context-separator" role="separator"></div>
      <div
        v-else
        :ref="(element) => setParentRef(index, element)"
        class="context-item"
        :class="{
          danger: item.danger,
          disabled: item.disabled,
          'has-children': item.children?.length,
          'submenu-open': openIndex === index
        }"
        role="menuitem"
        tabindex="-1"
        :aria-disabled="item.disabled ? 'true' : 'false'"
        :aria-haspopup="item.children?.length ? 'menu' : undefined"
        :aria-expanded="item.children?.length ? (openIndex === index ? 'true' : 'false') : undefined"
        :data-item-index="index"
        :title="item.title || item.hint || undefined"
        @mouseenter="item.children?.length && (openIndex = index)"
        @mouseleave="item.children?.length && closeSubmenu(index)"
        @focus="item.children?.length && (openIndex = index)"
        @click="choose(item)"
        @keydown="onParentKeydown($event, item, index)"
      >
        <EditorIcon v-if="item.icon" :name="item.icon" />
        <span class="context-label">{{ item.label }}</span>
        <span v-if="item.hint" class="context-hint">{{ item.hint }}</span>
        <EditorIcon v-if="item.children?.length" name="chevron-right" class="arrow" />
        <div v-if="item.children?.length" class="context-submenu" role="menu" :aria-label="item.label">
          <div
            v-for="(child, childIndex) in item.children"
            :ref="(element) => setChildRef(index, childIndex, element)"
            :key="`${child.label}-${childIndex}`"
            class="context-item"
            :class="{ danger: child.danger, disabled: child.disabled }"
            :data-interface-index="childIndex"
            role="menuitem"
            tabindex="-1"
            :aria-disabled="child.disabled ? 'true' : 'false'"
            :title="child.title || child.hint || undefined"
            @click.stop="choose(child)"
            @keydown="onChildKeydown($event, item, child, index, childIndex)"
          >
            <EditorIcon v-if="child.icon" :name="child.icon" />
            <span class="context-label">{{ child.label }}</span>
            <small v-if="child.hint">{{ child.hint }}</small>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import EditorIcon from './EditorIcon.vue'

const props = defineProps({
  x: { type: Number, required: true },
  y: { type: Number, required: true },
  items: { type: Array, default: () => [] }
})
const emit = defineEmits(['close'])

const menuRef = ref(null)
const openIndex = ref(-1)
const parentRefs = new Map()
const childRefs = new Map()
const position = ref({ x: props.x, y: props.y })
const menuSize = ref({ width: 240, height: 320 })

const viewportWidth = () => (typeof window !== 'undefined' && window.innerWidth) || 1024
const viewportHeight = () => (typeof window !== 'undefined' && window.innerHeight) || 768

// Keep the real submenu visibility usable on both sides of the trigger and on
// small viewports. The editor clamps the root box; this only picks a side.
const openLeft = computed(() => position.value.x + menuSize.value.width + 190 > viewportWidth() - 8)
const openUp = computed(() => position.value.y + menuSize.value.height + 80 > viewportHeight() - 8)

function estimateSize() {
  const height = props.items.reduce((total, item) => {
    if (item.separator) return total + 9
    return total + 34
  }, 16)
  return { width: 240, height }
}

function clampToViewport() {
  const fallback = estimateSize()
  const measured = menuRef.value?.getBoundingClientRect?.()
  const width = Math.max(180, measured?.width || fallback.width)
  const height = Math.max(40, measured?.height || fallback.height)
  menuSize.value = { width, height }
  const maxX = Math.max(8, viewportWidth() - width - 8)
  const maxY = Math.max(8, viewportHeight() - height - 8)
  position.value = {
    x: Math.max(8, Math.min(props.x, maxX)),
    y: Math.max(8, Math.min(props.y, maxY))
  }
}

function setParentRef(index, element) {
  if (element) parentRefs.set(index, element)
  else parentRefs.delete(index)
}

function setChildRef(parent, child, element) {
  const key = `${parent}:${child}`
  if (element) childRefs.set(key, element)
  else childRefs.delete(key)
}

function close({ restoreFocus = false, reason = 'dismiss' } = {}) {
  emit('close', { restoreFocus, reason })
}

function enabledParents() {
  return [...parentRefs.entries()]
    .sort(([a], [b]) => a - b)
    .map(([, element]) => element)
    .filter((element) => element && element.getAttribute('aria-disabled') !== 'true')
}

function enabledChildren(parentIndex, children) {
  return children
    .map((_, childIndex) => ({
      index: childIndex,
      element: childRefs.get(`${parentIndex}:${childIndex}`)
    }))
    .filter(({ element }) => element && element.getAttribute('aria-disabled') !== 'true')
}

function focusParent(index) {
  parentRefs.get(index)?.focus?.()
}

function focusChild(index, childIndex) {
  childRefs.get(`${index}:${childIndex}`)?.focus?.()
}

function focusInitial() {
  const parents = enabledParents()
  const first = parents[0]
  if (first) first.focus?.()
}

function closeSubmenu(index) {
  if (openIndex.value === index) openIndex.value = -1
}

function choose(item) {
  if (!item || item.disabled || item.children?.length) return
  close({ restoreFocus: true, reason: 'action' })
  item.action?.()
}

function openSubmenu(index, parent) {
  openIndex.value = index
  const children = parent.children || []
  const first = enabledChildren(index, children)[0]
  nextTick(() => {
    if (first) first.element.focus?.()
    else focusChild(index, 0)
  })
}

function moveParent(index, event) {
  const parents = enabledParents()
  if (!parents.length) return
  const currentIndex = [...parentRefs.entries()]
    .sort(([a], [b]) => a - b)
    .find(([, element]) => element === document.activeElement)?.[0]
  const keys = [...parentRefs.entries()].sort(([a], [b]) => a - b)
    .filter(([, element]) => element && element.getAttribute('aria-disabled') !== 'true')
    .map(([key]) => key)
  const at = keys.indexOf(currentIndex)
  let next = at
  if (event.key === 'Home') next = 0
  else if (event.key === 'End') next = keys.length - 1
  else if (event.key === 'ArrowDown') next = (at + 1 + keys.length) % keys.length
  else next = (at - 1 + keys.length) % keys.length
  focusParent(keys[next] ?? index)
}

function onParentKeydown(event, item, index) {
  event.stopPropagation()
  if (event.key === 'Escape') {
    event.preventDefault()
    close({ restoreFocus: true, reason: 'escape' })
    return
  }
  if (event.key === 'Tab') {
    close({ restoreFocus: false, reason: 'tab' })
    return
  }
  if (item.children?.length) {
    if (['ArrowRight', 'Enter', ' '].includes(event.key)) {
      event.preventDefault()
      openSubmenu(index, item)
      return
    }
    if (event.key === 'ArrowLeft' && openIndex.value === index) {
      event.preventDefault()
      closeSubmenu(index)
      return
    }
  } else if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    choose(item)
    return
  }
  if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
    event.preventDefault()
    closeSubmenu(index)
    moveParent(index, event)
  }
}

function onChildKeydown(event, parent, child, index, childIndex) {
  event.stopPropagation()
  const children = parent.children || []
  const enabled = enabledChildren(index, children)
  if (event.key === 'Escape') {
    event.preventDefault()
    close({ restoreFocus: true, reason: 'escape' })
    return
  }
  if (event.key === 'Tab') {
    close({ restoreFocus: false, reason: 'tab' })
    return
  }
  if (event.key === 'ArrowLeft') {
    event.preventDefault()
    closeSubmenu(index)
    focusParent(index)
    return
  }
  if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
    event.preventDefault()
    if (!enabled.length) return
    const at = enabled.findIndex((entry) => entry.index === childIndex)
    let next = at
    if (event.key === 'Home') next = 0
    else if (event.key === 'End') next = enabled.length - 1
    else if (event.key === 'ArrowDown') next = (at + 1 + enabled.length) % enabled.length
    else next = (at - 1 + enabled.length) % enabled.length
    enabled[Math.max(0, next)]?.element.focus?.()
    return
  }
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    choose(child)
  }
}

function onMenuKeydown(event) {
  event.stopPropagation()
  if (event.key === 'Escape') {
    event.preventDefault()
    close({ restoreFocus: true, reason: 'escape' })
    return
  }
  if (event.key === 'Tab') {
    close({ restoreFocus: false, reason: 'tab' })
    return
  }
  if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
    if (event.target?.closest?.('.context-item')) return
    event.preventDefault()
    const parents = enabledParents()
    if (event.key === 'End') parents.at(-1)?.focus?.()
    else parents[0]?.focus?.()
  }
}

function onViewportChange() {
  clampToViewport()
}

watch(
  () => [props.x, props.y, props.items.length],
  () => nextTick(() => clampToViewport())
)

onMounted(() => {
  clampToViewport()
  nextTick(() => {
    clampToViewport()
    focusInitial()
  })
  window.addEventListener('resize', onViewportChange)
})

onBeforeUnmount(() => {
  window.removeEventListener('resize', onViewportChange)
})
</script>
