<template>
  <div class="p-6 md:p-8 space-y-6">
    <div class="page-header">
      <div>
        <h1 class="page-title">Soumissions à revoir</h1>
        <p class="page-subtitle">Signalements de fraude, rejets en attente de correction, et resoumissions des agents</p>
      </div>
    </div>

    <div v-if="!canReview" class="card text-center py-10">
      <p class="text-sm font-semibold" style="color:#16215a">Accès non autorisé</p>
      <p class="text-xs mt-1" style="color:#8a9099">Cette page est réservée aux coordinateurs et responsables S&E.</p>
    </div>

    <template v-else>
      <!-- Project selector -->
      <div class="flex items-center gap-3">
        <label class="text-xs font-semibold text-on-surface">Projet</label>
        <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="load">
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!submissions.length" class="card text-center py-10">
        <LucideIcon name="CheckCircle" class="w-6 h-6 mb-2 mx-auto" style="color:#e7e8ea" />
        <p class="text-sm font-semibold" style="color:#16215a">Rien à revoir</p>
        <p class="text-xs mt-1" style="color:#8a9099">Aucune soumission signalée, rejetée ou en attente pour ce projet.</p>
      </div>

      <div v-else class="space-y-4">
        <div
          v-for="sub in submissions"
          :id="`submission-${sub.id}`"
          :key="sub.id"
          class="card"
          :style="highlightId === sub.id ? 'border:2px solid #ba1a1a' : ''"
        >
          <div class="flex items-start justify-between mb-3 flex-wrap gap-2">
            <div>
              <p class="text-sm font-semibold" style="color:#16215a">{{ sub.agent?.name || 'Agent inconnu' }}</p>
              <p class="text-xs mt-0.5" style="color:#8a9099">
                {{ sub.activity?.name || 'Aucune activité liée' }} · {{ formatDate(sub.created_at) }}
              </p>
            </div>
            <span class="badge" :class="statusBadgeClass(sub.status)">{{ statusBadgeLabel(sub.status) }}</span>
          </div>

          <!-- Motif de rejet (soumission déjà rejetée — resoumission attendue de l'agent) -->
          <div v-if="sub.status === 'rejected' && sub.validation_notes" class="p-3 rounded-xl mb-4" style="background:rgba(186,26,26,0.06);border:1px solid rgba(186,26,26,0.2)">
            <p class="text-xs font-semibold" style="color:#ba1a1a">Motif du rejet</p>
            <p class="text-xs mt-1" style="color:#8a9099">{{ sub.validation_notes }}</p>
          </div>

          <!-- Détails des vérifications échouées -->
          <div v-if="sub.status === 'flagged_fraud'" class="space-y-2 mb-4">
            <div
              v-for="check in flaggedChecks(sub)"
              :key="check.id"
              class="p-3 rounded-xl"
              style="background:rgba(186,26,26,0.06);border:1px solid rgba(186,26,26,0.2)"
            >
              <p class="text-xs font-semibold" style="color:#ba1a1a">{{ checkLabel(check.check_type) }}</p>
              <p v-if="check.details_json?.message" class="text-xs mt-1" style="color:#8a9099">{{ check.details_json.message }}</p>
            </div>
            <p v-if="!flaggedChecks(sub).length" class="text-xs" style="color:#8a9099">Aucun détail de vérification disponible.</p>
          </div>

          <!-- Avertissements : non bloquants, mais utiles au relecteur (ex.
               comptage automatique indisponible, plus de personnes sur la
               photo que déclaré). Affichés pour tous les statuts, pas
               seulement les soumissions signalées. -->
          <div v-if="warningChecks(sub).length" class="space-y-2 mb-4">
            <div
              v-for="check in warningChecks(sub)"
              :key="check.id"
              class="p-3 rounded-xl"
              style="background:rgba(201,150,58,0.08);border:1px solid rgba(201,150,58,0.25)"
            >
              <p class="text-xs font-semibold" style="color:#c9963a">{{ checkLabel(check.check_type) }}</p>
              <p class="text-xs mt-1" style="color:#8a9099">{{ check.details_json.message }}</p>
            </div>
          </div>

          <!-- Photos soumises -->
          <div v-if="sub.photo_urls?.length" class="mb-4">
            <p class="text-xs font-semibold mb-2" style="color:#16215a">Photos soumises</p>
            <div class="flex flex-wrap gap-2">
              <button
                v-for="(url, i) in sub.photo_urls"
                :key="i"
                type="button"
                class="p-0 border-0 bg-transparent cursor-pointer"
                @click="openLightbox(sub.photo_urls, i)"
              >
                <img :src="url" class="w-24 h-24 object-cover rounded-lg" style="border:1px solid #e7e8ea" alt="Photo soumise" />
              </button>
            </div>
            <!-- A4 — estimation indicative, jamais une preuve : à comparer
                 visuellement par le relecteur avec les données déclarées. -->
            <p v-if="sub.photo_headcount_estimate !== null && sub.photo_headcount_estimate !== undefined" class="text-[11px] mt-2" style="color:#8a9099">
              📷 Estimation IA : ~{{ sub.photo_headcount_estimate }} personne(s) sur la première photo
              (confiance {{ { high: 'élevée', medium: 'moyenne', low: 'faible' }[sub.photo_headcount_confidence] || sub.photo_headcount_confidence }}) — indicatif, à vérifier.
            </p>
          </div>

          <!-- Signature -->
          <div v-if="sub.signature_display_url" class="mb-4">
            <p class="text-xs font-semibold mb-2" style="color:#16215a">
              Signature
              <span v-if="sub.signature_verified === true" class="font-mono-label text-[10px] ml-1" style="color:#2e7d32">✓ intégrité vérifiée</span>
              <span v-else-if="sub.signature_verified === false" class="font-mono-label text-[10px] ml-1" style="color:#ba1a1a">⚠ fichier modifié depuis la signature</span>
            </p>
            <a :href="sub.signature_display_url" target="_blank" rel="noopener">
              <img :src="sub.signature_display_url" class="h-16 rounded-lg" style="border:1px solid #e7e8ea;background:#fff" alt="Signature" />
            </a>
          </div>

          <!-- Position GPS -->
          <div v-if="sub.gps_lat && sub.gps_lng" class="mb-4">
            <p class="text-xs font-semibold mb-2" style="color:#16215a">Position GPS déclarée</p>
            <ClientOnly>
              <FieldMap :points="[{ lat: sub.gps_lat, lng: sub.gps_lng, agent: sub.agent?.name, activity: sub.activity?.name, created_at: sub.created_at }]" />
              <template #fallback>
                <div class="w-full h-40 rounded-xl flex items-center justify-center" style="background:#ffffff">
                  <p class="text-xs" style="color:#8a9099">Chargement de la carte...</p>
                </div>
              </template>
            </ClientOnly>
            <p class="text-[10px] mt-1" style="color:#8a9099">{{ sub.gps_lat }}, {{ sub.gps_lng }}</p>
          </div>
          <p v-else class="text-xs mb-4" style="color:#8a9099">Aucune position GPS déclarée.</p>

          <!-- Actions -->
          <div class="flex gap-2 flex-wrap pt-3" style="border-top:1px solid #e7e8ea">
            <button v-if="sub.status === 'flagged_fraud' && canClearFlag" class="btn-secondary" style="color:#4a8fa8" @click="openClearFlag(sub)">
              Lever le flag
            </button>
            <button v-if="sub.status === 'pending'" class="btn-primary" :disabled="validatingId === sub.id" @click="submitValidate(sub)">
              {{ validatingId === sub.id ? 'Envoi...' : 'Valider' }}
            </button>
            <button v-if="sub.status !== 'rejected'" class="btn-secondary" style="color:#ba1a1a" @click="openReject(sub)">
              Rejeter{{ sub.status === 'flagged_fraud' ? ' définitivement' : '' }}
            </button>
          </div>
        </div>
      </div>

      <!-- Modale : lever le flag -->
      <div v-if="clearFlagTarget" class="quick-modal-backdrop" @click="clearFlagTarget = null">
        <div class="quick-modal card" @click.stop>
          <h3 class="font-display font-semibold text-sm mb-2" style="color:#16215a">Lever le signalement</h3>
          <p class="text-xs mb-3" style="color:#8a9099">
            Justifiez pourquoi cette soumission n'est pas frauduleuse (10 caractères minimum).
          </p>
          <textarea v-model="justification" class="input-field" rows="3" placeholder="ex: Vérifié sur le terrain, la zone GPS de référence était mal configurée."></textarea>
          <p v-if="clearFlagError" class="text-xs font-medium mt-2" style="color:#ba1a1a">{{ clearFlagError }}</p>
          <div class="flex gap-2 justify-end mt-4">
            <button class="btn-secondary" @click="clearFlagTarget = null">Annuler</button>
            <button class="btn-primary" :disabled="clearingFlag" @click="submitClearFlag">
              {{ clearingFlag ? 'Envoi...' : 'Confirmer' }}
            </button>
          </div>
        </div>
      </div>

      <!-- Modale : rejeter définitivement -->
      <div v-if="rejectTarget" class="quick-modal-backdrop" @click="rejectTarget = null">
        <div class="quick-modal card" @click.stop>
          <h3 class="font-display font-semibold text-sm mb-2" style="color:#16215a">Rejeter définitivement</h3>
          <p class="text-xs mb-3" style="color:#8a9099">Cette action est définitive.</p>
          <textarea v-model="rejectReason" class="input-field" rows="3" placeholder="Motif du rejet"></textarea>
          <p v-if="rejectError" class="text-xs font-medium mt-2" style="color:#ba1a1a">{{ rejectError }}</p>
          <div class="flex gap-2 justify-end mt-4">
            <button class="btn-secondary" @click="rejectTarget = null">Annuler</button>
            <button class="btn-primary" :disabled="rejecting" @click="submitReject">
              {{ rejecting ? 'Envoi...' : 'Confirmer' }}
            </button>
          </div>
        </div>
      </div>
    </template>

    <PhotoLightbox v-model="lightboxIndex" :images="lightboxImages" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'

const lightboxImages = ref([])
const lightboxIndex = ref(null)
const openLightbox = (images, index) => {
  lightboxImages.value = images
  lightboxIndex.value = index
}

definePageMeta({ layout: 'default' })

const route = useRoute()
const { currentUser, me } = useAuth()

// Matches FieldSubmissionPolicy::viewFlagged exactly.
const canReview = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))
// Matches FieldController::clearFlag's inline role check exactly —
// super_admin is deliberately excluded there (locked in by
// EvidenceValidationTest::test_clear_flag_is_restricted_to_coordinator_and_se_manager),
// unlike viewing the list itself which super_admin can also do.
const canClearFlag = computed(() => ['coordinator', 'se_manager'].includes(currentUser.value?.role))

