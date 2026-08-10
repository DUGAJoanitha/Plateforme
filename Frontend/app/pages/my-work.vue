<template>
  <div class="p-6 md:p-8 space-y-6">
    <!-- Greeting -->
    <div class="page-header">
      <div>
        <h1 class="page-title">Salut, {{ firstName }} 👋</h1>
        <p class="page-subtitle">{{ greetingSubtitle }}</p>
      </div>
    </div>

    <!-- Sub-tabs -->
    <div class="flex items-center gap-2 flex-wrap">
      <button
        v-for="tab in tabs"
        :key="tab.key"
        class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200 flex items-center gap-1.5"
        :style="activeTab === tab.key
          ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
          : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
        @click="activeTab = tab.key"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- Tâches (assignées + personnelles), groupées par échéance -->
    <div v-if="activeTab === 'tasks'" class="space-y-5">
      <div v-if="loadingTasks" class="text-sm" style="color:#8a9099">Chargement...</div>
      <template v-else>
        <TaskGroup title="En retard" tone="overdue" :items="grouped.overdue" @changed="loadTasks" />
        <TaskGroup title="Aujourd'hui" tone="today" :items="grouped.today" @changed="loadTasks" />
        <TaskGroup title="À venir" tone="upcoming" :items="grouped.upcoming" @changed="loadTasks" />
        <p v-if="!grouped.overdue.length && !grouped.today.length && !grouped.upcoming.length" class="text-sm" style="color:#8a9099">
          Aucune tâche en cours. Profitez-en !
        </p>
      </template>
    </div>

    <!-- Tâches créées (mes tâches personnelles) -->
    <div v-else-if="activeTab === 'created'" class="space-y-3">
      <div v-if="loadingCreated" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!createdTasks.length" class="text-sm" style="color:#8a9099">Vous n'avez créé aucune tâche personnelle.</div>
      <div v-else class="card-sm flex items-center justify-between" v-for="task in createdTasks" :key="task.id">
        <div>
          <p class="text-sm font-semibold" style="color:#16215a">{{ task.title }}</p>
          <p class="text-xs mt-0.5" style="color:#8a9099">{{ task.due_date ? formatDate(task.due_date) : 'Sans échéance' }}</p>
        </div>
        <span class="badge" :class="task.status === 'completed' ? 'badge-success' : 'badge-neutral'">
          {{ task.status === 'completed' ? 'Terminée' : 'En attente' }}
        </span>
      </div>
    </div>

    <!-- Notes personnelles -->
    <div v-else-if="activeTab === 'notes'" class="space-y-4">
      <div class="card space-y-3">
        <textarea v-model="newNote" class="input-field" rows="2" placeholder="Écrivez une note rapide..."></textarea>
        <div class="flex justify-end">
          <button class="btn-primary" :disabled="!newNote.trim() || savingNote" @click="createNote">
            {{ savingNote ? 'Enregistrement...' : 'Ajouter' }}
          </button>
        </div>
      </div>
      <div v-if="loadingNotes" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!notes.length" class="text-sm" style="color:#8a9099">Aucune note pour le moment.</div>
      <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div v-for="note in notes" :key="note.id" class="card-sm">
          <p class="text-sm" style="white-space:pre-wrap;color:#16215a">{{ note.content }}</p>
          <div class="flex items-center justify-between mt-3">
            <span class="font-mono-label text-[10px]" style="color:#8a9099">{{ formatDate(note.created_at) }}</span>
            <button class="text-xs font-semibold" style="color:#ba1a1a" @click="deleteNote(note)">Supprimer</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Calendrier (fusion de l'ancienne page autonome calendar.vue) -->
    <div v-else-if="activeTab === 'calendar'" class="space-y-4">
      <div class="flex items-center justify-between flex-wrap gap-3">
        <div class="flex items-center gap-2">
          <button
            class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
            :style="calendarView === 'team'
              ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
            @click="calendarView = 'team'"
          >
            Équipe
          </button>
          <button
            class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
            :style="calendarView === 'personal'
              ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
            @click="calendarView = 'personal'"
          >
            Personnel
          </button>
        </div>

        <div class="flex items-center gap-1.5">
          <button
            v-for="m in calendarModes"
            :key="m.key"
            class="font-mono-label text-[11px] px-3 py-1.5 rounded-full transition-all"
            :style="calendarMode === m.key
              ? 'background:rgba(136,69,49,0.12);color:#16215a;border:1px solid rgba(136,69,49,0.4);font-weight:600'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
            @click="calendarMode = m.key"
          >
            {{ m.label }}
          </button>
        </div>
      </div>

      <div class="flex items-center justify-between flex-wrap gap-3">
        <div v-if="calendarView === 'team'" class="flex items-center gap-2 flex-wrap">
          <label
            v-for="p in calProjects"
            :key="p.id"
            class="font-mono-label text-label-sm px-3 py-1.5 rounded-full flex items-center gap-1.5 cursor-pointer transition-all"
            :style="calSelectedProjectIds.includes(p.id)
              ? 'background:rgba(136,69,49,0.12);color:#16215a;border:1px solid rgba(136,69,49,0.4);font-weight:600'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
          >
            <input type="checkbox" :value="p.id" v-model="calSelectedProjectIds" class="hidden" />
            {{ p.name }}
          </label>
          <label class="text-xs flex items-center gap-1.5 cursor-pointer" style="color:#8a9099">
            <input type="checkbox" v-model="calHideOwnEvents" />
            Masquer mes propres échéances
          </label>
        </div>
        <div v-else />

        <div class="flex items-center gap-2">
          <template v-if="calendarMode === 'week' || calendarMode === 'day'">
            <button class="btn-secondary" style="padding:6px 12px" @click="shiftCursor(-1)">←</button>
            <span class="text-xs font-semibold" style="color:#16215a">{{ cursorLabel }}</span>
            <button class="btn-secondary" style="padding:6px 12px" @click="shiftCursor(1)">→</button>
          </template>
          <button class="text-xs font-semibold" style="color:#16215a" @click="goToday">Aujourd'hui</button>
          <button class="btn-secondary text-xs" :disabled="savingCalPrefs" @click="saveCalendarView">
            {{ savingCalPrefs ? 'Enregistrement...' : 'Enregistrer la vue' }}
          </button>
        </div>
      </div>

      <div v-if="loadingTasks || loadingTeamTasks" class="text-sm" style="color:#8a9099">Chargement...</div>
      <template v-else>
        <MonthCalendar v-if="calendarMode === 'month'" ref="monthCalendarRef" :items="calendarItems" />
        <WeekCalendar v-else-if="calendarMode === 'week'" :items="calendarItems" :current-date="calendarCursor" />

        <div v-else-if="calendarMode === 'day'" class="space-y-2">
          <div v-for="item in dayItems" :key="`${item.source || 'a'}-${item.id}`" class="card-sm flex items-center justify-between">
            <div>
              <p class="text-sm font-semibold" style="color:#16215a">{{ item.name || item.title }}</p>
              <p class="text-xs mt-0.5" style="color:#8a9099">{{ item.project?.name || item.project_name || 'Tâche personnelle' }}</p>
            </div>
            <span class="badge" :class="item.status === 'completed' ? 'badge-success' : 'badge-neutral'">{{ item.status }}</span>
          </div>
          <p v-if="!dayItems.length" class="text-sm" style="color:#8a9099">Aucune échéance ce jour-là.</p>
        </div>

        <div v-else class="space-y-2">
          <div v-for="item in agendaSortedItems" :key="`${item.source || 'a'}-${item.id}`" class="card-sm flex items-center justify-between">
            <div>
              <p class="text-sm font-semibold" style="color:#16215a">{{ item.name || item.title }}</p>
              <p class="text-xs mt-0.5" style="color:#8a9099">{{ item.project?.name || item.project_name || 'Tâche personnelle' }}</p>
            </div>
            <span class="font-mono-label text-xs font-semibold" style="color:#16215a">{{ formatDate(item.end_date || item.due_date) }}</span>
          </div>
          <p v-if="!agendaSortedItems.length" class="text-sm" style="color:#8a9099">Aucune échéance à venir.</p>
        </div>
      </template>
    </div>

    <!-- Fichiers — module non encore construit -->
    <div v-else-if="activeTab === 'files'" class="card text-center py-10">
      <p class="text-sm font-semibold" style="color:#16215a">Bientôt disponible</p>
      <p class="text-xs mt-1" style="color:#8a9099">La gestion de documents personnels arrive dans une prochaine mise à jour.</p>
    </div>

    <!-- Temps — module non encore construit -->
    <div v-else-if="activeTab === 'time'" class="card text-center py-10">
      <p class="text-sm font-semibold" style="color:#16215a">Bientôt disponible</p>
      <p class="text-xs mt-1" style="color:#8a9099">Le suivi du temps personnel arrive avec le module Rapports enrichi.</p>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()
const route = useRoute()

const firstName = computed(() => (currentUser.value?.name || '').split(' ')[0] || '')

const tabs = [
  { key: 'tasks', label: 'Tâches' },
  { key: 'created', label: 'Tâches créées' },
  { key: 'notes', label: 'Notes' },
  { key: 'calendar', label: 'Calendrier' },
  { key: 'files', label: 'Fichiers' },
  { key: 'time', label: 'Temps' },
]
const activeTab = ref(tabs.some((t) => t.key === route.query.tab) ? route.query.tab : 'tasks')

const loadingTasks = ref(true)
const grouped = ref({ overdue: [], today: [], upcoming: [] })
const summary = ref({ today_count: 0, overdue_count: 0 })

const loadingCreated = ref(true)
const createdTasks = ref([])

const loadingNotes = ref(true)
const notes = ref([])
const newNote = ref('')
const savingNote = ref(false)

// ── Calendrier (fusion Équipe/Personnel de l'ancienne page calendar.vue) ──
const calendarModes = [
  { key: 'month', label: 'Mois' },
  { key: 'week', label: 'Semaine' },
  { key: 'day', label: 'Jour' },
  { key: 'agenda', label: 'Agenda' },
]
const calendarView = ref('personal')
const calendarMode = ref('month')
const calendarCursor = ref(new Date())
const monthCalendarRef = ref(null)

const calProjects = ref([])
const calSelectedProjectIds = ref([])
const calHideOwnEvents = ref(false)
const teamTasks = ref([])
const loadingTeamTasks = ref(true)
const savingCalPrefs = ref(false)

// Vue personnelle : réutilise `grouped` (déjà chargé par l'onglet Tâches),
// jamais un second fetch — même source de données que l'onglet Tâches.
const personalCalendarItems = computed(() =>
  [...grouped.value.overdue, ...grouped.value.today, ...grouped.value.upcoming].map((t) => ({ ...t, name: t.title }))
)

const teamCalendarItems = computed(() => {
  let items = teamTasks.value.filter(
    (t) => !calSelectedProjectIds.value.length || calSelectedProjectIds.value.includes(t.project?.id)
  )
  if (calHideOwnEvents.value) {
    items = items.filter((t) => t.responsible?.id !== currentUser.value?.id)
  }
  return items
})

const calendarItems = computed(() => (calendarView.value === 'team' ? teamCalendarItems.value : personalCalendarItems.value))

const dayItems = computed(() => {
  const key = calendarCursor.value.toISOString().slice(0, 10)
  return calendarItems.value.filter((t) => (t.end_date || t.due_date || '').slice(0, 10) === key)
})

const agendaSortedItems = computed(() =>
  [...calendarItems.value]
    .filter((t) => t.end_date || t.due_date)
    .sort((a, b) => (a.end_date || a.due_date).localeCompare(b.end_date || b.due_date))
)

const cursorLabel = computed(() => {
  if (calendarMode.value === 'day') {
    return calendarCursor.value.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })
  }
  const dow = (calendarCursor.value.getDay() + 6) % 7
  const monday = new Date(calendarCursor.value)
  monday.setDate(calendarCursor.value.getDate() - dow)
  const sunday = new Date(monday)
  sunday.setDate(monday.getDate() + 6)
  return `${monday.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' })} – ${sunday.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' })}`
})

