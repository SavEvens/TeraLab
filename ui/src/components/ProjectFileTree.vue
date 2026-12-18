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

<style scoped>
.project-tree { list-style: none; margin: 0; padding-left: 10px; }
.project-tree > li { margin: 1px 0; }
.project-tree-file {
  background: none;
  border: 0;
  box-shadow: none;
  min-height: 0;
  padding: 1px 3px;
  color: inherit;
  cursor: pointer;
  justify-content: flex-start;
  text-transform: none;
  letter-spacing: 0;
  font: 500 10px/1.35 var(--mono);
}
.project-tree-file:hover:not(:disabled) {
  box-shadow: none;
  color: var(--cyan);
  text-decoration: underline;
}
.project-tree-file.selected { color: var(--cyan); text-decoration: underline; }
.project-tree-dir { font: 600 10px/1.35 var(--mono); color: var(--muted); }
.project-tree-dir strong { font-weight: 600; }
</style>
