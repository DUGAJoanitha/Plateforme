<template>
  <div class="p-6 md:p-8 space-y-6">
    <!-- Header -->
    <div class="page-header">
      <div>
        <h1 class="page-title">Projets</h1>
        <p class="page-subtitle">Gérez et suivez tous vos projets</p>
      </div>
      <button class="btn-primary" @click="openCreate">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Nouveau projet
      </button>
    </div>

    <!-- Create/Edit form -->
    <div v-if="formOpen" class="card space-y-4">
      <h2 class="font-display font-semibold text-sm text-on-surface">{{ editingId ? 'Modifier le projet' : 'Nouveau projet' }}</h2>

      <!-- Étape 1 (création uniquement) : type de projet — détermine les
           champs disponibles et les suggestions IA (budget/risques). -->
      <template v-if="!editingId && formStep === 'type'">
        <p class="text-xs" style="color:#8a9099">Choisissez le type de ce projet.</p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <button
            v-for="t in projectTypes"
            :key="t.key"
            type="button"
            class="type-card text-left"
            :class="{ 'type-card--selected': form.project_type === t.key }"
            @click="selectType(t.key)"
          >
            <span class="text-sm font-semibold text-on-surface block">{{ t.label }}</span>
            <span class="text-xs mt-1 block" style="color:#8a9099">{{ t.description }}</span>
          </button>
        </div>
        <div class="flex gap-2">
          <button class="btn-primary" :disabled="!form.project_type" @click="formStep = 'form'">Continuer</button>
          <button class="btn-secondary" @click="formOpen = false">Annuler</button>
        </div>
      </template>

      <!-- Étape 2 : formulaire — champs communs uniquement par défaut. -->
      <template v-else>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div class="md:col-span-2">
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
            <input v-model="form.name" class="input-field" placeholder="Nom du projet" />
          </div>
          <div class="md:col-span-2">
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Description</label>
            <textarea v-model="form.description" class="input-field" rows="2" placeholder="Description"></textarea>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Budget total (FCFA)</label>
            <input v-model.number="form.budget_total" type="number" step="25" class="input-field" placeholder="0" />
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
              <input v-model="form.start_date" type="date" class="input-field" :min="editingId ? undefined : todayInput" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Fin</label>
              <input v-model="form.end_date" type="date" class="input-field" :min="editingId ? undefined : (form.start_date || todayInput)" />
            </div>
          </div>

          <!-- Champs spécifiques au type choisi (config/project_types.php),
               ajoutés un par un via "+" — jamais tous actifs par défaut. -->
          <div v-if="!editingId && form.project_type" class="md:col-span-2 space-y-3">
            <div v-for="f in activeExtraFields" :key="f.name" class="flex items-start gap-2">
              <div class="flex-1"><DynamicFormField :field="f" v-model="form.custom_fields[f.name]" /></div>
              <button type="button" class="text-xs font-semibold hover:underline mt-6" style="color:#ba1a1a" @click="removeExtraField(f)">Retirer</button>
            </div>
            <div v-if="availableExtraFields.length">
              <button type="button" class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="extraFieldPickerOpen = !extraFieldPickerOpen">
                + Ajouter un champ
              </button>
              <div v-if="extraFieldPickerOpen" class="flex flex-wrap gap-2 mt-2">
                <button
                  v-for="f in availableExtraFields"
                  :key="f.name"
                  type="button"
                  class="text-xs px-3 py-1.5 rounded-full"
                  style="background:#fff;color:#8a9099;border:1px solid #e7e8ea"
                  @click="addExtraField(f)"
                >
                  + {{ f.label }}
                </button>
              </div>
            </div>
          </div>

          <!-- Team picker: only meaningful at creation, the update endpoint doesn't accept member_ids. -->
          <div v-if="!editingId" class="md:col-span-2">
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Équipe</label>
            <div class="flex flex-wrap gap-2">
              <label
                v-for="u in orgUsers"
                :key="u.id"
                class="text-xs px-3 py-1.5 rounded-full flex items-center gap-1.5 cursor-pointer transition-all"
                :style="form.member_ids.includes(u.id)
                  ? 'background:rgba(136,69,49,0.12);color:#16215a;border:1px solid rgba(136,69,49,0.4);font-weight:600'
                  : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
              >
                <input type="checkbox" :value="u.id" v-model="form.member_ids" class="hidden" />
                {{ u.name }}
              </label>
              <p v-if="!orgUsers.length" class="text-xs" style="color:#8a9099">Aucun autre membre disponible.</p>
            </div>
          </div>
        </div>
        <p v-if="formError" class="text-xs font-medium" style="color:#ba1a1a">{{ formError }}</p>
        <div class="flex gap-2">
          <button v-if="!editingId" class="btn-secondary" @click="formStep = 'type'">← Changer le type</button>
          <button class="btn-primary" :disabled="saving" @click="saveProject">
            {{ saving ? 'Enregistrement...' : (editingId ? 'Enregistrer' : 'Créer') }}
          </button>
          <button class="btn-secondary" @click="formOpen = false">Annuler</button>
        </div>
      </template>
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
      <div class="ml-auto relative">
        <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4" fill="none" stroke="#8a9099" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0" />
        </svg>
        <input v-model="search" type="text" placeholder="Rechercher un projet..." @keyup.enter="load"
               class="input-field pl-9 w-64 text-sm" style="padding-top:8px;padding-bottom:8px" />
      </div>
    </div>

    <!-- Projects Grid -->
    <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!filteredProjects.length" class="text-sm" style="color:#8a9099">Aucun projet trouvé.</div>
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
            <span class="badge" :class="statusBadge(project)">{{ statusLabel(project) }}</span>
            <button v-if="canEditProject" class="text-[11px] font-semibold hover:underline" style="color:#8a9099" @click="openEdit(project)">
              Modifier
            </button>
            <button v-if="canDeleteProject" class="text-[11px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeProject(project)">
              Supprimer
            </button>
          </div>
        </div>

        <NuxtLink :to="`/projects/${project.id}`" class="block group/title">
          <h3 class="font-display font-bold text-sm mb-1 transition-colors duration-200 group-hover/title:underline flex items-center gap-1.5" style="color:#16215a">
            {{ project.name }}
            <svg class="w-3.5 h-3.5 flex-shrink-0 opacity-0 group-hover/title:opacity-100 transition-opacity duration-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6" />
            </svg>
          </h3>
        </NuxtLink>
        <p class="text-xs mb-3 line-clamp-2" style="color:#8a9099">{{ project.description }}</p>

        <AIAssistantButton context-type="project" :context-id="project.id" label="Analyser avec l'IA" class="mb-4" />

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
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()

