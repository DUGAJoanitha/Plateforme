<template>
  <div class="gantt-chart">
    <div v-if="!rangeValid" class="text-xs" style="color:#8a9099">
      Pas assez d'activités datées (début/échéance) pour afficher le diagramme.
    </div>
    <template v-else>
      <!-- Échelle -->
      <div class="flex text-[10px]" style="color:#8a9099">
        <div :style="{ width: labelWidth + 'px' }" class="flex-shrink-0"></div>
        <div class="flex-1 flex justify-between px-1">
          <span v-for="tick in scaleTicks" :key="tick.label">{{ tick.label }}</span>
        </div>
      </div>

      <div class="mt-1 space-y-0.5">
        <template v-for="group in groupsWithActivities" :key="group.id">
          <p class="text-xs font-semibold mt-3 mb-1" style="color:#16215a">{{ group.label }}</p>

          <div v-for="activity in group.activities" :key="activity.id" class="flex items-center gap-2" style="height:30px">
            <div :style="{ width: labelWidth + 'px' }" class="flex-shrink-0 text-xs truncate pr-2" :title="activity.name">
              {{ activity.name }}
            </div>
            <div class="flex-1 relative" style="height:18px;background:#ffffff;border-radius:4px">
              <div v-if="todayPct !== null" class="gantt-today-marker" :style="{ left: todayPct + '%' }"></div>
              <div
                v-if="barStyle(activity)"
                class="gantt-bar absolute rounded flex items-center justify-end"
                :class="{ 'gantt-bar--clickable': clickable }"
                :style="barStyle(activity)"
                :title="`${activity.name} — ${statusLabel(activity.status)}${isOverdue(activity) ? ' (en retard)' : ''}`"
                @click="clickable && emit('activity-click', activity)"
              >
                <span v-if="isOverdue(activity)" class="text-[10px] px-1" style="color:#fff">⚠</span>
              </div>
              <span v-else class="text-[9px]" style="color:#8a9099;position:absolute;left:4px;top:1px">Dates manquantes</span>
            </div>
          </div>
        </template>
      </div>

      <!-- Légende -->
      <div class="flex flex-wrap gap-3 mt-4 text-[10px]" style="color:#8a9099">
        <span v-for="item in legend" :key="item.label" class="flex items-center gap-1.5">
          <span class="w-2.5 h-2.5 rounded-sm inline-block" :style="{ background: item.color }"></span>
          {{ item.label }}
        </span>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  // Mono-project mode (project page): array of Goal objects, each with an
  // `activities` array — same shape already returned by
  // GET /v1/projects/{id}/goals. Ignored when `groups` is provided.
  goals: { type: Array, default: () => [] },
  // Multi-project mode (SE-manager dashboard): a pre-grouped alternative —
  // [{ id, label, activities }] — lets the same component group by
  // project instead of by Goal without knowing anything about either
  // domain concept itself.
  groups: { type: Array, default: () => [] },
  // Opt-in: mono-project bars aren't interactive (you're already on that
  // project's page); the multi-project widget sets this to redirect to the
  // project page on click.
  clickable: { type: Boolean, default: false },
})

const emit = defineEmits(['activity-click'])

const labelWidth = 140

const statusColors = {
  pending: '#e7e8ea',
  in_progress: '#16215a',
  blocked: '#6b7a99',
  // Plan §G — soumission terrain en attente de validation S&E, distinct de
  // "Bloquée" (dépendance non résolue) et de "Terminée" (couleur propre,
  // ne partage plus #4a8fa8 avec Terminée).
  awaiting_validation: '#c98a2c',
  completed: '#4a8fa8',
  cancelled: '#8a9099',
}
const statusLabels = {
  pending: 'À faire',
  in_progress: 'En cours',
  blocked: 'Bloquée',
  awaiting_validation: 'En attente de validation',
  completed: 'Terminée',
  cancelled: 'Annulée',
}
const statusLabel = (s) => statusLabels[s] || s

const legend = [
  { label: 'À faire', color: statusColors.pending },
  { label: 'En cours', color: statusColors.in_progress },
  { label: 'Bloquée', color: statusColors.blocked },
  { label: 'En attente de validation', color: statusColors.awaiting_validation },
  { label: 'Terminée', color: statusColors.completed },
  { label: 'En retard', color: '#ba1a1a' },
]

// Normalizes both modes to the same { id, label, activities } shape so the
// rest of the component never needs to know whether it's grouped by Goal
// or by project.
const groupsWithActivities = computed(() => {
  const source = props.groups.length
    ? props.groups
    : props.goals.map((g) => ({ id: g.id, label: g.title || g.name, activities: g.activities }))

  return source.filter((g) => g.activities?.length)
})

const datedActivities = computed(() =>
  groupsWithActivities.value
    .flatMap((g) => g.activities)
    .filter((a) => a.start_date && a.end_date)
)

const rangeStart = computed(() => {
  if (!datedActivities.value.length) return null
  return Math.min(...datedActivities.value.map((a) => new Date(a.start_date).getTime()))
})
const rangeEnd = computed(() => {
  if (!datedActivities.value.length) return null
  return Math.max(...datedActivities.value.map((a) => new Date(a.end_date).getTime()))
})
// A single-point range (e.g. one activity starting/ending the same day)
// can't be divided into a meaningful scale — same threshold as "at least a day".
const rangeValid = computed(() => rangeStart.value !== null && rangeEnd.value > rangeStart.value)
const rangeSpan = computed(() => (rangeValid.value ? rangeEnd.value - rangeStart.value : 0))

const isOverdue = (activity) =>
  !!activity.end_date && new Date(activity.end_date).getTime() < Date.now()
  && !['completed', 'cancelled', 'awaiting_validation'].includes(activity.status)

const barStyle = (activity) => {
  if (!activity.start_date || !activity.end_date || !rangeValid.value) return null
  const start = new Date(activity.start_date).getTime()
  const end = new Date(activity.end_date).getTime()
  const left = ((start - rangeStart.value) / rangeSpan.value) * 100
  const width = Math.max(((end - start) / rangeSpan.value) * 100, 1.5)

  return {
    left: `${left}%`,
    width: `${width}%`,
    top: '0',
    bottom: '0',
    background: isOverdue(activity) ? '#ba1a1a' : (statusColors[activity.status] || '#8a9099'),
  }
}

const todayPct = computed(() => {
  if (!rangeValid.value) return null
  const pct = ((Date.now() - rangeStart.value) / rangeSpan.value) * 100
  return pct >= 0 && pct <= 100 ? pct : null
})

// 5 evenly-spaced date labels across the range, including both ends.
const scaleTicks = computed(() => {
  if (!rangeValid.value) return []
  const steps = 4
  return Array.from({ length: steps + 1 }, (_, i) => {
    const t = rangeStart.value + (rangeSpan.value * i) / steps
    return { label: new Date(t).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' }) }
  })
})
</script>

<style scoped>
.gantt-bar {
  position: absolute;
  min-width: 3px;
}
.gantt-bar--clickable {
  cursor: pointer;
}
.gantt-today-marker {
  position: absolute;
  top: -2px;
  bottom: -2px;
  width: 2px;
  background: #ba1a1a;
  opacity: 0.4;
  z-index: 1;
}
</style>
