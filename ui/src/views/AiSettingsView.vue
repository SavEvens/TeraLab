<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <section class="ai-settings-view">
    <div class="page-head">
      <h1>AI &amp; MCP</h1>
      <div class="spacer"></div>
      <router-link to="/labs" class="ed-back">← Labs</router-link>
    </div>
    <p class="hint">
      Configure the read-only editor assistant's MCP server and administrator-approved model endpoint.
    </p>
    <AiSettingsPanel />
  </section>
</template>

<script setup>
import AiSettingsPanel from '../components/AiSettingsPanel.vue'
</script>
