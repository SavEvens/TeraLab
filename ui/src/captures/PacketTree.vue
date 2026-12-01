<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <ul v-if="depth <= MAX_DEPTH && nodes.length" class="packet-tree" :class="{ nested: depth > 0 }" role="tree">
    <li v-for="(node, index) in visible" :key="`${depth}-${index}-${node.field}`" role="treeitem" :aria-expanded="node.children?.length ? 'true' : undefined">
      <span class="tree-field" :title="node.field">{{ node.label || node.field }}</span>
      <PacketTree v-if="node.children?.length" :nodes="node.children" :depth="depth + 1" />
    </li>
  </ul>
</template>

<script setup>
import { computed } from 'vue'

defineOptions({ name: 'PacketTree' })

const props = defineProps({
  nodes: { type: Array, default: () => [] },
  depth: { type: Number, default: 0 }
})

const MAX_DEPTH = 4
const MAX_CHILDREN = 60
const visible = computed(() => (Array.isArray(props.nodes) ? props.nodes : []).slice(0, MAX_CHILDREN))
</script>