const activeFilter = ref('Tous')
const filters = ['Tous', 'En cours', 'Planifié', 'En retard', 'Terminé']
const search = ref('')
const projects = ref([])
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
})

// ── Partie E: project type (replaces the organisation-sector-driven extra
// fields — config/project_types.php now drives the dynamic form and the AI
// budget/risk suggestions, not config/sectors.php). ──────────────────────
const projectTypes = ref([])
const formStep = ref('type') // 'type' | 'form' — creation only, edit always goes straight to 'form'
const activeExtraFieldNames = ref([])
const extraFieldPickerOpen = ref(false)

const selectedTypePreset = computed(() => projectTypes.value.find((t) => t.key === form.project_type) || null)
const activeExtraFields = computed(() =>
  (selectedTypePreset.value?.extra_fields || []).filter((f) => activeExtraFieldNames.value.includes(f.name))
)
const availableExtraFields = computed(() =>
  (selectedTypePreset.value?.extra_fields || []).filter((f) => !activeExtraFieldNames.value.includes(f.name))
)

const selectType = (key) => {
  form.project_type = key
  activeExtraFieldNames.value = []
  form.custom_fields = {}
  extraFieldPickerOpen.value = false
}

const addExtraField = (field) => {
  activeExtraFieldNames.value.push(field.name)
  if (!(field.name in form.custom_fields)) {
    form.custom_fields[field.name] = field.type === 'boolean' ? false : null
  }
}

const removeExtraField = (field) => {
  activeExtraFieldNames.value = activeExtraFieldNames.value.filter((n) => n !== field.name)
  delete form.custom_fields[field.name]
}

const loadProjectTypes = async () => {
  try {
    const res = await apiFetch('/v1/project-types')
    projectTypes.value = res.data || []
  } catch {
    projectTypes.value = []
  }
}

// Priority 0/1 of the Modifier/Supprimer audit correction: gated to match
// ProjectPolicy exactly (update: coordinator/se_manager/super_admin;
// delete: coordinator/super_admin — se_manager can edit but not delete).
const canEditProject = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))
const canDeleteProject = computed(() => ['coordinator', 'super_admin'].includes(currentUser.value?.role))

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

const todayInput = new Date().toISOString().slice(0, 10)

const formatDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { month: 'short', year: 'numeric' }) : '—'
const formatBudget = (value) => value ? `${(value / 1000000).toFixed(1)}M FCFA` : '—'

const filteredProjects = computed(() => {
  if (activeFilter.value === 'Tous') return projects.value
  return projects.value.filter(p => statusLabel(p) === activeFilter.value)
})

const load = async () => {
  loading.value = true
  try {
    const query = search.value ? `?search=${encodeURIComponent(search.value)}` : ''
    const res = await apiFetch(`/v1/projects${query}`)
    projects.value = res.data || []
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
  activeExtraFieldNames.value = []
  extraFieldPickerOpen.value = false
  formStep.value = 'type'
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
  formStep.value = 'form'
  formError.value = ''
  formOpen.value = true
}

const saveProject = async () => {
  saving.value = true
  formError.value = ''
  try {
    if (editingId.value) {
      const { name, description, budget_total, start_date, end_date, status } = form
      await apiFetch(`/v1/projects/${editingId.value}`, {
        method: 'PUT',
        body: { name, description, budget_total, start_date, end_date, status },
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
  if (!confirm(`Es-tu sûr de vouloir supprimer le projet "${project.name}" ? Cette action est irréversible.`)) return
  try {
    await apiFetch(`/v1/projects/${project.id}`, { method: 'DELETE' })
    await load()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer ce projet.')
  }
}

onMounted(async () => {
  if (!currentUser.value) await useAuth().me().catch(() => {})
  await Promise.all([load(), loadProgrammes(), loadOrgUsers(), loadProjectTypes()])
  // Deep-link from the centralized "+ Créer" button (topbar).
  const route = useRoute()
  if (route.query.create) openCreate()
  // Deep-link from the project detail page's "Modifier" button.
  if (route.query.edit) {
    const target = projects.value.find((p) => String(p.id) === String(route.query.edit))
    if (target) openEdit(target)
  }
})
</script>

<style scoped>
.type-card {
  padding: 16px;
  border-radius: 1rem;
  border: 1px solid #e7e8ea;
  background: #fff;
  transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
  cursor: pointer;
}
.type-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(136, 69, 49, 0.1);
}
.type-card--selected {
  border-color: #16215a;
  background: rgba(136, 69, 49, 0.06);
  box-shadow: 0 6px 16px rgba(136, 69, 49, 0.14);
}
</style>
