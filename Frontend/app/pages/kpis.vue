<template>
  <div class="p-6 md:p-8 space-y-6">
    <!-- Header -->
    <div class="page-header">
      <div>
        <h1 class="page-title">KPIs</h1>
        <p class="page-subtitle">Indicateurs clés de performance — calculés automatiquement depuis les actions du projet (dépenses validées, activités terminées), sans saisie manuelle</p>
      </div>
    </div>

    <!-- Project selector -->
    <div class="flex items-center gap-3">
      <label class="text-xs font-semibold text-on-surface">Projet</label>
      <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="load">
        <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
      </select>
    </div>

    <!-- Chart widgets — scoped to the selected project only -->
    <div v-if="kpis.length" class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <GaugeWidget
        title="Taux de réalisation moyen des KPI"
        :value="avgKpiPerformance"
        :thresholds="[{ upTo: 50, color: '#ba1a1a' }, { upTo: 70, color: '#c9963a' }, { upTo: Infinity, color: '#2e7d32' }]"
      />
      <BarChartWidget
        title="KPI par statut"
        subtitle="Sur la bonne voie vs hors trajectoire (seuil ajusté au risque du projet)"
        :labels="['Sur la bonne voie', 'Hors trajectoire']"
        :datasets="[{ label: 'KPI', data: onTrackCounts, color: ['#2e7d32', '#ba1a1a'] }]"
      />
      <LineChartWidget
        title="Évolution d'un KPI"
        unit=""
        :labels="trendLabels"
        :data="trendData"
      >
        <template #header-action>
          <select v-model="trendKpiId" class="input-field w-auto" style="padding:2px 8px;font-size:11px" @change="loadTrend">
            <option v-for="kpi in kpis" :key="kpi.id" :value="kpi.id">{{ kpi.name }}</option>
          </select>
        </template>
      </LineChartWidget>
    </div>

    <!-- Performance & Impact (catégorie 3) — score composite (50% KPI +
         30% exécution des activités + 20% respect des échéances) et
         bénéficiaires atteints vs cible. -->
    <div v-if="kpis.length" class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <GaugeWidget
        title="Score d'impact du projet"
        subtitle="50% KPI + 30% activités + 20% échéances"
        :value="performanceKpis.impact_score || 0"
        :thresholds="[{ upTo: 50, color: '#ba1a1a' }, { upTo: 75, color: '#c9963a' }, { upTo: Infinity, color: '#2e7d32' }]"
      />
      <div class="card widget-card">
        <p class="font-display font-bold text-sm mb-1" style="color:#16215a">Bénéficiaires atteints vs cible</p>
        <p class="text-xs mb-3" style="color:#8a9099">Détecté via les KPI de type bénéficiaires ({{ performanceKpis.beneficiaries_kpi_count || 0 }} KPI)</p>
        <div v-if="!performanceKpis.beneficiaries_kpi_count" class="text-xs" style="color:#8a9099">Aucun KPI bénéficiaires pour ce projet.</div>
        <template v-else>
          <div class="flex items-end gap-4 mb-3">
            <p class="text-3xl font-bold font-display tabular-nums" style="color:#16215a">{{ Math.round(performanceKpis.beneficiaries_reached) }}</p>
            <p class="text-lg font-semibold font-display ml-auto" style="color:#8a9099">/ {{ Math.round(performanceKpis.beneficiaries_target) }}</p>
          </div>
          <div class="progress-track h-2.5">
            <div class="progress-fill h-2.5" :style="`width:${Math.min(performanceKpis.beneficiaries_rate || 0, 100)}%`"></div>
          </div>
          <p class="font-mono-label text-xs mt-1.5" style="color:#8a9099">{{ performanceKpis.beneficiaries_rate ?? 0 }}%</p>
        </template>
      </div>
      <div class="card widget-card">
        <p class="font-display font-bold text-sm mb-3" style="color:#16215a">Composantes du score d'impact</p>
        <div class="space-y-2.5">
          <div v-for="row in impactBreakdown" :key="row.label" class="flex items-center justify-between text-xs">
            <span style="color:#8a9099">{{ row.label }}</span>
            <span class="font-mono-label font-semibold" style="color:#16215a">{{ row.value }}%</span>
          </div>
        </div>
      </div>
    </div>

    <!-- KPI Gauges — no creation, no manual value entry: each KPI is fully
         automatic (see KPI::syncFromBudget()/syncFromActivities()), so
         there is nothing here to type into a form, only to read. -->
    <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!kpis.length" class="text-sm" style="color:#8a9099">
      Aucun KPI pour ce projet pour l'instant — ils apparaissent automatiquement dès la première ligne budgétaire ou la première activité créée.
    </div>
    <div v-else class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
      <div
        v-for="kpi in kpis"
        :id="`kpi-${kpi.id}`"
        :key="kpi.id"
        class="space-y-2"
        :style="highlightKpiId === kpi.id ? 'outline:2px solid #16215a;border-radius:20px' : ''"
      >
        <GaugeWidget
          :title="kpi.name"
          :subtitle="`${formatNumber(kpi.current_value)} / ${formatNumber(kpi.target_value)} ${kpi.unit}`"
          :value="kpi.performance"
        />
        <div class="flex items-center justify-between px-1">
          <span class="badge text-[10px]" :class="kpi.is_on_track ? 'badge-success' : 'badge-warning'">{{ kpi.is_on_track ? 'Sur la bonne voie' : 'À risque' }}</span>
          <button class="text-xs font-semibold" style="color:#4a8fa8" @click="openHistory(kpi)">Historique</button>
        </div>

        <!-- Tendance (sparkline) -->
        <div v-if="kpi.measures?.length >= 2" class="px-1">
          <div class="flex items-center justify-between mb-1">
            <span class="font-mono-label text-[10px] uppercase tracking-wider" style="color:#8a9099">Tendance</span>
            <span class="font-mono-label text-xs font-semibold" :style="`color:${trendColor(kpi)}`">{{ trendLabel(kpi) }}</span>
          </div>
          <svg class="w-full h-8" viewBox="0 0 100 32" preserveAspectRatio="none">
            <polyline
              :points="sparklinePoints(kpi.measures, 100, 32)"
              fill="none"
              :stroke="trendColor(kpi)"
              stroke-width="2.5"
              stroke-linecap="round"
              stroke-linejoin="round"
            />
          </svg>
        </div>

        <div class="px-1">
          <AIAssistantButton context-type="kpi" :context-id="kpi.id" label="Pourquoi ce résultat ?" />
        </div>
      </div>
    </div>

    <!-- History modal -->
    <div v-if="historyKpi" class="quick-modal-backdrop" @click="historyKpi = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-1" style="color:#16215a">Historique — {{ historyKpi.name }}</h3>
        <p class="text-xs mb-4" style="color:#8a9099">{{ historyMeasures.length }} mesure(s) enregistrée(s)</p>

        <div v-if="loadingHistory" class="text-xs" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!historyMeasures.length" class="text-xs" style="color:#8a9099">Aucune mesure enregistrée pour cet indicateur.</div>
        <template v-else>
          <LineChartWidget title="Valeurs mesurées" :labels="historyChartLabels" :data="historyChartData" :height="140" />
          <div class="space-y-1.5 mt-3" style="max-height:200px;overflow-y:auto">
            <div v-for="m in [...historyMeasures].reverse()" :key="m.id" class="flex items-center justify-between text-xs py-1.5" style="border-bottom:1px solid #e7e8ea">
              <span style="color:#8a9099">{{ formatDate(m.collected_at) }}</span>
              <span class="font-mono-label font-semibold" style="color:#16215a">{{ m.value }}</span>
              <span class="font-mono-label text-[10px]" :style="m.source === 'field_collection' ? 'color:#4a8fa8' : 'color:#8a9099'">
                {{ m.source === 'field_collection' ? 'Collecte terrain' : 'Manuel' }}
              </span>
            </div>
          </div>
        </template>

        <div class="flex justify-end mt-4">
          <button class="btn-secondary" @click="historyKpi = null">Fermer</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import GaugeWidget from '~/components/widgets/GaugeWidget.vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import LineChartWidget from '~/components/widgets/LineChartWidget.vue'