const shiftCursor = (delta) => {
  const days = calendarMode.value === 'week' ? delta * 7 : delta
  const d = new Date(calendarCursor.value)
  d.setDate(d.getDate() + days)
  calendarCursor.value = d
}

const goToday = () => {
  if (calendarMode.value === 'month') {
    monthCalendarRef.value?.goToday()
  } else {
    calendarCursor.value = new Date()
  }
}

const greetingSubtitle = computed(() => {
  const today = summary.value.today_count
  const overdue = summary.value.overdue_count
  return `Vous avez ${today} tâche${today > 1 ? 's' : ''} pour aujourd'hui et ${overdue} tâche${overdue > 1 ? 's' : ''} ${overdue > 1 ? 'sont' : 'est'} en retard.`
})

const formatDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' }) : '—'

const loadTasks = async () => {
  loadingTasks.value = true
  try {
    const res = await apiFetch('/v1/my-work/tasks')
    grouped.value = res.data || { overdue: [], today: [], upcoming: [] }
    summary.value = res.summary || { today_count: 0, overdue_count: 0 }
  } catch {
    grouped.value = { overdue: [], today: [], upcoming: [] }
  } finally {
    loadingTasks.value = false
  }
}

const loadCreated = async () => {
  loadingCreated.value = true
  try {
    const res = await apiFetch('/v1/my-work/created')
    createdTasks.value = res.data || []
  } catch {
    createdTasks.value = []
  } finally {
    loadingCreated.value = false
  }
}

