<template>
  <div class="space-y-6">
    <div class="grid grid-cols-2 lg:grid-cols-3 gap-4">
      <StatCard icon="Folder" :value="data.projects.length" label="Projets financés" />
      <StatCard icon="TrendingUp" :value="`${avgProgress}%`" label="Avancement global moyen" />
      <StatCard icon="FileText" :value="data.reports.length" label="Rapports disponibles" />
    </div>

    <div class="card">
      <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Vue synthétique des projets</h2>
      <div v-if="!data.projects.length" class="text-xs" style="color:#8a9099">Aucun projet.</div>
      <div v-else class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div v-for="p in data.projects" :key="p.id" class="p-4 rounded-lg" style="background:#ffffff;border:1px solid #e7e8ea">
          <div class="flex items-center justify-between gap-2 mb-2">
            <p class="text-sm font-semibold truncate min-w-0" style="color:#16215a">{{ p.name }}</p>
            <span class="font-mono-label text-xs font-bold flex-shrink-0" style="color:#16215a">{{ p.progress }}%</span>
          </div>
          <div class="progress-track h-1.5 mb-3">
            <div class="progress-fill h-1.5" :style="`width:${p.progress}%`"></div>
          </div>
          <p class="text-xs mb-3" style="color:#8a9099">{{ p.narrative }}</p>
          <div class="flex items-center gap-4 text-xs" style="color:#8a9099">
            <span v-if="p.kpi_achievement_rate !== null">KPI atteints : <strong style="color:#4a8fa8">{{ p.kpi_achievement_rate }}%</strong></span>
            <span>Taux de consommation budget : <strong style="color:#8a9099">{{ p.budget_consumption_rate }}%</strong></span>
          </div>
        </div>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <div class="flex items-center gap-2 mb-4">
          <LucideIcon name="Map" class="w-4 h-4" style="color:#16215a" />
          <h2 class="font-display font-medium text-sm" style="color:#16215a">Carte d'impact (zones couvertes)</h2>
        </div>
        <div v-if="!data.projects.length" class="text-xs" style="color:#8a9099">Aucune donnée.</div>
        <div v-else class="space-y-2">
          <div v-for="p in data.projects" :key="p.id" class="flex items-center justify-between text-xs">
            <span style="color:#8a9099">{{ p.name }}</span>
            <span class="font-mono-label" style="color:#8a9099">{{ p.field_data_points_collected }} points de collecte</span>
          </div>
        </div>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Rapports téléchargeables</h2>
        <div v-if="!data.reports.length" class="text-xs" style="color:#8a9099">Aucun rapport disponible.</div>
        <div v-else class="space-y-2">
          <button
            v-for="r in data.reports"
            :key="r.id"
            type="button"
            class="flex items-center justify-between p-3 rounded-lg hover:bg-brand-tinted transition-colors w-full text-left"
            style="background:#ffffff"
            @click="download(r)"
          >
            <span class="text-xs font-semibold truncate min-w-0" style="color:#8a9099">{{ r.title }}</span>
            <LucideIcon name="FileText" class="w-3.5 h-3.5 flex-shrink-0" style="color:#16215a" />
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  data: { type: Object, required: true },
})

const avgProgress = computed(() => {
  if (!props.data.projects.length) return 0
  return Math.round(props.data.projects.reduce((sum, p) => sum + p.progress, 0) / props.data.projects.length)
})

const download = async (report) => {
  const config = useRuntimeConfig()
  const token = useCookie('auth_token')
  const res = await fetch(`${config.public.apiBase}/v1/reports/${report.id}/download`, {
    headers: { Authorization: `Bearer ${token.value}` },
  })
  if (!res.ok) return
  const blob = await res.blob()
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = report.title || 'rapport'
  a.click()
  URL.revokeObjectURL(url)
}
</script>
