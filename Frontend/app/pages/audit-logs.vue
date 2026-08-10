<template>
  <div class="p-6 md:p-8 space-y-6 antialiased">
    <div class="flex items-center justify-between mb-8">
      <div>
        <h1 class="text-3xl font-bold text-on-surface" style="text-wrap: balance;">Logs d'Audit</h1>
        <p class="text-sm mt-1" style="color:#8a9099;text-wrap: pretty;">
          {{ isSuperAdmin ? "Historique de connexions de toute l'organisation." : 'Historique de vos connexions.' }}
        </p>
      </div>
      <button class="btn-secondary">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
        </svg>
        Exporter CSV
      </button>
    </div>

    <div class="table-container">
      <div class="overflow-x-auto">
        <table class="w-full text-left">
          <thead>
            <tr>
              <th class="table-header">Date & Heure</th>
              <th v-if="isSuperAdmin" class="table-header">Utilisateur</th>
              <th class="table-header">Action</th>
              <th class="table-header">Adresse IP</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td class="px-6 py-4 text-sm" :colspan="isSuperAdmin ? 4 : 3" style="color:#8a9099">Chargement...</td>
            </tr>
            <tr v-else-if="!logs.length">
              <td class="px-6 py-4 text-sm" :colspan="isSuperAdmin ? 4 : 3" style="color:#8a9099">Aucune activité enregistrée.</td>
            </tr>
            <tr v-for="(log, idx) in logs" :key="log.id"
                v-else
                class="table-row"
                :style="{ animationDelay: `${idx * 30}ms` }">
              <td class="px-6 py-4 text-sm text-on-surface tabular-nums font-medium whitespace-nowrap">{{ formatDate(log.created_at) }}</td>
              <td v-if="isSuperAdmin" class="px-6 py-4 text-sm" style="color:#8a9099">
                <span class="font-bold text-on-surface">{{ log.user?.name || '—' }}</span>
                <span class="text-xs block" style="color:#8a9099">{{ log.user?.email }}</span>
              </td>
              <td class="px-6 py-4">
                <span :class="['badge', actionBadgeClass(log.action)]">{{ actionLabel(log.action) }}</span>
              </td>
              <td class="px-6 py-4 text-xs tabular-nums font-mono" style="color:#8a9099">{{ log.ip_address }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser, me } = useAuth()

const logs = ref([])
const loading = ref(true)
const isSuperAdmin = computed(() => currentUser.value?.role === 'super_admin')

const actionLabel = (action) => ({
  login: 'Connexion',
  logout: 'Déconnexion',
  login_failed: 'Échec de connexion',
}[action] || action)

const actionBadgeClass = (action) => ({
  login: 'badge-success',
  logout: 'badge-neutral',
  login_failed: 'badge-error',
}[action] || 'badge-neutral')

const formatDate = (value) => value ? new Date(value).toLocaleString('fr-FR') : ''

const loadLogs = async () => {
  loading.value = true
  try {
    const endpoint = isSuperAdmin.value
      ? `/v1/organisations/${currentUser.value.organisation.id}/audit-logs`
      : '/v1/auth/audit-logs'
    const res = await apiFetch(endpoint)
    logs.value = res.data || []
  } catch {
    logs.value = []
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  if (!currentUser.value) {
    await me().catch(() => {})
  }
  await loadLogs()
})
</script>

<style scoped>
@keyframes fadeIn {
  from { opacity: 0; }
  to { opacity: 1; }
}

tbody tr {
  animation: fadeIn 0.3s ease-out both;
}
</style>
