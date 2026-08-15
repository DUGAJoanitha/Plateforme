<template>
  <div class="p-6 md:p-8 space-y-8 antialiased">
    <!-- Header -->
    <div class="page-header">
      <div>
        <h1 class="page-title" style="text-wrap: balance;">Programmes</h1>
        <p class="page-subtitle" style="text-wrap: pretty;">Regroupez plusieurs projets et assignez une équipe au niveau du portefeuille.</p>
      </div>
      <button class="btn-primary" @click="openCreate">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Nouveau Programme
      </button>
    </div>

    <!-- Summary Cards -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
      <div class="card">
        <p class="text-sm font-medium mb-2" style="color:#8a9099">Programmes actifs</p>
        <p class="text-4xl font-bold text-on-surface tabular-nums">{{ programmes.length }}</p>
      </div>
      <div class="card">
        <p class="text-sm font-medium mb-2" style="color:#8a9099">Projets associés</p>
        <p class="text-4xl font-bold text-on-surface tabular-nums">{{ totalProjects }}</p>
      </div>
      <div class="card">
        <p class="text-sm font-medium mb-2" style="color:#8a9099">Membres assignés</p>
        <p class="text-4xl font-bold text-on-surface tabular-nums">{{ totalMembers }}</p>
      </div>
    </div>

    <!-- Create form -->
    <div v-if="formOpen" class="card space-y-4">
      <h2 class="font-display font-semibold text-sm text-on-surface">Nouveau programme</h2>
      <div class="grid grid-cols-1 gap-4">
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
          <input v-model="form.name" class="input-field" placeholder="ex: Développement Rural Phase 1" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Description (optionnel)</label>
          <textarea v-model="form.description" class="input-field" rows="2"></textarea>
        </div>
      </div>
      <p v-if="formError" class="text-xs font-medium" style="color:#ba1a1a">{{ formError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="saving" @click="createProgramme">{{ saving ? 'Création...' : 'Créer' }}</button>
        <button class="btn-secondary" @click="formOpen = false">Annuler</button>
      </div>
    </div>

    <!-- Programmes List -->
    <div class="space-y-6">
      <h2 class="text-xl font-semibold text-on-surface" style="text-wrap: balance;">Programmes actifs</h2>
      <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!programmes.length" class="text-sm" style="color:#8a9099">Aucun programme pour le moment.</div>
      <div v-else class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div v-for="(prog, index) in programmes" :key="prog.id"
             class="card flex flex-col gap-5"
             :style="{ animationDelay: `${index * 100}ms` }">

          <div class="flex justify-between items-start">
            <div class="flex-1">
              <h3 class="text-lg font-bold text-on-surface" style="text-wrap: balance;">{{ prog.name }}</h3>
              <p class="text-sm mt-2" style="color:#8a9099;text-wrap: pretty;">{{ prog.description || '—' }}</p>
            </div>
          </div>

          <div class="grid grid-cols-2 gap-4">
            <div class="rounded-xl p-4" style="background:#ffffff">
              <p class="text-xs mb-1" style="color:#8a9099">Projets inclus</p>
              <p class="text-lg font-bold text-on-surface tabular-nums">{{ prog.projects_count }}</p>
            </div>
            <div class="rounded-xl p-4" style="background:#ffffff">
              <p class="text-xs mb-1" style="color:#8a9099">Membres assignés</p>
              <p class="text-lg font-bold text-on-surface tabular-nums">{{ prog.members?.length || 0 }}</p>
            </div>
          </div>

          <div class="flex flex-wrap gap-1.5">
            <span v-for="m in prog.members" :key="m.id" class="badge badge-neutral">{{ m.name }}</span>
          </div>

          <div class="flex items-center justify-between pt-4" style="border-top:1px solid #e7e8ea">
            <button class="text-sm font-semibold" style="color:#16215a" @click="openMembersModal(prog)">
              Gérer les membres
            </button>
            <button class="text-sm font-semibold" style="color:#4a8fa8" @click="openKpisModal(prog)">
              Indicateurs du programme
            </button>
            <button class="text-sm font-semibold" style="color:#16215a" @click="openExecutionModal(prog)">
              Exécution
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Members modal -->
    <div v-if="membersModalProgramme" class="quick-modal-backdrop" @click="membersModalProgramme = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Membres — {{ membersModalProgramme.name }}</h3>
        <p class="text-xs mb-3" style="color:#8a9099">Ces membres supervisent l'ensemble des projets du programme, pas un seul projet.</p>
        <div class="space-y-2 mb-4" style="max-height:280px;overflow-y:auto">
          <label v-for="u in orgUsers" :key="u.id" class="flex items-center gap-2 text-sm">
            <input type="checkbox" :value="u.id" v-model="memberSelection" />
            <span>{{ u.name }}</span>
            <span class="font-mono-label text-[10px] ml-auto" style="color:#8a9099">{{ u.role }}</span>
          </label>
          <p v-if="!orgUsers.length" class="text-xs" style="color:#8a9099">Aucun utilisateur dans l'organisation.</p>
        </div>
        <div class="flex gap-2 justify-end">
          <button class="btn-secondary" @click="membersModalProgramme = null">Annuler</button>
          <button class="btn-primary" :disabled="savingMembers" @click="saveMembers">{{ savingMembers ? 'Enregistrement...' : 'Enregistrer' }}</button>
        </div>
      </div>
    </div>

    <!-- Programme KPIs modal -->
    <div v-if="kpisModalProgramme" class="quick-modal-backdrop" @click="kpisModalProgramme = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-1" style="color:#16215a">Indicateurs — {{ kpisModalProgramme.name }}</h3>
        <p class="text-xs mb-4" style="color:#8a9099">
          Agrégation sur {{ programmeKpis.projects_count }} projet(s) · {{ programmeKpis.kpis_count }} KPI au total
        </p>

        <div class="card-sm mb-4 flex items-center justify-between" style="background:#ffffff">
          <span class="text-xs font-semibold" style="color:#8a9099">Taux de réalisation global du programme</span>
          <span class="font-mono-label text-lg font-bold" style="color:#16215a">{{ programmeKpis.programme_realisation_rate }}%</span>
        </div>

        <div v-if="loadingKpis" class="text-xs" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!programmeKpis.data?.length" class="text-xs" style="color:#8a9099">Aucun KPI dans ce programme.</div>
        <div v-else class="space-y-3" style="max-height:280px;overflow-y:auto">
          <div v-for="kpi in programmeKpis.data" :key="kpi.name" class="py-1.5">
            <div class="flex items-center justify-between text-sm mb-1">
              <div>
                <p class="font-semibold" style="color:#16215a">{{ kpi.name }}</p>
                <p class="text-xs" style="color:#8a9099">{{ kpi.projects_count }} projet(s) contributeur(s)</p>
              </div>
              <span class="font-mono-label text-sm font-semibold" style="color:#4a8fa8">{{ kpi['average_performance_%'] }}%</span>
            </div>
            <div class="progress-track h-2">
              <div
                class="h-2 rounded-full"
                :style="`width:${Math.min(kpi['average_performance_%'], 100)}%;background:${kpi['average_performance_%'] >= 70 ? '#4a8fa8' : '#4a8fa8'}`"
              ></div>
            </div>
          </div>
        </div>

        <div class="flex justify-end mt-4">
          <button class="btn-secondary" @click="kpisModalProgramme = null">Fermer</button>
        </div>
      </div>
    </div>

    <!-- Programme execution overview modal (§7.1) -->
    <div v-if="executionModalProgramme" class="quick-modal-backdrop" @click="executionModalProgramme = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-1" style="color:#16215a">Exécution — {{ executionModalProgramme.name }}</h3>
        <p class="text-xs mb-4" style="color:#8a9099">Synthèse physique et financière agrégée sur les projets du programme.</p>

        <div v-if="loadingExecution" class="text-xs" style="color:#8a9099">Chargement...</div>
        <template v-else>
          <div class="space-y-4">
            <div>
              <div class="flex items-center justify-between text-sm mb-1">
                <span class="font-semibold" style="color:#16215a">Exécution physique</span>
                <span class="font-mono-label text-sm font-bold" style="color:#4a8fa8">{{ programmeExecution['completion_rate_%'] ?? 0 }}%</span>
              </div>
              <div class="progress-track h-2">
                <div
                  class="h-2 rounded-full"
                  :style="`width:${Math.min(programmeExecution['completion_rate_%'] ?? 0, 100)}%;background:#4a8fa8`"
                ></div>
              </div>
              <p class="text-xs mt-1.5" style="color:#8a9099">
                {{ programmeExecution.completed_activities }} / {{ programmeExecution.total_activities }} activité(s) complétée(s)
              </p>
            </div>

            <div>
              <div class="flex items-center justify-between text-sm mb-1">
                <span class="font-semibold" style="color:#16215a">Exécution financière</span>
                <span class="font-mono-label text-sm font-bold" :style="programmeExecution['consumption_rate_%'] > 100 ? 'color:#ba1a1a' : 'color:#4a8fa8'">
                  {{ programmeExecution['consumption_rate_%'] ?? 0 }}%
                </span>
              </div>
              <div class="progress-track h-2">
                <div
                  class="h-2 rounded-full"
                  :style="`width:${Math.min(programmeExecution['consumption_rate_%'] ?? 0, 100)}%;background:${programmeExecution['consumption_rate_%'] > 100 ? '#ba1a1a' : '#4a8fa8'}`"
                ></div>
              </div>
              <p class="text-xs mt-1.5" style="color:#8a9099">
                {{ formatExecutionMoney(programmeExecution.spent) }} consommé sur {{ formatExecutionMoney(programmeExecution.allocated) }} alloué
              </p>
            </div>
          </div>
        </template>

        <div class="flex justify-end mt-4">
          <button class="btn-secondary" @click="executionModalProgramme = null">Fermer</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const programmes = ref([])
const orgUsers = ref([])
const loading = ref(true)

const formOpen = ref(false)
const saving = ref(false)
const formError = ref('')
const form = reactive({ name: '', description: '' })

const membersModalProgramme = ref(null)
const memberSelection = ref([])
const savingMembers = ref(false)

const kpisModalProgramme = ref(null)
const programmeKpis = ref({ data: [], programme_realisation_rate: 0, projects_count: 0, kpis_count: 0 })
const loadingKpis = ref(false)

const executionModalProgramme = ref(null)
const programmeExecution = ref({
  completed_activities: 0,
  total_activities: 0,
  'completion_rate_%': 0,
  allocated: 0,
  spent: 0,
  'consumption_rate_%': 0,
})
const loadingExecution = ref(false)

const formatExecutionMoney = (v) => Number(v ?? 0).toLocaleString('fr-FR', { maximumFractionDigits: 0 })

const totalProjects = computed(() => programmes.value.reduce((sum, p) => sum + (p.projects_count || 0), 0))
const totalMembers = computed(() => programmes.value.reduce((sum, p) => sum + (p.members?.length || 0), 0))

const load = async () => {
  loading.value = true
  try {
    const res = await apiFetch('/v1/programmes')
    programmes.value = res.data || []
  } catch {
    programmes.value = []
  } finally {
    loading.value = false
  }
}

const loadUsers = async () => {
  try {
    const res = await apiFetch('/v1/users')
    orgUsers.value = res.data?.data || res.data || []
  } catch {
    orgUsers.value = []
  }
}

const openCreate = () => {
  form.name = ''
  form.description = ''
  formError.value = ''
  formOpen.value = true
}

const createProgramme = async () => {
  saving.value = true
  formError.value = ''
  try {
    await apiFetch('/v1/programmes', { method: 'POST', body: { ...form } })
    formOpen.value = false
    await load()
  } catch (error) {
    formError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    saving.value = false
  }
}

const openMembersModal = (prog) => {
  membersModalProgramme.value = prog
  memberSelection.value = (prog.members || []).map(m => m.id)
}

const saveMembers = async () => {
  savingMembers.value = true
  try {
    await apiFetch(`/v1/programmes/${membersModalProgramme.value.id}/members`, {
      method: 'PUT',
      body: { user_ids: memberSelection.value },
    })
    membersModalProgramme.value = null
    await load()
  } finally {
    savingMembers.value = false
  }
}

const openKpisModal = async (prog) => {
  kpisModalProgramme.value = prog
  loadingKpis.value = true
  try {
    const res = await apiFetch(`/v1/programmes/${prog.id}/kpis/aggregated`)
    programmeKpis.value = res
  } catch {
    programmeKpis.value = { data: [], programme_realisation_rate: 0, projects_count: 0, kpis_count: 0 }
  } finally {
    loadingKpis.value = false
  }
}

const openExecutionModal = async (prog) => {
  executionModalProgramme.value = prog
  loadingExecution.value = true
  try {
    const res = await apiFetch(`/v1/programmes/${prog.id}/execution-overview`)
    programmeExecution.value = res.data || programmeExecution.value
  } catch {
    programmeExecution.value = {
      completed_activities: 0,
      total_activities: 0,
      'completion_rate_%': 0,
      allocated: 0,
      spent: 0,
      'consumption_rate_%': 0,
    }
  } finally {
    loadingExecution.value = false
  }
}

onMounted(async () => {
  await Promise.all([load(), loadUsers()])
})
</script>

<style scoped>
@keyframes slideUpFade {
  from { opacity: 0; transform: translateY(12px); }
  to { opacity: 1; transform: translateY(0); }
}

.grid > .card {
  animation: slideUpFade 0.6s cubic-bezier(0.2, 0, 0, 1) both;
}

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
