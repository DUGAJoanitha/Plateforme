<template>
  <div class="p-6 md:p-8 space-y-6 antialiased">
    <div class="page-header">
      <div>
        <h1 class="page-title" style="text-wrap: balance;">Rapports</h1>
        <p class="page-subtitle" style="text-wrap: pretty;">Suivi consolidé de vos projets, équipes et rapports générés.</p>
      </div>
      <button v-if="activeTab === 'generated'" class="btn-primary" :disabled="!selectedProjectId" @click="formOpen = true">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Générer un Rapport
      </button>
    </div>

    <!-- Sub-tabs -->
    <div class="flex items-center gap-2 flex-wrap">
      <button
        v-for="tab in tabs"
        :key="tab.key"
        class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
        :style="activeTab === tab.key
          ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
          : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
        @click="activeTab = tab.key"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- ═══ Toutes les tâches (consolidé, filtrable) ═══ -->
    <div v-if="activeTab === 'tasks'" class="space-y-4">
      <div class="flex items-center gap-3 flex-wrap">
        <select v-model="taskFilters.project_id" class="input-field w-auto min-w-[200px]" style="padding-top:8px;padding-bottom:8px" @change="loadTasks">
          <option :value="null">Tous les projets</option>
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
        <select v-model="taskFilters.status" class="input-field w-auto min-w-[160px]" style="padding-top:8px;padding-bottom:8px" @change="loadTasks">
          <option :value="null">Tous les statuts</option>
          <option value="pending">En attente</option>
          <option value="in_progress">En cours</option>
          <option value="blocked">Bloquée</option>
          <option value="completed">Terminée</option>
        </select>
      </div>
      <div class="table-container">
        <div class="overflow-x-auto">
          <table class="w-full">
            <thead>
              <tr>
                <th class="table-header text-left px-5 py-3">Activité</th>
                <th class="table-header text-left px-5 py-3">Projet</th>
                <th class="table-header text-left px-5 py-3">Responsable</th>
                <th class="table-header text-left px-5 py-3">Échéance</th>
                <th class="table-header text-left px-5 py-3">Statut</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loadingTasks"><td class="px-5 py-4 text-sm" colspan="5" style="color:#8a9099">Chargement...</td></tr>
              <tr v-else-if="!allTasks.length"><td class="px-5 py-4 text-sm" colspan="5" style="color:#8a9099">Aucune activité.</td></tr>
              <tr v-for="t in allTasks" v-else :key="t.id" class="table-row">
                <td class="px-5 py-4 text-sm font-semibold" style="color:#16215a">{{ t.name }}</td>
                <td class="px-5 py-4 text-xs" style="color:#8a9099">{{ t.project?.name || '—' }}</td>
                <td class="px-5 py-4 text-xs" style="color:#8a9099">{{ t.responsible?.name || '—' }}</td>
                <td class="px-5 py-4 font-mono-label text-xs" style="color:#8a9099">{{ formatDate(t.end_date) }}</td>
                <td class="px-5 py-4"><span class="badge" :class="statusBadge(t.status)">{{ statusLabel(t.status) }}</span></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ═══ Vue d'ensemble ═══ -->
    <div v-else-if="activeTab === 'overview'" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
      <div v-if="loadingOverview" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!overview.length" class="text-sm" style="color:#8a9099">Aucun projet.</div>
      <div v-else v-for="p in overview" :key="p.id" class="card">
        <div class="flex items-start justify-between mb-3">
          <h3 class="font-display font-bold text-sm" style="color:#16215a">{{ p.name }}</h3>
          <!-- Plan §3.4 — HealthBadge unifié (remplace le badge 2 couleurs). -->
          <HealthBadge :risk-score="p.risk_score || 0" />
        </div>
        <div class="mb-3">
          <div class="flex justify-between text-xs mb-1"><span style="color:#8a9099">Avancement</span><span class="font-mono-label font-semibold" style="color:#16215a">{{ p['progress_%'] }}%</span></div>
          <div class="progress-track h-2"><div class="progress-fill h-2" :style="`width:${p['progress_%']}%`"></div></div>
        </div>
        <div class="mb-3">
          <div class="flex justify-between text-xs mb-1"><span style="color:#8a9099">Consommation budget</span><span class="font-mono-label font-semibold" style="color:#4a8fa8">{{ p['budget_consumption_%'] }}%</span></div>
          <div class="progress-track h-2"><div class="progress-fill h-2" :style="`width:${Math.min(p['budget_consumption_%'],100)}%`"></div></div>
        </div>
        <div class="flex items-center justify-between text-xs pt-2" style="border-top:1px solid #e7e8ea;color:#8a9099">
          <span>{{ p.activities_total }} activité(s)</span>
          <span style="color:#ba1a1a" v-if="p.activities_late">{{ p.activities_late }} en retard</span>
        </div>
      </div>
    </div>

    <!-- ═══ Charge de travail (style Gantt hebdomadaire par membre) ═══ -->
    <div v-else-if="activeTab === 'workload'" class="space-y-3">
      <div v-if="loadingWorkload" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!workload.length" class="text-sm" style="color:#8a9099">Aucune tâche assignée cette semaine.</div>
      <div v-else v-for="m in workload" :key="m.user_id" class="card-sm">
        <div class="flex items-center justify-between mb-2">
          <p class="text-sm font-semibold" style="color:#16215a">{{ m.name }}</p>
          <span class="text-xs" style="color:#8a9099">{{ m.open_count }} tâche(s) ouverte(s) ({{ m.late_count }} en retard) · {{ m.completed_this_week }} terminée(s)</span>
        </div>
        <div class="workload-bar">
          <div class="workload-seg workload-seg--open" :style="`width:${barPct(m.open_count - m.late_count, m.total_assigned)}%`"></div>
          <div class="workload-seg workload-seg--late" :style="`width:${barPct(m.late_count, m.total_assigned)}%`"></div>
          <div class="workload-seg workload-seg--done" :style="`width:${barPct(m.completed_this_week, m.total_assigned)}%`"></div>
        </div>
      </div>
    </div>

    <!-- ═══ Rapport par membre ═══ -->
    <div v-else-if="activeTab === 'member'" class="table-container">
      <div class="overflow-x-auto">
        <table class="w-full">
          <thead>
            <tr>
              <th class="table-header text-left px-5 py-3">Membre</th>
              <th class="table-header text-left px-5 py-3">Total assigné</th>
              <th class="table-header text-left px-5 py-3">Ouvertes</th>
              <th class="table-header text-left px-5 py-3">En retard</th>
              <th class="table-header text-left px-5 py-3">Taux de complétion</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loadingWorkload"><td class="px-5 py-4 text-sm" colspan="5" style="color:#8a9099">Chargement...</td></tr>
            <tr v-else-if="!workload.length"><td class="px-5 py-4 text-sm" colspan="5" style="color:#8a9099">Aucune donnée.</td></tr>
            <tr v-for="m in workload" v-else :key="m.user_id" class="table-row">
              <td class="px-5 py-4 text-sm font-semibold" style="color:#16215a">{{ m.name }}</td>
              <td class="px-5 py-4 font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ m.total_assigned }}</td>
              <td class="px-5 py-4 font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ m.open_count }}</td>
              <td class="px-5 py-4 font-mono-label text-xs tabular-nums" :style="m.late_count ? 'color:#ba1a1a' : 'color:#8a9099'">{{ m.late_count }}</td>
              <td class="px-5 py-4">
                <div class="flex items-center gap-2">
                  <div class="progress-track w-20 h-1.5"><div class="progress-fill h-1.5" :style="`width:${m['completion_rate_%']}%`"></div></div>
                  <span class="font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ m['completion_rate_%'] }}%</span>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- ═══ Check-ins ═══ -->
    <div v-else-if="activeTab === 'checkins'" class="space-y-4">
      <div class="flex items-center gap-3">
        <label class="text-xs font-semibold text-on-surface">Projet</label>
        <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="loadCheckIns">
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <div class="card space-y-3">
        <div class="flex gap-2">
          <button
            v-for="opt in checkInStatuses"
            :key="opt.value"
            class="font-mono-label text-xs px-3 py-1.5 rounded-full transition-all"
            :style="newCheckIn.status === opt.value ? `background:${opt.color};color:#fff;font-weight:600` : `background:#ffffff;color:${opt.color}`"
            @click="newCheckIn.status = opt.value"
          >
            {{ opt.label }}
          </button>
        </div>
        <textarea v-model="newCheckIn.note" class="input-field" rows="2" placeholder="Note courte (optionnel)..."></textarea>
        <div class="flex justify-end">
          <button class="btn-primary" :disabled="!selectedProjectId || postingCheckIn" @click="postCheckIn">
            {{ postingCheckIn ? 'Publication...' : 'Publier le check-in' }}
          </button>
        </div>
      </div>

      <div v-if="loadingCheckIns" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!checkIns.length" class="text-sm" style="color:#8a9099">Aucun check-in pour ce projet.</div>
      <div v-else class="space-y-2">
        <div v-for="c in checkIns" :key="c.id" class="card-sm flex items-start gap-3">
          <span class="badge flex-shrink-0" :class="checkInBadge(c.status)">{{ checkInLabel(c.status) }}</span>
          <div class="flex-1">
            <p class="text-sm" style="color:#16215a">{{ c.note || '(sans note)' }}</p>
            <p class="text-xs mt-1" style="color:#8a9099">{{ c.user?.name }} · {{ formatDateTime(c.created_at) }}</p>
          </div>
        </div>
      </div>
    </div>

    <!-- ═══ Feuilles de temps — module non encore construit ═══ -->
    <div v-else-if="activeTab === 'timesheets'" class="card text-center py-10">
      <p class="text-sm font-semibold" style="color:#16215a">Bientôt disponible</p>
      <p class="text-xs mt-1" style="color:#8a9099">Le suivi du temps par activité arrive dans une prochaine mise à jour.</p>
    </div>

    <!-- ═══ Rapports générés (PDF/Excel) ═══ -->
    <template v-else>
      <div class="flex items-center gap-3">
        <label class="text-xs font-semibold text-on-surface">Projet</label>
        <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="load">
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <div v-if="formOpen" class="card space-y-4">
        <h2 class="font-display font-semibold text-sm text-on-surface">Nouveau rapport</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Type</label>
            <select v-model="genForm.type" class="input-field">
              <option value="summary">Résumé</option>
              <option value="financial">Financier</option>
              <option value="activities">Activités</option>
              <option value="full">Complet</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Format</label>
            <select v-model="genForm.format" class="input-field">
              <option value="pdf">PDF</option>
              <option value="excel">Excel</option>
            </select>
          </div>
        </div>
        <p v-if="genError" class="text-xs font-medium" style="color:#ba1a1a">{{ genError }}</p>
        <div class="flex gap-2">
          <button class="btn-primary" :disabled="generating" @click="generateReport">{{ generating ? 'Génération...' : 'Générer' }}</button>
          <button class="btn-secondary" @click="formOpen = false">Annuler</button>
        </div>
      </div>

      <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!reports.length" class="text-sm" style="color:#8a9099">Aucun rapport généré pour ce projet.</div>
      <div v-else class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
        <div v-for="(report, index) in reports" :key="report.id"
             class="card flex flex-col gap-4"
             :style="{ animationDelay: `${index * 80}ms` }">
          <div class="flex justify-between items-start">
            <svg class="w-8 h-8 text-brand-mid" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            </svg>
            <span class="badge" :class="report.status === 'generated' ? 'badge-success' : report.status === 'failed' ? 'badge-error' : 'badge-neutral'">{{ report.type }}</span>
          </div>

          <div>
            <h3 class="text-lg font-bold text-on-surface" style="text-wrap: balance;">{{ report.title }}</h3>
            <p class="text-sm mt-1" style="color:#8a9099;text-wrap: pretty;">Généré le <span class="tabular-nums font-medium text-on-surface">{{ formatDate(report.created_at) }}</span></p>
          </div>

          <div class="mt-auto pt-4 flex gap-2">
            <button class="flex-1 text-on-surface text-sm font-semibold py-2 rounded-lg transition-colors active:scale-[0.96] shadow-sm min-h-[40px]" style="background:#ffffff"
                    :disabled="report.status !== 'generated'" @click="download(report)">
              Télécharger
            </button>
            <button class="text-on-surface px-3 py-2 rounded-lg transition-colors active:scale-[0.96] shadow-sm min-h-[40px] min-w-[40px] flex items-center justify-center" style="background:#ffffff" @click="remove(report)">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
              </svg>
            </button>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const tabs = [
  { key: 'generated', label: 'Rapports générés' },
  { key: 'tasks', label: 'Toutes les tâches' },
  { key: 'overview', label: "Vue d'ensemble" },
  { key: 'workload', label: 'Charge de travail' },
  { key: 'member', label: 'Rapport par membre' },
  { key: 'checkins', label: 'Check-ins' },
  { key: 'timesheets', label: 'Feuilles de temps' },
]
const activeTab = ref('generated')

