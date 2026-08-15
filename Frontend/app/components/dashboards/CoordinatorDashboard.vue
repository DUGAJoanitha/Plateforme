<template>
  <div class="space-y-6">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <StatCard icon="Folder" :value="data.projects.length" label="Projets en cours" />
      <StatCard icon="Clock" :value="data.activities.due_soon" label="Échéances (7 jours)" badge-class="badge-warning" />
      <StatCard icon="AlertTriangle" :value="data.activities.overdue" label="Activités en retard" badge-class="badge-error" />
      <StatCard icon="Wallet" :value="formatMoney(data.budget.spent)" label="Budget consommé" :badge="data.budget.over_budget ? 'Dépassement' : null" badge-class="badge-error" />
    </div>

    <div class="card">
      <div class="flex items-center justify-between mb-4">
        <h2 class="font-display font-medium text-sm" style="color:#16215a">Mes projets</h2>
        <NuxtLink to="/projects" class="text-xs font-semibold font-mono-label" style="color:#16215a">Voir tout →</NuxtLink>
      </div>
      <div v-if="!data.projects.length" class="text-xs" style="color:#8a9099">Aucun projet assigné.</div>
      <div v-else class="space-y-2">
        <div v-for="p in data.projects" :key="p.id" class="flex items-center gap-4 p-3 rounded-lg hover:bg-brand-tinted transition-colors">
          <div class="w-1.5 h-10 rounded-full flex-shrink-0" style="background:linear-gradient(180deg,#16215a,#4a8fa8)"></div>
          <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold truncate" style="color:#16215a">{{ p.name }}</p>
            <div class="flex items-center gap-2 mt-1.5">
              <div class="progress-track flex-1 h-1.5">
                <div class="progress-fill h-1.5" :style="`width:${p.progress}%`"></div>
              </div>
              <span class="font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ p.progress }}%</span>
            </div>
          </div>
          <span class="badge text-xs flex-shrink-0" :class="statusBadge(p.status)">{{ statusLabel(p.status) }}</span>
        </div>
      </div>
    </div>

    <!-- min-w-0 on every item: CSS Grid tracks, like flex items, default to
         min-width:auto — without this, a track refuses to shrink below its
         content's own intrinsic width, which is what let a long notification
         line or project name silently force this row wider than the page
         at the lg: breakpoint (grid-cols-1 below it hides the issue by
         stacking everything full-width instead). -->
    <div class="grid grid-cols-1 lg:grid-cols-[1.3fr_0.9fr_1.1fr] gap-6">
      <div class="card min-w-0">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Top 3 KPI critiques</h2>
        <KpiPerformanceList :items="data.critical_kpis" empty-text="Aucun KPI enregistré." />
      </div>

      <div class="card min-w-0">
        <h2 class="font-display font-medium text-sm mb-3" style="color:#16215a">Notifications récentes</h2>
        <div v-if="!data.notifications.length" class="text-xs" style="color:#8a9099">Aucune notification.</div>
        <div v-else class="notif-list">
          <div v-for="n in data.notifications.slice(0, 5)" :key="n.id" class="notif-row">
            <span class="notif-icon" :style="`background:${typeMeta(n.type).bg};color:${typeMeta(n.type).color}`">
              <LucideIcon :name="typeMeta(n.type).icon" class="w-3.5 h-3.5" />
            </span>
            <div class="min-w-0 flex-1">
              <p class="notif-title">{{ n.title }}</p>
              <p class="notif-body">{{ n.body }}</p>
            </div>
            <span class="notif-time flex-shrink-0">{{ relativeTime(n.created_at) }}</span>
          </div>
        </div>
        <NuxtLink v-if="data.notifications.length" to="/inbox" class="notif-see-all">Voir tout →</NuxtLink>
      </div>

      <AiInsightsPanel :risk-scores="data.ai_insights.risk_scores" :recommendations="data.ai_insights.recommendations" />
    </div>

    <div class="card">
      <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Accès rapide</h2>
      <div class="flex flex-wrap gap-2">
        <NuxtLink to="/projects" class="btn-secondary">Nouvelle activité</NuxtLink>
        <NuxtLink to="/projects" class="btn-secondary">Calendrier des projets</NuxtLink>
        <NuxtLink to="/reports" class="btn-secondary">Générer un rapport</NuxtLink>
      </div>
    </div>
  </div>
