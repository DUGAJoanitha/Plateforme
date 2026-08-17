<template>
  <div class="p-6 md:p-8 space-y-6">
    <div class="flex items-center justify-between">
      <div>
        <h1 class="text-2xl font-bold text-on-surface">Terrain</h1>
        <p class="text-sm mt-0.5" style="color:#8a9099">Formulaires terrain et soumissions</p>
      </div>
      <div class="flex items-center gap-2">
        <NuxtLink v-if="canReviewFlagged" :to="`/field/review?project=${selectedProjectId || ''}`" class="btn-secondary">
          Soumissions à revoir
        </NuxtLink>
        <button class="btn-primary" :disabled="!selectedProjectId" @click="openCreate">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
          Nouveau formulaire
        </button>
      </div>
    </div>

    <!-- Project selector -->
    <div class="flex items-center gap-3">
      <label class="text-xs font-semibold text-on-surface">Projet</label>
      <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="loadForms">
        <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
      </select>
    </div>

    <!-- Create form -->
    <div v-if="formOpen" class="card-sm space-y-4">
      <h2 class="font-semibold text-on-surface text-sm">{{ editingFormId ? 'Modifier le formulaire terrain' : 'Nouveau formulaire terrain' }}</h2>
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
        <input v-model="createForm.name" class="input-field" placeholder="ex: Vérification état forage" />
      </div>
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Description (optionnel)</label>
        <textarea v-model="createForm.description" class="input-field" rows="2"></textarea>
      </div>

      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Activité concernée</label>
        <select v-model="createForm.activity_id" class="input-field" :disabled="!assignedActivities.length">
          <option value="" disabled>Choisir une activité assignée à un agent...</option>
          <option v-for="a in assignedActivities" :key="a.id" :value="a.id">
            {{ a.name }} — {{ assigneeNames(a) }}
          </option>
        </select>
        <p class="text-xs mt-1.5" style="color:#8a9099">
          Seules les activités déjà assignées à un agent terrain apparaissent ici — le formulaire ne sera visible que pour cet/ces agent(s).
        </p>
        <p v-if="!assignedActivities.length" class="text-xs mt-1.5 font-medium" style="color:#ba1a1a">
          Aucune activité assignée sur ce projet — assignez d'abord un agent à une activité (onglet Activités).
        </p>
      </div>

      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Lier à un KPI (optionnel)</label>
        <select v-model="createForm.kpi_id" class="input-field">
          <option value="">Aucun</option>
          <option v-for="k in linkableKpis" :key="k.id" :value="k.id">{{ k.name }}</option>
        </select>
        <p class="text-xs mt-1.5" style="color:#8a9099">
          Une soumission validée de ce formulaire fera progresser ce KPI automatiquement, sans ressaisie.
        </p>
        <input
          v-if="createForm.kpi_id"
          v-model="createForm.kpi_value_field"
          class="input-field mt-2"
          placeholder="Nom du champ qui contient la valeur (ex: beneficiaries_count)"
        />
      </div>

      <div>
        <div class="flex items-center justify-between mb-1.5">
          <label class="block text-xs font-semibold text-on-surface">Champs du formulaire</label>
          <button class="text-xs font-semibold" style="color:#16215a" @click="addField">+ Ajouter un champ</button>
        </div>
        <p v-if="!createForm.fields.length" class="text-xs" style="color:#8a9099">Aucun champ — ajoutez-en au moins un.</p>
        <div v-for="(field, idx) in createForm.fields" :key="idx" class="grid grid-cols-12 gap-2 items-start mb-2 p-2 rounded-xl" style="border:1px solid #e7e8ea">
          <input v-model="field.label" class="input-field col-span-4" placeholder="Libellé (ex: Nombre de bénéficiaires)" @input="syncFieldName(field)" />
          <select v-model="field.type" class="input-field col-span-3">
            <option value="text">Texte</option>
            <option value="number">Nombre</option>
            <option value="date">Date</option>
            <option value="select">Choix multiple</option>
            <option value="boolean">Oui/Non</option>
          </select>
          <input
            v-if="field.type === 'select'"
            v-model="field.optionsText"
            class="input-field col-span-4"
            placeholder="Options séparées par des virgules"
          />
          <label v-else class="col-span-4 flex items-center gap-1.5 text-xs pt-2.5" style="color:#8a9099">
            <input type="checkbox" v-model="field.required" /> obligatoire
          </label>
          <button class="col-span-1 text-xs font-semibold pt-2.5" style="color:#ba1a1a" @click="createForm.fields.splice(idx, 1)">✕</button>
        </div>
      </div>

      <div class="flex flex-wrap gap-4">
        <label class="flex items-center gap-2 text-xs font-semibold text-on-surface">
          <input type="checkbox" v-model="createForm.requires_photo" /> Photo obligatoire
        </label>
        <label class="flex items-center gap-2 text-xs font-semibold text-on-surface">
          <input type="checkbox" v-model="createForm.requires_gps" /> Géolocalisation obligatoire
        </label>
        <label class="flex items-center gap-2 text-xs font-semibold text-on-surface">
          <input type="checkbox" v-model="createForm.requires_signature" /> Signature obligatoire
        </label>
      </div>
      <p class="text-xs" style="color:#8a9099">Photo/GPS activent les vérifications anti-fraude (duplication, cohérence GPS) au moment de la soumission.</p>

      <p v-if="createError" class="text-xs font-medium" style="color:#ba1a1a">{{ createError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="creating" @click="createFieldForm">
          {{ creating ? 'Enregistrement...' : (editingFormId ? 'Enregistrer les modifications' : 'Publier le formulaire') }}
        </button>
        <button class="btn-secondary" @click="formOpen = false">Annuler</button>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <!-- Forms list -->
      <div class="card-sm">
        <h2 class="font-semibold text-on-surface mb-4">Formulaires actifs</h2>
        <div v-if="loadingForms" class="text-sm" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!forms.length" class="text-sm" style="color:#8a9099">Aucun formulaire pour ce projet.</div>
        <div v-else class="space-y-3">
          <div v-for="form in forms" :key="form.id"
               class="flex items-center gap-4 p-3 rounded-xl hover:bg-brand-tinted cursor-pointer transition-colors"
               style="border:1px solid #e7e8ea"
               :class="{ 'bg-brand-tinted': selectedFormId === form.id }"
               @click="selectForm(form)">
            <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0" style="background:rgba(74, 143, 168,0.1);color:#16215a">
              <LucideIcon name="Folder" class="w-5 h-5" />
            </div>
            <div class="flex-1 min-w-0">
              <p class="text-sm font-semibold text-on-surface truncate">{{ form.name }}</p>
              <p class="text-xs mt-0.5 truncate" style="color:#16215a">{{ form.activity?.name || 'Aucune activité liée' }}</p>
              <p class="text-xs mt-0.5" style="color:#8a9099">v{{ form.version }} · {{ form.submissions?.length || 0 }} soumission(s) récentes</p>
            </div>
            <button
              type="button"
              class="text-[10px] font-semibold flex-shrink-0 hover:underline"
              style="color:#16215a"
              @click.stop="openEdit(form)"
            >
              Modifier
            </button>
          </div>
        </div>
      </div>

      <!-- Submissions for selected form -->
      <div class="card-sm">
        <h2 class="font-semibold text-on-surface mb-4">Soumissions {{ selectedFormId ? '' : '(sélectionnez un formulaire)' }}</h2>
        <div v-if="loadingSubmissions" class="text-sm" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!submissions.length" class="text-sm" style="color:#8a9099">Aucune soumission.</div>
        <div v-else class="space-y-3">
          <div v-for="sub in submissions" :key="sub.id" class="p-3 rounded-xl transition-colors" style="border:1px solid #e7e8ea">
            <div class="flex items-start justify-between mb-2">
              <div>
                <p class="text-xs font-semibold text-on-surface">{{ sub.agent?.name || 'Agent inconnu' }}</p>
                <p class="text-[10px] mt-0.5" style="color:#8a9099">{{ formatDate(sub.created_at) }}</p>
              </div>
              <span class="badge" :class="statusBadge(sub.status)" style="font-size:10px">{{ statusLabel(sub.status) }}</span>
            </div>
            <div class="flex gap-2 justify-end">
              <button class="text-[10px] font-semibold hover:underline" style="color:#16215a" @click="openDetail(sub)">
                Voir le détail{{ sub.status === 'pending' ? ' & traiter' : '' }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Map -->
    <div class="card-sm">
      <div class="flex items-center justify-between mb-4">
        <h2 class="font-semibold text-on-surface">Carte des interventions terrain</h2>
        <span class="text-xs" style="color:#8a9099">{{ mapPoints.length }} point(s) géolocalisé(s)</span>
      </div>
      <ClientOnly>
        <FieldMap :points="mapPoints" />
        <template #fallback>
          <div class="w-full h-72 rounded-xl flex items-center justify-center" style="background:#ffffff">
            <p class="text-sm" style="color:#8a9099">Chargement de la carte...</p>
          </div>
        </template>
      </ClientOnly>
    </div>

    <!-- Détail d'une soumission — photos, GPS, signature, réponses. C'est ici
         (et uniquement ici) que Valider/Rejeter sont proposés. -->
    <div v-if="detailLoading || detailTarget" class="quick-modal-backdrop" @click="closeDetail">
      <div class="quick-modal card" @click.stop>
        <div v-if="detailLoading" class="text-sm py-6 text-center" style="color:#8a9099">Chargement...</div>
        <template v-else-if="detailTarget">
          <div class="flex items-start justify-between mb-3 gap-2">
            <div>
              <h3 class="font-display font-semibold text-sm" style="color:#16215a">{{ detailTarget.agent?.name || 'Agent inconnu' }}</h3>
              <p class="text-xs mt-0.5" style="color:#8a9099">
                {{ detailTarget.form?.name || 'Formulaire' }} · {{ detailTarget.activity?.name || 'Aucune activité liée' }} · {{ formatDate(detailTarget.created_at) }}
              </p>
            </div>
            <span class="badge flex-shrink-0" :class="statusBadge(detailTarget.status)" style="font-size:10px">{{ statusLabel(detailTarget.status) }}</span>
          </div>

          <!-- Réponses -->
          <div class="mb-4 space-y-1.5">
            <p class="text-xs font-semibold mb-1" style="color:#16215a">Réponses</p>
            <p v-if="!answerEntries.length" class="text-xs" style="color:#8a9099">Aucune réponse enregistrée.</p>
            <div v-for="a in answerEntries" :key="a.key" class="flex justify-between gap-3 text-xs py-1" style="border-bottom:1px solid #e7e8ea">
              <span style="color:#8a9099">{{ a.label }}</span>
              <span class="font-semibold text-right" style="color:#16215a">{{ a.value }}</span>
            </div>
          </div>

          <!-- Photos -->
          <div v-if="detailTarget.photo_urls?.length" class="mb-4">
            <p class="text-xs font-semibold mb-2" style="color:#16215a">Photos ({{ detailTarget.photo_urls.length }})</p>
            <div class="flex flex-wrap gap-2">
              <button
                v-for="(url, i) in detailTarget.photo_urls"
                :key="i"
                type="button"
                class="p-0 border-0 bg-transparent cursor-pointer"
                @click="lightboxIndex = i"
              >
                <img :src="url" class="w-24 h-24 object-cover rounded-lg" style="border:1px solid #e7e8ea" alt="Photo soumise" />
              </button>
            </div>
            <PhotoLightbox v-model="lightboxIndex" :images="detailTarget.photo_urls" />
            <!-- A4 — estimation indicative, jamais une preuve. -->
            <p v-if="detailTarget.photo_headcount_estimate !== null && detailTarget.photo_headcount_estimate !== undefined" class="text-[11px] mt-2" style="color:#8a9099">
              📷 Estimation IA : ~{{ detailTarget.photo_headcount_estimate }} personne(s) sur la première photo
              (confiance {{ { high: 'élevée', medium: 'moyenne', low: 'faible' }[detailTarget.photo_headcount_confidence] || detailTarget.photo_headcount_confidence }}) — indicatif, à vérifier.
            </p>
            <!-- Module 4 (RGPD) — le floutage n'est appliqué qu'après
                 validation ; tant qu'il n'a pas eu lieu, on n'affiche rien
                 plutôt qu'un statut « en attente » qui n'apprendrait rien. -->
            <p v-if="detailTarget.face_blur_status" class="text-[11px] mt-1" :style="`color:${detailTarget.face_blur_status === 'unavailable' ? '#c9963a' : '#8a9099'}`">
              {{ faceBlurLabel(detailTarget) }}
            </p>
          </div>
          <p v-else class="text-xs mb-4" style="color:#8a9099">Aucune photo soumise.</p>

          <!-- Signature -->
          <div v-if="detailTarget.signature_display_url" class="mb-4">
            <p class="text-xs font-semibold mb-2" style="color:#16215a">
              Signature
              <span v-if="detailTarget.signature_verified === true" class="font-mono-label text-[10px] ml-1" style="color:#2e7d32">✓ intégrité vérifiée</span>
              <span v-else-if="detailTarget.signature_verified === false" class="font-mono-label text-[10px] ml-1" style="color:#ba1a1a">⚠ fichier modifié depuis la signature</span>
            </p>
            <a :href="detailTarget.signature_display_url" target="_blank" rel="noopener">
              <img :src="detailTarget.signature_display_url" class="h-16 rounded-lg" style="border:1px solid #e7e8ea;background:#fff" alt="Signature" />
            </a>
          </div>

          <!-- GPS -->
          <div v-if="detailTarget.gps_lat && detailTarget.gps_lng" class="mb-4">
            <p class="text-xs font-semibold mb-2" style="color:#16215a">Position GPS déclarée</p>
            <ClientOnly>
              <FieldMap :points="[{ lat: detailTarget.gps_lat, lng: detailTarget.gps_lng, agent: detailTarget.agent?.name, activity: detailTarget.activity?.name, created_at: detailTarget.created_at }]" />
              <template #fallback>
                <div class="w-full h-40 rounded-xl flex items-center justify-center" style="background:#ffffff">
                  <p class="text-xs" style="color:#8a9099">Chargement de la carte...</p>
                </div>
              </template>
            </ClientOnly>
            <p class="text-[10px] mt-1" style="color:#8a9099">{{ detailTarget.gps_lat }}, {{ detailTarget.gps_lng }}</p>
          </div>
          <p v-else class="text-xs mb-4" style="color:#8a9099">Aucune position GPS déclarée.</p>

          <p v-if="detailError" class="text-xs font-medium mb-3" style="color:#ba1a1a">{{ detailError }}</p>

          <div class="flex gap-2 justify-end pt-3" style="border-top:1px solid #e7e8ea">
            <button class="btn-secondary" @click="closeDetail">Fermer</button>
            <template v-if="detailTarget.status === 'pending'">
              <button class="btn-secondary" style="color:#ba1a1a" :disabled="detailActionLoading" @click="rejectDetail">Rejeter</button>
              <button class="btn-primary" :disabled="detailActionLoading" @click="validateDetail">
                {{ detailActionLoading ? 'Envoi...' : 'Valider' }}
              </button>
            </template>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()
// Matches FieldSubmissionPolicy::viewFlagged exactly.
const canReviewFlagged = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))

const projects = ref([])
const selectedProjectId = ref(null)
const forms = ref([])
const loadingForms = ref(true)
const formOpen = ref(false)
const creating = ref(false)
const createError = ref('')
const createForm = reactive({
  name: '',
  description: '',
  activity_id: '',
  kpi_id: '',
  kpi_value_field: '',
  requires_photo: false,
  requires_gps: false,
  requires_signature: false,
  fields: [],
})

// Activities actually assigned to a field agent (single responsible or the
// multi-assignee pivot, role === 'field_agent') — the only ones offered when
// creating a form, since that link is what scopes the form to that agent's
// own list. An activity assigned to a coordinator/se_manager (e.g. "créer un
// projet") is a management task, not fieldwork, and must not show up here.
const isFieldAgent = (u) => u?.role === 'field_agent'
const activities = ref([])
const assignedActivities = computed(() => activities.value.filter(a => isFieldAgent(a.responsible) || (a.assignees || []).some(isFieldAgent)))
const assigneeNames = (a) => {
  const names = [a.responsible, ...(a.assignees || [])].filter(isFieldAgent).map(u => u.name)
  return [...new Set(names)].join(', ') || 'Non assignée'
}

// Only 'project'-type KPIs accept a field-collection-driven measure — a
// 'financial'/'activity' one is computed automatically and would silently
// ignore a linked form (see FieldController::recordKpiMeasureFromSubmission).
const kpis = ref([])
const linkableKpis = computed(() => kpis.value.filter(k => k.type === 'project'))

const loadActivitiesAndKpis = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    activities.value = []
    kpis.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/activities`)
    // A slow, still in-flight request for a project the user has since
    // switched away from must not overwrite the newly selected project's
    // data (see the identical fix/comment in risks.vue/kpis.vue/finance.vue).
    if (selectedProjectId.value !== projectId) return
    activities.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) activities.value = []
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/kpis`)
    if (selectedProjectId.value !== projectId) return
    kpis.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) kpis.value = []
  }
}

