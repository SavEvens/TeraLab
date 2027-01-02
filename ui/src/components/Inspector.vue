<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <aside class="inspector" aria-label="Node inspector">
    <div class="palette-head inspector-head">
      <div class="inspector-heading">
        <h2>Inspector</h2>
        <span v-if="node" class="badge">{{ node.data.kind }}</span>
      </div>
      <button
        v-if="collapsible"
        type="button"
        class="ghost icon inspector-collapse"
        aria-label="Collapse inspector"
        title="Collapse inspector"
        @click="$emit('collapse')"
      ><EditorIcon name="collapse" /></button>
    </div>
    <template v-if="node">
      <template v-if="isAnnotation">
        <details class="inspector-section" data-section="annotation" open>
          <summary>Annotation</summary>
          <div class="inspector-fields">
            <label>Name <input :value="node.data.name" @input="update('name', $event.target.value)" /></label>
            <label v-if="isPicture">Image
              <select :value="node.data.image" @change="update('image', $event.target.value)">
                <option value="">—</option>
                <option v-if="node.data.image && !hasNodeImage(node)" :value="node.data.image">
                  ⚠ {{ node.data.image }} (not mapped to this template)
                </option>
                <option v-for="image in imagesForNode(node)" :key="image.id" :value="image.reference">
                  {{ image.name }} ({{ image.format || image.kind }})
                </option>
              </select>
            </label>
          </div>
        </details>
        <div class="row inspector-actions">
          <button type="button" class="danger" @click="$emit('delete', node)">Delete</button>
        </div>
      </template>
      <template v-else>
        <details class="inspector-section" data-section="general" open>
          <summary>General</summary>
          <div class="inspector-fields">
            <label>Name <input :value="node.data.name" @input="update('name', $event.target.value)" /></label>
            <label v-if="templates.length">Apply template
              <select :value="node.data.template" @change="$emit('template', $event.target.value)">
                <option value="">—</option>
                <option v-for="template in templates" :key="template.id" :value="template.id">{{ template.name || template.id }}</option>
              </select>
            </label>
            <div class="field-grid">
              <label>Type
                <select :value="node.data.kind" @change="update('kind', $event.target.value)">
                  <!-- A stored legacy/imported kind stays visible and selected
                       until the user explicitly moves to a supported engine. -->
                  <option v-if="isUnknownEngine" :value="node.data.kind">{{ node.data.kind }} (unsupported)</option>
                  <option value="qemu">qemu</option>
                  <option value="vpcs">vpcs</option>
                  <option value="iol">iol</option>
                  <option value="dynamips">dynamips</option>
                  <option value="docker">docker</option>
                </select>
              </label>
            </div>
            <p v-if="isUnknownEngine" class="hint" data-test="unknown-kind-hint">
              Stored type “{{ node.data.kind }}” is preserved until you choose a supported engine.
            </p>
            <template v-if="isDocker && dockerImageEditable">
              <label>Image
                <input :value="node.data.image" list="docker-image-options" :placeholder="dockerImagePlaceholder" @input="update('image', $event.target.value)" />
              </label>
              <p class="hint">{{ dockerImageHint }}</p>
            </template>
            <template v-else-if="isDocker">
              <!-- Non-admins inherit the administrator's template image. Existing
                   non-default values stay visible, never silently cleared; the API
                   explains any refusal in the editor's existing error banner. -->
              <label>Image
                <output class="docker-image-readonly" data-test="docker-image-value">{{ dockerImageValue || '—' }}</output>
              </label>
              <p class="hint">{{ dockerImageReadOnlyHint }}</p>
            </template>
            <template v-else-if="showImage">
              <label>Image
                <select :value="node.data.image" @change="update('image', $event.target.value)">
                  <option value="">—</option>
                  <option v-if="node.data.image && !hasNodeImage(node)" :value="node.data.image">
                    ⚠ {{ node.data.image }} (not mapped to this template)
                  </option>
                  <option v-for="image in imagesForNode(node)" :key="image.id" :value="image.reference">
                    {{ image.name }} ({{ image.format || image.kind }})
                  </option>
                </select>
              </label>
              <p v-if="isVpcs" class="hint" data-test="vpcs-image-warning">
                VPCS does not use a disk image; clear this stored value before starting.
              </p>
            </template>
            <datalist v-if="isDocker && dockerImageEditable && dockerImageSuggestions" id="docker-image-options">
              <option v-for="image in dockerImages" :key="image.reference" :value="image.reference">
                {{ image.size ? `${image.reference} (${image.size})` : image.reference }}
              </option>
            </datalist>
            <template v-if="showIso">
              <label>ISO
                <select :value="node.data.iso" @change="update('iso', $event.target.value)">
                  <option value="">—</option>
                  <option v-if="node.data.iso && !hasReference(node.data.iso, 'iso')" :value="node.data.iso">
                    ⚠ {{ node.data.iso }} (unmapped)
                  </option>
                  <option v-for="image in imagesFor('iso')" :key="image.id" :value="image.reference">
                    {{ image.name }} ({{ image.format || image.kind }})
                  </option>
                </select>
              </label>
              <p v-if="isVpcs" class="hint" data-test="vpcs-iso-warning">
                VPCS does not accept ISO images; clear this stored value before starting.
              </p>
            </template>
          </div>
        </details>

        <details class="inspector-section" data-section="resources" open>
          <summary>Resources</summary>
          <div class="inspector-fields field-grid">
            <label>CPU <input type="number" min="1" :value="node.data.cpu" @input="update('cpu', Number($event.target.value))" /></label>
            <label>
              RAM (MiB)
              <input
                type="number"
                :min="isEngineNode ? 64 : undefined"
                :max="isEngineNode ? ramMax : undefined"
                :aria-invalid="Boolean(ramErrorText)"
                :value="ramDraft"
                @input="onRamInput"
                @change="commitRam"
                @blur="commitRam"
              />
              <span v-if="ramErrorText" class="error field-error" role="alert">{{ ramErrorText }}</span>
            </label>
          </div>
        </details>

        <details class="inspector-section" data-section="interfaces" open>
          <summary>Interfaces</summary>
          <div class="inspector-fields">
            <div class="field-grid">
              <label>Ethernet
                <input type="number" min="0" :value="node.data.interfaces.length" @change="updatePorts(Number($event.target.value))" />
              </label>
            </div>
            <div v-if="capturePorts.length" class="capture-ports" role="group" aria-label="Capture interfaces">
              <button
                v-for="port in capturePorts"
                :key="port.index"
                type="button"
                class="ghost capture-port"
                :disabled="port.disabled"
                :title="port.hint || `Capture traffic on ${port.label}`"
                @click="$emit('capture', port.index)"
              >Capture {{ port.label }}</button>
            </div>
            <div class="row inspector-interface-actions" role="group" aria-label="Link and network actions">
              <button type="button" class="ghost inspector-add-link" :disabled="!addLinkEnabled" @click="$emit('add-link', node)">Add link…</button>
              <button type="button" class="ghost inspector-attach-network" :disabled="!attachEnabled" @click="$emit('attach', node)">Attach to network…</button>
            </div>
          </div>
        </details>

        <details class="inspector-section" data-section="console" open>
          <summary>Console</summary>
          <div class="inspector-fields">
            <div class="field-grid">
              <label>Console
                <select :value="node.data.console" @change="update('console', $event.target.value)">
                  <option value="telnet">telnet</option>
                  <option v-if="!telnetOnlyConsole" value="vnc">vnc</option>
                  <!-- Engines that only accept telnet keep a legacy stored mode
                       visible so it can be switched, never rewritten silently. -->
                  <option v-else-if="node.data.console && node.data.console !== 'telnet'" :value="node.data.console">
                    {{ node.data.console }} ({{ isDocker ? 'docker uses telnet' : `${node.data.kind} uses telnet` }})
                  </option>
                </select>
              </label>
            </div>
            <label v-if="!isDocker">{{ configLabel }}
              <textarea :value="node.data.config || ''" rows="6" :placeholder="configPlaceholder" @input="update('config', $event.target.value)" />
            </label>
            <p v-if="isVpcs" class="hint">VPCS does not consume a startup config.</p>
            <div class="row inspector-console-actions">
              <button type="button" @click="$emit('console', node)">Console</button>
              <button
                type="button"
                class="ghost"
                :disabled="!node.data.config"
                aria-label="Download config"
                title="Download the stored config as a .cfg file"
                @click="$emit('config', node)"
              >Download config</button>
            </div>
            <div v-if="controls" class="row inspector-runtime-actions" role="group" aria-label="Node runtime actions">
              <button type="button" class="ghost node-start" :disabled="!controls.start" @click="$emit('start', node)">Start node</button>
              <button type="button" class="ghost node-stop" :disabled="!controls.stop" @click="$emit('stop', node)">Stop node</button>
              <button type="button" class="ghost node-wipe" :disabled="!controls.wipe" @click="$emit('wipe', node)">Wipe node</button>
            </div>
          </div>
        </details>

        <details v-if="hasAdvanced" class="inspector-section" data-section="advanced" open>
          <summary>Advanced</summary>
          <div class="inspector-fields field-grid">
            <label v-if="showNic">NIC driver
              <select :value="canonicalNic(node.data.nic)" @change="update('nic', $event.target.value)">
                <option value="virtio">virtio</option>
                <option value="vmxnet3">vmxnet3</option>
                <option value="e1000">e1000</option>
                <option value="rtl8139">rtl8139</option>
              </select>
            </label>
            <label v-if="showSerial">Serial ports
              <input type="number" min="0" max="8" :value="node.data.serial || 0" @input="update('serial', Number($event.target.value))" />
            </label>
            <label v-if="showNvram">NVRAM (KiB)
              <input type="number" min="64" max="4096" :value="node.data.nvram || 512" @input="update('nvram', Number($event.target.value))" />
            </label>
          </div>
        </details>

        <div class="row inspector-actions">
          <button type="button" class="danger" @click="$emit('delete', node)">Delete</button>
        </div>
      </template>
    </template>
    <p v-else class="hint">Select a node to edit it, or use “Add node” to place a template.</p>
  </aside>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import EditorIcon from './EditorIcon.vue'

