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
        <select
          :value="node.data.type"
          aria-label="Network type"
          :disabled="isHost && !canAdmin"
          :title="isHost && !canAdmin ? 'Only an administrator may change a host network type.' : undefined"
          @change="update('type', $event.target.value)"
        >
          <option value="bridge">bridge</option>
          <option value="ovs">ovs</option>
          <!-- Host networks are shown with their stored type so an editor can
               see the binding, but the control is read-only for them. -->
          <option v-if="isHost" value="host">host (admin-provided)</option>
          <!-- Imported cloud/NAT/pnet/internal types stay visible and are
               preserved until the user explicitly retypes the network. -->
          <option v-if="importedType" :value="node.data.type">{{ node.data.type }} (imported)</option>
        </select>
      </label>

      <template v-if="isHost">
        <label v-if="canAdmin">Host uplink
          <select
            aria-label="Host uplink"
            :value="node.data.uplink || ''"
            :aria-describedby="hostHintId"
            @change="update('uplink', $event.target.value)"
          >
            <option v-if="node.data.uplink && !uplinkOptions.includes(String(node.data.uplink))" :value="node.data.uplink">
              {{ node.data.uplink }} (not allowlisted)
            </option>
            <option v-for="option in uplinkOptions" :key="option" :value="option">{{ option }}</option>
          </select>
        </label>
        <p v-else class="hint host-uplink-readonly" data-test="host-uplink-readonly">
          Host uplink: <strong>{{ node.data.uplink || 'unbound' }}</strong>
          <span class="host-uplink-note">Only an administrator can change or delete this binding.</span>
        </p>
        <p :id="hostHintId" class="hint network-warning host-network-hint">{{ hostHint }}</p>
      </template>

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

      <template v-if="importedType && canAdmin">
        <label>Bind to host uplink
          <select
            v-model="bindUplink"
            aria-label="Bind to host uplink"
            :disabled="!uplinkOptions.length"
            :aria-describedby="uplinkOptions.length ? hostHintId : undefined"
          >
            <option value="">{{ uplinkOptions.length ? 'Choose an uplink…' : 'No uplinks configured' }}</option>
            <option v-for="option in uplinkOptions" :key="option" :value="option">{{ option }}</option>
          </select>
        </label>
        <div class="row">
          <button
            class="bind-host"
            data-test="bind-host-uplink"
            :disabled="!bindUplink"
            @click="bindToHost"
          >Bind to host uplink</button>
        </div>
        <p v-if="!uplinkOptions.length" class="hint network-warning" role="status">
          An administrator must configure the agent uplink allowlist before binding.
        </p>
      </template>

      <div class="row">
        <button v-if="canDelete" class="danger delete-network" @click="$emit('delete', node)">Delete network</button>
      </div>
    </template>
    <p v-else class="hint">Select a network to edit it.</p>
  </aside>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { session } from '../stores/session'
import { HOST_NETWORK_TYPE, HOST_UPLINK_SECURITY_HINT, isHostNetwork } from '../host-network'

const props = defineProps({
  node: { type: Object, default: null },
  // Explicit for reuse outside the editor; otherwise the authenticated role is
  // read from the session store.
  canAdmin: { type: Boolean, default: null },
  uplinks: { type: Array, default: () => [] }
})
const emit = defineEmits(['update', 'delete', 'bind'])

const attachmentCount = computed(() => Math.max(0, Number(props.node?.data?.attachments) || 0))
const canAdmin = computed(() => (props.canAdmin === null
  ? session.user?.role === 'admin'
  : props.canAdmin))
const isHost = computed(() => isHostNetwork(props.node))
const canDelete = computed(() => !isHost.value || canAdmin.value)
const uplinkOptions = computed(() => (Array.isArray(props.uplinks) ? props.uplinks : []).map(String))
const importedType = computed(() => {
  const type = String(props.node?.data?.type || '').toLowerCase()

  return type !== '' && type !== 'bridge' && type !== 'ovs' && type !== HOST_NETWORK_TYPE
})
const hostHint = computed(() => `This is an administrator-provided host uplink (${props.node?.data?.uplink || 'unbound'}). ${HOST_UPLINK_SECURITY_HINT}`)
const hostHintId = 'network-host-hint'
const bindUplink = ref('')

watch(() => props.node?.id, () => { bindUplink.value = '' })

function update(key, value) {
  emit('update', { key, value })
}

function bindToHost() {
  if (!canAdmin.value || !bindUplink.value) return
  emit('bind', { uplink: bindUplink.value })
}
</script>

<style scoped>
.network-warning { color: var(--amber); }
.host-uplink-note { display: block; color: var(--amber); }
</style>
