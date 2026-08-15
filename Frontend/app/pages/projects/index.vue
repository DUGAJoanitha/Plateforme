<template>
  <div class="p-6 md:p-8 space-y-6">
    <!-- Header -->
    <div class="page-header">
      <div>
        <h1 class="page-title">Projets</h1>
        <p class="page-subtitle">Gérez et suivez tous vos projets</p>
      </div>
      <button v-if="canCreateProject" class="btn-primary" @click="openCreate">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Nouveau projet
      </button>
    </div>

    <!-- Create/Edit form -->
    <div v-if="formOpen" class="card space-y-4">
      <h2 class="font-display font-semibold text-sm text-on-surface">{{ editingId ? 'Modifier le projet' : 'Nouveau projet' }}</h2>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div class="md:col-span-2">
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
            <input v-model="form.name" class="input-field" placeholder="Nom du projet" />
          </div>
          <div class="md:col-span-2">
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Description (optionnel)</label>
            <!-- Plan §3.6 — éditeur de texte enrichi (remplace le textarea). -->
            <RichTextEditor v-model="form.description" placeholder="Description" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Budget total (FCFA)</label>
            <input v-model.number="form.budget_total" type="number" step="25" class="input-field" placeholder="0" :disabled="isCoordinator && editingId" />
            <p v-if="isCoordinator && editingId" class="text-[11px] mt-1" style="color:#8a9099">Réservé au responsable S&amp;E / super administrateur.</p>
          </div>
          <div v-if="editingId">
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Statut</label>
            <select v-model="form.status" class="input-field">
              <option value="planning">Planifié</option>
              <option value="active">En cours</option>
              <option value="on_hold">En pause</option>
              <option value="completed">Terminé</option>
              <option value="cancelled">Annulé</option>
            </select>
          </div>
          <div v-else>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Programme (optionnel)</label>
            <select v-model="form.programme_id" class="input-field">
              <option :value="null">Aucun programme</option>
              <option v-for="p in programmes" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </div>
          <div class="grid grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Début</label>
              <!-- Plan §1.1 — date antérieure autorisée (aucune borne minimale). -->
              <input v-model="form.start_date" type="date" class="input-field" :disabled="isCoordinator && editingId" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Fin</label>
              <!-- La date de fin ne peut être ni antérieure à aujourd'hui (un projet
                   ne se crée pas déjà terminé) ni antérieure à son propre début. -->
              <input v-model="form.end_date" type="date" class="input-field" :min="endDateMin" :disabled="isCoordinator && editingId" />
            </div>
          </div>

          <!-- Plan §1.5 — bailleur & zone géographique (optionnels). -->
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Bailleur (optionnel)</label>
            <input v-model="form.funder_name" class="input-field" placeholder="Nom du bailleur / financeur" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Zone géographique (optionnel)</label>
            <input v-model="form.geographic_zone" class="input-field" placeholder="Ex. Est, Région de Gao..." />
          </div>

          <!-- Plan §3.5 — bornes GPS de plausibilité (édition uniquement,
               anti-fraude terrain). Les 4 champs vides = contrôle désactivé. -->
          <template v-if="editingId">
            <div class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Bornes GPS de plausibilité (optionnel)</label>
              <p class="text-[11px] mb-2" style="color:#8a9099">Laisser vide pour désactiver le contrôle anti-fraude terrain.</p>
              <div class="grid grid-cols-2 gap-4">
                <input v-model.number="form.reference_lat_min" type="number" step="0.000001" class="input-field" placeholder="Latitude min" />
                <input v-model.number="form.reference_lat_max" type="number" step="0.000001" class="input-field" placeholder="Latitude max" />
                <input v-model.number="form.reference_lng_min" type="number" step="0.000001" class="input-field" placeholder="Longitude min" />
                <input v-model.number="form.reference_lng_max" type="number" step="0.000001" class="input-field" placeholder="Longitude max" />
              </div>
            </div>
          </template>

          <!-- Plan §1.3 — équipe : multi-select avec recherche (badges/tags). -->
          <div v-if="!editingId" class="md:col-span-2">
            <UserMultiSelect
              label="Équipe"
              :users="orgUsers"
              :model-value="form.member_ids"
              placeholder="Rechercher un membre à ajouter..."
              @update:model-value="form.member_ids = $event"
            />
            <p v-if="!orgUsers.length" class="text-xs mt-1" style="color:#8a9099">Aucun autre membre disponible.</p>
          </div>
      </div>
      <p v-if="formError" class="text-xs font-medium" style="color:#ba1a1a">{{ formError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="saving" @click="saveProject">
          {{ saving ? 'Enregistrement...' : (editingId ? 'Enregistrer' : 'Créer') }}
        </button>
        <button class="btn-secondary" @click="formOpen = false">Annuler</button>
      </div>
    </div>

    <!-- Filters -->
    <div class="flex items-center gap-2 flex-wrap">
      <button v-for="filter in filters" :key="filter" @click="activeFilter = filter"
        class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
        :style="activeFilter === filter
          ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
          : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'">
        {{ filter }}
      </button>
      <!-- Plan §2.2 — bascule actifs/archivés (include_archived=only). -->
      <div class="flex items-center gap-1 p-0.5 rounded-full" style="background:#eef0f2">
        <button v-for="mode in ['actifs', 'archives']" :key="mode" @click="setArchivedMode(mode === 'archives')"
          class="font-mono-label text-label-sm px-4 py-1.5 rounded-full transition-all duration-200"
          :style="archivedMode === (mode === 'archives')
            ? 'background:#16215a;color:#ffffff;font-weight:600'
            : 'color:#8a9099'">
          {{ mode === 'actifs' ? 'Actifs' : 'Archivés' }}
        </button>
      </div>
      <!-- Grille (cartes) / Liste (tableau) / Carte SIG (Plan §3.5). -->
      <div class="flex items-center gap-1 p-0.5 rounded-full" style="background:#eef0f2">
        <button v-for="v in ['grid', 'list', 'map']" :key="v" @click="setViewMode(v)"
          class="font-mono-label text-label-sm px-4 py-1.5 rounded-full transition-all duration-200"
          :style="viewMode === v
            ? 'background:#16215a;color:#ffffff;font-weight:600'
            : 'color:#8a9099'">
          {{ v === 'grid' ? 'Grille' : v === 'list' ? 'Liste' : 'Carte' }}
        </button>
      </div>
      <div class="ml-auto relative">
        <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4" fill="none" stroke="#8a9099" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0" />
        </svg>
        <input v-model="search" type="text" placeholder="Rechercher un projet..." @keyup.enter="page = 1; load()"
               class="input-field pl-9 w-64 text-sm" style="padding-top:8px;padding-bottom:8px" />
      </div>
    </div>

    <!-- Plan §3.5 — carte SIG des projets (Leaflet). -->
    <div v-if="viewMode === 'map'">
      <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
      <ProjectsMap v-else :projects="mapProjects" />
    </div>

    <!-- Projects List/Grid -->
    <div v-else-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!filteredProjects.length" class="text-sm" style="color:#8a9099">Aucun projet trouvé.</div>

    <!-- Vue Liste : tableau compact, une ligne par projet — complète la
         grille de cartes pour parcourir/comparer beaucoup de projets d'un
         coup d'œil (tri visuel par colonne plutôt que carte par carte). -->
    <div v-else-if="viewMode === 'list'" class="table-container">
      <table class="w-full text-left border-collapse">
        <thead>
          <tr>
            <th class="table-header px-6 py-4">Projet</th>
            <th class="table-header px-6 py-4">Statut</th>
            <th class="table-header px-6 py-4">Santé</th>
            <th class="table-header px-6 py-4">Progression</th>
            <th class="table-header px-6 py-4">Échéance</th>
            <th class="table-header px-6 py-4">Budget</th>
            <th class="table-header px-6 py-4"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="project in filteredProjects" :key="project.id" style="border-top:1px solid #f0f1f3">
            <td class="px-6 py-4">
              <span v-if="project.archived_at" class="font-semibold text-sm" style="color:#16215a">{{ project.name }}</span>
              <NuxtLink v-else :to="`/projects/${project.id}`" class="font-semibold text-sm hover:underline" style="color:#16215a">
                {{ project.name }}
              </NuxtLink>
              <p v-if="project.archived_at" class="text-[11px] mt-0.5" style="color:#8a9099">Archivé le {{ formatDate(project.archived_at) }}</p>
            </td>
            <td class="px-6 py-4">
              <span v-if="project.archived_at" class="badge badge-neutral">Archivé</span>
              <span v-else class="badge" :class="statusBadge(project)">{{ statusLabel(project) }}</span>
            </td>
            <td class="px-6 py-4"><HealthBadge v-if="project.risk_score != null" :risk-score="project.risk_score" /></td>
            <td class="px-6 py-4">
              <div class="flex items-center gap-2">
                <div class="progress-track h-2" style="width:80px">
                  <div class="progress-fill h-2" :style="`width:${timeProgress(project)}%`"></div>
                </div>
                <span class="font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ timeProgress(project) }}%</span>
              </div>
            </td>
            <td class="px-6 py-4 text-xs" style="color:#8a9099">{{ formatDate(project.end_date) }}</td>
            <td class="px-6 py-4 font-mono-label text-xs font-semibold" style="color:#16215a">{{ formatBudget(project.budget_total) }}</td>
            <td class="px-6 py-4">
              <div class="flex items-center gap-3 justify-end">
                <button v-if="canRestoreProject && project.archived_at" class="text-[11px] font-semibold hover:underline" style="color:#16215a" @click="restoreProject(project)">Restaurer</button>
                <template v-if="!project.archived_at">
                  <button v-if="canEditProject" class="text-[11px] font-semibold hover:underline" style="color:#8a9099" @click="openEdit(project)">Modifier</button>
                  <button v-if="canDeleteProject" class="text-[11px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeProject(project)">Supprimer</button>
                </template>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-else class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
      <div v-for="project in filteredProjects" :key="project.id"
           class="card group hover:shadow-card-hover transition-all duration-200">

        <div class="flex items-start justify-between mb-4">
          <div class="kpi-icon">
            <svg class="w-5 h-5" style="color:#16215a" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V7z" />
            </svg>
          </div>
          <div class="flex items-center gap-2">
            <span v-if="project.archived_at" class="badge badge-neutral">Archivé</span>
            <span v-else class="badge" :class="statusBadge(project)">{{ statusLabel(project) }}</span>
            <!-- Plan §3.4 — indicateur de santé (risk_score), complémentaire du badge de statut. -->
            <HealthBadge v-if="project.risk_score != null" :risk-score="project.risk_score" />
            <button v-if="canRestoreProject && project.archived_at" class="text-[11px] font-semibold hover:underline" style="color:#16215a" @click="restoreProject(project)">
              Restaurer
            </button>
            <template v-if="!project.archived_at">
              <button v-if="canEditProject" class="text-[11px] font-semibold hover:underline" style="color:#8a9099" @click="openEdit(project)">
                Modifier
              </button>
              <button v-if="canDeleteProject" class="text-[11px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeProject(project)">
                Supprimer
              </button>
            </template>
          </div>
        </div>

        <h3 v-if="project.archived_at" class="font-display font-bold text-sm mb-1" style="color:#16215a">{{ project.name }}</h3>
        <NuxtLink v-else :to="`/projects/${project.id}`" class="block group/title">
          <h3 class="font-display font-bold text-sm mb-1 transition-colors duration-200 group-hover/title:underline flex items-center gap-1.5" style="color:#16215a">
            {{ project.name }}
            <svg class="w-3.5 h-3.5 flex-shrink-0 opacity-0 group-hover/title:opacity-100 transition-opacity duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6" />
            </svg>
          </h3>
        </NuxtLink>
        <p class="text-xs mb-3 line-clamp-2" style="color:#8a9099">{{ plainText(project.description) }}</p>
        <p v-if="project.funder_name || project.geographic_zone" class="text-xs mb-3" style="color:#16215a">
          {{ [project.funder_name ? `Bailleur : ${project.funder_name}` : '', project.geographic_zone ? `Zone : ${project.geographic_zone}` : ''].filter(Boolean).join(' · ') }}
        </p>
        <p v-if="project.archived_at" class="text-[11px] mb-3" style="color:#8a9099">Archivé le {{ formatDate(project.archived_at) }}</p>

        <AIAssistantButton v-if="!project.archived_at" context-type="project" :context-id="project.id" label="Analyser avec l'IA" class="mb-4" />

        <div class="mb-4">
          <div class="flex justify-between text-xs mb-1.5">
            <span style="color:#8a9099">Progression (temporelle)</span>
            <span class="font-mono-label font-semibold tabular-nums" style="color:#16215a">{{ timeProgress(project) }}%</span>
          </div>
          <div class="progress-track h-2">
            <div class="progress-fill h-2" :style="`width:${timeProgress(project)}%`"></div>
          </div>
        </div>

        <div class="flex items-center justify-between pt-3" style="border-top:1px solid #e7e8ea">
          <div class="flex items-center gap-1 text-xs" style="color:#8a9099">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
            {{ formatDate(project.end_date) }}
          </div>
          <span class="font-mono-label text-xs font-semibold" style="color:#16215a">{{ formatBudget(project.budget_total) }}</span>
        </div>
      </div>
    </div>

    <!-- Plan §1.4 — pagination serveur. -->
    <div v-if="meta.last_page > 1" class="flex items-center justify-center gap-3 pt-2">
      <button class="btn-secondary" style="padding:6px 14px;font-size:12px" :disabled="page <= 1" @click="goToPage(page - 1)">
        ← Précédent
      </button>
      <span class="font-mono-label text-xs tabular-nums" style="color:#8a9099">
        Page {{ meta.current_page }} / {{ meta.last_page }}
      </span>
      <button class="btn-secondary" style="padding:6px 14px;font-size:12px" :disabled="page >= meta.last_page" @click="goToPage(page + 1)">
        Suivant →
      </button>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()

// Antidating a project (start_date in the past — Plan §1.1) stays allowed
// unconditionally, but end_date must never resolve to a project that's
// already over the moment it's created: it can't be before today, and it
// can't be before start_date either (an end before its own start makes no
// sense regardless of today). The field's :min is whichever of the two is
// later.
const todayInput = new Date().toISOString().slice(0, 10)
const endDateMin = computed(() => {
  const start = form.start_date
  if (!start) return todayInput
  return start > todayInput ? start : todayInput
})

const activeFilter = ref('Tous')
const filters = ['Tous', 'En cours', 'Planifié', 'En retard', 'Terminé']
const archivedMode = ref(false)
// Plan §3.5 — vue carte (Leaflet) vs grille.
const viewMode = ref('grid')
const mapProjects = ref([])
const search = ref('')
const projects = ref([])
// Plan §1.4 — pagination serveur (le backend pagine déjà, meta consommé ici).
const page = ref(1)
const meta = reactive({ total: 0, per_page: 15, current_page: 1, last_page: 1 })
const programmes = ref([])
const orgUsers = ref([])
const loading = ref(true)
const formOpen = ref(false)
const editingId = ref(null)
const saving = ref(false)
const formError = ref('')
const form = reactive({
  name: '', description: '', budget_total: 0, start_date: '', end_date: '',
  status: 'planning', programme_id: null, project_type: '', custom_fields: {}, member_ids: [],
  funder_name: '', geographic_zone: '',
  reference_lat_min: null, reference_lat_max: null, reference_lng_min: null, reference_lng_max: null,
})

// Priority 0/1 of the Modifier/Supprimer audit correction: gated to match
// ProjectPolicy exactly (update: coordinator/se_manager/super_admin;
// delete: coordinator/super_admin — se_manager can edit but not delete).
const canEditProject = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))
const canDeleteProject = computed(() => ['coordinator', 'super_admin'].includes(currentUser.value?.role))
// Plan §2.3 — le coordinateur ne peut pas toucher au budget/dates au update.
const isCoordinator = computed(() => currentUser.value?.role === 'coordinator')
// Plan §2.1 — la restauration d'un projet archivé est réservée au super_admin
// (ProjectPolicy::restore).
const canRestoreProject = computed(() => currentUser.value?.role === 'super_admin')
// ProjectPolicy::create — mêmes rôles que le raccourci de la barre latérale.
const canCreateProject = computed(() => !['super_admin', 'se_manager', 'accountant', 'partner'].includes(currentUser.value?.role))