const props = defineProps({
  node: { type: Object, default: null },
  templates: { type: Array, default: () => [] },
  images: { type: Array, default: () => [] },
  dockerImages: { type: Array, default: () => [] },
  // Only global administrators may override the template image. The editor
  // passes the session role here; a non-admin gets a read-only inherited value.
  dockerImageEditable: { type: Boolean, default: true },
  dockerImageSuggestions: { type: Boolean, default: true },
  // Server-side rejection is passed back for inline display; local validation
  // errors never rewrite the visible draft.
  ramError: { type: String, default: '' },
  // Optional workspace affordances. Standalone consumers keep the original
  // minimal field set unless they pass these.
  collapsible: { type: Boolean, default: false },
  controls: { type: Object, default: null },
  capturePorts: { type: Array, default: () => [] },
  addLinkEnabled: { type: Boolean, default: false },
  attachEnabled: { type: Boolean, default: false }
})
const emit = defineEmits([
  'update', 'delete', 'console', 'config', 'ports', 'template',
  'ram-valid', 'ram-invalid', 'collapse', 'start', 'stop', 'wipe', 'capture', 'add-link', 'attach'
])

// Text and picture objects are canvas annotations, not engine nodes. Some
// loaded labs keep their graph type as `lab`, so classify by data.kind too.
const ANNOTATION_KINDS = ['text', 'picture']
const KNOWN_ENGINES = ['qemu', 'vpcs', 'iol', 'dynamips', 'docker']
const annotationKind = computed(() => {
  const kind = String(props.node?.data?.kind ?? '').toLowerCase()
  if (ANNOTATION_KINDS.includes(kind)) return kind
  const type = String(props.node?.type ?? '').toLowerCase()

  return ANNOTATION_KINDS.includes(type) ? type : ''
})
const isAnnotation = computed(() => annotationKind.value !== '')
const isPicture = computed(() => annotationKind.value === 'picture')
const nodeKind = computed(() => String(props.node?.data?.kind ?? ''))
const isKnownEngine = computed(() => KNOWN_ENGINES.includes(nodeKind.value))
const isUnknownEngine = computed(() => !isAnnotation.value && !isKnownEngine.value)

