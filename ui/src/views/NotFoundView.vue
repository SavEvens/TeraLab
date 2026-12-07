<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->
<template>
  <section class="not-found" role="alert">
    <div class="not-found-card">
      <p class="not-found-code">404</p>
      <h1>Page not found</h1>
      <p>This page does not exist. The address may be mistyped or the page may have moved.</p>
      <router-link to="/labs" class="not-found-link">← Back to Labs</router-link>
    </div>
  </section>
</template>

<script setup>
</script>

<style scoped>
.not-found {
  display: grid;
  place-content: center;
  min-height: 60vh;
  padding: 24px;
  text-align: center;
}

.not-found-card {
  max-width: 34rem;
}

.not-found-code {
  margin: 0;
  color: var(--magenta, #ff3ec8);
  font: 700 3rem/1 var(--mono, monospace);
  letter-spacing: 0.1em;
}

.not-found-link {
  display: inline-block;
  margin-top: 12px;
}
</style>