const projects = ref([])
const selectedProjectId = ref(null)
const submissions = ref([])
const loading = ref(true)
const highlightId = ref(null)

const checkLabels = {
  duplicate_photo: "Duplication d'image détectée",
  gps_out_of_bounds: 'GPS hors de la zone de référence du projet',
  metadata_inconsistency: 'Incohérence dans les métadonnées de la photo',
  ai_visual_analysis: 'Analyse IA du contenu de la photo',
  headcount_coherence: 'Incohérence entre le nombre déclaré et le comptage sur la photo',
}
const checkLabel = (type) => checkLabels[type] || type
const flaggedChecks = (sub) => (sub.fraud_check_results || []).filter((c) => c.result === 'flagged')

// Les avertissements ne bloquent jamais une soumission (seul 'flagged' le
// fait), mais un relecteur qui doit trancher a besoin de les voir : c'est là
// que se trouve, entre autres, « comptage impossible à vérifier ».
const warningChecks = (sub) => (sub.fraud_check_results || []).filter((c) => c.result === 'warning' && c.details_json?.message)

const statusBadges = {
  flagged_fraud: { label: 'Suspicion de fraude détectée — vérification requise', class: 'badge-error' },
  // A 'pending' row on this screen is either a first submission still
  // waiting, or a resoumission after a rejection — same badge either way,
  // since the point of this queue is "needs your decision" either way.
  pending: { label: 'En attente de revue', class: 'badge-warning' },
  rejected: { label: 'Rejetée — en attente de correction par l\'agent', class: 'badge-error' },
}
const statusBadgeLabel = (status) => statusBadges[status]?.label || status
const statusBadgeClass = (status) => statusBadges[status]?.class || 'badge-error'