// Docker nodes start a container reference, not an image-store file, so the
// image row becomes a free-text field with the locally pulled images offered
// as suggestions and the template default used when the field is empty.
const isDocker = computed(() => nodeKind.value === 'docker')
const isIol = computed(() => nodeKind.value === 'iol')
const isVpcs = computed(() => nodeKind.value === 'vpcs')
const isQemu = computed(() => nodeKind.value === 'qemu')
const isDynamips = computed(() => nodeKind.value === 'dynamips')

// The agent accepts only telnet for VPCS, IOL, Dynamips and Docker. QEMU and
// unknown/legacy kinds keep both modes; a stored legacy mode on a telnet-only
// engine stays visible so it can be switched without a silent rewrite.
const telnetOnlyConsole = computed(() => isVpcs.value || isIol.value || isDynamips.value || isDocker.value)
const showImage = computed(() => {
  if (isAnnotation.value) return false
  if (isDocker.value || isQemu.value || isIol.value || isDynamips.value || isUnknownEngine.value) return true

  // VPCS has no disk image. Keep a legacy stored value visible so it can be
  // cleared before a start fails on the agent's image check.
  return Boolean(props.node?.data?.image)
})
const showIso = computed(() => isQemu.value || (isVpcs.value && Boolean(props.node?.data?.iso)))
const showNic = computed(() => isQemu.value || isUnknownEngine.value)
// The agent validates serial globally (0..8) and the API forwards it for
// non-Docker engines, even where the engine ignores it. Imported/stored legacy
// labs can therefore carry an out-of-range value that would fail start. Show
// Serial only for those engines when the stored value is invalid so it stays
// visible and correctable; valid values remain hidden.
const serialInvalid = computed(() => {
  const raw = props.node?.data?.serial
  if (typeof raw !== 'number' && typeof raw !== 'string') return false
  if (typeof raw === 'string' && raw.trim() === '') return false
  const value = Number(raw)

  return !Number.isInteger(value) || value < 0 || value > 8
})
const legacySerial = computed(() => (
  (isVpcs.value || isIol.value || isDynamips.value) && serialInvalid.value
))
const showSerial = computed(() => isQemu.value || isUnknownEngine.value || legacySerial.value)
// Only IOL's existing NVRAM field is kept: the existing .unl reader drops
// nvram, so exposing a new Dynamips editor would advertise an edit that cannot
// reliably survive reload. Stored Dynamips NVRAM values stay untouched.
const showNvram = computed(() => isIol.value)
const hasAdvanced = computed(() => showNic.value || showSerial.value || showNvram.value)