let fieldNameCounter = 0
const addField = () => {
  fieldNameCounter += 1
  createForm.fields.push({ name: `champ_${fieldNameCounter}`, label: '', type: 'text', required: false, optionsText: '' })
}
// The field's technical `name` (used as the data_json key) is derived from
// its label so a form-builder doesn't need to expose that distinction —
// kept distinct from the label only so kpi_value_field can reference it.
const syncFieldName = (field) => {
  const slug = (field.label || '').toLowerCase().trim()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
  field.name = slug || field.name
}

const selectedFormId = ref(null)
const submissions = ref([])
const loadingSubmissions = ref(false)
const mapPoints = ref([])

const statusMap = {
  pending: { label: 'En attente', badge: 'badge-warning' },
  synced: { label: 'Synchronisé', badge: 'badge-neutral' },
  validated: { label: 'Validé', badge: 'badge-success' },
  rejected: { label: 'Rejeté', badge: 'badge-error' },
}
const statusLabel = (s) => statusMap[s]?.label || s
const statusBadge = (s) => statusMap[s]?.badge || 'badge-neutral'
const formatDate = (v) => v ? new Date(v).toLocaleString('fr-FR') : ''

// Module 4 (RGPD) — 'unavailable' doit se lire comme un avertissement, pas
// comme une anonymisation réussie : les photos sont alors restées intactes.
const faceBlurLabel = (sub) => ({
  blurred: `🔒 ${sub.faces_blurred_count} visage(s) floutés automatiquement avant archivage (RGPD).`,
  no_faces: '🔒 Aucun visage détecté sur les photos — rien à anonymiser.',
  unavailable: '⚠ Anonymisation des visages impossible (détection indisponible) — photos conservées en l\'état.',
  not_applicable: '',
}[sub.face_blur_status] || '')