const projects = ref([])
const selectedProjectId = ref(null)

// ── Rapports générés (existant) ──────────────────────────────────────────
const reports = ref([])
const loading = ref(true)
const formOpen = ref(false)
const generating = ref(false)
const genError = ref('')
const genForm = reactive({ type: 'summary', format: 'pdf' })

const formatDate = (v) => v ? new Date(v).toLocaleDateString('fr-FR') : ''
const formatDateTime = (v) => v ? new Date(v).toLocaleString('fr-FR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''

const load = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    reports.value = []
    return
  }
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/reports`)
    // A slow, still in-flight request for a project the user has since
    // switched away from must not overwrite the newly selected project's
    // data (see the identical fix/comment in risks.vue/kpis.vue/finance.vue).
    if (selectedProjectId.value !== projectId) return
    reports.value = res.data?.data || res.data || []
  } catch {
    if (selectedProjectId.value === projectId) reports.value = []
  } finally {
    if (selectedProjectId.value === projectId) loading.value = false
  }
}

const generateReport = async () => {
  generating.value = true
  genError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/reports/generate`, { method: 'POST', body: { ...genForm } })
    formOpen.value = false
    await load()
  } catch (error) {
    genError.value = error?.data?.message || 'Erreur lors de la génération du rapport.'
  } finally {
    generating.value = false
  }
}

