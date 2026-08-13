<template>
  <span
    class="inline-flex items-center gap-1.5 font-mono-label text-[10px] font-semibold uppercase tracking-wide px-2 py-0.5 rounded-full"
    :style="`background:${style.bg};color:${style.color}`"
    :title="`Niveau de risque : ${Math.round(riskScore)}/100`"
  >
    <span class="w-1.5 h-1.5 rounded-full" :style="`background:${style.color}`"></span>
    {{ label }}
  </span>
</template>

<script setup>
import { computed } from 'vue'

/**
 * Plan §3.4 — indicateur visuel de santé d'un projet à partir du risk_score.
 * 3 seuils (défaut vert < 33, orange 33-66, rouge > 66), intégré en
 * complément du badge de statut (jamais en remplacement — non-régression
 * visuelle). Aucun backend impliqué : le risk_score est déjà exposé.
 */
const props = defineProps({
  riskScore: { type: [Number, String], default: 0 },
  thresholds: {
    type: Object,
    default: () => ({ low: 33, high: 66 }),
  },
})

const score = computed(() => Math.max(0, Math.min(100, Number(props.riskScore) || 0)))

const style = computed(() => {
  if (score.value < props.thresholds.low) {
    return { label: 'Bon état', bg: 'rgba(46,125,50,0.12)', color: '#2e7d32' }
  }
  if (score.value <= props.thresholds.high) {
    return { label: 'Surveillance', bg: 'rgba(116,83,0,0.12)', color: '#745300' }
  }
  return { label: 'À risque', bg: 'rgba(186,26,26,0.1)', color: '#ba1a1a' }
})

const label = computed(() => style.value.label)
</script>
