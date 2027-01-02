<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="modal-backdrop" @click.self="$emit('close')" @keydown.esc.stop.prevent="$emit('close')">
    <div class="modal link-modal attach-network-dialog" role="dialog" aria-modal="true" aria-label="Attach to network">
      <div class="picker-head">
        <h2>Attach to network</h2>
        <button class="ghost icon" aria-label="Close" title="Close" @click="$emit('close')"><EditorIcon name="close" /></button>
      </div>
      <p class="hint">
        Pick the network, node and interface. An interface can belong to only
        one network; choosing an attached interface moves it.
      </p>

      <p v-if="!networks.length" class="empty">Add a network before attaching an interface.</p>
      <p v-else-if="!nodes.length" class="empty">Add an engine node before attaching an interface.</p>

      <div v-else class="link-ends">
        <fieldset class="link-end">
          <legend>Network</legend>
          <label>Network
            <select ref="networkSelect" v-model="networkId" aria-label="Network">
              <option v-for="network in networks" :key="network.id" :value="String(network.id)">
                {{ network.name || `Net-${network.id}` }} · {{ network.type || 'bridge' }}{{ network.collapsed ? ' · direct link (2)' : '' }}
              </option>
            </select>
          </label>
        </fieldset>

        <fieldset class="link-end">
          <legend>Interface</legend>
          <label>Node
            <select v-model="nodeId" aria-label="Node" @change="nodeChanged">
              <option v-for="node in nodes" :key="node.id" :value="node.id">{{ node.data.name }}</option>
            </select>
          </label>
          <label>Interface
            <select v-model.number="portIndex" aria-label="Interface">
              <option v-for="(port, index) in ports" :key="port.id ?? index" :value="index">
                {{ optionLabel(index) }}
              </option>
            </select>
          </label>
        </fieldset>
      </div>

      <p v-if="summary" class="link-summary">{{ summary }}</p>

      <div class="row">
        <button :disabled="!networkId || !nodeId || !ports.length" @click="submit">Attach interface</button>
        <button class="ghost" @click="$emit('close')">Cancel</button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { attachmentIndex, isAttachedNetworkId, portLabel } from '../topology'
import EditorIcon from './EditorIcon.vue'

const props = defineProps({
  networks: { type: Array, default: () => [] },
  nodes: { type: Array, default: () => [] },
  initialNetwork: { type: String, default: '' },
  initialNode: { type: String, default: '' }
})
const emit = defineEmits(['attach', 'close'])

const hasZeroNetwork = computed(() => props.networks.some((network) => String(network.id) === '0'))
const nodeById = (id) => props.nodes.find((node) => String(node.id) === String(id)) || null

const networkSelect = ref(null)
const initialNodeId = String(nodeById(props.initialNode)?.id ?? props.nodes[0]?.id ?? '')
const networkId = ref(String(
  props.networks.find((network) => String(network.id) === String(props.initialNetwork))?.id
    ?? props.networks[0]?.id
    ?? ''
))
const nodeId = ref(initialNodeId)
const portIndex = ref(attachmentIndex(nodeById(initialNodeId), hasZeroNetwork.value))

const device = computed(() => nodeById(nodeId.value))
const ports = computed(() => device.value?.data?.interfaces || [])
const port = computed(() => ports.value[portIndex.value] || null)

function nodeChanged() {
  portIndex.value = attachmentIndex(device.value, hasZeroNetwork.value)
}

function networkName(id) {
  return props.networks.find((network) => String(network.id) === String(id))?.name || `Net-${id}`
}

function optionLabel(index) {
  const iface = ports.value[index]
  if (!iface) return ''
  const label = portLabel(device.value, index)
  if (!isAttachedNetworkId(iface.network_id, hasZeroNetwork.value)) return `${label} · free`

  return `${label} · ${networkName(iface.network_id)}`
}

const summary = computed(() => {
  if (!networkId.value || !port.value) return ''
  const label = portLabel(device.value, portIndex.value)
  if (!isAttachedNetworkId(port.value.network_id, hasZeroNetwork.value)) {
    return `${device.value.data.name} ${label} joins ${networkName(networkId.value)}.`
  }
  if (String(port.value.network_id) === String(networkId.value)) {
    return `${device.value.data.name} ${label} is already on ${networkName(networkId.value)}.`
  }

  return `${device.value.data.name} ${label} moves from ${networkName(port.value.network_id)} to ${networkName(networkId.value)}.`
})

function submit() {
  if (!networkId.value || !device.value || !port.value) return
  emit('attach', {
    networkId: String(networkId.value),
    nodeId: String(device.value.data.id),
    portIndex: portIndex.value
  })
}

onMounted(async () => {
  await nextTick()
  networkSelect.value?.focus?.()
})
</script>