const { downloadReport: download } = useReportDownload()

const remove = async (report) => {
  const confirmed = await useConfirm().confirm({
    title: 'Supprimer ce rapport ?',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  await apiFetch(`/v1/reports/${report.id}`, { method: 'DELETE' })
  await load()
}

// ── Toutes les tâches (consolidé multi-projets) ──────────────────────────
const allTasks = ref([])
const loadingTasks = ref(true)
const taskFilters = reactive({ project_id: null, status: null })

const statusMap = {
  pending: { label: 'En attente', badge: 'badge-neutral' },
  in_progress: { label: 'En cours', badge: 'badge-brand' },
  blocked: { label: 'Bloquée', badge: 'badge-error' },
  completed: { label: 'Terminée', badge: 'badge-success' },
  cancelled: { label: 'Annulée', badge: 'badge-neutral' },
}
const statusLabel = (s) => statusMap[s]?.label || s
const statusBadge = (s) => statusMap[s]?.badge || 'badge-neutral'

const loadTasks = async () => {
  loadingTasks.value = true
  try {
    const params = new URLSearchParams()
    if (taskFilters.project_id) params.set('project_id', taskFilters.project_id)
    if (taskFilters.status) params.set('status', taskFilters.status)
    const res = await apiFetch(`/v1/reports/tasks?${params.toString()}`)
    allTasks.value = res.data || []
  } catch {
    allTasks.value = []
  } finally {
    loadingTasks.value = false
  }
}

// ── Vue d'ensemble ────────────────────────────────────────────────────────
const overview = ref([])
const loadingOverview = ref(true)

const loadOverview = async () => {
  loadingOverview.value = true
  try {
    const res = await apiFetch('/v1/reports/projects-overview')
    overview.value = res.data || []
  } catch {
    overview.value = []
  } finally {
    loadingOverview.value = false
  }
}

// ── Charge de travail / Rapport par membre ───────────────────────────────
const workload = ref([])
const loadingWorkload = ref(true)

const loadWorkload = async () => {
  loadingWorkload.value = true
  try {
    const res = await apiFetch('/v1/reports/workload')
    workload.value = res.data || []
  } catch {
    workload.value = []
  } finally {
    loadingWorkload.value = false
  }
}

const barPct = (value, total) => total > 0 ? Math.round((value / total) * 100) : 0

// ── Check-ins ─────────────────────────────────────────────────────────────
const checkIns = ref([])
const loadingCheckIns = ref(true)
const postingCheckIn = ref(false)
const newCheckIn = reactive({ status: 'on_track', note: '' })
const checkInStatuses = [
  { value: 'on_track', label: 'Sur la bonne voie', color: '#4a8fa8' },
  { value: 'at_risk', label: 'À risque', color: '#4a8fa8' },
  { value: 'blocked', label: 'Bloqué', color: '#ba1a1a' },
]
const checkInLabel = (s) => checkInStatuses.find(o => o.value === s)?.label || s
const checkInBadge = (s) => s === 'on_track' ? 'badge-success' : s === 'at_risk' ? 'badge-warning' : 'badge-error'

const loadCheckIns = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    checkIns.value = []
    return
  }
  loadingCheckIns.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/check-ins`)
    if (selectedProjectId.value !== projectId) return
    checkIns.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) checkIns.value = []
  } finally {
    if (selectedProjectId.value === projectId) loadingCheckIns.value = false
  }
}

const postCheckIn = async () => {
  postingCheckIn.value = true
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/check-ins`, {
      method: 'POST',
      body: { status: newCheckIn.status, note: newCheckIn.note || undefined },
    })
    newCheckIn.note = ''
    await loadCheckIns()
  } finally {
    postingCheckIn.value = false
  }
}

// ── Bootstrap ─────────────────────────────────────────────────────────────
const loadProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
    if (projects.value.length) {
      selectedProjectId.value = projects.value[0].id
      await Promise.all([load(), loadCheckIns()])
    } else {
      loading.value = false
      loadingCheckIns.value = false
    }
  } catch {
    loading.value = false
    loadingCheckIns.value = false
  }
}

onMounted(async () => {
  await Promise.all([loadProjects(), loadTasks(), loadOverview(), loadWorkload()])
})
</script>

<style scoped>
@keyframes popIn {
  from { opacity: 0; transform: scale(0.96) translateY(8px); }
  to { opacity: 1; transform: scale(1) translateY(0); }
}

.grid > .card {
  animation: popIn 0.5s cubic-bezier(0.2, 0, 0, 1) both;
}

.workload-bar {
  display: flex;
  width: 100%;
  height: 8px;
  border-radius: 9999px;
  overflow: hidden;
  background: #e7e8ea;
}
.workload-seg { height: 100%; transition: width 0.4s ease; }
.workload-seg--open { background: #16215a; }
.workload-seg--late { background: #ba1a1a; }
.workload-seg--done { background: #4a8fa8; }
</style>