const loadForms = async () => {
  submissions.value = []
  selectedFormId.value = null
  const projectId = selectedProjectId.value
  if (!projectId) {
    forms.value = []
    return
  }
  loadingForms.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/field/forms`)
    if (selectedProjectId.value !== projectId) return
    forms.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) forms.value = []
  } finally {
    if (selectedProjectId.value === projectId) loadingForms.value = false
  }
  if (selectedProjectId.value !== projectId) return
  await loadActivitiesAndKpis()
  try {
    const mapRes = await apiFetch(`/v1/projects/${projectId}/field/map-data`)
    if (selectedProjectId.value !== projectId) return
    mapPoints.value = mapRes.data || []
  } catch {
    if (selectedProjectId.value === projectId) mapPoints.value = []
  }
}

const loadProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
    if (projects.value.length) {
      // Deep-link from a "system_message" fraud-flag notification
      // (ValidateFieldSubmissionEvidenceJob), pre-filtered on the project.
      const fromQuery = Number(useRoute().query.project)
      selectedProjectId.value = projects.value.some(p => p.id === fromQuery) ? fromQuery : projects.value[0].id
      await loadForms()
    } else {
      loadingForms.value = false
    }
  } catch {
    loadingForms.value = false
  }
}

const selectForm = async (form) => {
  selectedFormId.value = form.id
  loadingSubmissions.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/field/forms/${form.id}/submissions`)
    submissions.value = res.data?.data || res.data || []
  } catch {
    submissions.value = []
  } finally {
    loadingSubmissions.value = false
  }
}

