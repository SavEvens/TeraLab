<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <div :class="['app-shell', { bare }]">
    <header v-if="!bare" class="topbar">
      <button
        ref="navToggle"
        class="nav-toggle"
        type="button"
        :aria-expanded="navOpen"
        aria-controls="primary-nav"
        :aria-label="navOpen ? 'Close navigation' : 'Open navigation'"
        @click="toggleNav"
      >
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" /></svg>
      </button>
      <router-link to="/labs" class="brand">TeraLab</router-link>
      <div class="spacer"></div>
      <router-link v-if="session.user" to="/ai-settings" class="topbar-link" aria-label="AI and MCP settings">
        AI &amp; MCP
      </router-link>
      <span v-if="session.user" class="user">{{ session.user.username }} · {{ session.user.role }}</span>
      <button v-if="session.user" class="ghost icon" title="Log out" aria-label="Log out" @click="doLogout">⏻</button>
    </header>

    <div v-if="!bare" class="shell-body">
      <nav id="primary-nav" ref="primaryNav" class="rail" :class="{ 'rail-open': navOpen }" aria-label="Primary">
        <router-link to="/labs" class="rail-link">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h10M4 17h7"/><circle cx="18" cy="12" r="2"/><circle cx="14" cy="17" r="2"/></svg>
          <span>Labs</span>
        </router-link>
        <router-link to="/appliances" class="rail-link">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="7" height="7" rx="1"/><rect x="13" y="4" width="7" height="7" rx="1"/><rect x="4" y="13" width="7" height="7" rx="1"/><rect x="13" y="13" width="7" height="7" rx="1"/></svg>
          <span>Appliances</span>
        </router-link>
        <router-link to="/system" class="rail-link">
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/></svg>
          <span>System</span>
        </router-link>
        <div class="rail-footer">
          <span class="rail-footer-status">
            <span class="dot" aria-hidden="true"></span><span class="rail-footer-label">System online</span>
          </span>
          <span class="rail-footer-version"><span class="rail-footer-product">TeraLab </span>v{{ version }}</span>
        </div>
      </nav>
      <div v-if="navOpen" class="nav-scrim" aria-hidden="true" @click="closeNav({ restoreFocus: true })"></div>
      <main class="app-main">
        <router-view />
      </main>
    </div>

    <main v-else class="app-main is-bare">
      <router-view />
    </main>

    <ConsoleDock />
    <ToastHost />
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { session, logout, clearSession, refreshCsrfToken } from './stores/session'
import { api, setCsrfRefreshHandler, setUnauthorizedHandler } from './api'
import { closeAllCaptures } from './stores/captures'
import { discardDesktopLaunch } from './desktopCapture'
import ConsoleDock from './components/ConsoleDock.vue'
import ToastHost from './components/ToastHost.vue'

const router = useRouter()
const route = useRoute()
const version = ref('1.7-dev')
const bare = computed(() => ['login', 'setup', 'editor'].includes(String(route.name)))
// The rail becomes a drawer below 820px. Only one drawer state exists in the
// shell; every close path goes through closeNav so ARIA state and focus stay
// in sync with what is on screen.
const navOpen = ref(false)
const navToggle = ref(null)
const primaryNav = ref(null)

function openNav() {
  if (navOpen.value) return
  navOpen.value = true
  nextTick(() => primaryNav.value?.querySelector('.rail-link')?.focus())
}

function closeNav({ restoreFocus = false } = {}) {
  if (!navOpen.value) return
  navOpen.value = false
  if (restoreFocus) nextTick(() => navToggle.value?.focus())
}

function toggleNav() {
  if (navOpen.value) closeNav({ restoreFocus: true })
  else openNav()
}

// A route change closes the drawer; move focus back to the toggle so it never
// stays on a link that has just become invisible.
watch(() => route.fullPath, () => closeNav({ restoreFocus: true }))

function onGlobalKeydown(event) {
  if (event.key === 'Escape' && navOpen.value) {
    event.preventDefault()
    closeNav({ restoreFocus: true })
  }
}

async function doLogout() {
  try {
    await logout()
  } finally {
    // Sensitive capture state is memory-only: close every browser socket and
    // forget not-yet-submitted desktop launch material on any logout result.
    closeAllCaptures()
    discardDesktopLaunch()
  }
  router.push({ name: 'login' })
}

let recoveringSession = false

// One navigation for a burst of simultaneous 401s. The public entry points are
// excluded so a failed login cannot trigger a recovery redirect, and the login
// route is skipped so a late 401 cannot loop.
function handleUnauthorized() {
  if (recoveringSession) return
  const current = router.currentRoute.value
  if (!current || ['login', 'guest', 'setup'].includes(String(current.name))) return
  const next = current.fullPath
  recoveringSession = true
  clearSession()
  closeAllCaptures()
  discardDesktopLaunch()
  Promise.resolve(router.replace({ name: 'login', query: { next } }))
    .finally(() => { recoveringSession = false })
}

onMounted(async () => {
  setCsrfRefreshHandler(refreshCsrfToken)
  setUnauthorizedHandler(handleUnauthorized)
  window.addEventListener('keydown', onGlobalKeydown)
  try {
    version.value = (await api.health()).version || version.value
  } catch {}
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onGlobalKeydown)
  setCsrfRefreshHandler(null)
  setUnauthorizedHandler(null)
})
</script>
