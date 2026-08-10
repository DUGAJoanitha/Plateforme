<template>
  <div class="week-calendar card" style="padding:0">
    <div class="week-grid">
      <div v-for="day in weekDays" :key="day.key" class="week-day" :class="{ 'week-day--today': day.isToday }">
        <div class="week-day-header">
          <span class="week-day-name">{{ day.label }}</span>
          <span class="week-day-num" :class="{ 'week-day-num--today': day.isToday }">{{ day.num }}</span>
        </div>
        <div class="week-day-items">
          <span v-for="item in day.items" :key="item.id" class="calendar-chip" :class="chipClass(item)">
            {{ item.name || item.title }}
          </span>
          <p v-if="!day.items.length" class="week-day-empty">—</p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
/**
 * Week grid, sibling of MonthCalendar.vue — same item shape/date-slicing
 * convention (`end_date || due_date`), but purely presentational: the parent
 * owns the date cursor (no internal prev/next) so a single page-level
 * "Aujourd'hui" control can drive month/week/day/agenda modes uniformly.
 */
import { computed } from 'vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
  currentDate: { type: Date, required: true },
})

const weekdayLabels = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim']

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

const weekDays = computed(() => {
  const ref = props.currentDate
  const dow = (ref.getDay() + 6) % 7
  const monday = new Date(ref.getFullYear(), ref.getMonth(), ref.getDate() - dow)
  const todayKey = new Date().toISOString().slice(0, 10)

  return Array.from({ length: 7 }, (_, i) => {
    const date = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + i)
    const key = date.toISOString().slice(0, 10)
    return {
      key,
      label: weekdayLabels[i],
      num: date.getDate(),
      isToday: key === todayKey,
      items: itemsByDate.value[key] || [],
    }
  })
})
</script>

<style scoped>
.week-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 1px;
  background: #e7e8ea;
  padding: 1px;
  overflow: hidden;
  border-radius: 12px;
}

.week-day {
  background: #ffffff;
  min-height: 180px;
  padding: 8px;
}
.week-day--today { background: #ffffff; }

.week-day-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}
.week-day-name {
  font-size: 10px;
  font-weight: 600;
  text-transform: uppercase;
  color: #8a9099;
}
.week-day-num {
  font-size: 12px;
  font-weight: 600;
  color: #16215a;
  width: 20px;
  height: 20px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.week-day-num--today { background: #16215a; color: #ffffff; border-radius: 9999px; }

.week-day-items { display: flex; flex-direction: column; gap: 3px; }
.calendar-chip {
  display: block;
  font-size: 10px;
  font-weight: 600;
  padding: 2px 6px;
  border-radius: 4px;
  white-space: normal;
  word-break: break-word;
}
.calendar-chip--active { background: rgba(136,69,49,0.12); color: #16215a; }
.calendar-chip--done { background: rgba(74, 143, 168,0.12); color: #4a8fa8; }
.week-day-empty { font-size: 10px; color: #e7e8ea; }
</style>