const formatDate = (v) => (v ? new Date(v).toLocaleString('fr-FR') : '—')

const load = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    submissions.value = []
    return
  }
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/field/submissions?status=flagged_fraud,rejected,pending`)
    // A slow, still in-flight request for a project the user has since
    // switched away from must not overwrite the newly selected project's
    // data (see the identical fix/comment in risks.vue/kpis.vue/finance.vue).
    if (selectedProjectId.value !== projectId) return
    submissions.value = res.data?.data || res.data || []
  } catch {
    if (selectedProjectId.value === projectId) submissions.value = []
  } finally {
    if (selectedProjectId.value === projectId) loading.value = false
  }
  if (selectedProjectId.value !== projectId) return

  // Deep-link from a "system_message" fraud-flag notification.
  const highlightSubmissionId = Number(route.query.submission)
  if (highlightSubmissionId && submissions.value.some((s) => s.id === highlightSubmissionId)) {
    highlightId.value = highlightSubmissionId
    await nextTick()
    document.getElementById(`submission-${highlightSubmissionId}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  }
}

const loadProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
    if (projects.value.length) {
      const fromQuery = Number(route.query.project)
      selectedProjectId.value = projects.value.some((p) => p.id === fromQuery) ? fromQuery : projects.value[0].id
      await load()
    } else {
      loading.value = false
    }
  } catch {
    loading.value = false
  }
}