const setArchivedMode = (archived) => {
  archivedMode.value = archived
  page.value = 1
  load()
}

const goToPage = (target) => {
  page.value = Math.max(1, Math.min(target, meta.last_page))
  load()
}

// Plan §3.5 — la carte a besoin de tout le jeu de projets (pas la page en
// cours) ; on recharge en per_page large et on calcule l'avancement temporel
// pour la popup.
const setViewMode = (mode) => {
  viewMode.value = mode
  if (mode === 'map') loadMapData()
}

const loadMapData = async () => {
  loading.value = true
  try {
    const params = ['per_page=500']
    if (search.value) params.push(`search=${encodeURIComponent(search.value)}`)
    if (archivedMode.value) params.push('include_archived=only')
    const res = await apiFetch(`/v1/projects?${params.join('&')}`)
    mapProjects.value = (res.data || []).map((p) => ({ ...p, progress_percent: timeProgress(p) }))
  } catch {
    mapProjects.value = []
  } finally {
    loading.value = false
  }
}

const statusMap = {
  planning: { label: 'Planifié', badge: 'badge-planned' },
  active: { label: 'En cours', badge: 'badge-brand' },
  on_hold: { label: 'En pause', badge: 'badge-warning' },
  completed: { label: 'Terminé', badge: 'badge-success' },
  cancelled: { label: 'Annulé', badge: 'badge-error' },
}

