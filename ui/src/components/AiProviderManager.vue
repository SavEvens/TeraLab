<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <div class="modal-backdrop ai-provider-manager-backdrop" @click.self="requestClose">
    <div
      ref="dialogRef"
      class="modal ai-provider-manager-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="ai-provider-manager-title"
      data-test="provider-manager-dialog"
      tabindex="-1"
      @keydown.esc.stop.prevent="requestClose"
      @keydown.tab="trapFocus"
    >
      <div class="row ai-provider-manager-head">
        <div>
          <h2 id="ai-provider-manager-title" ref="headingRef" tabindex="-1">Manage model providers</h2>
          <p class="hint">
            Shared administrator-managed endpoints are listed here. Config/environment entries are read-only legacy
            entries. Adding an RFC1918 or IPv6 ULA address requires confirming its exact scheme, canonical IP and port;
            no config file change is needed. Public hosts keep strict public DNS policy.
          </p>
        </div>
        <button
          type="button"
          class="ghost"
          data-test="close-provider-manager"
          :disabled="adding || removing"
          @click="requestClose"
        >Close</button>
      </div>

      <p v-if="loading" class="hint" role="status" data-test="provider-manager-loading">
        Loading shared model providers…
      </p>
      <template v-else-if="loadError">
        <p
          ref="loadErrorRef"
          class="error"
          role="alert"
          tabindex="-1"
          data-test="provider-manager-load-error"
        >
          {{ loadError }}
        </p>
        <button type="button" class="ghost" data-test="retry-provider-manager" @click="loadProviders">Retry</button>
      </template>
      <template v-else>
        <ul class="ai-provider-list" aria-label="Approved model providers">
          <li v-for="provider in providers" :key="provider.id" class="ai-provider-item">
            <div class="ai-provider-item-main">
              <strong>{{ provider.label }}</strong>
              <code>{{ provider.url }}</code>
              <span v-if="isReadOnlyProvider(provider)" class="badge">config/env · read-only</span>
              <span v-if="providerUsesHttp(provider)" class="badge insecure-badge">HTTP · unencrypted</span>
            </div>
            <div v-if="!isReadOnlyProvider(provider)" class="row ai-provider-item-actions">
              <template v-if="removingProviderId === provider.id">
                <button
                  type="button"
                  class="danger"
                  data-test="confirm-remove-provider"
                  :disabled="removing"
                  @click="removeProvider(provider)"
                >{{ removing ? 'Removing…' : 'Confirm remove' }}</button>
                <button
                  type="button"
                  class="ghost"
                  data-test="cancel-remove-provider"
                  :disabled="removing"
                  @click="cancelRemoveProvider"
                >Cancel</button>
              </template>
              <button
                v-else
                type="button"
                class="ghost"
                data-test="remove-provider"
                :aria-label="`Remove provider ${provider.label}`"
                :disabled="adding || removing"
                @click="askRemoveProvider(provider)"
              >Remove</button>
            </div>
          </li>
        </ul>
        <p v-if="providers.length === 0" class="hint">No model providers are registered yet.</p>

        <p
          v-if="removalError"
          ref="removalErrorRef"
          class="error"
          role="alert"
          tabindex="-1"
          data-test="provider-manager-removal-error"
        >{{ removalError }}</p>

        <div v-if="!addFormOpen" class="row ai-provider-add-toggle">
          <button
            ref="addToggleRef"
            type="button"
            class="ghost ai-add-provider-toggle"
            data-test="open-add-provider"
            @click="openAddProvider"
          >Add a Provider</button>
        </div>
        <form v-else class="ai-provider-add" data-test="provider-manager-add-form" @submit.prevent="addProvider">
          <label>
            Provider URL
            <input
              ref="addUrlRef"
              v-model="addProviderForm.url"
              aria-label="New provider URL"
              maxlength="512"
              autocomplete="off"
              spellcheck="false"
              placeholder="https://api.example.com/v1 or http://192.168.1.29:14444/v1"
            />
          </label>
          <label>
            Display label (optional)
            <input
              v-model="addProviderForm.label"
              aria-label="New provider label"
              maxlength="120"
              autocomplete="off"
              placeholder="Defaults to the hostname"
            />
          </label>

          <div
            v-if="lanConfirmationOrigin"
            class="warn ai-lan-confirmation"
            role="alert"
            data-test="lan-origin-confirmation"
          >
            <p>
              Private LAN endpoint. Explicitly confirm this exact origin before adding:
              <code>{{ lanConfirmationOrigin }}</code>
            </p>
            <label class="check-inline">
              <input
                v-model="lanConfirmed"
                type="checkbox"
                data-test="confirm-lan-origin-checkbox"
                :aria-label="`Confirm exact LAN origin ${lanConfirmationOrigin}`"
              />
              I confirm authorizing exactly {{ lanConfirmationOrigin }}
            </label>
            <p class="hint">
              Approval is stored only for this managed provider record. Removing the provider removes the approval.
            </p>
          </div>
          <p
            v-if="originInfo.kind === 'loopback'"
            class="warn ai-http-warning"
            role="note"
            data-test="loopback-provider-note"
          >
            Loopback endpoints are not self-approved from the GUI. Adding one is only accepted when the server
            operator already allowlisted this exact origin or configured it in config/environment.
          </p>
          <p v-if="addProviderUsesHttp" class="warn ai-http-warning" role="alert" data-test="add-http-warning">
            Unencrypted HTTP provider: model provider API keys and lab context would be sent without transport
            encryption. Use HTTP only for a trusted public endpoint or an explicitly confirmed private LAN origin.
          </p>

          <p
            v-if="providerError"
            ref="addErrorRef"
            class="error"
            role="alert"
            tabindex="-1"
            data-test="provider-manager-error"
          >{{ providerError }}</p>
          <div class="row">
            <button type="submit" :disabled="addDisabled">{{ adding ? 'Adding…' : 'Add provider' }}</button>
            <button
              type="button"
              class="ghost"
              data-test="cancel-add-provider"
              :disabled="adding"
              @click="cancelAddProvider"
            >Cancel</button>
          </div>
        </form>
        <p v-if="providerMessage" class="ok" role="status" data-test="provider-manager-message">{{ providerMessage }}</p>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { api } from '../api'

