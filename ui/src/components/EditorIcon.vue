<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <svg
    class="editor-icon"
    :class="`editor-icon-${name}`"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.8"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
    focusable="false"
  >
    <template v-if="name === 'arrow-left'">
      <path d="M15 5 8 12l7 7" />
    </template>
    <template v-else-if="name === 'undo'">
      <path d="M9 7 4 12l5 5" />
      <path d="M4 12h9a5 5 0 0 1 5 5v1" />
    </template>
    <template v-else-if="name === 'redo'">
      <path d="m15 7 5 5-5 5" />
      <path d="M20 12h-9a5 5 0 0 0-5 5v1" />
    </template>
    <template v-else-if="name === 'play'">
      <path d="M7 5.5 18 12 7 18.5z" />
    </template>
    <template v-else-if="name === 'stop'">
      <rect x="6" y="6" width="12" height="12" rx="1.2" />
    </template>
    <template v-else-if="name === 'lab'">
      <path d="M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.8 3h10.4a2 2 0 0 0 1.8-3l-5-9V3" />
      <path d="M8 15h8" />
    </template>
    <template v-else-if="name === 'view'">
      <rect x="3" y="4" width="18" height="16" rx="2" />
      <path d="M3 9h18M9 9v11" />
    </template>
    <template v-else-if="name === 'chevron-down'">
      <path d="m6 9 6 6 6-6" />
    </template>
    <template v-else-if="name === 'chevron-right'">
      <path d="m9 6 6 6-6 6" />
    </template>
    <template v-else-if="name === 'check'">
      <path d="m5 12 4 4L19 6" />
    </template>
    <template v-else-if="name === 'node'">
      <rect x="4" y="5" width="16" height="12" rx="2" />
      <path d="M9 21h6M12 17v4" />
    </template>
    <template v-else-if="name === 'link'">
      <path d="M10 14a4 4 0 0 0 5.7 0l2.6-2.6a4 4 0 0 0-5.7-5.7l-1.2 1.2" />
      <path d="M14 10a4 4 0 0 0-5.7 0l-2.6 2.6a4 4 0 0 0 5.7 5.7l1.2-1.2" />
    </template>
    <template v-else-if="name === 'network'">
      <rect x="3" y="10" width="18" height="7" rx="1.2" />
      <path d="M7 17v3M12 17v3M17 17v3M7 10V7h3v3M14 10V7h3v3" />
    </template>
    <template v-else-if="name === 'text'">
      <path d="M5 6h14M12 6v13M8 19h8" />
    </template>
    <template v-else-if="name === 'image'">
      <rect x="3" y="5" width="18" height="14" rx="2" />
      <circle cx="8.5" cy="10" r="1.4" />
      <path d="m21 16-5-5-7 7" />
    </template>
    <template v-else-if="name === 'close'">
      <path d="m6 6 12 12M18 6 6 18" />
    </template>
    <template v-else-if="name === 'fit'">
      <path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" />
    </template>
    <template v-else-if="name === 'zoom-in'">
      <circle cx="11" cy="11" r="6" />
      <path d="m20 20-4.2-4.2M8 11h6M11 8v6" />
    </template>
    <template v-else-if="name === 'zoom-out'">
      <circle cx="11" cy="11" r="6" />
      <path d="m20 20-4.2-4.2M8 11h6" />
    </template>
    <template v-else-if="name === 'lock'">
      <rect x="5" y="10" width="14" height="10" rx="2" />
      <path d="M8 10V7a4 4 0 0 1 8 0v3" />
    </template>
    <template v-else-if="name === 'unlock'">
      <rect x="5" y="10" width="14" height="10" rx="2" />
      <path d="M8 10V7a4 4 0 0 1 7-2.6" />
    </template>
    <template v-else-if="name === 'save'">
      <path d="M5 4h11l3 3v13H5z" />
      <path d="M8 4v6h8V4M8 20v-5h8v5" />
    </template>
    <template v-else-if="name === 'snapshots'">
      <path d="M4 8h3l2-2h6l2 2h3v11H4z" />
      <circle cx="12" cy="13" r="3" />
    </template>
    <template v-else-if="name === 'code'">
      <path d="m9 8-4 4 4 4M15 8l4 4-4 4" />
    </template>
    <template v-else-if="name === 'folder'">
      <path d="M4 6h6l2 2h8v10H4z" />
    </template>
    <template v-else-if="name === 'upload'">
      <path d="M12 16V5M8 9l4-4 4 4M5 19h14" />
    </template>
    <template v-else-if="name === 'info'">
      <circle cx="12" cy="12" r="9" />
      <path d="M12 11v6M12 7.5v.5" />
    </template>
    <template v-else-if="name === 'trash'">
      <path d="M5 7h14M9 7V4h6v3M7 7l1 13h8l1-13M10 11v6M14 11v6" />
    </template>
    <template v-else-if="name === 'inspector'">
      <rect x="4" y="4" width="16" height="16" rx="2" />
      <path d="M14 4v16" />
    </template>
    <template v-else-if="name === 'presentation'">
      <rect x="3" y="5" width="18" height="11" rx="1.2" />
      <path d="M8 20h8M12 16v4" />
    </template>
    <template v-else-if="name === 'terminal'">
      <rect x="3" y="4" width="18" height="16" rx="2" />
      <path d="m7 9 3 3-3 3M13 15h4" />
    </template>
    <template v-else-if="name === 'monitor'">
      <rect x="3" y="4" width="18" height="12" rx="2" />
      <path d="M9 20h6M12 16v4" />
    </template>
    <template v-else-if="name === 'capture'">
      <path d="M3 12h4l2-4 4 8 2-4h6" />
    </template>
    <template v-else-if="name === 'duplicate'">
      <rect x="8" y="8" width="12" height="12" rx="1.5" />
      <path d="M16 8V4H4v12h4" />
    </template>
    <template v-else-if="name === 'edit'">
      <path d="M4 20h4L19 9l-4-4L4 16zM13 7l4 4" />
    </template>
    <template v-else-if="name === 'grid'">
      <rect x="4" y="4" width="6" height="6" rx="1" />
      <rect x="14" y="4" width="6" height="6" rx="1" />
      <rect x="4" y="14" width="6" height="6" rx="1" />
      <rect x="14" y="14" width="6" height="6" rx="1" />
    </template>
    <template v-else-if="name === 'snap'">
      <path d="M6 4v8a6 6 0 0 0 12 0V4h-4v8a2 2 0 0 1-4 0V4z" />
    </template>
    <template v-else-if="name === 'map'">
      <rect x="3" y="4" width="18" height="16" rx="2" />
      <path d="M9 4v16M15 4v16M3 10h18M3 14h18" />
    </template>
    <template v-else-if="name === 'ai'">
      <path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M18.4 5.6l-2.1 2.1M7.7 16.3l-2.1 2.1" />
      <circle cx="12" cy="12" r="3.2" />
    </template>
    <template v-else-if="name === 'collapse'">
      <path d="M15 6 9 12l6 6" />
    </template>
    <template v-else-if="name === 'attach'">
      <path d="M10 14a4 4 0 0 0 5.7 0l2.6-2.6a4 4 0 0 0-5.7-5.7l-1.2 1.2" />
      <path d="M14 10a4 4 0 0 0-5.7 0l-2.6 2.6a4 4 0 0 0 5.7 5.7l1.2-1.2M17 15v6M14 18h6" />
    </template>
    <template v-else-if="name === 'download'">
      <path d="M12 4v11M8 11l4 4 4-4M5 19h14" />
    </template>
    <template v-else-if="name === 'paste'">
      <rect x="6" y="5" width="12" height="15" rx="1.5" />
      <path d="M9 5V4h6v1M9 11h6M9 15h4" />
    </template>
    <template v-else-if="name === 'eye'">
      <path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6z" />
      <circle cx="12" cy="12" r="2.5" />
    </template>
    <template v-else>
      <circle cx="12" cy="12" r="8" />
    </template>
  </svg>
</template>

<script setup>
defineProps({ name: { type: String, default: '' } })
</script>

<style scoped>
.editor-icon {
  width: 16px;
  height: 16px;
  display: block;
  flex: 0 0 auto;
  pointer-events: none;
}
</style>
