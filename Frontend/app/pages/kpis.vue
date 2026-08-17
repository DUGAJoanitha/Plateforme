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
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <div class="flex items-center gap-3">
        <label class="text-xs font-semibold text-on-surface">Projet</label>
        <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="load">
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>
      <button v-if="isManager && selectedProjectId" class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openCreateKpi">
        + Nouveau KPI
      </button>
    </div>

    <!-- A2 — suggestions d'extraction automatique d'indicateurs depuis un
         commentaire de projet. Jamais une écriture directe : le comptage
         effectif n'existe que si la suggestion est explicitement acceptée. -->
    <div v-if="isManager && extractionSuggestions.length" class="card space-y-3">
      <div>
        <h2 class="font-display font-semibold text-sm text-on-surface">Suggestions extraites des commentaires</h2>
        <p class="text-xs mt-0.5" style="color:#8a9099">Détecté automatiquement dans un commentaire de projet — à vérifier avant d'enregistrer.</p>
      </div>
      <div v-for="s in extractionSuggestions" :key="s.id" class="flex items-center justify-between p-3 rounded-xl" style="border:1px solid #e7e8ea">
        <div>
          <p class="text-sm font-semibold" style="color:#16215a">{{ s.kpi?.name }} : {{ s.suggested_value }} {{ s.kpi?.unit }}</p>
          <p class="text-xs mt-1" style="color:#8a9099">« {{ s.excerpt }} » — confiance {{ Math.round(s.confidence * 100) }}%</p>
        </div>
        <div class="flex gap-2 flex-shrink-0">
          <button class="text-xs font-semibold hover:underline" style="color:#4a8fa8" @click="acceptExtractionSuggestion(s)">Accepter</button>
          <button class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="rejectExtractionSuggestion(s)">Rejeter</button>
        </div>
      </div>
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

    <!-- KPI Gauges — the two aggregate types ('financial'/'activity') stay
         fully automatic (KPI::syncFromBudget()/syncFromActivities()); only
         'project'-type KPIs (created via "+ Nouveau KPI" above) accept a
         manual target/measures. -->
    <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!kpis.length" class="text-sm" style="color:#8a9099">
      Aucun KPI pour ce projet pour l'instant — les indicateurs financiers/activités apparaissent automatiquement dès la première ligne budgétaire ou la première activité créée, ou créez un indicateur personnalisé avec "+ Nouveau KPI".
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
          <div class="flex items-center gap-3">
            <button
              v-if="kpi.type === 'project' && isManager"
              class="text-xs font-semibold" style="color:#16215a"
              @click="openAddMeasure(kpi)"
            >Ajouter une mesure</button>
            <button class="text-xs font-semibold" style="color:#4a8fa8" @click="openHistory(kpi)">Historique</button>
          </div>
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

    <!-- Modal "Nouveau KPI" — indicateur personnalisé (type 'project'), le
         seul type que l'utilisateur saisit à la main (financial/activity
         restent auto-gérés par KPI::syncFromBudget()/syncFromActivities()). -->
    <div v-if="createKpiOpen" class="quick-modal-backdrop" @click="createKpiOpen = false">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-4" style="color:#16215a">Nouveau KPI</h3>

        <div class="space-y-3">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
            <input v-model="createKpiForm.name" class="input-field" placeholder="ex: Points d'eau réhabilités" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Description (optionnel)</label>
            <textarea v-model="createKpiForm.description" class="input-field" rows="2"></textarea>
          </div>
          <div class="flex gap-3">
            <div class="flex-1">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Valeur cible</label>
              <input v-model.number="createKpiForm.target_value" type="number" min="0" class="input-field" />
            </div>
            <div class="flex-1">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Valeur de référence (optionnel)</label>
              <input v-model.number="createKpiForm.baseline" type="number" min="0" class="input-field" />
            </div>
          </div>
          <div class="flex gap-3">
            <div class="flex-1">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Unité</label>
              <input v-model="createKpiForm.unit" class="input-field" placeholder="ex: points d'eau, bénéficiaires..." />
            </div>
            <div class="flex-1">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Fréquence de suivi</label>
              <select v-model="createKpiForm.frequency" class="input-field">
                <option value="daily">Quotidienne</option>
                <option value="weekly">Hebdomadaire</option>
                <option value="monthly">Mensuelle</option>
                <option value="quarterly">Trimestrielle</option>
                <option value="yearly">Annuelle</option>
              </select>
            </div>
          </div>

          <p v-if="createKpiError" class="text-xs font-medium" style="color:#ba1a1a">{{ createKpiError }}</p>
          <div class="flex gap-2 mt-2">
            <button class="btn-primary" :disabled="savingKpi" @click="saveCreateKpi">
              {{ savingKpi ? 'Création...' : 'Créer' }}
            </button>
            <button class="btn-secondary" @click="createKpiOpen = false">Annuler</button>
          </div>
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
          <!-- §5.3 — désagrégation : graphique empilé par dimension, affiché
               seulement si au moins une mesure de cet indicateur a une
               ventilation (sinon le comportement actuel est inchangé). -->
          <div v-for="dim in historyDimensions" :key="dim.dimension" class="mt-4">
            <BarChartWidget
              :title="`Désagrégation par ${dimensionLabel(dim.dimension)}`"
              :labels="historyChartLabels"
              :datasets="dimensionDatasets(dim)"
              :height="140"
              stacked
              show-legend
            />
          </div>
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

    <!-- §5.3 — modal "Ajouter une mesure" (KPI project uniquement) avec
         ventilation optionnelle par dimension -->
    <div v-if="measureKpi" class="quick-modal-backdrop" @click="measureKpi = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-1" style="color:#16215a">Ajouter une mesure — {{ measureKpi.name }}</h3>
        <p class="text-xs mb-4" style="color:#8a9099">La valeur s'ajoute à la valeur courante (cumul).</p>

        <div class="space-y-3">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Valeur ({{ measureKpi.unit }})</label>
            <input v-model.number="measureForm.value" type="number" min="0" class="input-field" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Date de mesure</label>
            <input v-model="measureForm.collected_at" type="date" class="input-field" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Notes (optionnel)</label>
            <textarea v-model="measureForm.notes" class="input-field" rows="2" placeholder="Comptage terrain, source…"></textarea>
          </div>

          <!-- Ventilation optionnelle -->
          <div>
            <div class="flex items-center justify-between mb-1.5">
              <label class="text-xs font-semibold text-on-surface">Désagrégation (optionnel)</label>
              <button class="text-xs font-semibold" style="color:#4a8fa8" @click="addBreakdownRow">+ Ajouter une ligne</button>
            </div>
            <p class="text-xs mb-2" style="color:#8a9099">Genre, tranche d'âge, région… la somme peut différer du total saisi.</p>
            <div v-for="(row, i) in measureForm.breakdowns" :key="i" class="flex items-center gap-2 mb-2">
              <input v-model="row.dimension" class="input-field w-[30%]" placeholder="Dimension" />
              <input v-model="row.breakdown_key" class="input-field w-[35%]" placeholder="Clé (ex. Femmes)" />
              <input v-model.number="row.value" type="number" min="0" class="input-field w-[20%]" placeholder="Valeur" />
              <button class="text-xs font-semibold flex-shrink-0" style="color:#ba1a1a" @click="measureForm.breakdowns.splice(i, 1)">✕</button>
            </div>
          </div>

          <p v-if="measureError" class="text-xs font-medium" style="color:#ba1a1a">{{ measureError }}</p>
          <div class="flex gap-2 mt-2">
            <button class="btn-primary" :disabled="savingMeasure" @click="saveMeasure">
              {{ savingMeasure ? 'Enregistrement...' : 'Enregistrer' }}
            </button>
            <button class="btn-secondary" @click="measureKpi = null">Annuler</button>
          </div>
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

