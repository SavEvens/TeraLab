<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="network-node" :class="[data.type, { cloud: isCloud }]">
    <div class="node-icon">
      <img v-if="iconSrc" :src="iconSrc" alt="" />
      <svg v-else viewBox="0 0 32 32" aria-hidden="true">
        <path
          v-if="isCloud"
          d="M9 22a5 5 0 0 1 .5-10A7 7 0 0 1 23 14a4 4 0 0 1-1 8z"
        />
        <template v-else>
          <rect x="4" y="12" width="24" height="9" rx="1.5" />
          <path d="M8 21v3M13 21v3M19 21v3M24 21v3M10 12V9h4v3M19 12V9h4v3" />
        </template>
      </svg>
    </div>
    <span
      class="node-label"
      :title="`${data.name || data.id} · ${data.type || 'bridge'} · ${attachmentCount} attached`"
    >{{ data.name || data.id }}</span>
    <span class="network-badge" :title="`${attachmentCount} attached interface(s)`">{{ attachmentCount }}</span>
    <Handle id="network-l" type="target" :position="Position.Left" class="node-handle target" />
    <Handle id="network-r" type="source" :position="Position.Right" class="node-handle source" />
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { Handle, Position } from '@vue-flow/core'
import { safeIconSrc } from '../media'

const props = defineProps({ data: { type: Object, required: true } })
const iconSrc = computed(() => safeIconSrc(props.data.icon))
const isCloud = computed(() => !['bridge', 'ovs'].includes(String(props.data.type || '').toLowerCase()))
const attachmentCount = computed(() => Math.max(0, Number(props.data.attachments) || 0))
</script>

<style scoped>
.network-node {
  position: relative;
  width: 96px;
  min-height: 86px;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 2px 4px 4px;
  background: transparent;
  border: 0;
  border-radius: 8px;
  user-select: none;
}
.network-node .node-icon {
  width: 56px;
  height: 52px;
  display: grid;
  place-items: center;
  border-radius: 50%;
  background: transparent;
  border: 1px solid transparent;
  transition: border-color 120ms ease, box-shadow 120ms ease, background 120ms ease;
}
.network-node .node-icon img { width: 50px; height: 50px; object-fit: contain; }
.network-node .node-icon svg {
  width: 42px;
  height: 42px;
  fill: none;
  stroke: var(--cyan);
  stroke-width: 1.4;
  stroke-linecap: round;
  stroke-linejoin: round;
  filter: drop-shadow(0 0 6px rgba(61, 243, 255, 0.25));
}
.network-node:hover .node-icon {
  background: rgba(13, 18, 42, 0.45);
  border-color: rgba(61, 243, 255, 0.45);
  box-shadow: 0 0 18px rgba(61, 243, 255, 0.18);
}
.network-node.selected .node-icon {
  border-color: var(--cyan);
  box-shadow: 0 0 0 1px var(--cyan), 0 0 22px rgba(61, 243, 255, 0.28);
}
.network-node .node-label {
  max-width: 92px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--text);
  font: 600 10px/1.3 var(--mono);
  letter-spacing: 0.02em;
  text-align: center;
  text-shadow: 0 1px 4px #000;
}
.network-node .network-badge {
  position: absolute;
  top: 0;
  right: 6px;
  min-width: 15px;
  padding: 0 4px;
  border-radius: 8px;
  background: var(--bg-deep);
  border: 1px solid rgba(91, 140, 255, 0.65);
  color: #a9c2ff;
  font: 600 9px/1.5 var(--mono);
  text-align: center;
}
.network-node .node-handle {
  width: 20px;
  height: 64%;
  top: 18%;
  border: 0;
  border-radius: 0;
  background: transparent;
  opacity: 0;
}
.network-node .node-handle.source { right: 0; }
.network-node .node-handle.target { left: 0; }
</style>
