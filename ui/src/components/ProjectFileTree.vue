<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <ul class="project-tree" role="tree">
    <li v-for="node in nodes" :key="node.path" role="treeitem" :aria-expanded="node.type === 'directory' ? true : undefined">
      <span v-if="node.type === 'directory'" class="project-tree-dir" data-test="project-tree-dir">
        <strong>{{ node.name }}/</strong>
      </span>
      <button
        v-else
        type="button"
        :class="['project-tree-file', { selected: node.path === selected }]"
        :data-test="`project-file-${node.path}`"
        :aria-current="node.path === selected ? 'true' : undefined"
        @click="$emit('select', node.path)"
      >{{ node.name }}</button>
      <ProjectFileTree
        v-if="node.type === 'directory' && node.children && node.children.length"
        :nodes="node.children"
        :selected="selected"
        @select="$emit('select', $event)"
      />
    </li>
  </ul>
</template>

<script setup>
defineOptions({ name: 'ProjectFileTree' })
defineProps({
  nodes: { type: Array, default: () => [] },
  selected: { type: String, default: '' }
})
defineEmits(['select'])
</script>