const isOverdue = (project) => {
  if (!project.end_date) return false
  return ['active', 'on_hold'].includes(project.status) && new Date(project.end_date) < new Date()
}

const statusLabel = (project) => isOverdue(project) ? 'En retard' : (statusMap[project.status]?.label || project.status)
const statusBadge = (project) => isOverdue(project) ? 'badge-warning' : (statusMap[project.status]?.badge || 'badge-neutral')

const timeProgress = (project) => {
  if (!project.start_date || !project.end_date) return 0
  const start = new Date(project.start_date).getTime()
  const end = new Date(project.end_date).getTime()
  const now = Date.now()
  if (end <= start) return 0
  return Math.max(0, Math.min(100, Math.round(((now - start) / (end - start)) * 100)))
}

const formatDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { month: 'short', year: 'numeric' }) : '—'
const formatBudget = (value) => value ? `${(value / 1000000).toFixed(1)}M FCFA` : '—'

// Plan §3.6 — la description peut contenir du HTML (éditeur enrichi) ;
// l'affichage en lecture le réduit à du texte pur (jamais de v-html brut).
const plainText = (value) => {
  if (!value) return ''
  if (typeof document === 'undefined') return value.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()
  const el = document.createElement('div')
  el.innerHTML = value
  return el.textContent || ''
}

