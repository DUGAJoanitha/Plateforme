<template>
  <div class="p-6 md:p-8 space-y-6 antialiased">
    <div class="page-header">
      <div>
        <h1 class="page-title">Organisations (Multi-tenant)</h1>
        <p class="page-subtitle">Gestion des organisations clientes de la plateforme — réservé au super administrateur.</p>
      </div>
      <button class="btn-primary" @click="openCreate">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Nouvelle organisation
      </button>
    </div>

    <div v-if="!isSuperAdmin" class="card">
      <p class="text-sm" style="color:#8a9099">Accès réservé au super administrateur.</p>
    </div>

    <template v-else>
      <!-- Create/Edit form -->
      <div v-if="formOpen" class="card space-y-4">
        <h2 class="font-display font-semibold text-sm text-on-surface">{{ editingId ? "Modifier l'organisation" : 'Nouvelle organisation' }}</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
            <input v-model="form.name" class="input-field" placeholder="Nom de l'organisation" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Type</label>
            <select v-model="form.type" class="input-field">
              <option value="NGO">ONG</option>
              <option value="Government">Institution publique</option>
              <option value="Private">Entreprise privée</option>
              <option value="International">Organisation internationale</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Pays</label>
            <input v-model="form.country" class="input-field" placeholder="Pays" />
          </div>
        </div>
        <p v-if="formError" class="text-xs font-medium" style="color:#ba1a1a">{{ formError }}</p>
        <div class="flex gap-2">
          <button class="btn-primary" :disabled="saving" @click="save">{{ saving ? 'Enregistrement...' : 'Enregistrer' }}</button>
          <button class="btn-secondary" @click="closeForm">Annuler</button>
        </div>
      </div>

      <!-- List -->
      <div class="table-container">
        <div class="overflow-x-auto">
          <table class="w-full text-left">
            <thead>
              <tr>
                <th class="table-header">Organisation</th>
                <th class="table-header">Type</th>
                <th class="table-header">Pays</th>
                <th class="table-header">Utilisateurs</th>
                <th class="table-header">Projets</th>
                <th class="table-header"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loading">
                <td class="px-6 py-4 text-sm" colspan="6" style="color:#8a9099">Chargement...</td>
              </tr>
              <tr v-else-if="!organisations.length">
                <td class="px-6 py-4 text-sm" colspan="6" style="color:#8a9099">Aucune organisation.</td>
              </tr>
              <tr v-for="org in organisations" v-else :key="org.id" class="table-row">
                <td class="px-6 py-4 text-sm font-bold text-on-surface">{{ org.name }}</td>
                <td class="px-6 py-4 text-sm" style="color:#8a9099">{{ org.type }}</td>
                <td class="px-6 py-4 text-sm" style="color:#8a9099">{{ org.country || '—' }}</td>
                <td class="px-6 py-4 text-sm tabular-nums text-on-surface">{{ org.users_count ?? '—' }}</td>
                <td class="px-6 py-4 text-sm tabular-nums text-on-surface">{{ org.projects_count ?? '—' }}</td>
                <td class="px-6 py-4 text-right whitespace-nowrap">
                  <button class="text-xs font-semibold text-brand-mid hover:underline mr-3" @click="openEdit(org)">Modifier</button>
                  <button class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="remove(org)">Supprimer</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser, me } = useAuth()
const isSuperAdmin = computed(() => currentUser.value?.role === 'super_admin')

const organisations = ref([])
const loading = ref(true)
const formOpen = ref(false)
const editingId = ref(null)
const saving = ref(false)
const formError = ref('')
const form = reactive({ name: '', type: 'NGO', country: '' })

const load = async () => {
  if (!isSuperAdmin.value) return
  loading.value = true
  try {
    const res = await apiFetch('/v1/organisations')
    organisations.value = res.data || []
  } catch {
    organisations.value = []
  } finally {
    loading.value = false
  }
}

const openCreate = () => {
  editingId.value = null
  form.name = ''
  form.type = 'NGO'
  form.country = ''
  formError.value = ''
  formOpen.value = true
}

const openEdit = (org) => {
  editingId.value = org.id
  form.name = org.name
  form.type = org.type
  form.country = org.country || ''
  formError.value = ''
  formOpen.value = true
}

const closeForm = () => {
  formOpen.value = false
}

const save = async () => {
  saving.value = true
  formError.value = ''
  try {
    if (editingId.value) {
      await apiFetch(`/v1/organisations/${editingId.value}`, { method: 'PUT', body: { ...form } })
    } else {
      await apiFetch('/v1/organisations', { method: 'POST', body: { ...form } })
    }
    formOpen.value = false
    await load()
  } catch (error) {
    formError.value = error?.data?.message || 'Une erreur est survenue.'
  } finally {
    saving.value = false
  }
}

const remove = async (org) => {
  const confirmed = await useConfirm().confirm({
    title: `Supprimer l'organisation "${org.name}" ?`,
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  await apiFetch(`/v1/organisations/${org.id}`, { method: 'DELETE' })
  await load()
}

// Mono-organisation app (not a multi-tenant SaaS) — this page's multi-org
// management has no legitimate use here anymore. The nav link is gone; this
// redirect covers a directly-typed URL for every role, including super_admin.
// Kept (not deleted) in case a future multi-org evolution needs it back.
onMounted(async () => {
  if (!currentUser.value) {
    await me().catch(() => {})
  }
  return navigateTo('/dashboard')
})
</script>
