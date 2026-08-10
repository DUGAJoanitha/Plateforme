<template>
  <div class="space-y-6">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <StatCard icon="TrendingUp" :value="`${data.global_realisation_rate}%`" label="Taux de réalisation global" />
      <StatCard icon="AlertTriangle" :value="data.data_quality_alerts.length" label="Alertes qualité données" badge-class="badge-warning" />
      <StatCard icon="BarChart3" :value="data.kpi_comparison.length" label="Projets suivis" />
      <StatCard icon="ShieldAlert" :value="`${data.at_risk_projects_rate}%`" label="Taux de projets à risque" badge-class="badge-error" />
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <GaugeWidget
        title="Taux de réalisation moyen des KPI"
        :value="data.global_realisation_rate"
        :thresholds="[{ upTo: 50, color: '#ba1a1a' }, { upTo: 70, color: '#c9963a' }, { upTo: Infinity, color: '#2e7d32' }]"
      />
      <LineChartWidget
        title="Évolution du taux de réalisation moyen"
        subtitle="12 derniers mois"
        :labels="realisationTrendLabels"
        :data="realisationTrendData"
        unit="%"
      />
      <BarChartWidget
        title="Projets par niveau de risque"
        subtitle="Risque le plus sévère encore actif par projet"
        :labels="['Faible', 'Moyen', 'Élevé', 'Critique']"
        :datasets="[{ label: 'Projets', data: riskLevelCounts, color: ['#2e7d32', '#c9963a', '#e08a3c', '#ba1a1a'] }]"
      />
      <ComboChartWidget
        title="Activités terminées vs taux de retard cumulé"
        subtitle="12 derniers mois"
        :labels="activitiesTrendLabels"
        bar-label="Activités terminées"
        :bar-data="activitiesTrendCompleted"
        bar-color="#16215a"
        line-label="Taux de retard cumulé"
        :line-data="activitiesTrendOverdueRate"
        line-color="#4a8fa8"
        line-unit="%"
      />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Comparatif KPI par projet</h2>
        <KpiPerformanceList
          :items="data.kpi_comparison.map(p => ({ project_id: p.project_id, project_name: p.project_name, performance: p.avg_performance || 0 }))"
          empty-text="Aucun KPI enregistré."
        />
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Classement des projets</h2>
        <div v-if="!data.project_ranking.length" class="text-xs" style="color:#8a9099">Aucune donnée disponible.</div>
        <div v-else class="space-y-2">
          <div v-for="(p, i) in data.project_ranking" :key="p.project_id" class="flex items-center justify-between text-xs p-2 rounded-lg" style="background:#ffffff">
            <span style="color:#8a9099">#{{ i + 1 }} {{ p.project_name }}</span>
            <span class="font-mono-label font-bold" style="color:#16215a">{{ p.avg_performance ?? '—' }}%</span>
          </div>
        </div>
      </div>
    </div>

    <!-- Gantt multi-projets — complémentaire au Gantt par projet (page projet) -->
    <div class="card">
      <div class="flex items-center justify-between mb-4">
        <h2 class="font-display font-medium text-sm" style="color:#16215a">Planning des activités (tous projets)</h2>
        <span class="text-[10px]" style="color:#8a9099">Activités en cours ou à échéance sous 60 jours</span>
      </div>
      <div v-if="loadingGantt" class="text-xs" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!ganttGroups.length" class="text-xs" style="color:#8a9099">Aucune activité à afficher.</div>
      <GanttChart v-else :groups="ganttGroups" clickable @activity-click="goToProject" />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <div class="lg:col-span-2 card">
        <div class="flex items-center gap-2 mb-4">
          <LucideIcon name="Map" class="w-4 h-4" style="color:#16215a" />
          <h2 class="font-display font-medium text-sm" style="color:#16215a">Couverture géographique</h2>
        </div>
        <ClientOnly>
          <FieldMap :points="data.geo_coverage.map(p => ({ lat: p.lat, lng: p.lng }))" />
        </ClientOnly>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Alertes qualité terrain</h2>
        <div v-if="!data.data_quality_alerts.length" class="text-xs" style="color:#8a9099">Aucune anomalie détectée.</div>
        <div v-else class="space-y-2">
          <div v-for="a in data.data_quality_alerts" :key="a.id" class="p-3 rounded-lg" style="background:rgba(186,26,26,0.06);border:1px solid rgba(186,26,26,0.2)">
            <p class="text-xs font-semibold" style="color:#93000a">Soumission #{{ a.id }}</p>
            <p class="text-xs mt-0.5" style="color:#8a9099">{{ new Date(a.created_at).toLocaleDateString('fr-FR') }}</p>
          </div>
        </div>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <div class="lg:col-span-2 card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Accès rapide</h2>
        <div class="flex flex-wrap gap-2">
          <NuxtLink to="/kpis" class="btn-secondary">Module KPI</NuxtLink>
          <NuxtLink to="/reports" class="btn-secondary">Générer un rapport</NuxtLink>
          <NuxtLink to="/field" class="btn-secondary">Cartographie</NuxtLink>
        </div>
      </div>

      <AiInsightsPanel :risk-scores="data.ai_insights.risk_scores" :recommendations="data.ai_insights.recommendations" />
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import GaugeWidget from '~/components/widgets/GaugeWidget.vue'
import LineChartWidget from '~/components/widgets/LineChartWidget.vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import ComboChartWidget from '~/components/widgets/ComboChartWidget.vue'

const props = defineProps({
  data: { type: Object, required: true },
})

const formatMonth = (ym) => new Date(`${ym}-01`).toLocaleDateString('fr-FR', { month: 'short', year: '2-digit' })

const realisationTrendLabels = computed(() => (props.data.realisation_rate_trend || []).map((t) => formatMonth(t.month)))
const realisationTrendData = computed(() => (props.data.realisation_rate_trend || []).map((t) => t.avg_realisation_rate))

const riskLevelCounts = computed(() => {
  const levels = props.data.projects_by_risk_level || {}
  return [levels.LOW || 0, levels.MEDIUM || 0, levels.HIGH || 0, levels.CRITICAL || 0]
})

const activitiesTrendLabels = computed(() => (props.data.activities_trend || []).map((t) => formatMonth(t.month)))
const activitiesTrendCompleted = computed(() => (props.data.activities_trend || []).map((t) => t.completed_count))
const activitiesTrendOverdueRate = computed(() => (props.data.activities_trend || []).map((t) => t.cumulative_overdue_rate))

// Self-fetched rather than passed down from dashboard.vue's `data` prop: the
// main dashboard payload (KPIs/ranking/geo) stays fast and lightweight,
// while this dedicated endpoint (potentially many activities across every
// project) loads independently with its own loading state.
const router = useRouter()
const ganttActivities = ref([])
const loadingGantt = ref(true)

const ganttGroups = computed(() => {
  const byProject = new Map()
  for (const activity of ganttActivities.value) {
    if (!byProject.has(activity.project_id)) {
      byProject.set(activity.project_id, { id: activity.project_id, label: activity.project_name, activities: [] })
    }
    byProject.get(activity.project_id).activities.push(activity)
  }
  return Array.from(byProject.values())
})

const goToProject = (activity) => {
  router.push(`/projects/${activity.project_id}`)
}

onMounted(async () => {
  try {
    const res = await apiFetch('/v1/dashboard/se-manager/gantt')
    ganttActivities.value = res.data || []
  } catch {
    ganttActivities.value = []
  } finally {
    loadingGantt.value = false
  }
})
</script>