const props = defineProps({
  initialProviders: { type: Array, default: () => [] }
})
const emit = defineEmits(['close', 'synced', 'created', 'removed'])

const providers = ref([])
const loading = ref(true)
const loadError = ref('')
const adding = ref(false)
const removing = ref(false)
const providerError = ref('')
const providerMessage = ref('')
const removalError = ref('')
const removingProviderId = ref('')
const lanConfirmed = ref(false)
const addProviderForm = reactive({ url: '', label: '' })
const addFormOpen = ref(false)

const dialogRef = ref(null)
const headingRef = ref(null)
const loadErrorRef = ref(null)
const addErrorRef = ref(null)
const removalErrorRef = ref(null)
const addToggleRef = ref(null)
const addUrlRef = ref(null)
let previouslyFocused = null

function cloneProviders(values) {
  return Array.isArray(values) ? values.map((provider) => ({ ...provider })) : []
}

function isReadOnlyProvider(provider) {
  if (!provider || typeof provider !== 'object') return true
  if (provider.read_only === true || provider.source === 'config') return true
  if (provider.read_only === false || provider.source === 'database') return false
  return true
}

function providerUsesHttp(provider) {
  return typeof provider?.url === 'string' && /^http:\/\//i.test(provider.url)
}

function canonicalIpv6(raw) {
  const value = String(raw || '').toLowerCase()
  if (!/^[0-9a-f:]+$/.test(value)) return ''
  let parts
  if (value.includes('::')) {
    if (value.indexOf('::') !== value.lastIndexOf('::')) return ''
    const [leftRaw, rightRaw] = value.split('::')
    const left = leftRaw === '' ? [] : leftRaw.split(':')
    const right = rightRaw === '' ? [] : rightRaw.split(':')
    const missing = 8 - left.length - right.length
    if (missing < 1) return ''
    parts = [...left, ...Array.from({ length: missing }, () => '0'), ...right]
  } else {
    parts = value.split(':')
    if (parts.length !== 8) return ''
  }
  if (parts.length !== 8 || parts.some((part) => !/^[0-9a-f]{1,4}$/.test(part))) return ''
  const groups = parts.map((part) => parseInt(part, 16))
  let bestStart = -1
  let bestLength = 0
  for (let index = 0; index < groups.length;) {
    if (groups[index] !== 0) {
      index += 1
      continue
    }
    let end = index
    while (end < groups.length && groups[end] === 0) end += 1
    if (end - index > bestLength) {
      bestStart = index
      bestLength = end - index
    }
    index = end
  }
  if (bestLength < 2) return groups.map((group) => group.toString(16)).join(':')
  const left = groups.slice(0, bestStart).map((group) => group.toString(16)).join(':')
  const right = groups.slice(bestStart + bestLength).map((group) => group.toString(16)).join(':')
  return `${left}::${right}`
}

