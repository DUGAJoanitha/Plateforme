<template>
  <div v-if="items.length" class="space-y-2">
    <h3 class="font-mono-label text-xs uppercase tracking-wider flex items-center gap-2" :style="`color:${toneColor}`">
      <span class="w-1.5 h-1.5 rounded-full" :style="`background:${toneColor}`"></span>
      {{ title }} ({{ items.length }})
    </h3>
    <div v-for="item in items" :key="`${item.source}-${item.id}`" class="card-sm space-y-2">
      <div class="flex items-center justify-between">
        <div class="flex items-center gap-3 min-w-0">
          <button
            v-if="item.source === 'activity'"
            type="button"
            class="flex-shrink-0"
            :disabled="busyKey === `${item.source}-${item.id}`"
            :title="item.status === 'completed' ? 'Marquer à faire' : 'Marquer réalisé'"
            @click="toggleActivity(item)"
          >
            <LucideIcon
              :name="item.status === 'completed' ? 'CheckCircle' : 'Circle'"
              class="w-4 h-4"
              :style="item.status === 'completed' ? 'color:#2e7d32' : 'color:#8a9099'"
            />
          </button>
          <LucideIcon v-else name="CheckSquare" class="w-4 h-4 flex-shrink-0" :style="`color:${toneColor}`" />
          <div class="min-w-0">
            <p class="text-sm font-semibold truncate" style="color:#16215a">{{ item.title }}</p>
            <p class="text-xs mt-0.5" style="color:#8a9099">{{ item.project_name || 'Tâche personnelle' }}</p>
          </div>
        </div>
        <span class="font-mono-label text-xs font-semibold flex-shrink-0 ml-2" :style="`color:${toneColor}`">
          {{ item.due_date ? formatDate(item.due_date) : 'Sans échéance' }}
        </span>
      </div>

      <!-- Avancement direct, sans passer par la page projet -->
      <div v-if="item.source === 'activity'" class="flex items-center gap-2">
        <div class="progress-track flex-1 h-1.5">
          <div class="progress-fill h-1.5" :style="`width:${item.progress}%`"></div>
        </div>
        <input
          type="number" min="0" max="100"
          class="input-field w-16 text-xs"
          style="padding:4px 6px"
          :value="item.progress"
          :disabled="busyKey === `${item.source}-${item.id}`"
          @change="updateActivityProgress(item, $event.target.value)"
          @keydown.enter.prevent="$event.target.blur()"
        />
        <span class="text-xs" style="color:#8a9099">%</span>
      </div>

      <!-- Statut explicite (en attente/en cours/terminée) — même enregistrement
           Activity que la page projet, donc immédiatement visible là-bas
           aussi. 'blocked' (bouton dédié ci-dessous, motif obligatoire) et
           'awaiting_validation'/'cancelled' (système/manager uniquement) ne
           sont volontairement pas dans cette liste. -->
      <div v-if="item.source === 'activity' && !['blocked', 'awaiting_validation', 'cancelled'].includes(item.status)" class="flex items-center gap-2">
        <label class="text-xs flex-shrink-0" style="color:#8a9099">Statut</label>
        <select
          class="input-field text-xs flex-1"
          style="padding:4px 8px"
          :value="item.status"
          :disabled="busyKey === `${item.source}-${item.id}`"
          @change="setActivityStatus(item, $event.target.value)"
        >
          <option value="pending">En attente</option>
          <option value="in_progress">En cours</option>
          <option value="completed">Terminée</option>
        </select>
      </div>
      <!-- L'assigné(e) fait évoluer le statut lui-même, sans passer par la
           page projet — signaler/lever un blocage au même titre que cocher
           "terminé" ci-dessus. -->
      <div v-if="item.source === 'activity' && !['completed', 'cancelled'].includes(item.status)" class="flex justify-end">
        <button
          v-if="item.status !== 'blocked'"
          type="button"
          class="text-xs font-semibold hover:underline"
          style="color:#ba1a1a"
          :disabled="busyKey === `${item.source}-${item.id}`"
          @click="blockActivity(item)"
        >
          Signaler un blocage
        </button>
        <button
          v-else
          type="button"
          class="text-xs font-semibold hover:underline"
          style="color:#2e7d32"
          :disabled="busyKey === `${item.source}-${item.id}`"
          @click="unblockActivity(item)"
        >
          Débloquer (reprendre le travail)
        </button>
      </div>
      <div v-else-if="item.source !== 'activity'" class="flex justify-end">
        <button
          type="button"
          class="text-xs font-semibold hover:underline"
          style="color:#4a8fa8"
          :disabled="busyKey === `${item.source}-${item.id}`"
          @click="completePersonalTask(item)"
        >
          Marquer terminée
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue'

