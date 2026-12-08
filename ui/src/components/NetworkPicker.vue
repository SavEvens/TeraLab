<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="modal-backdrop" @click.self="$emit('close')">
    <div class="modal network-picker" role="dialog" aria-modal="true" aria-label="Add network">
      <div class="picker-head">
        <h2>Add network</h2>
        <button class="ghost" aria-label="Close" @click="$emit('close')">✕</button>
      </div>

      <p class="hint">
        Bridges connect device interfaces. An OVS network runs as an isolated
        Linux bridge; the editor never hides a network based on visibility.
      </p>
      <p v-if="full" class="error network-warning" role="alert">
        This lab already has the maximum of 64 networks.
      </p>

      <label>Name
        <input
          v-model="name"
          aria-label="Network name"
          placeholder="Leave empty for Net-N"
          :disabled="full"
        />
      </label>
      <label>Count
        <input
          v-model.number="count"
          type="number"
          min="1"
          :max="Math.max(1, remaining)"
          aria-label="Network count"
          :aria-describedby="countNotice ? 'network-count-notice' : undefined"
          :disabled="full"
        />
      </label>
      <p v-if="countNotice" id="network-count-notice" class="hint network-count-warning" role="status">{{ countNotice }}</p>
      <label>Type
        <select v-model="type" aria-label="Network type" :disabled="full">
          <option value="bridge">bridge</option>
          <option value="ovs">ovs</option>
        </select>
      </label>

      <p v-if="type === 'ovs'" class="hint network-warning">
        OVS networks run as an isolated Linux bridge; they do not provide
        Open vSwitch features.
      </p>

      <div class="row">
        <button
          class="add-network-confirm"
          :disabled="full"
          :aria-describedby="countNotice ? 'network-count-notice' : undefined"
          @click="add"
        >Add network</button>
        <button class="ghost" @click="$emit('close')">Cancel</button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'

const props = defineProps({
  // Networks already declared in the lab. The format caps a lab at 64.
  existing: { type: Number, default: 0 }
})
const emit = defineEmits(['add', 'close'])

const MAX_NETWORKS = 64
const name = ref('')
const count = ref(1)
const type = ref('bridge')

const remaining = computed(() => Math.max(0, MAX_NETWORKS - props.existing))
const full = computed(() => remaining.value === 0)
const requested = computed(() => Math.max(1, Math.trunc(Number(count.value) || 1)))
const overLimit = computed(() => !full.value && requested.value > remaining.value)
// Keep the typed value visible: the notice explains why Add will use fewer
// networks, instead of silently rewriting what the user entered.
const countNotice = computed(() => overLimit.value
  ? `Only ${remaining.value} more network${remaining.value === 1 ? '' : 's'} can be added (${MAX_NETWORKS} total).`
  : '')

function clampCount(value) {
  const total = Math.max(1, Math.trunc(Number(value) || 1))

  return Math.max(1, Math.min(total, Math.max(1, remaining.value)))
}

function add() {
  if (full.value) return
  emit('add', {
    name: name.value.trim(),
    count: clampCount(count.value),
    type: type.value
  })
}
</script>

<style scoped>
.network-warning { color: var(--amber); }
</style>
