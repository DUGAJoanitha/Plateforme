<template>
  <div class="p-6 md:p-8 space-y-6 max-w-3xl">
    <div class="page-header">
      <div>
        <h1 class="page-title">Collecte terrain</h1>
        <p class="page-subtitle">Remplissez un formulaire pour une de vos activités assignées</p>
      </div>
    </div>

    <div v-if="currentUser && currentUser.role !== 'field_agent'" class="card-sm text-sm" style="color:#ba1a1a">
      Cette page est réservée aux agents terrain — la soumission de collecte n'est pas ouverte à votre rôle.
    </div>

    <template v-else>

    <!-- Step 1: project -->
    <div class="card-sm space-y-2">
      <label class="block text-xs font-semibold text-on-surface">Projet</label>
      <select v-model="selectedProjectId" class="input-field" @change="onProjectChange">
        <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
      </select>
    </div>

    <!-- Step 2: my assigned activity -->
    <div class="card-sm space-y-2">
      <label class="block text-xs font-semibold text-on-surface">Activité assignée</label>
      <p class="text-xs" style="color:#8a9099">Chaque collecte doit prouver une activité précise qui vous est assignée.</p>
      <div v-if="loadingActivities" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!myActivities.length" class="p-3 rounded-xl text-xs font-medium" style="background:#ffdad6;color:#ba1a1a">
        Aucune activité ne vous est assignée sur ce projet. Contactez votre coordinateur.
      </div>
      <select v-else v-model="selectedActivityId" class="input-field" @change="onActivityChange">
        <option v-for="a in myActivities" :key="a.id" :value="a.id">{{ a.name }}</option>
      </select>
    </div>

    <!-- Step 3: form -->
    <div v-if="selectedActivityId" class="card-sm space-y-2">
      <label class="block text-xs font-semibold text-on-surface">Formulaire</label>
      <div v-if="loadingForms" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!forms.length" class="text-sm" style="color:#8a9099">Aucun formulaire pour cette activité.</div>
      <div v-else class="space-y-2">
        <button
          v-for="f in forms" :key="f.id"
          class="w-full text-left p-3 rounded-xl flex items-center gap-3 transition-colors"
          style="border:1px solid #e7e8ea"
          :class="{ 'bg-brand-tinted': selectedForm?.id === f.id, 'opacity-50 cursor-not-allowed': f.already_submitted_by_me }"
          :disabled="f.already_submitted_by_me"
          @click="!f.already_submitted_by_me && selectForm(f)"
        >
          <div class="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" style="background:rgba(74,143,168,0.1);color:#16215a">
            <LucideIcon name="FileText" class="w-4 h-4" />
          </div>
          <div class="min-w-0">
            <p class="text-sm font-semibold text-on-surface truncate">{{ f.name }}</p>
            <p v-if="f.already_submitted_by_me" class="text-xs font-semibold truncate" style="color:#4a8fa8">Déjà soumis</p>
            <p v-else-if="f.description" class="text-xs truncate" style="color:#8a9099">{{ f.description }}</p>
          </div>
        </button>
      </div>
    </div>

    <!-- Step 4: fill the form -->
    <div v-if="selectedForm" class="card-sm space-y-4">
      <h2 class="font-semibold text-on-surface text-sm">{{ selectedForm.name }}</h2>

      <!-- GPS -->
      <div class="p-3 rounded-xl flex items-center gap-3" style="border:1px solid #e7e8ea">
        <LucideIcon name="Map" class="w-4 h-4 flex-shrink-0" style="color:#16215a" />
        <div class="flex-1 min-w-0">
          <p v-if="locating" class="text-xs" style="color:#8a9099">Localisation en cours...</p>
          <p v-else-if="locationError" class="text-xs" style="color:#ba1a1a">{{ locationError }}</p>
          <p v-else-if="gpsLat" class="text-xs font-semibold text-on-surface">{{ gpsLat.toFixed(5) }}, {{ gpsLng.toFixed(5) }}</p>
          <p v-else class="text-xs" style="color:#8a9099">Position non capturée</p>
        </div>
        <button class="text-xs font-semibold" style="color:#16215a" @click="captureLocation">Actualiser</button>
      </div>

      <!-- Dynamic fields -->
      <div v-for="field in schemaFields" :key="field.name">
        <label class="block text-xs font-semibold text-on-surface mb-1.5">
          {{ field.label }} <span v-if="field.required" style="color:#ba1a1a">*</span>
        </label>
        <input v-if="field.type === 'text'" v-model="answers[field.name]" class="input-field" />
        <input v-else-if="field.type === 'number'" v-model.number="answers[field.name]" type="number" class="input-field" />
        <input v-else-if="field.type === 'date'" v-model="answers[field.name]" type="date" class="input-field" />
        <select v-else-if="field.type === 'select'" v-model="answers[field.name]" class="input-field">
          <option value="" disabled>Choisir...</option>
          <option v-for="o in field.options" :key="o" :value="o">{{ o }}</option>
        </select>
        <label v-else-if="field.type === 'boolean'" class="flex items-center gap-2 text-xs" style="color:#8a9099">
          <input type="checkbox" v-model="answers[field.name]" /> Oui
        </label>
      </div>

      <!-- Photos -->
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">
          Photos <span v-if="selectedForm.requires_photo" style="color:#ba1a1a">*</span>
        </label>
        <div class="flex flex-wrap gap-2">
          <div v-for="(p, idx) in photoPreviews" :key="idx" class="relative w-20 h-20">
            <img :src="p" class="w-20 h-20 rounded-xl object-cover" />
            <button class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full flex items-center justify-center text-white text-xs" style="background:#16215acc" @click="removePhoto(idx)">✕</button>
          </div>
          <label class="w-20 h-20 rounded-xl flex items-center justify-center cursor-pointer" style="border:1px dashed #e7e8ea">
            <LucideIcon name="Camera" class="w-5 h-5" style="color:#8a9099" />
            <input type="file" accept="image/*" capture="environment" multiple class="hidden" @change="addPhotos" />
          </label>
        </div>
      </div>

      <!-- Signature -->
      <div v-if="selectedForm.requires_signature">
        <div class="flex items-center justify-between mb-1.5">
          <label class="block text-xs font-semibold text-on-surface">Signature</label>
          <button class="text-xs font-semibold" style="color:#16215a" @click="clearSignature">Effacer</button>
        </div>
        <canvas
          ref="signatureCanvas"
          class="w-full rounded-xl cursor-crosshair"
          style="height:160px;border:1px solid #e7e8ea;touch-action:none"
          @pointerdown="startSignature"
          @pointermove="drawSignature"
          @pointerup="stopSignature"
          @pointerleave="stopSignature"
        ></canvas>
      </div>

      <p v-if="submitError" class="text-xs font-medium" style="color:#ba1a1a">{{ submitError }}</p>
      <button class="btn-primary w-full justify-center" :disabled="submitting" @click="submit">
        {{ submitting ? 'Envoi...' : 'Envoyer la collecte' }}
      </button>
    </div>

    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, nextTick } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()