// Only IOL applies the stored config at boot. Other engines keep the text so
// existing labs stay editable and exportable, but the label must not promise
// that the engine consumes it. Never rewrite the stored config here.
const configLabel = computed(() => isIol.value
  ? 'Startup config (IOL, applied on first boot)'
  : 'Stored config (not applied by this engine)')
const configPlaceholder = computed(() => isIol.value
  ? 'hostname R1\ninterface Ethernet0/0'
  : 'Stored with the lab; apply it manually in the guest console')

const dockerTemplateImage = computed(() => {
  const template = props.templates.find((item) => item.id === props.node?.data?.template)

  return template?.options?.docker?.image || ''
})
// An empty reference inherits the template; a legacy override remains visible
// read-only so it can be diagnosed instead of being silently discarded.
const dockerImageValue = computed(() => props.node?.data?.image || dockerTemplateImage.value || '')
const dockerImageReadOnlyHint = computed(() => dockerTemplateImage.value
  ? 'Empty uses the template default. Custom images require an administrator-created/configured template.'
  : 'No image is configured on this template; ask an administrator to configure one.')
const dockerImagePlaceholder = computed(() => dockerTemplateImage.value || 'e.g. frrouting/frr:v8.4.1')
const dockerImageHint = computed(() => {
  const base = dockerTemplateImage.value
    ? `Empty uses the template default (${dockerTemplateImage.value}).`
    : 'No container image set — enter a container reference.'
  return props.dockerImageSuggestions ? `${base} Pulled images are offered as you type.` : base
})