const filteredProjects = computed(() => {
  if (archivedMode.value || activeFilter.value === 'Tous') return projects.value
  return projects.value.filter(p => statusLabel(p) === activeFilter.value)
})

const load = async () => {
  loading.value = true
  try {
    const params = [`page=${page.value}`, `per_page=${meta.per_page}`]
    if (search.value) params.push(`search=${encodeURIComponent(search.value)}`)
    // Plan §2.2 — vue "Archivés" via include_archived=only.
    if (archivedMode.value) params.push('include_archived=only')
    const query = params.length ? `?${params.join('&')}` : ''
    const res = await apiFetch(`/v1/projects${query}`)
    projects.value = res.data || []
    // Plan §1.4 — consume backend meta for the pagination controls.
    if (res.meta) Object.assign(meta, res.meta)
  } catch {
    projects.value = []
  } finally {
    loading.value = false
  }
}

const loadProgrammes = async () => {
  try {
    const res = await apiFetch('/v1/programmes')
    programmes.value = res.data || []
  } catch {
    programmes.value = []
  }
}

const loadOrgUsers = async () => {
  try {
    const res = await apiFetch('/v1/users')
    orgUsers.value = res.data || []
  } catch {
    // Some roles (e.g. field_agent) can't list users — the team picker is
    // simply empty for them rather than blocking project creation.
    orgUsers.value = []
  }
}