const projects = ref([])
const selectedProjectId = ref(null)

const activities = ref([])
const loadingActivities = ref(false)
const myActivities = computed(() => {
  const me = currentUser.value?.id
  if (!me) return []
  return activities.value.filter(a => a.responsible?.id === me || a.assignees?.some(u => u.id === me))
})
const selectedActivityId = ref(null)

const forms = ref([])
const loadingForms = ref(false)
const selectedForm = ref(null)

const schemaFields = computed(() => {
  const schema = selectedForm.value?.schema_json
  const parsed = typeof schema === 'string' ? JSON.parse(schema) : schema
  return parsed?.fields || []
})
const answers = reactive({})

const gpsLat = ref(null)
const gpsLng = ref(null)
const locating = ref(false)
const locationError = ref('')

const photoFiles = ref([])
const photoPreviews = ref([])

const signatureCanvas = ref(null)
let signatureCtx = null
let signing = false
let signatureHasStrokes = false

const submitting = ref(false)
const submitError = ref('')

const loadProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
    if (projects.value.length) {
      selectedProjectId.value = projects.value[0].id
      await onProjectChange()
    }
  } catch {
    projects.value = []
  }
}

const onProjectChange = async () => {
  selectedActivityId.value = null
  selectedForm.value = null
  forms.value = []
  const projectId = selectedProjectId.value
  if (!projectId) return

  loadingActivities.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/activities`)
    // A slow, still in-flight request for a project the user has since
    // switched away from must not overwrite the newly selected project's
    // data (see the identical fix/comment in risks.vue/kpis.vue/finance.vue).
    if (selectedProjectId.value !== projectId) return
    activities.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) activities.value = []
  } finally {
    if (selectedProjectId.value === projectId) loadingActivities.value = false
  }

  if (selectedProjectId.value === projectId && myActivities.value.length) {
    selectedActivityId.value = myActivities.value[0].id
    await onActivityChange()
  }
}

const onActivityChange = async () => {
  selectedForm.value = null
  const projectId = selectedProjectId.value
  const activityId = selectedActivityId.value
  if (!activityId) {
    forms.value = []
    return
  }
  loadingForms.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/field/forms?activity_id=${activityId}`)
    if (selectedProjectId.value !== projectId || selectedActivityId.value !== activityId) return
    forms.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId && selectedActivityId.value === activityId) forms.value = []
  } finally {
    if (selectedProjectId.value === projectId && selectedActivityId.value === activityId) loadingForms.value = false
  }
}

const selectForm = async (f) => {
  selectedForm.value = f
  Object.keys(answers).forEach(k => delete answers[k])
  photoFiles.value = []
  photoPreviews.value = []
  submitError.value = ''
  await captureLocation()
  await nextTick()
  initSignatureCanvas()
}