// null while creating a brand-new form; set to a form's id while editing one
// — createFieldForm() branches POST vs PUT off this.
const editingFormId = ref(null)

const openCreate = () => {
  editingFormId.value = null
  createForm.name = ''
  createForm.description = ''
  createForm.activity_id = assignedActivities.value[0]?.id || ''
  createForm.kpi_id = ''
  createForm.kpi_value_field = ''
  createForm.requires_photo = false
  createForm.requires_gps = false
  createForm.requires_signature = false
  createForm.fields = []
  fieldNameCounter = 0
  createError.value = ''
  formOpen.value = true
}

// There was previously no way back into an already-created form: the
// "+ Ajouter un champ" builder only ever ran once, at creation — a
// coordinator who forgot a field, or wanted to add one later, had nothing to
// click. This reopens the same builder pre-filled from the existing
// schema_json so createFieldForm() can PUT the change.
const openEdit = (form) => {
  editingFormId.value = form.id
  createForm.name = form.name || ''
  createForm.description = form.description || ''
  createForm.activity_id = form.activity_id || form.activity?.id || ''
  createForm.kpi_id = form.kpi_id || ''
  createForm.kpi_value_field = form.kpi_value_field || ''
  createForm.requires_photo = !!form.requires_photo
  createForm.requires_gps = !!form.requires_gps
  createForm.requires_signature = !!form.requires_signature
  const schemaFields = form.schema_json?.fields || []
  createForm.fields = schemaFields.map((f) => ({
    name: f.name,
    label: f.label || f.name,
    type: f.type || 'text',
    required: !!f.required,
    optionsText: (f.options || []).join(', '),
  }))
  fieldNameCounter = createForm.fields.length
  createError.value = ''
  formOpen.value = true
}