const openCreate = () => {
  editingId.value = null
  form.name = ''
  form.description = ''
  form.budget_total = 0
  form.start_date = ''
  form.end_date = ''
  form.status = 'planning'
  form.programme_id = null
  form.project_type = ''
  form.custom_fields = {}
  form.member_ids = []
  form.funder_name = ''
  form.geographic_zone = ''
  form.reference_lat_min = null
  form.reference_lat_max = null
  form.reference_lng_min = null
  form.reference_lng_max = null
  formError.value = ''
  formOpen.value = true
}

const toDateInput = (value) => value ? new Date(value).toISOString().slice(0, 10) : ''

const openEdit = (project) => {
  editingId.value = project.id
  form.name = project.name
  form.description = project.description || ''
  form.budget_total = project.budget_total
  form.start_date = toDateInput(project.start_date)
  form.end_date = toDateInput(project.end_date)
  form.status = project.status
  form.funder_name = project.funder_name || ''
  form.geographic_zone = project.geographic_zone || ''
  form.reference_lat_min = project.reference_lat_min ?? null
  form.reference_lat_max = project.reference_lat_max ?? null
  form.reference_lng_min = project.reference_lng_min ?? null
  form.reference_lng_max = project.reference_lng_max ?? null
  formError.value = ''
  formOpen.value = true
}