// ── GPS ──────────────────────────────────────────────────────────────────
const captureLocation = () => {
  if (!navigator.geolocation) {
    locationError.value = "Géolocalisation non disponible sur ce navigateur."
    return
  }
  locating.value = true
  locationError.value = ''
  navigator.geolocation.getCurrentPosition(
    (pos) => {
      gpsLat.value = pos.coords.latitude
      gpsLng.value = pos.coords.longitude
      locating.value = false
    },
    (err) => {
      locationError.value = `Position indisponible : ${err.message}`
      locating.value = false
    },
    { enableHighAccuracy: true, timeout: 10000 }
  )
}

// ── Photos ───────────────────────────────────────────────────────────────
const addPhotos = (event) => {
  const files = Array.from(event.target.files || [])
  files.forEach(file => {
    photoFiles.value.push(file)
    photoPreviews.value.push(URL.createObjectURL(file))
  })
  event.target.value = ''
}
const removePhoto = (idx) => {
  URL.revokeObjectURL(photoPreviews.value[idx])
  photoFiles.value.splice(idx, 1)
  photoPreviews.value.splice(idx, 1)
}

// ── Signature (simple canvas pad, mouse/touch via Pointer Events) ─────────
const initSignatureCanvas = () => {
  const canvas = signatureCanvas.value
  if (!canvas) return
  const rect = canvas.getBoundingClientRect()
  canvas.width = rect.width
  canvas.height = rect.height
  signatureCtx = canvas.getContext('2d')
  signatureCtx.lineWidth = 2.5
  signatureCtx.lineCap = 'round'
  signatureCtx.strokeStyle = '#16215a'
  signatureHasStrokes = false
}
const canvasPoint = (event) => {
  const rect = signatureCanvas.value.getBoundingClientRect()
  return { x: event.clientX - rect.left, y: event.clientY - rect.top }
}
const startSignature = (event) => {
  if (!signatureCtx) return
  signing = true
  signatureHasStrokes = true
  const { x, y } = canvasPoint(event)
  signatureCtx.beginPath()
  signatureCtx.moveTo(x, y)
}
const drawSignature = (event) => {
  if (!signing || !signatureCtx) return
  const { x, y } = canvasPoint(event)
  signatureCtx.lineTo(x, y)
  signatureCtx.stroke()
}
const stopSignature = () => { signing = false }
const clearSignature = () => {
  if (!signatureCtx || !signatureCanvas.value) return
  signatureCtx.clearRect(0, 0, signatureCanvas.value.width, signatureCanvas.value.height)
  signatureHasStrokes = false
}
const signatureBlob = () => new Promise((resolve) => {
  if (!signatureHasStrokes || !signatureCanvas.value) return resolve(null)
  signatureCanvas.value.toBlob((blob) => resolve(blob), 'image/png')
})

// ── Submit ───────────────────────────────────────────────────────────────
const submit = async () => {
  submitError.value = ''

  const missing = schemaFields.value.some(f => f.required && (answers[f.name] === undefined || answers[f.name] === ''))
  if (missing) {
    submitError.value = 'Veuillez remplir tous les champs obligatoires.'
    return
  }
  if (selectedForm.value.requires_photo && !photoFiles.value.length) {
    submitError.value = 'Ce formulaire exige au moins une photo.'
    return
  }
  if (selectedForm.value.requires_gps && (!gpsLat.value || !gpsLng.value)) {
    submitError.value = 'Ce formulaire exige une position GPS.'
    return
  }
  if (selectedForm.value.requires_signature && !signatureHasStrokes) {
    submitError.value = 'Ce formulaire exige une signature.'
    return
  }

  submitting.value = true
  try {
    const body = new FormData()
    body.append('data_json', JSON.stringify(answers))
    body.append('activity_id', selectedActivityId.value)
    if (gpsLat.value) body.append('gps_lat', gpsLat.value)
    if (gpsLng.value) body.append('gps_lng', gpsLng.value)
    body.append('captured_at', new Date().toISOString())
    photoFiles.value.forEach(file => body.append('photos[]', file))
    if (selectedForm.value.requires_signature) {
      const blob = await signatureBlob()
      if (blob) body.append('signature', blob, 'signature.png')
    }

    await apiFetch(`/v1/projects/${selectedProjectId.value}/field/forms/${selectedForm.value.id}/submit`, {
      method: 'POST',
      body,
    })

    selectedForm.value = null
    alert('Collecte envoyée avec succès.')
  } catch (error) {
    submitError.value = error?.data?.message || "Échec de l'envoi — vérifiez votre connexion."
  } finally {
    submitting.value = false
  }
}

onMounted(async () => {
  if (!currentUser.value) await useAuth().me().catch(() => {})
  await loadProjects()
})
</script>
