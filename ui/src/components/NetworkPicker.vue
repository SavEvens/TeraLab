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
          :max="type === 'host' ? 1 : Math.max(1, remaining)"
          aria-label="Network count"
          :aria-describedby="countNotice ? 'network-count-notice' : undefined"
          :disabled="full || type === 'host'"
        />
      </label>
      <p v-if="type === 'host'" class="hint host-count-notice">
        A host network binds one segment to one host uplink, so only one is added.
      </p>
      <p v-if="countNotice" id="network-count-notice" class="hint network-count-warning" role="status">{{ countNotice }}</p>
      <label>Type
        <select v-model="type" aria-label="Network type" :disabled="full">
          <option value="bridge">bridge</option>
          <option value="ovs">ovs</option>
          <!-- Host networks expose a real host bridge to the lab, so the option
               is never rendered or fetched for non-administrators. -->
          <option v-if="isAdmin" value="host">Host network</option>
        </select>
      </label>

      <template v-if="type === 'host' && isAdmin">
        <label>Host uplink
          <select
            v-model="uplink"
            aria-label="Host uplink"
            :disabled="full || !hostOptions.length"
            :aria-describedby="hostError ? 'network-host-error' : undefined"
          >
            <option v-for="option in hostOptions" :key="option" :value="option">{{ option }}</option>
          </select>
        </label>
        <p class="hint network-warning host-security-warning">{{ hostSecurityHint }}</p>
        <p v-if="hostError" id="network-host-error" class="error network-warning host-picker-error" role="alert">{{ hostError }}</p>
      </template>

      <p v-else-if="type === 'ovs'" class="hint network-warning">
        OVS networks run as an isolated Linux bridge; they do not provide
        Open vSwitch features.
      </p>

      <div class="row">
        <button
          class="add-network-confirm"
          :disabled="addDisabled"
          :aria-describedby="countNotice ? 'network-count-notice' : (hostError ? 'network-host-error' : undefined)"
          @click="add"
        >Add network</button>
        <button class="ghost" @click="$emit('close')">Cancel</button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '../api'
import { session } from '../stores/session'
import { hostUplinksFrom, HOST_UPLINK_SECURITY_HINT } from '../host-network'

const props = defineProps({
  // Networks already declared in the lab. The format caps a lab at 64.
  existing: { type: Number, default: 0 },
  // Explicit for reuse outside the editor; otherwise the authenticated role is
  // read from the session store. Non-admins never call the admin-only endpoint.
  canAdmin: { type: Boolean, default: null },
  uplinks: { type: Array, default: null },
  hostState: { type: String, default: '' }
})
const emit = defineEmits(['add', 'close'])

const MAX_NETWORKS = 64
const name = ref('')
const count = ref(1)
const type = ref('bridge')
const uplink = ref('')
const fetchedUplinks = ref([])
const fetchError = ref('')
const hostSecurityHint = HOST_UPLINK_SECURITY_HINT

const isAdmin = computed(() => (props.canAdmin === null
  ? session.user?.role === 'admin'
  : props.canAdmin))
const remaining = computed(() => Math.max(0, MAX_NETWORKS - props.existing))
const full = computed(() => remaining.value === 0)
const requested = computed(() => Math.max(1, Math.trunc(Number(count.value) || 1)))
const overLimit = computed(() => !full.value && type.value !== 'host' && requested.value > remaining.value)
// Keep the typed value visible: the notice explains why Add will use fewer
// networks, instead of silently rewriting what the user entered.
const countNotice = computed(() => overLimit.value
  ? `Only ${remaining.value} more network${remaining.value === 1 ? '' : 's'} can be added (${MAX_NETWORKS} total).`
  : '')
const hostOptions = computed(() => (Array.isArray(props.uplinks) ? props.uplinks : fetchedUplinks.value).map(String))
const hostError = computed(() => {
  if (!isAdmin.value || type.value !== 'host') return ''
  if (props.hostState === 'unreachable' || fetchError.value) {
    return 'Host uplinks could not be loaded from the agent. Ask an administrator to check the agent connection.'
  }
  if (!hostOptions.value.length) {
    return 'No host uplinks are configured on the agent. An administrator must configure the allowlist before adding a host network.'
  }

  return ''
})
const addDisabled = computed(() => full.value || !!hostError.value)

watch(type, (next) => {
  if (next !== 'host') return
  count.value = 1
  if (!hostOptions.value.includes(uplink.value)) uplink.value = hostOptions.value[0] || ''
})

watch(hostOptions, (options) => {
  if (type.value === 'host' && !options.includes(uplink.value)) uplink.value = options[0] || ''
})

onMounted(async () => {
  if (!isAdmin.value || Array.isArray(props.uplinks)) return
  try {
    fetchedUplinks.value = hostUplinksFrom((await api.host())?.data)
  } catch {
    fetchError.value = 'unreachable'
  }
})

function clampCount(value) {
  const total = Math.max(1, Math.trunc(Number(value) || 1))

  return Math.max(1, Math.min(total, Math.max(1, remaining.value)))
}

function add() {
  if (addDisabled.value) return
  const payload = {
    name: name.value.trim(),
    count: type.value === 'host' ? 1 : clampCount(count.value),
    type: type.value
  }
  // Keep ordinary bridge/OVS payloads exactly as before; a binding only exists
  // for a host network and never reaches the ensure-bridge endpoint.
  if (type.value === 'host') payload.uplink = uplink.value
  emit('add', payload)
}
</script>

<style scoped>
.network-warning { color: var(--amber); }
.host-count-notice { color: var(--cyan); }
</style>