const { currentUser } = useAuth()
// Matches KPIPolicy::addMeasure — la saisie manuelle de mesure (et donc sa
// ventilation) est réservée à coordinator/se_manager/super_admin.
const isManager = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))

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
  const projectId = selectedProjectId.value
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/performance-kpis`)
    // A slow, still in-flight request for a project the user has since
    // switched away from must not overwrite the newly selected project's
    // data (see the identical fix/comment in risks.vue).
    if (selectedProjectId.value !== projectId) return
    performanceKpis.value = res.data || {}
  } catch {
    if (selectedProjectId.value === projectId) performanceKpis.value = {}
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
  const projectId = selectedProjectId.value
  if (!projectId) {
    kpis.value = []
    return
  }
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/kpis`)
    if (selectedProjectId.value !== projectId) return
    kpis.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) kpis.value = []
  } finally {
    if (selectedProjectId.value === projectId) loading.value = false
  }
  if (selectedProjectId.value !== projectId) return

  trendKpiId.value = kpis.value.some((k) => k.id === trendKpiId.value) ? trendKpiId.value : (kpis.value[0]?.id || null)
  await Promise.all([loadTrend(), loadPerformanceKpis(), loadExtractionSuggestions()])
}

// A2 — suggestions issues de l'extraction automatique depuis un commentaire
// de projet (texte libre) — jamais une écriture directe, toujours à valider.
const extractionSuggestions = ref([])
const loadExtractionSuggestions = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    extractionSuggestions.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/kpis/extraction-suggestions`)
    if (selectedProjectId.value !== projectId) return
    extractionSuggestions.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) extractionSuggestions.value = []
  }
}

const acceptExtractionSuggestion = async (s) => {
  try {
    await apiFetch(`/v1/kpi-extraction-suggestions/${s.id}/accept`, { method: 'POST' })
    extractionSuggestions.value = extractionSuggestions.value.filter(x => x.id !== s.id)
    await load()
  } catch {
    // Left in the list — the user can retry.
  }
}

const rejectExtractionSuggestion = async (s) => {
  try {
    await apiFetch(`/v1/kpi-extraction-suggestions/${s.id}/reject`, { method: 'POST' })
    extractionSuggestions.value = extractionSuggestions.value.filter(x => x.id !== s.id)
  } catch {
    // Left in the list — the user can retry.
  }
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

// §5.3 — graphique empilé de désagrégation dans le modal historique, affiché
// seulement si au moins une mesure porte des breakdowns.
const breakdownPalette = ['#16215a', '#4a8fa8', '#2e7d32', '#e08a3c', '#ba1a1a', '#c9963a']
const historyDimensions = computed(() => {
  const byDimension = new Map()
  for (const m of historyMeasures.value) {
    for (const b of m.breakdowns || []) {
      if (!byDimension.has(b.dimension)) byDimension.set(b.dimension, new Set())
      byDimension.get(b.dimension).add(b.breakdown_key)
    }
  }
  return [...byDimension.entries()].map(([dimension, keys]) => ({ dimension, keys: [...keys] }))
})
const dimensionDatasets = (dim) => dim.keys.map((key, i) => ({
  label: key,
  color: breakdownPalette[i % breakdownPalette.length],
  data: historyMeasures.value.map((m) => {
    const found = (m.breakdowns || []).find((b) => b.dimension === dim.dimension && b.breakdown_key === key)
    return found ? Number(found.value) : 0
  }),
}))
const dimensionLabel = (dimension) => ({
  gender: 'genre',
  age_group: "tranche d'âge",
  region: 'région',
}[dimension] || dimension)

// ── Modal "Nouveau KPI" ──────────────────────────────────────────────────
const createKpiOpen = ref(false)
const savingKpi = ref(false)
const createKpiError = ref('')
const createKpiForm = reactive({ name: '', description: '', target_value: null, baseline: null, unit: '', frequency: 'monthly' })

const openCreateKpi = () => {
  createKpiForm.name = ''
  createKpiForm.description = ''
  createKpiForm.target_value = null
  createKpiForm.baseline = null
  createKpiForm.unit = ''
  createKpiForm.frequency = 'monthly'
  createKpiError.value = ''
  createKpiOpen.value = true
}

const saveCreateKpi = async () => {
  savingKpi.value = true
  createKpiError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/kpis`, {
      method: 'POST',
      body: {
        type: 'project',
        name: createKpiForm.name,
        description: createKpiForm.description || undefined,
        target_value: createKpiForm.target_value,
        baseline: createKpiForm.baseline ?? undefined,
        unit: createKpiForm.unit,
        frequency: createKpiForm.frequency,
      },
    })
    createKpiOpen.value = false
    await load()
  } catch (error) {
    createKpiError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingKpi.value = false
  }
}

