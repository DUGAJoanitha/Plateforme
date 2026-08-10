<template>
  <div class="space-y-6">
    <!-- Priority action: new collection, front and center for this role -->
    <div class="card flex flex-col sm:flex-row items-center justify-between gap-4" style="background:linear-gradient(135deg,rgba(74, 143, 168,0.12),rgba(22, 33, 90,0.05))">
      <div>
        <h2 class="font-display font-medium text-base" style="color:#16215a">Prêt pour la collecte ?</h2>
        <p class="text-xs mt-1" style="color:#8a9099">{{ data.sync_status.pending_upload }} formulaire(s) en attente de synchronisation</p>
      </div>
      <NuxtLink to="/field" class="btn-primary">
        <LucideIcon name="Plus" class="w-4 h-4" />
        Nouvelle collecte
      </NuxtLink>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Mes activités assignées</h2>
        <ActivityTimeline :items="data.my_activities" icon="CheckSquare" empty-text="Aucune activité assignée." />
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Mes dernières soumissions</h2>
        <div v-if="!data.recent_submissions.length" class="text-xs" style="color:#8a9099">Aucune soumission pour le moment.</div>
        <div v-else class="space-y-2">
          <div v-for="s in data.recent_submissions" :key="s.id" class="flex items-center justify-between p-3 rounded-lg" style="background:#ffffff">
            <span class="text-xs" style="color:#8a9099">Soumission #{{ s.id }} · {{ new Date(s.created_at).toLocaleDateString('fr-FR') }}</span>
            <span class="badge text-xs" :class="submissionBadge(s.status)">{{ submissionLabel(s.status) }}</span>
          </div>
        </div>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Rappels</h2>
        <div v-if="!data.notifications.length" class="text-xs" style="color:#8a9099">Aucun rappel.</div>
        <div v-else class="space-y-2">
          <div v-for="n in data.notifications" :key="n.id" class="p-3 rounded-lg" style="background:#ffffff;border:1px solid #e7e8ea">
            <p class="text-xs font-semibold" style="color:#8a9099">{{ n.title }}</p>
            <p class="text-xs mt-0.5" style="color:#8a9099">{{ n.body }}</p>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="flex items-center gap-2 mb-4">
          <LucideIcon name="MessageSquare" class="w-4 h-4" style="color:#16215a" />
          <h2 class="font-display font-medium text-sm" style="color:#16215a">Messages du coordinateur</h2>
        </div>
        <div v-if="!data.coordinator_messages.length" class="text-xs" style="color:#8a9099">Aucun message.</div>
        <div v-else class="space-y-2">
          <div v-for="m in data.coordinator_messages" :key="m.id" class="p-3 rounded-lg" style="background:#ffffff;border:1px solid #e7e8ea">
            <p class="text-xs font-semibold" style="color:#8a9099">{{ m.author?.name || 'Coordinateur' }}</p>
            <p class="text-xs mt-0.5" style="color:#8a9099">{{ m.content }}</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
defineProps({
  data: { type: Object, required: true },
})

const submissionMap = {
  pending: { label: 'En attente', badge: 'badge-neutral' },
  synced: { label: 'Synchronisée', badge: 'badge-planned' },
  validated: { label: 'Validée', badge: 'badge-success' },
  rejected: { label: 'Rejetée', badge: 'badge-error' },
}
const submissionLabel = (s) => submissionMap[s]?.label || s
const submissionBadge = (s) => submissionMap[s]?.badge || 'badge-neutral'
</script>