const createFieldForm = async () => {
  if (!createForm.activity_id) {
    createError.value = 'Choisissez une activité assignée à un agent terrain.'
    return
  }
  if (!createForm.fields.length) {
    createError.value = 'Ajoutez au moins un champ au formulaire.'
    return
  }

  creating.value = true
  createError.value = ''
  try {
    const schema = {
      fields: createForm.fields.map(f => ({
        name: f.name,
        label: f.label || f.name,
        type: f.type,
        required: !!f.required,
        ...(f.type === 'select' ? { options: f.optionsText.split(',').map(o => o.trim()).filter(Boolean) } : {}),
      })),
    }

    const body = {
      name: createForm.name,
      description: createForm.description || undefined,
      activity_id: createForm.activity_id,
      schema_json: JSON.stringify(schema),
      kpi_id: createForm.kpi_id || undefined,
      kpi_value_field: createForm.kpi_id ? createForm.kpi_value_field : undefined,
      requires_photo: createForm.requires_photo,
      requires_gps: createForm.requires_gps,
      requires_signature: createForm.requires_signature,
    }

    if (editingFormId.value) {
      await apiFetch(`/v1/projects/${selectedProjectId.value}/field/forms/${editingFormId.value}`, { method: 'PUT', body })
    } else {
      await apiFetch(`/v1/projects/${selectedProjectId.value}/field/forms`, { method: 'POST', body })
    }
    formOpen.value = false
    await loadForms()
  } catch (error) {
    createError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    creating.value = false
  }
}

