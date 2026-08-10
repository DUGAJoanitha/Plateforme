<template>
  <div class="card widget-card">
    <div class="flex items-center justify-between mb-1">
      <p class="font-display font-bold text-sm" style="color:#16215a">{{ title }}</p>
      <slot name="header-action" />
    </div>
    <p v-if="subtitle" class="text-xs mb-2" style="color:#8a9099">{{ subtitle }}</p>
    <div class="chart-wrap" :style="`height:${height}px`">
      <p v-if="!labels.length" class="text-xs flex items-center justify-center h-full" style="color:#8a9099">
        Pas assez de données pour tracer une courbe.
      </p>
      <Line v-else :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>

<script setup>
/**
 * Single reusable line-chart component — used for every "courbe" widget
 * across the dashboards/finance/kpis pages (KPI history, monthly trends...),
 * so there is exactly one Chart.js line implementation in the project.
 */
import { computed } from 'vue'
import { Line } from 'vue-chartjs'

const props = defineProps({
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
  labels: { type: Array, default: () => [] },
  data: { type: Array, default: () => [] },
  color: { type: String, default: '#16215a' },
  unit: { type: String, default: '' },
  height: { type: Number, default: 220 },
})

const chartData = computed(() => ({
  labels: props.labels,
  datasets: [
    {
      data: props.data,
      borderColor: props.color,
      backgroundColor: `${props.color}22`,
      pointBackgroundColor: props.color,
      fill: true,
      tension: 0.35,
      spanGaps: true,
    },
  ],
}))

const chartOptions = computed(() => ({
  maintainAspectRatio: false,
  animation: { duration: 500 },
  plugins: {
    legend: { display: false },
    tooltip: {
      callbacks: {
        label: (ctx) => `${ctx.parsed.y}${props.unit}`,
      },
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: '#8a9099', font: { size: 10 } } },
    y: { grid: { color: '#e7e8ea' }, ticks: { color: '#8a9099', font: { size: 10 } } },
  },
}))
</script>

<style scoped>
.widget-card { display: flex; flex-direction: column; }
.chart-wrap { position: relative; }
</style>