// The agent only accepts these four drivers. Legacy labs may still carry an
// older alias; show the canonical equivalent without rewriting the stored
// value (any other value is left untouched too).
const LEGACY_NIC_ALIASES = { 'virtio-net-pci': 'virtio', i82559er: 'e1000' }

function canonicalNic(value) {
  const nic = value || 'e1000'

  return LEGACY_NIC_ALIASES[nic] || nic
}

function imagesFor(kind) {
  return props.images.filter((image) => image.kind === kind)
}

// When the node's template has at least one mapped image, the selector offers
// only that set. Templates without a mapping keep the previous behaviour and
// list every image of the node's engine kind.
function imagesForNode(node) {
  const mapped = props.images.filter((image) => image.template && image.template === node.data.template)

  return mapped.length ? mapped : imagesFor(node.data.kind)
}

function hasNodeImage(node) {
  return imagesForNode(node).some((image) => image.reference === node.data.image)
}

function hasReference(value, kind) {
  return imagesFor(kind).some((image) => image.reference === value)
}

// RAM mirrors the agent's authoring bounds. Text and picture objects are not
// engine nodes, so their RAM field is left outside this enforcement.
const isEngineNode = computed(() => !isAnnotation.value)
const ramMax = computed(() => (props.node?.data?.kind === 'dynamips' ? 8192 : 131072))
const ramDraft = ref(String(props.node?.data?.ram ?? ''))
const localRamError = ref('')
const ramErrorText = computed(() => props.ramError || localRamError.value)
let lastCommittedRam = String(props.node?.data?.ram ?? '')

watch(
  () => [props.node?.id, props.node?.data?.ram, props.node?.data?.kind],
  () => {
    ramDraft.value = String(props.node?.data?.ram ?? '')
    lastCommittedRam = ramDraft.value
    localRamError.value = ''
  }
)

function onRamInput(event) {
  ramDraft.value = event.target.value
  localRamError.value = ''
}

function ramProblem(raw) {
  if (!isEngineNode.value) return ''
  const text = String(raw ?? '').trim()
  if (text === '') return 'Enter a RAM size in MiB.'
  if (!/^\d+$/.test(text)) return 'RAM must be a whole number of MiB.'
  const value = Number(text)
  if (!Number.isSafeInteger(value) || value < 64 || value > ramMax.value) {
    return `RAM must be between 64 and ${ramMax.value} MiB.`
  }

  return ''
}

// Validate on change/blur (not on every keystroke) so an intermediate value
// never autosaves. Invalid drafts stay visible and are reported to the editor,
// which keeps the save dirty without touching the previously stored value.
function commitRam() {
  const text = String(ramDraft.value)
  if (text === lastCommittedRam && !localRamError.value && !props.ramError) return
  const problem = ramProblem(text)
  if (problem) {
    localRamError.value = problem
    emit('ram-invalid', problem)
    return
  }
  const value = Number(text)
  if (!Number.isFinite(value)) {
    localRamError.value = 'Enter a numeric RAM size.'
    emit('ram-invalid', localRamError.value)
    return
  }
  localRamError.value = ''
  lastCommittedRam = text
  emit('update', { key: 'ram', value })
  emit('ram-valid')
}

function update(key, value) {
  emit('update', { key, value })
}

function updatePorts(count) {
  emit('ports', Math.max(0, count))
}
</script>

<style scoped>
.field-error { display: block; margin-top: 3px; font-size: 10px; line-height: 1.35; }
input[aria-invalid="true"] { border-color: var(--red); }
.docker-image-readonly { display: inline-block; min-width: 180px; padding: 4px 6px; font: 500 11px/1.3 var(--mono); color: var(--muted-2); }
</style>