// Detail view: a manager must see the answers, photos, GPS and signature
// before validating/rejecting — the list row itself only opens this, it
// never validates/rejects directly.
const detailTarget = ref(null)
const detailLoading = ref(false)
const detailError = ref('')
const detailActionLoading = ref(false)
const lightboxIndex = ref(null)

const openDetail = async (sub) => {
  detailTarget.value = null
  detailError.value = ''
  detailLoading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/field/submissions/${sub.id}`)
    detailTarget.value = res.data
  } catch (error) {
    detailError.value = error?.data?.message || 'Impossible de charger le détail de cette soumission.'
  } finally {
    detailLoading.value = false
  }
}

const closeDetail = () => {
  detailTarget.value = null
  detailError.value = ''
  lightboxIndex.value = null
}

// Renders data_json against the form's schema_json so answers show their
// human label ("Vérification état forage" fields) instead of raw technical
// keys — falls back to the key itself when the form/schema isn't available.
const answerEntries = computed(() => {
  if (!detailTarget.value) return []
  let data = detailTarget.value.data_json
  if (typeof data === 'string') {
    try { data = JSON.parse(data) } catch { data = {} }
  }
  data = data || {}

  let schemaFields = []
  const schema = detailTarget.value.form?.schema_json
  if (schema) {
    try {
      const parsed = typeof schema === 'string' ? JSON.parse(schema) : schema
      schemaFields = parsed?.fields || []
    } catch { schemaFields = [] }
  }

  return Object.entries(data).map(([key, value]) => {
    const field = schemaFields.find(f => f.name === key)
    const display = value === true ? 'Oui' : value === false ? 'Non' : (value ?? '—')
    return { key, label: field?.label || key, value: display }
  })
})

const validateDetail = async () => {
  if (!detailTarget.value) return
  detailActionLoading.value = true
  detailError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/field/submissions/${detailTarget.value.id}/validate`, { method: 'POST' })
    closeDetail()
    await selectForm({ id: selectedFormId.value })
  } catch (error) {
    detailError.value = error?.data?.message || 'Impossible de valider cette soumission.'
  } finally {
    detailActionLoading.value = false
  }
}

const rejectDetail = async () => {
  if (!detailTarget.value) return
  const reason = await usePrompt().prompt({
    title: 'Rejeter cette soumission',
    description: 'Le motif est communiqué à l\'agent terrain.',
    placeholder: 'Motif du rejet...',
    confirmLabel: 'Rejeter',
    color: 'danger',
    required: true,
  })
  if (!reason) return
  detailActionLoading.value = true
  detailError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/field/submissions/${detailTarget.value.id}/reject`, { method: 'POST', body: { reason } })
    closeDetail()
    await selectForm({ id: selectedFormId.value })
  } catch (error) {
    detailError.value = error?.data?.message || 'Impossible de rejeter cette soumission.'
  } finally {
    detailActionLoading.value = false
  }
}

onMounted(async () => {
  if (!currentUser.value) await useAuth().me().catch(() => {})
  await loadProjects()
})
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
  padding: 16px;
}
.quick-modal {
  width: 100%;
  max-width: 480px;
  max-height: 85vh;
  overflow-y: auto;
  background: #ffffff;
}
</style>