definePageMeta({ layout: 'default' })

const projects = ref([])
const selectedProjectId = ref(null)
const kpis = ref([])
const loading = ref(true)

const formatNumber = (v) => Number(v ?? 0).toLocaleString('fr-FR', { maximumFractionDigits: 2 })

// Excludes the two automatic aggregate KPIs ('financial'/'activity' — see
// KPI::syncFromBudget()/syncFromActivities() backend-side) from every
// average/score on this page: they already have their own dedicated gauge
// card below, and folding them in would double-count activity execution and
// let budget consumption inflate the average regardless of whether that's
// actually a good thing. Mirrors ProjectController::performanceKpis()'s
// own scoping exactly.
const definedKpis = computed(() => kpis.value.filter((k) => k.type === 'project'))

const avgKpiPerformance = computed(() => {
  if (!definedKpis.value.length) return 0
  return definedKpis.value.reduce((sum, k) => sum + Number(k.performance || 0), 0) / definedKpis.value.length
})
const onTrackCounts = computed(() => {
  const onTrack = definedKpis.value.filter((k) => k.is_on_track).length
  return [onTrack, definedKpis.value.length - onTrack]
})

// ── Performance & Impact (catégorie 3) ─────────────────────────────────
const performanceKpis = ref({})
const loadPerformanceKpis = async () => {
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/performance-kpis`)
    performanceKpis.value = res.data || {}
  } catch {
    performanceKpis.value = {}
  }
}
const impactBreakdown = computed(() => [
  { label: 'Taux d\'atteinte des objectifs (KPI)', value: performanceKpis.value.goal_achievement_rate ?? 0 },
  { label: 'Taux d\'exécution des activités', value: performanceKpis.value.activity_execution_rate ?? 0 },
  { label: 'Taux de respect des échéances', value: performanceKpis.value.deadline_compliance_rate ?? 0 },
])

// Deep-link from a "kpi_milestone" notification (NotificationService) —
// highlights and scrolls to the specific KPI once the list has loaded.
const highlightKpiId = ref(null)

const load = async () => {
  if (!selectedProjectId.value) {
    kpis.value = []
    return
  }
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/kpis`)
    kpis.value = res.data || []
  } catch {
    kpis.value = []
  } finally {
    loading.value = false
  }

  trendKpiId.value = kpis.value.some((k) => k.id === trendKpiId.value) ? trendKpiId.value : (kpis.value[0]?.id || null)
  await Promise.all([loadTrend(), loadPerformanceKpis()])
}

const loadProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
    if (projects.value.length) {
      // Deep-link from the project detail page ("Voir les KPI"), pre-filtered on it.
      const route = useRoute()
      const fromQuery = Number(route.query.project)
      selectedProjectId.value = projects.value.some(p => p.id === fromQuery) ? fromQuery : projects.value[0].id
      await load()

      const highlightId = Number(route.query.kpi)
      if (highlightId && kpis.value.some(k => k.id === highlightId)) {
        highlightKpiId.value = highlightId
        await nextTick()
        document.getElementById(`kpi-${highlightId}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      }
    } else {
      loading.value = false
    }
  } catch {
    loading.value = false
  }
}

// ── Historique ────────────────────────────────────────────────────────────
// Single fetch helper shared by the "Historique" modal and the top-of-page
// "Évolution d'un KPI" widget, so there is exactly one place that calls
// GET /kpis/{kpi}/history and exactly one chart implementation (LineChartWidget)
// rendering the result — no more per-page-location duplication.
const fetchKpiHistory = async (kpiId) => {
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/kpis/${kpiId}/history`)
    return (res.data?.data || res.data || []).slice().sort(
      (a, b) => new Date(a.collected_at) - new Date(b.collected_at)
    )
  } catch {
    return []
  }
}

const historyKpi = ref(null)
const historyMeasures = ref([])
const loadingHistory = ref(false)

const formatDate = (v) => v ? new Date(v).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'

const openHistory = async (kpi) => {
  historyKpi.value = kpi
  loadingHistory.value = true
  historyMeasures.value = await fetchKpiHistory(kpi.id)
  loadingHistory.value = false
}

const historyChartLabels = computed(() => historyMeasures.value.map((m) => formatDate(m.collected_at)))
const historyChartData = computed(() => historyMeasures.value.map((m) => Number(m.value)))

// ── Widget "Évolution d'un KPI" (dropdown de sélection, haut de page) ──────
const trendKpiId = ref(null)
const trendMeasures = ref([])

const loadTrend = async () => {
  trendMeasures.value = trendKpiId.value ? await fetchKpiHistory(trendKpiId.value) : []
}

const trendLabels = computed(() => trendMeasures.value.map((m) => formatDate(m.collected_at)))
const trendData = computed(() => trendMeasures.value.map((m) => Number(m.value)))

// Shared sparkline point-builder — used both by the always-visible per-card
// trend chart and the larger chart in the history modal, so the two never drift.
const sparklinePoints = (measures, width, height, padding = 5) => {
  const values = (measures || []).map(m => Number(m.value))
  if (!values.length) return ''
  const min = Math.min(...values)
  const max = Math.max(...values)
  const range = max - min || 1
  const usableHeight = height - padding * 2
  const step = values.length > 1 ? width / (values.length - 1) : 0

  return values.map((v, i) => {
    const x = values.length > 1 ? i * step : width / 2
    const y = height - padding - ((v - min) / range) * usableHeight
    return `${x},${y}`
  }).join(' ')
}

const trendDirection = (kpi) => {
  const values = (kpi.measures || []).map(m => Number(m.value))
  if (values.length < 2) return 'stable'
  const first = values[0]
  const last = values[values.length - 1]
  if (first === 0) return last > 0 ? 'up' : 'stable'
  if (last > first * 1.02) return 'up'
  if (last < first * 0.98) return 'down'
  return 'stable'
}
const trendMeta = {
  up: { label: '↗ En hausse', color: '#4a8fa8' },
  down: { label: '↘ En baisse', color: '#ba1a1a' },
  stable: { label: '→ Stable', color: '#8a9099' },
}
const trendLabel = (kpi) => trendMeta[trendDirection(kpi)].label
const trendColor = (kpi) => trendMeta[trendDirection(kpi)].color

const historyChartPoints = computed(() => {
  return sparklinePoints(historyMeasures.value, 300, 100, 5)
})

onMounted(loadProjects)
</script>

<style scoped>
.quick-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 50;
}
.quick-modal {
  width: 100%;
  max-width: 440px;
  margin: 16px;
  background: #ffffff;
}
</style>
