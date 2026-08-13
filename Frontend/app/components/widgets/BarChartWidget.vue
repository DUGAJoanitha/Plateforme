<template>
  <div class="card widget-card">
    <p class="font-display font-bold text-sm mb-1" style="color:#16215a">{{ title }}</p>
    <p v-if="subtitle" class="text-xs mb-2" style="color:#8a9099">{{ subtitle }}</p>
    <div class="chart-wrap" :style="`height:${height}px`">
      <p v-if="!labels.length" class="text-xs flex items-center justify-center h-full" style="color:#8a9099">
        Aucune donnée à afficher.
      </p>
      <Bar v-else :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>

<script setup>
/**
 * Single reusable bar-chart component. `datasets` takes 1 series (simple
 * distribution, e.g. risks by level) or 2+ (side-by-side comparison, e.g.
 * allocated vs spent per budget category).
 */
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'

const props = defineProps({
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
  labels: { type: Array, default: () => [] },
  // [{ label, data: number[], color: string|string[] }]
  datasets: { type: Array, required: true },
  unit: { type: String, default: '' },
  height: { type: Number, default: 220 },
  showLegend: { type: Boolean, default: false },
  // §5.3 — empile les séries (barres par dimension) plutôt que de les placer
  // côte à côte. Off par défaut: aucun graphique existant n'est affecté.
  stacked: { type: Boolean, default: false },
})

const chartData = computed(() => ({
  labels: props.labels,
  datasets: props.datasets.map((d) => ({
    label: d.label,
    data: d.data,
    backgroundColor: d.color,
    borderRadius: 6,
    maxBarThickness: 36,
    stack: props.stacked ? 'stack' : undefined,
  })),
}))

const chartOptions = computed(() => ({
  maintainAspectRatio: false,
  animation: { duration: 500 },
  plugins: {
    legend: { display: props.showLegend || props.datasets.length > 1, labels: { color: '#8a9099', boxWidth: 10, font: { size: 11 } } },
    tooltip: {
      callbacks: {
        label: (ctx) => `${ctx.dataset.label ? ctx.dataset.label + ': ' : ''}${ctx.parsed.y}${props.unit}`,
      },
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: '#8a9099', font: { size: 10 } }, stacked: props.stacked },
    y: { grid: { color: '#e7e8ea' }, ticks: { color: '#8a9099', font: { size: 10 } }, stacked: props.stacked, beginAtZero: props.stacked },
  },
}))
</script>

<style scoped>
.widget-card { display: flex; flex-direction: column; }
.chart-wrap { position: relative; }
</style>
