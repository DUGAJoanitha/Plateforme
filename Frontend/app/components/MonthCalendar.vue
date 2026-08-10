<template>
  <div class="month-calendar space-y-4">
    <div class="flex items-center gap-3">
      <button class="btn-secondary" style="padding:6px 12px" @click="shiftMonth(-1)">←</button>
      <h2 class="font-display font-semibold text-sm" style="color:#16215a">{{ monthLabel }}</h2>
      <button class="btn-secondary" style="padding:6px 12px" @click="shiftMonth(1)">→</button>
      <button class="text-xs font-semibold ml-2" style="color:#16215a" @click="goToday">Aujourd'hui</button>
    </div>

    <div class="calendar-grid card">
      <div v-for="d in weekdayLabels" :key="d" class="calendar-weekday">{{ d }}</div>
      <div
        v-for="cell in calendarCells"
        :key="cell.key"
        class="calendar-cell"
        :class="{ 'calendar-cell--outside': !cell.inMonth, 'calendar-cell--today': cell.isToday }"
        @click="cell.items.length && (selectedDay = cell)"
      >
        <span class="calendar-daynum">{{ cell.day }}</span>
        <div class="calendar-chips">
          <span v-for="item in cell.items.slice(0, 3)" :key="item.id" class="calendar-chip" :class="chipClass(item)">
            {{ item.name || item.title }}
          </span>
          <span v-if="cell.items.length > 3" class="calendar-more">+{{ cell.items.length - 3 }}</span>
        </div>
      </div>
    </div>

    <div v-if="selectedDay" class="quick-modal-backdrop" @click="selectedDay = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">{{ formatFullDate(selectedDay.date) }}</h3>
        <div class="space-y-2" style="max-height:320px;overflow-y:auto">
          <div v-for="item in selectedDay.items" :key="item.id" class="card-sm">
            <p class="text-sm font-semibold" style="color:#16215a">{{ item.name || item.title }}</p>
            <p v-if="item.status" class="text-xs mt-0.5" style="color:#8a9099">{{ item.status }}</p>
          </div>
        </div>
        <div class="flex justify-end mt-4">
          <button class="btn-secondary" @click="selectedDay = null">Fermer</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
/**
 * Reusable month-grid calendar, extracted from the standalone calendar.vue
 * page so any screen can aggregate a set of dated items (activities, tasks...)
 * without re-implementing the month math. Consumer supplies `items` (each
 * needs at minimum an `id` and an `end_date`/`due_date`); everything else
 * (navigation, day detail) is handled here.
 */
import { ref, computed } from 'vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
})

const weekdayLabels = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim']
const currentMonth = ref(new Date(new Date().getFullYear(), new Date().getMonth(), 1))
const selectedDay = ref(null)

const monthLabel = computed(() => currentMonth.value.toLocaleDateString('fr-FR', { month: 'long', year: 'numeric' }))

const shiftMonth = (delta) => {
  currentMonth.value = new Date(currentMonth.value.getFullYear(), currentMonth.value.getMonth() + delta, 1)
}
const goToday = () => {
  currentMonth.value = new Date(new Date().getFullYear(), new Date().getMonth(), 1)
}

const itemsByDate = computed(() => {
  const map = {}
  for (const item of props.items) {
    const dateKey = (item.end_date || item.due_date || '').slice(0, 10)
    if (!dateKey) continue
    if (!map[dateKey]) map[dateKey] = []
    map[dateKey].push(item)
  }
  return map
})

const chipClass = (item) => (item.status === 'completed' ? 'calendar-chip--done' : 'calendar-chip--active')

const calendarCells = computed(() => {
  const year = currentMonth.value.getFullYear()
  const month = currentMonth.value.getMonth()
  const firstOfMonth = new Date(year, month, 1)
  const startOffset = (firstOfMonth.getDay() + 6) % 7
  const gridStart = new Date(year, month, 1 - startOffset)
  const todayKey = new Date().toISOString().slice(0, 10)

  const cells = []
  for (let i = 0; i < 42; i++) {
    const date = new Date(gridStart.getFullYear(), gridStart.getMonth(), gridStart.getDate() + i)
    const key = date.toISOString().slice(0, 10)
    cells.push({
      key,
      date,
      day: date.getDate(),
      inMonth: date.getMonth() === month,
      isToday: key === todayKey,
      items: itemsByDate.value[key] || [],
    })
  }
  return cells
})

const formatFullDate = (date) => date.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })

defineExpose({ goToday, shiftMonth })
</script>

<style scoped>
.calendar-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 1px;
  background: #e7e8ea;
  padding: 1px;
  overflow: hidden;
}

.calendar-weekday {
  background: #ffffff;
  padding: 8px;
  text-align: center;
  font-size: 11px;
  font-weight: 600;
  color: #8a9099;
  text-transform: uppercase;
}

.calendar-cell {
  background: #ffffff;
  min-height: 92px;
  padding: 6px;
  cursor: default;
  transition: background 0.15s ease;
}
.calendar-cell:has(.calendar-chip) { cursor: pointer; }
.calendar-cell:hover { background: #ffffff; }
.calendar-cell--outside { opacity: 0.4; }
.calendar-cell--today .calendar-daynum {
  background: #16215a;
  color: #ffffff;
  border-radius: 9999px;
}

.calendar-daynum {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  font-size: 11px;
  font-weight: 600;
  color: #16215a;
}

.calendar-chips {
  margin-top: 4px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.calendar-chip {
  font-size: 9.5px;
  font-weight: 600;
  padding: 1px 5px;
  border-radius: 4px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.calendar-chip--active { background: rgba(136,69,49,0.12); color: #16215a; }
.calendar-chip--done { background: rgba(74, 143, 168,0.12); color: #4a8fa8; }
.calendar-more { font-size: 9px; color: #8a9099; padding-left: 2px; }

.quick-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 50;
}
.quick-modal {
  width: 100%;
  max-width: 400px;
  margin: 16px;
  background: #ffffff;
}
</style>
