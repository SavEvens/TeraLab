<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <aside class="inspector network-inspector" aria-label="Network inspector">
    <div class="palette-head">
      <h2>Network</h2>
      <span v-if="node" class="badge">{{ node.data.type }}</span>
    </div>
    <template v-if="node">
      <label>Name
        <input
          :value="node.data.name"
          aria-label="Network name"
          @input="update('name', $event.target.value)"
        />
      </label>
      <label>Type
        <select :value="node.data.type" aria-label="Network type" @change="update('type', $event.target.value)">
          <option value="bridge">bridge</option>
          <option value="ovs">ovs</option>
          <!-- Imported cloud/NAT/pnet/internal types stay visible and are
               preserved until the user explicitly retypes the network. -->
          <option v-if="importedType" :value="node.data.type">{{ node.data.type }} (imported)</option>
        </select>
      </label>

      <p class="hint network-attachments">
        <strong>{{ attachmentCount }}</strong> attached interface(s)
      </p>
      <p v-if="node.data.collapsed" class="hint network-direct-hint">
        Shown as a direct link; attaching a third interface makes the node visible.
      </p>
      <p v-if="importedType" class="hint network-warning">
        Imported type “{{ node.data.type }}” is preserved; the agent runs this
        network as an isolated bridge.
      </p>
      <p v-else-if="node.data.type === 'ovs'" class="hint network-warning">
        OVS runs as an isolated Linux bridge; it exposes no Open vSwitch features.
      </p>

      <div class="row">
        <button class="danger delete-network" @click="$emit('delete', node)">Delete network</button>
      </div>
    </template>
    <p v-else class="hint">Select a network to edit it.</p>
  </aside>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  node: { type: Object, default: null }
})
const emit = defineEmits(['update', 'delete'])

const attachmentCount = computed(() => Math.max(0, Number(props.node?.data?.attachments) || 0))
const importedType = computed(() => {
  const type = String(props.node?.data?.type || '').toLowerCase()

  return type !== '' && type !== 'bridge' && type !== 'ovs'
})

function update(key, value) {
  emit('update', { key, value })
}
</script>

<style scoped>
.network-warning { color: var(--amber); }
</style>