function parseOriginInput(raw) {
  const value = typeof raw === 'string' ? raw.trim() : ''
  if (value === '') return { kind: 'none', origin: '', http: false }
  let parsed
  try {
    parsed = new URL(value)
  } catch {
    return { kind: 'invalid', origin: '', http: /^http:\/\//i.test(value) }
  }
  const protocol = parsed.protocol.toLowerCase()
  if (!['http:', 'https:'].includes(protocol) || parsed.username || parsed.password || parsed.search || parsed.hash) {
    return { kind: 'invalid', origin: '', http: protocol === 'http:' }
  }
  const http = protocol === 'http:'
  const scheme = http ? 'http' : 'https'
  const port = parsed.port ? Number(parsed.port) : (http ? 80 : 443)
  if (!Number.isInteger(port) || port < 1 || port > 65535) {
    return { kind: 'invalid', origin: '', http }
  }
  let host = parsed.hostname.toLowerCase()
  if (host.startsWith('[') && host.endsWith(']')) {
    const canonical = canonicalIpv6(host.slice(1, -1))
    if (!canonical) return { kind: 'invalid', origin: '', http }
    const first = parseInt(canonical.split(':')[0] || '0', 16)
    if ((first & 0xfe00) === 0xfc00) {
      return { kind: 'lan', origin: `${scheme}://[${canonical}]:${port}`, http }
    }
    if (canonical === '::1') {
      return { kind: 'loopback', origin: `${scheme}://[::1]:${port}`, http }
    }
    return { kind: 'public', origin: `${scheme}://[${canonical}]:${port}`, http }
  }
  const octets = host.split('.')
  const isIpv4 = octets.length === 4 && octets.every((part) => (
    /^\d{1,3}$/.test(part) && Number(part) <= 255 && String(Number(part)) === part
  ))
  if (isIpv4) {
    const numbers = octets.map(Number)
    const isRfc1918 = numbers[0] === 10
      || (numbers[0] === 172 && numbers[1] >= 16 && numbers[1] <= 31)
      || (numbers[0] === 192 && numbers[1] === 168)
    const isLoopback = numbers[0] === 127
    return {
      kind: isRfc1918 ? 'lan' : (isLoopback ? 'loopback' : 'public'),
      origin: `${scheme}://${host}:${port}`,
      http
    }
  }
  if (/^[0-9.]+$/.test(host)) return { kind: 'invalid', origin: '', http }
  return { kind: 'public', origin: `${scheme}://${host}:${port}`, http }
}

const originInfo = computed(() => parseOriginInput(addProviderForm.url))
const lanConfirmationOrigin = computed(() => (originInfo.value.kind === 'lan' ? originInfo.value.origin : ''))
const addProviderUsesHttp = computed(() => originInfo.value.http && originInfo.value.kind !== 'none')
const addDisabled = computed(() => (
  adding.value || (lanConfirmationOrigin.value !== '' && !lanConfirmed.value)
))

watch(() => addProviderForm.url, () => {
  lanConfirmed.value = false
  providerError.value = ''
})

function resetAddForm() {
  addProviderForm.url = ''
  addProviderForm.label = ''
  lanConfirmed.value = false
}

async function openAddProvider() {
  providerError.value = ''
  providerMessage.value = ''
  addFormOpen.value = true
  await nextTick()
  addUrlRef.value?.focus()
}

async function cancelAddProvider() {
  if (adding.value) return
  resetAddForm()
  providerError.value = ''
  addFormOpen.value = false
  await nextTick()
  addToggleRef.value?.focus()
}

function requestClose() {
  if (adding.value || removing.value) return
  emit('close')
}

async function loadProviders() {
  loading.value = true
  loadError.value = ''
  try {
    const data = (await api.aiSettings()).data || {}
    providers.value = cloneProviders(data.providers)
    emit('synced', cloneProviders(providers.value))
    loadError.value = ''
  } catch (exception) {
    loadError.value = exception?.message || 'Could not load shared model providers.'
  } finally {
    loading.value = false
  }
  if (loadError.value) {
    await nextTick()
    loadErrorRef.value?.focus()
  }
}

async function focusAddError() {
  await nextTick()
  addErrorRef.value?.focus()
}

async function focusRemovalError() {
  await nextTick()
  removalErrorRef.value?.focus()
}

async function addProvider() {
  if (adding.value) return
  providerError.value = ''
  providerMessage.value = ''
  const url = addProviderForm.url.trim()
  if (url === '') {
    providerError.value = 'Provider URL is required.'
    await focusAddError()
    return
  }
  if (lanConfirmationOrigin.value && !lanConfirmed.value) {
    providerError.value = `Confirm the exact LAN origin ${lanConfirmationOrigin.value} before adding.`
    await focusAddError()
    return
  }
  const payload = { url }
  const label = addProviderForm.label.trim()
  if (label !== '') payload.label = label
  if (lanConfirmationOrigin.value) payload.confirm_lan_origin = lanConfirmationOrigin.value
  adding.value = true
  try {
    const provider = (await api.createAiProvider(payload)).data?.provider
    if (!provider || typeof provider.id !== 'string' || typeof provider.url !== 'string') {
      throw new Error('The provider response was invalid.')
    }
    providers.value = [...providers.value.filter((entry) => entry.id !== provider.id), { ...provider }]
    emit('synced', cloneProviders(providers.value))
    emit('created', { ...provider })
    resetAddForm()
    addFormOpen.value = false
    providerMessage.value = `Added "${provider.label}" and selected it in AI settings.`
    await nextTick()
    addToggleRef.value?.focus()
  } catch (exception) {
    providerError.value = exception?.message || 'Could not add provider.'
    await focusAddError()
  } finally {
    adding.value = false
  }
}

function askRemoveProvider(provider) {
  removalError.value = ''
  removingProviderId.value = provider?.id || ''
}

function cancelRemoveProvider() {
  removalError.value = ''
  removingProviderId.value = ''
}

async function removeProvider(provider) {
  if (removing.value || !provider?.id) return
  removing.value = true
  removalError.value = ''
  providerMessage.value = ''
  try {
    await api.deleteAiProvider(provider.id)
    providers.value = providers.value.filter((entry) => entry.id !== provider.id)
    emit('synced', cloneProviders(providers.value))
    emit('removed', { ...provider })
    removingProviderId.value = ''
    providerMessage.value = `Removed "${provider.label}" and its managed approval.`
  } catch (exception) {
    removalError.value = exception?.message || 'Could not remove provider.'
    await focusRemovalError()
  } finally {
    removing.value = false
  }
}

function focusableElements() {
  const root = dialogRef.value
  if (!root) return []
  return [...root.querySelectorAll(
    'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'
  )].filter((element) => !element.hasAttribute('hidden'))
}

function trapFocus(event) {
  if (event.key !== 'Tab') return
  const items = focusableElements()
  if (items.length === 0) {
    event.preventDefault()
    dialogRef.value?.focus()
    return
  }
  const first = items[0]
  const last = items[items.length - 1]
  const activeIndex = items.indexOf(document.activeElement)
  if (activeIndex === -1) {
    event.preventDefault()
    ;(event.shiftKey ? last : first).focus()
    return
  }
  if (event.shiftKey && activeIndex === 0) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && activeIndex === items.length - 1) {
    event.preventDefault()
    first.focus()
  }
}

onMounted(async () => {
  previouslyFocused = document.activeElement
  providers.value = cloneProviders(props.initialProviders)
  await nextTick()
  headingRef.value?.focus()
  await loadProviders()
})

onBeforeUnmount(() => {
  if (previouslyFocused && typeof previouslyFocused.focus === 'function'
    && document.contains(previouslyFocused)
  ) {
    previouslyFocused.focus()
  }
})
</script>