// ── Modal "Ajouter une mesure" (avec désagrégation optionnelle) ─────────
const measureKpi = ref(null)
const savingMeasure = ref(false)
const measureError = ref('')
const measureForm = reactive({ value: null, collected_at: '', notes: '', breakdowns: [] })

const openAddMeasure = (kpi) => {
  measureKpi.value = kpi
  measureForm.value = null
  measureForm.collected_at = new Date().toISOString().slice(0, 10)
  measureForm.notes = ''
  measureForm.breakdowns = []
  measureError.value = ''
}

const addBreakdownRow = () => {
  measureForm.breakdowns.push({ dimension: '', breakdown_key: '', value: null })
}

const saveMeasure = async () => {
  savingMeasure.value = true
  measureError.value = ''
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/kpis/${measureKpi.value.id}/measures`, {
      method: 'POST',
      body: {
        value: measureForm.value,
        collected_at: measureForm.collected_at,
        notes: measureForm.notes || undefined,
      },
    })
    const measureId = res.data?.measure?.id

    const breakdowns = measureForm.breakdowns
      .filter((b) => b.dimension && b.breakdown_key && b.value !== null && b.value !== '')
      .map((b) => ({ dimension: b.dimension, breakdown_key: b.breakdown_key, value: Number(b.value) }))

    if (measureId && breakdowns.length) {
      await apiFetch(`/v1/projects/${selectedProjectId.value}/kpis/${measureKpi.value.id}/measures/${measureId}/breakdowns`, {
        method: 'POST',
        body: { breakdowns },
      })
    }

    measureKpi.value = null
    await load()
  } catch (error) {
    measureError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingMeasure.value = false
  }
}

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
