<template>
  <div class="card">
    <div class="flex items-center justify-between gap-4 flex-wrap">
      <div class="flex items-center gap-4">
        <div
          class="w-16 h-16 rounded-full flex items-center justify-center font-mono-label font-bold text-lg flex-shrink-0"
          :style="`background:${style.bg};color:${style.color}`"
        >
          {{ Math.round(healthScore) }}
        </div>
        <div>
          <p class="text-[10px] font-semibold uppercase tracking-wide" style="color:#8a9099">Score de santé du projet</p>
          <p class="text-sm font-bold" :style="`color:${style.color}`">{{ style.label }} — {{ Math.round(healthScore) }}/100</p>
          <p class="text-xs mt-0.5" style="color:#8a9099">Recalculé chaque nuit à partir des retards, du budget, des KPI et des risques actifs.</p>
        </div>
      </div>
      <button class="text-xs font-semibold hover:underline" style="color:#16215a" @click="expanded = !expanded">
        {{ expanded ? 'Masquer le détail' : 'Voir le détail' }}
      </button>
    </div>

    <div v-if="expanded" class="mt-4 pt-4" style="border-top:1px solid #e7e8ea">
      <p v-if="loading" class="text-xs" style="color:#8a9099">Chargement...</p>
      <p v-else-if="!factors.length" class="text-xs" style="color:#8a9099">Aucun facteur de risque actif détecté — c'est ce qui explique un bon score.</p>
      <div v-else class="space-y-2">
        <div v-for="(f, i) in factors" :key="i" class="flex items-start gap-2 text-xs">
          <span class="badge text-[10px] flex-shrink-0" :class="severityBadge(f.severity)">{{ f.severity }}</span>
          <span style="color:#16215a">{{ f.description }}</span>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
/**
 * A8 — "Score de santé du projet" : présentation inversée du risk_score déjà
 * calculé côté backend (100 - risk_score, pour que 82/100 se lise comme
 * "bonne santé"). Volontairement le MÊME score que la jauge de risques.vue,
 * pas un second calcul indépendant — deux nombres qui se contredisent
 * ("le score de risque dit 40, le score de santé dit 75") serait pire que
 * n'en avoir qu'un seul bien présenté.
 */
import { ref, computed, watch } from 'vue'

const props = defineProps({
  projectId: { type: [Number, String], required: true },
  riskScore: { type: [Number, String], default: 0 },
})

const healthScore = computed(() => 100 - Math.max(0, Math.min(100, Number(props.riskScore) || 0)))

const style = computed(() => {
  const s = healthScore.value
  if (s >= 67) return { label: 'Bon état', bg: 'rgba(46,125,50,0.12)', color: '#2e7d32' }
  if (s >= 34) return { label: 'Surveillance', bg: 'rgba(116,83,0,0.12)', color: '#745300' }
  return { label: 'À risque', bg: 'rgba(186,26,26,0.1)', color: '#ba1a1a' }
})

const severityBadge = (severity) => ({
  CRITICAL: 'badge-error',
  HIGH: 'badge-warning',
  MEDIUM: 'badge-brand',
}[severity] || 'badge-neutral')

const expanded = ref(false)
const loading = ref(false)
const factors = ref([])
const loadedForProject = ref(null)

const loadFactors = async () => {
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${props.projectId}/risks/score-history`)
    const rows = res.data || []
    factors.value = rows.length ? (rows[rows.length - 1].factors || []) : []
    loadedForProject.value = props.projectId
  } catch {
    factors.value = []
  } finally {
    loading.value = false
  }
}

watch(expanded, (open) => {
  if (open && loadedForProject.value !== props.projectId) loadFactors()
})
</script>