// ── Lever le flag ─────────────────────────────────────────────────────
const clearFlagTarget = ref(null)
const justification = ref('')
const clearFlagError = ref('')
const clearingFlag = ref(false)

const openClearFlag = (sub) => {
  clearFlagTarget.value = sub
  justification.value = ''
  clearFlagError.value = ''
}

const submitClearFlag = async () => {
  if (justification.value.trim().length < 10) {
    clearFlagError.value = 'La justification doit contenir au moins 10 caractères.'
    return
  }
  clearingFlag.value = true
  clearFlagError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/field/submissions/${clearFlagTarget.value.id}/clear-flag`, {
      method: 'POST',
      body: { justification: justification.value },
    })
    clearFlagTarget.value = null
    await load()
  } catch (error) {
    clearFlagError.value = error?.data?.message || 'Impossible de lever le signalement.'
  } finally {
    clearingFlag.value = false
  }
}

// ── Rejeter définitivement (réutilise rejectSubmission existant) ────────
const rejectTarget = ref(null)
const rejectReason = ref('')
const rejectError = ref('')
const rejecting = ref(false)

const openReject = (sub) => {
  rejectTarget.value = sub
  rejectReason.value = ''
  rejectError.value = ''
}

const submitReject = async () => {
  if (!rejectReason.value.trim()) {
    rejectError.value = 'Le motif est requis.'
    return
  }
  rejecting.value = true
  rejectError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/field/submissions/${rejectTarget.value.id}/reject`, {
      method: 'POST',
      body: { reason: rejectReason.value },
    })
    rejectTarget.value = null
    await load()
  } catch (error) {
    rejectError.value = error?.data?.message || 'Impossible de rejeter cette soumission.'
  } finally {
    rejecting.value = false
  }
}

// ── Valider (les soumissions 'pending' listées ici — resoumissions après
// rejet, ou flags levés — n'avaient aucune action de validation sur cet
// écran ; il fallait rouvrir la page Terrain principale pour ça). ────────
const validatingId = ref(null)

const submitValidate = async (sub) => {
  validatingId.value = sub.id
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/field/submissions/${sub.id}/validate`, { method: 'POST' })
    await load()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de valider cette soumission.')
  } finally {
    validatingId.value = null
  }
}

onMounted(async () => {
  if (!currentUser.value) await me().catch(() => {})
  if (canReview.value) {
    await loadProjects()
  } else {
    loading.value = false
  }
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
}
.quick-modal {
  width: 100%;
  max-width: 440px;
  margin: 16px;
  background: #ffffff;
}
</style>