const loadNotes = async () => {
  loadingNotes.value = true
  try {
    const res = await apiFetch('/v1/notes')
    notes.value = res.data || []
  } catch {
    notes.value = []
  } finally {
    loadingNotes.value = false
  }
}

const createNote = async () => {
  savingNote.value = true
  try {
    await apiFetch('/v1/notes', { method: 'POST', body: { content: newNote.value } })
    newNote.value = ''
    await loadNotes()
  } finally {
    savingNote.value = false
  }
}

const deleteNote = async (note) => {
  await apiFetch(`/v1/notes/${note.id}`, { method: 'DELETE' })
  await loadNotes()
}

const loadCalendarPreferences = async () => {
  try {
    const res = await apiFetch('/v1/my-work/calendar-preferences')
    const prefs = res.data
    if (prefs) {
      calendarView.value = prefs.view || 'personal'
      calendarMode.value = prefs.view_mode || 'month'
      calSelectedProjectIds.value = prefs.selected_project_ids || []
      calHideOwnEvents.value = !!prefs.hide_own_events
    }
  } catch {
    // pas de préférence enregistrée pour l'instant, on garde les défauts
  }
}

const loadCalProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    calProjects.value = res.data || []
    // Ne remplace la sélection que si aucune préférence enregistrée ne l'a déjà fixée.
    if (!calSelectedProjectIds.value.length) {
      calSelectedProjectIds.value = calProjects.value.map((p) => p.id)
    }
  } catch {
    calProjects.value = []
  }
}

const loadTeamTasks = async () => {
  loadingTeamTasks.value = true
  try {
    const res = await apiFetch('/v1/reports/tasks')
    teamTasks.value = (res.data || []).filter((t) => t.end_date)
  } catch {
    teamTasks.value = []
  } finally {
    loadingTeamTasks.value = false
  }
}

const saveCalendarView = async () => {
  savingCalPrefs.value = true
  try {
    await apiFetch('/v1/my-work/calendar-preferences', {
      method: 'PUT',
      body: {
        view: calendarView.value,
        view_mode: calendarMode.value,
        selected_project_ids: calSelectedProjectIds.value,
        hide_own_events: calHideOwnEvents.value,
      },
    })
  } finally {
    savingCalPrefs.value = false
  }
}

onMounted(async () => {
  await loadCalendarPreferences()
  await Promise.all([loadTasks(), loadCreated(), loadNotes(), loadCalProjects(), loadTeamTasks()])
})
</script>
