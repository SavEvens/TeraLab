<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div
    class="context-menu"
    :class="{ 'open-left': openLeft }"
    role="menu"
    :style="{ left: `${x}px`, top: `${y}px` }"
    @click.stop
    @contextmenu.prevent
    @keydown="onMenuKeydown"
  >
    <template v-for="(item, index) in items" :key="`${item.label}-${index}`">
      <div v-if="item.separator" class="context-separator" role="separator"></div>
      <div
        v-else
        class="context-item"
        :class="{ danger: item.danger, disabled: item.disabled, 'has-children': item.children?.length, 'submenu-open': openIndex === index }"
        role="menuitem"
        tabindex="0"
        :aria-disabled="item.disabled ? 'true' : 'false'"
        :aria-haspopup="item.children?.length ? 'menu' : undefined"
        :aria-expanded="item.children?.length ? (openIndex === index ? 'true' : 'false') : undefined"
        @mouseenter="item.children?.length && (openIndex = index)"
        @mouseleave="item.children?.length && closeSubmenu(index)"
        @focus="item.children?.length && (openIndex = index)"
        @click="choose(item)"
        @keydown="onParentKeydown($event, item, index)"
      >
        <span>{{ item.label }}</span>
        <span v-if="item.children?.length" class="arrow">▸</span>
        <div v-if="item.children?.length" class="context-submenu" role="menu">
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
            @click.stop="choose(child)"
            @keydown="onChildKeydown($event, item, child, index, childIndex)"
          >
            <span>{{ child.label }}</span>
            <small v-if="child.hint">{{ child.hint }}</small>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'

const props = defineProps({
  x: { type: Number, required: true },
  y: { type: Number, required: true },
  items: { type: Array, default: () => [] }
})
const emit = defineEmits(['close'])

const openIndex = ref(-1)
const childRefs = new Map()

// The submenu opens to the left when the right edge of the viewport cannot
// hold it. Widths match the fixed menu widths in style.css.
const openLeft = computed(() => props.x + 200 + 190 > (typeof window !== 'undefined' ? window.innerWidth : 1024))

function setChildRef(parent, child, element) {
  const key = `${parent}:${child}`
  if (element) childRefs.set(key, element)
  else childRefs.delete(key)
}

function closeSubmenu(index) {
  if (openIndex.value === index) openIndex.value = -1
}

function choose(item) {
  if (item.disabled || item.children?.length) return
  emit('close')
  item.action?.()
}

function focusChild(index, childIndex) {
  const element = childRefs.get(`${index}:${childIndex}`)
  element?.focus?.()
}

function onParentKeydown(event, item, index) {
  if (!item.children?.length) return
  if (['ArrowRight', 'Enter', ' '].includes(event.key)) {
    event.preventDefault()
    openIndex.value = index
    nextTick(() => focusChild(index, 0))
  } else if (event.key === 'ArrowLeft' && openIndex.value === index) {
    event.preventDefault()
    closeSubmenu(index)
  }
}

function onChildKeydown(event, parent, child, index, childIndex) {
  const children = parent.children || []
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
    return
  }
  if (event.key === 'ArrowLeft') {
    event.preventDefault()
    closeSubmenu(index)
    event.currentTarget.closest('.context-submenu')?.parentElement?.focus?.()
    return
  }
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    const delta = event.key === 'ArrowDown' ? 1 : -1
    focusChild(index, Math.min(children.length - 1, Math.max(0, childIndex + delta)))
    return
  }
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    choose(child)
  }
}

function onMenuKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}
</script>
