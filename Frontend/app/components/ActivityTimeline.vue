<template>
  <div>
    <div v-if="!items.length" class="text-xs" style="color:#8a9099">{{ emptyText }}</div>
    <div v-else class="space-y-2">
      <div v-for="item in items" :key="item.id" class="flex items-center gap-3 p-3 rounded-lg hover:bg-brand-tinted transition-colors">
        <div class="activity-dot">
          <LucideIcon :name="icon" class="w-3.5 h-3.5" />
        </div>
        <div class="flex-1 min-w-0">
          <p class="text-xs font-semibold truncate" style="color:#8a9099">{{ item.name }}</p>
          <p v-if="item.end_date" class="font-mono-label text-xs mt-0.5" style="color:#8a9099">
            Échéance : {{ new Date(item.end_date).toLocaleDateString('fr-FR') }}
          </p>
        </div>
        <span v-if="item.status" class="badge text-xs flex-shrink-0" :class="statusBadge(item.status)">{{ statusLabel(item.status) }}</span>
      </div>
    </div>
  </div>
</template>

<script setup>
defineProps({
  items: { type: Array, default: () => [] },
  icon: { type: String, default: 'Clock' },
  emptyText: { type: String, default: 'Aucune activité.' },
})

const statusMap = {
  pending: { label: 'À faire', badge: 'badge-neutral' },
  in_progress: { label: 'En cours', badge: 'badge-brand' },
  blocked: { label: 'Bloquée', badge: 'badge-error' },
  completed: { label: 'Terminée', badge: 'badge-success' },
  cancelled: { label: 'Annulée', badge: 'badge-neutral' },
}
const statusLabel = (s) => statusMap[s]?.label || s
const statusBadge = (s) => statusMap[s]?.badge || 'badge-neutral'
</script>