const props = defineProps({
  title: { type: String, required: true },
  tone: { type: String, default: 'upcoming' },
  items: { type: Array, default: () => [] },
})

const emit = defineEmits(['changed'])

const toneColor = computed(() => ({
  overdue: '#ba1a1a',
  today: '#16215a',
  upcoming: '#4a8fa8',
}[props.tone] || '#8a9099'))

const formatDate = (value) => new Date(value).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' })

// Every control here mutates the SAME Activity/PersonalTask record the
// project page's "Objectifs & Activités" tab reads — no separate sync step,
// the next load of either screen reflects the change automatically.
const busyKey = ref(null)

const toggleActivity = async (item) => {
  const key = `${item.source}-${item.id}`
  busyKey.value = key
  try {
    await apiFetch(`/v1/projects/${item.project_id}/activities/${item.id}/toggle-completion`, { method: 'PUT' })
    emit('changed')
  } catch (error) {
    alert(error?.data?.message || "Impossible de mettre à jour le statut de l'activité.")
  } finally {
    busyKey.value = null
  }
}

const updateActivityProgress = async (item, value) => {
  const key = `${item.source}-${item.id}`
  busyKey.value = key
  try {
    await apiFetch(`/v1/projects/${item.project_id}/activities/${item.id}/progress`, {
      method: 'PUT',
      body: { progress: Number(value) },
    })
    emit('changed')
  } catch (error) {
    alert(error?.data?.message || "Impossible de mettre à jour l'avancement.")
  } finally {
    busyKey.value = null
  }
}

const setActivityStatus = async (item, status) => {
  const key = `${item.source}-${item.id}`
  busyKey.value = key
  try {
    await apiFetch(`/v1/projects/${item.project_id}/activities/${item.id}/status`, {
      method: 'PUT',
      body: { status },
    })
    emit('changed')
  } catch (error) {
    alert(error?.data?.message || 'Impossible de mettre à jour le statut.')
  } finally {
    busyKey.value = null
  }
}

const blockActivity = async (item) => {
  const reason = await usePrompt().prompt({
    title: 'Signaler un blocage',
    description: `Motif du blocage pour "${item.title}"`,
    placeholder: 'ex : en attente de matériel...',
    confirmLabel: 'Signaler',
    required: true,
  })
  if (reason === null) return
  const key = `${item.source}-${item.id}`
  busyKey.value = key
  try {
    await apiFetch(`/v1/projects/${item.project_id}/activities/${item.id}/block`, {
      method: 'POST',
      body: { reason },
    })
    emit('changed')
  } catch (error) {
    alert(error?.data?.message || 'Impossible de signaler ce blocage.')
  } finally {
    busyKey.value = null
  }
}

const unblockActivity = async (item) => {
  const key = `${item.source}-${item.id}`
  busyKey.value = key
  try {
    await apiFetch(`/v1/projects/${item.project_id}/activities/${item.id}/unblock`, { method: 'POST' })
    emit('changed')
  } catch (error) {
    alert(error?.data?.message || 'Impossible de lever ce blocage.')
  } finally {
    busyKey.value = null
  }
}

const completePersonalTask = async (item) => {
  const key = `${item.source}-${item.id}`
  busyKey.value = key
  try {
    await apiFetch(`/v1/personal-tasks/${item.id}`, { method: 'PUT', body: { status: 'completed' } })
    emit('changed')
  } catch (error) {
    alert(error?.data?.message || 'Impossible de terminer cette tâche.')
  } finally {
    busyKey.value = null
  }
}
</script>
