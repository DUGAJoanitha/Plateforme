<template>
  <div />
</template>

<script setup>
// This page was a leftover static/mocked design import (hardcoded percentages,
// fake sidebar, fake logs — never wired to any API, never linked from the app's
// navigation). It duplicated what /kpis.vue (real CRUD + measures) and the
// SE-manager dashboard (real cross-project KPI comparison) already cover, so
// rather than rebuild a third fake-turned-real page, it now redirects to the
// real one.
definePageMeta({ layout: false })

await navigateTo('/kpis', { replace: true })
</script>