const saveProject = async () => {
  saving.value = true
  formError.value = ''
  try {
    if (editingId.value) {
      // Plan §2.3 : pour le coordinateur, budget/dates sont désactivées dans
      // le formulaire et le backend les ignore silencieusement de toute façon.
      const { name, description, budget_total, start_date, end_date, status, funder_name, geographic_zone } = form
      // §3.5 — '' (input vidé) → null pour désactiver le contrôle GPS.
      const gpsNull = (v) => (v === '' || v === null || v === undefined) ? null : Number(v)
      await apiFetch(`/v1/projects/${editingId.value}`, {
        method: 'PUT',
        body: {
          name, description, budget_total, start_date, end_date, status, funder_name, geographic_zone,
          reference_lat_min: gpsNull(form.reference_lat_min),
          reference_lat_max: gpsNull(form.reference_lat_max),
          reference_lng_min: gpsNull(form.reference_lng_min),
          reference_lng_max: gpsNull(form.reference_lng_max),
        },
      })
    } else {
      await apiFetch('/v1/projects', { method: 'POST', body: { ...form } })
    }
    formOpen.value = false
    await load()
  } catch (error) {
    formError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    saving.value = false
  }
}

const removeProject = async (project) => {
  const confirmed = await useConfirm().confirm({
    title: `Supprimer le projet "${project.name}" ?`,
    description: "S'il contient des activités ou dépenses, il sera archivé (restaurable). Sinon, suppression définitive.",
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    const res = await apiFetch(`/v1/projects/${project.id}`, { method: 'DELETE' })
    // Plan §2.1 — réponse différenciée archivage vs suppression définitive.
    alert(res?.deleted_permanently
      ? 'Projet supprimé définitivement.'
      : 'Projet archivé. Retrouvez-le dans l\'onglet « Archivés » (restauration réservée au super admin).')
    await load()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer ce projet.')
  }
}

const restoreProject = async (project) => {
  const confirmed = await useConfirm().confirm({
    title: `Restaurer le projet "${project.name}" ?`,
    confirmLabel: 'Restaurer',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${project.id}/restore`, { method: 'POST' })
    alert('Projet restauré.')
    await load()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de restaurer ce projet.')
  }
}

onMounted(async () => {
  if (!currentUser.value) await useAuth().me().catch(() => {})
  await Promise.all([load(), loadProgrammes(), loadOrgUsers()])
  // Deep-link from the centralized "+ Créer" button (topbar) — that menu is
  // itself hidden for roles that can't create a project, but guard the
  // query param too in case of a stale link.
  const route = useRoute()
  if (route.query.create && canCreateProject.value) openCreate()
  // Deep-link from the project detail page's "Modifier" button.
  if (route.query.edit) {
    const target = projects.value.find((p) => String(p.id) === String(route.query.edit))
    if (target) openEdit(target)
  }
})
</script>
