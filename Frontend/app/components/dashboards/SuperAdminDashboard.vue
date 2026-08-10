<template>
  <div class="space-y-6">
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-4">
      <StatCard icon="Folder" :value="data.projects.active_total" label="Projets actifs" />
      <StatCard icon="Users" :value="data.users.active_total" label="Utilisateurs actifs" />
      <StatCard icon="Users" :value="data.users.total" label="Utilisateurs" />
      <StatCard icon="Folder" :value="data.projects.total" label="Projets / programmes" />
      <StatCard
        icon="AlertTriangle"
        :value="data.system_alerts.failed_jobs"
        label="Jobs en échec"
        :badge="data.system_alerts.pending_jobs ? `${data.system_alerts.pending_jobs} en attente` : null"
        badge-class="badge-warning"
      />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Utilisateurs par rôle</h2>
        <div class="space-y-2">
          <div v-for="(count, role) in data.users.by_role" :key="role" class="flex items-center justify-between text-xs">
            <span style="color:#8a9099">{{ roleLabel(role) }}</span>
            <span class="badge badge-neutral">{{ count }}</span>
          </div>
        </div>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Projets par statut</h2>
        <div class="space-y-2">
          <div v-for="(count, status) in data.projects.by_status" :key="status" class="flex items-center justify-between text-xs">
            <span style="color:#8a9099">{{ statusLabel(status) }}</span>
            <span class="badge" :class="statusBadge(status)">{{ count }}</span>
          </div>
        </div>
        <p class="font-mono-label text-xs mt-3 pt-3" style="color:#8a9099;border-top:1px solid #e7e8ea">
          {{ data.usage_stats.field_submissions_total }} soumissions terrain au total
        </p>
      </div>
    </div>

    <!-- KPI Qualité des Données et de la Plateforme (catégorie 4) -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Qualité des données terrain</h2>
        <div class="flex items-end gap-2 mb-1">
          <span class="font-display text-3xl font-bold" :style="dataQuality.anomaly_rate > 10 ? 'color:#ba1a1a' : 'color:#16215a'">{{ dataQuality.anomaly_rate }}%</span>
          <span class="text-xs mb-1" style="color:#8a9099">taux d'anomalies</span>
        </div>
        <p class="text-xs" style="color:#8a9099">{{ dataQuality.submissions_flagged }} signalée(s) sur {{ dataQuality.submissions_checked }} soumission(s) vérifiée(s)</p>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Génération de rapports</h2>
        <div class="flex items-end gap-2 mb-1">
          <span class="font-display text-3xl font-bold" style="color:#16215a">{{ reportGeneration.avg_generation_seconds ?? '—' }}</span>
          <span v-if="reportGeneration.avg_generation_seconds != null" class="text-xs mb-1" style="color:#8a9099">sec. en moyenne</span>
        </div>
        <p class="text-xs" style="color:#8a9099">{{ reportGeneration.total_generated }} généré(s) · {{ reportGeneration.failure_rate }}% d'échec</p>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Utilisation de la plateforme</h2>
        <div class="flex items-end gap-2 mb-2">
          <span class="font-display text-3xl font-bold" style="color:#16215a">{{ usageStats.active_users_7d }}</span>
          <span class="text-xs mb-1" style="color:#8a9099">actifs sur 7 jours ({{ usageStats.active_users_30d }} sur 30j)</span>
        </div>
        <div v-if="Object.keys(usageStats.logins_today_by_role || {}).length" class="space-y-1">
          <div v-for="(count, role) in usageStats.logins_today_by_role" :key="role" class="flex items-center justify-between text-xs">
            <span style="color:#8a9099">{{ roleLabel(role) }}</span>
            <span class="font-mono-label" style="color:#16215a">{{ count }} connexion(s) aujourd'hui</span>
          </div>
        </div>
        <p v-else class="text-xs" style="color:#8a9099">Aucune connexion aujourd'hui.</p>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <div class="lg:col-span-2 card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Journal d'audit récent</h2>
        <div v-if="!data.recent_audit_logs.length" class="text-xs" style="color:#8a9099">Aucune activité récente.</div>
        <div v-else class="space-y-3">
          <div v-for="log in data.recent_audit_logs" :key="log.id" class="flex gap-3">
            <div class="activity-dot">
              <LucideIcon :name="auditIcon(log.action)" class="w-3.5 h-3.5" />
            </div>
            <div>
              <p class="text-xs font-semibold" style="color:#8a9099">{{ log.user?.name || 'Utilisateur' }} · {{ auditLabel(log.action) }}</p>
              <p class="font-mono-label text-xs mt-0.5" style="color:#8a9099">{{ new Date(log.created_at).toLocaleString('fr-FR') }} · {{ log.ip_address }}</p>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Accès rapide</h2>
        <div class="space-y-2">
          <NuxtLink to="/settings?tab=team" class="btn-secondary w-full justify-center">Gérer les utilisateurs</NuxtLink>
          <NuxtLink to="/audit-logs" class="btn-secondary w-full justify-center">Journal d'audit</NuxtLink>
          <NuxtLink to="/settings" class="btn-secondary w-full justify-center">Paramètres globaux</NuxtLink>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  data: { type: Object, required: true },
})

const dataQuality = computed(() => props.data.data_quality || { anomaly_rate: 0, submissions_checked: 0, submissions_flagged: 0 })
const reportGeneration = computed(() => props.data.report_generation || { avg_generation_seconds: null, failure_rate: 0, total_generated: 0 })
const usageStats = computed(() => props.data.usage_stats || {})

const roleLabels = {
  super_admin: 'Super administrateur',
  coordinator: 'Coordinateur',
  se_manager: 'Responsable S&E',
  field_agent: 'Agent terrain',
  accountant: 'Comptable',
  partner: 'Bailleur/Partenaire',
}
const roleLabel = (r) => roleLabels[r] || r

const statusMap = {
  planning: { label: 'Planifié', badge: 'badge-planned' },
  active: { label: 'En cours', badge: 'badge-brand' },
  on_hold: { label: 'En pause', badge: 'badge-warning' },
  completed: { label: 'Terminé', badge: 'badge-success' },
  cancelled: { label: 'Annulé', badge: 'badge-error' },
}
const statusLabel = (s) => statusMap[s]?.label || s
const statusBadge = (s) => statusMap[s]?.badge || 'badge-neutral'

const auditActionIcon = { login: 'LogIn', logout: 'LogOut', login_failed: 'AlertTriangle' }
const auditActionText = { login: 'connexion', logout: 'déconnexion', login_failed: 'tentative de connexion échouée' }
const auditIcon = (a) => auditActionIcon[a] || 'Activity'
const auditLabel = (a) => auditActionText[a] || a
</script>
