<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div class="capture-view">
    <div class="capture-toolbar">
      <span class="capture-status" :class="statusClass" data-test="capture-status">{{ stateLabel }}</span>
      <span class="capture-counter">captured <strong>{{ tab.captured }}</strong></span>
      <span class="capture-counter">shown <strong>{{ tab.packets.length }}</strong></span>
      <span class="capture-counter">dropped <strong>{{ tab.dropped }}</strong></span>
      <span class="capture-counter">bytes <strong>{{ tab.bytes }}</strong></span>
      <span class="spacer"></span>
      <button class="ghost" :disabled="!tab.socket && tab.ended" aria-label="Stop capture" @click="stopCapture(tab.id)">Stop</button>
      <button class="ghost" aria-label="Clear packet list" @click="clearCapture(tab.id)">Clear</button>
      <button aria-label="Export pcapng" :disabled="!tab.exportBytes" @click="download">Export pcapng</button>
    </div>
    <p v-if="tab.error" class="capture-error banner" role="alert" data-test="capture-error">{{ tab.error }}</p>
    <p v-if="tab.totalPackets > tab.packets.length" class="capture-retained" data-test="capture-retained">
      showing last {{ tab.packets.length }} of {{ tab.totalPackets }}
    </p>
    <p v-if="tab.endReason" class="capture-end" data-test="capture-end">ended: {{ tab.endReason }}</p>
    <div class="capture-split">
      <div class="capture-list-wrap" ref="listBody" @scroll.passive="onScroll">
        <table class="capture-list">
          <thead>
            <tr><th>#</th><th>Time</th><th>Source</th><th>Destination</th><th>Protocol</th><th>Info</th></tr>
          </thead>
          <tbody data-test="capture-rows">
            <tr
              v-for="(packet, index) in tab.packets"
              :key="`${packet.number}-${index}`"
              class="capture-row"
              :class="{ selected: packet.number === tab.selected }"
              @click="tab.selected = packet.number"
            >
              <td>{{ packet.number }}</td>
              <td>{{ formatPacketTime(packet.timestamp) }}</td>
              <td>{{ packet.summary.source }}</td>
              <td>{{ packet.summary.destination }}</td>
              <td>{{ packet.summary.protocol }}</td>
              <td>{{ packet.summary.info }}</td>
            </tr>
          </tbody>
        </table>
        <p v-if="!tab.packets.length" class="empty">Waiting for packets…</p>
      </div>
      <div class="capture-detail capture-details">
        <h3>Packet details</h3>
        <PacketTree :nodes="selected?.tree || []" />
        <p v-if="!selected" class="empty">Select a packet to inspect its dissected fields.</p>
        <h3>Hex</h3>
        <PacketHex :hex="selected?.hex || ''" />
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import PacketTree from './PacketTree.vue'
import PacketHex from './PacketHex.vue'
import { clearCapture, exportCapture, stopCapture } from '../stores/captures'
import { formatPacketTime } from './time'
import { notify } from '../stores/toasts'

const props = defineProps({ tab: { type: Object, required: true } })

const listBody = ref(null)
const atBottom = ref(true)
const selected = computed(() => props.tab.packets.find((packet) => packet.number === props.tab.selected) || null)
const stateLabel = computed(() => {
  if (props.tab.state === 'partial') return 'partial'
  if (props.tab.state === 'error') return 'error'
  if (props.tab.state === 'connecting') return 'connecting'
  if (props.tab.state === 'stopped') return 'stopped'
  return 'live'
})
const statusClass = computed(() => ({
  ok: props.tab.state === 'live',
  warn: props.tab.state === 'partial' || props.tab.state === 'connecting',
  err: props.tab.state === 'error'
}))

function onScroll() {
  const element = listBody.value
  if (!element) return
  atBottom.value = element.scrollTop + element.clientHeight >= element.scrollHeight - 8
}

watch(() => props.tab.packets.length, async () => {
  await nextTick()
  const element = listBody.value
  if (element && atBottom.value) element.scrollTop = element.scrollHeight
})

function download() {
  const result = exportCapture(props.tab.id)
  if (!result) return
  const url = URL.createObjectURL(result.blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = result.filename
  anchor.click()
  URL.revokeObjectURL(url)
  if (result.partial) {
    notify('warn', 'Partial pcapng exported. A fresh capture is required to continue; the session did not end cleanly.')
  } else {
    notify('success', `pcapng exported as ${result.filename}`)
  }
}
</script>