</template>

<script setup>
defineProps({
  data: { type: Object, required: true },
})

const statusMap = {
  planning: { label: 'Planifié', badge: 'badge-planned' },
  active: { label: 'En cours', badge: 'badge-brand' },
  on_hold: { label: 'En pause', badge: 'badge-warning' },
  completed: { label: 'Terminé', badge: 'badge-success' },
  cancelled: { label: 'Annulé', badge: 'badge-error' },
}
const statusLabel = (s) => statusMap[s]?.label || s
const statusBadge = (s) => statusMap[s]?.badge || 'badge-neutral'
const formatMoney = (v) => v ? `${(v / 1000000).toFixed(1)}M FCFA` : '0 FCFA'

// Same icon/color-per-type mapping as pages/inbox.vue, so a notification
// reads consistently whether seen here or in the full inbox.
const typeMetaMap = {
  assigned: { icon: 'CheckSquare', color: '#16215a', bg: 'rgba(22,33,90,0.1)' },
  mentioned: { icon: 'MessageSquare', color: '#4a8fa8', bg: 'rgba(74,143,168,0.1)' },
  shared: { icon: 'Users', color: '#4a8fa8', bg: 'rgba(74,143,168,0.1)' },
  overdue: { icon: 'AlertTriangle', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  reminder: { icon: 'Clock', color: '#4a8fa8', bg: 'rgba(74,143,168,0.1)' },
  budget_alert: { icon: 'Wallet', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  kpi_milestone: { icon: 'BarChart3', color: '#4a8fa8', bg: 'rgba(74,143,168,0.1)' },
  risk_alert: { icon: 'ShieldAlert', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  activity_update: { icon: 'Activity', color: '#16215a', bg: 'rgba(22,33,90,0.1)' },
  overdue_manual: { icon: 'AlertTriangle', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  activity_completed: { icon: 'CheckCircle', color: '#2e7d32', bg: 'rgba(46,125,50,0.1)' },
  stale_activity: { icon: 'AlarmClock', color: '#4a8fa8', bg: 'rgba(74,143,168,0.1)' },
}
const typeMeta = (type) => typeMetaMap[type] || { icon: 'Bell', color: '#8a9099', bg: '#e7e8ea' }

const relativeTime = (value) => {
  if (!value) return ''
  const diffMin = Math.round((Date.now() - new Date(value).getTime()) / 60000)
  if (diffMin < 1) return "à l'instant"
  if (diffMin < 60) return `${diffMin} min`
  const diffH = Math.round(diffMin / 60)
  if (diffH < 24) return `${diffH} h`
  return `${Math.round(diffH / 24)} j`
}
</script>

<style scoped>
/* Compact dashboard rows — 1 line each, not the full-detail bordered cards
   the inbox page uses, so this widget stays scannable at a glance and
   doesn't force its taller siblings (KPI gauge, Insights IA) in the same
   grid row to inherit a much bigger height than their own content needs. */
.notif-list {
  display: flex;
  flex-direction: column;
}
.notif-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 0;
  border-bottom: 1px solid #e7e8ea;
}
.notif-row:last-child {
  border-bottom: none;
}
.notif-icon {
  width: 26px;
  height: 26px;
  border-radius: 8px;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}
.notif-title {
  font-size: 12.5px;
  font-weight: 600;
  color: #16215a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.notif-body {
  font-size: 11.5px;
  color: #8a9099;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.notif-time {
  font-size: 10px;
  color: #8a9099;
  font-variant-numeric: tabular-nums;
}
.notif-see-all {
  display: block;
  margin-top: 10px;
  font-size: 11px;
  font-weight: 600;
  color: #16215a;
  text-align: right;
}
</style>
