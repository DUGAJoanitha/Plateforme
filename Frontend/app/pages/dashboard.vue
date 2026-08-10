<template>
  <div class="p-6 md:p-8 space-y-6">
    <div class="page-header">
      <div>
        <h1 class="page-title">Tableau de bord</h1>
        <p class="page-subtitle">{{ subtitle }} · {{ currentDate }}</p>
      </div>
      <AIAssistantButton context-type="dashboard" />
    </div>

    <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement du tableau de bord...</div>
    <div v-else-if="error" class="text-sm" style="color:#93000a">Impossible de charger le tableau de bord.</div>

    <component :is="dashboardComponent" v-else-if="dashboardComponent" :data="dashboardData" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import SuperAdminDashboard from '~/components/dashboards/SuperAdminDashboard.vue'
import CoordinatorDashboard from '~/components/dashboards/CoordinatorDashboard.vue'
import SeManagerDashboard from '~/components/dashboards/SeManagerDashboard.vue'
import FieldAgentDashboard from '~/components/dashboards/FieldAgentDashboard.vue'
import AccountantDashboard from '~/components/dashboards/AccountantDashboard.vue'
import DonorDashboard from '~/components/dashboards/DonorDashboard.vue'

definePageMeta({ layout: 'default' })

const { currentUser, me } = useAuth()

const currentDate = new Date().toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' })
const loading = ref(true)
const error = ref(false)
const dashboardData = ref(null)

const roleComponents = {
  super_admin: SuperAdminDashboard,
  coordinator: CoordinatorDashboard,
  se_manager: SeManagerDashboard,
  field_agent: FieldAgentDashboard,
  accountant: AccountantDashboard,
  partner: DonorDashboard,
}

const roleSubtitles = {
  super_admin: 'Vue globale de la plateforme',
  coordinator: 'Vos projets et activités',
  se_manager: 'Performance, KPI et qualité des données',
  field_agent: 'Vos collectes et activités du jour',
  accountant: 'Suivi et validation financière',
  partner: 'Vue synthétique de vos projets financés',
}

const dashboardComponent = computed(() => roleComponents[currentUser.value?.role] || null)
const subtitle = computed(() => roleSubtitles[currentUser.value?.role] || "Vue d'ensemble de vos projets et performances")

const load = async () => {
  loading.value = true
  error.value = false
  try {
    const res = await apiFetch('/v1/dashboard')
    dashboardData.value = res.data
  } catch {
    error.value = true
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  if (!currentUser.value) {
    await me().catch(() => {})
  }
  await load()
})
</script>
