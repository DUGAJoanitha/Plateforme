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
 * Bars + line combo — Chart.js supports mixed types natively via a
 * per-dataset `type` override on top of a base 'bar' chart, so this reuses
 * vue-chartjs's <Bar> component rather than needing a separate library.
 * Two independent y-axes (y/y1) since the bar and line series are usually
 * on different scales (e.g. amounts vs a cumulative percentage).
 */
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'

const props = defineProps({
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
  labels: { type: Array, default: () => [] },
  barLabel: { type: String, required: true },
  barData: { type: Array, default: () => [] },
  barColor: { type: String, default: '#16215a' },
  barUnit: { type: String, default: '' },
  lineLabel: { type: String, required: true },
  lineData: { type: Array, default: () => [] },
  lineColor: { type: String, default: '#4a8fa8' },
  lineUnit: { type: String, default: '' },
  height: { type: Number, default: 240 },
})

const chartData = computed(() => ({
  labels: props.labels,
  datasets: [
    {
      type: 'bar',
      label: props.barLabel,
      data: props.barData,
      backgroundColor: props.barColor,
      borderRadius: 6,
      maxBarThickness: 30,
      yAxisID: 'y',
      order: 2,
    },
    {
      type: 'line',
      label: props.lineLabel,
      data: props.lineData,
      borderColor: props.lineColor,
      backgroundColor: props.lineColor,
      pointBackgroundColor: props.lineColor,
      tension: 0.35,
      yAxisID: 'y1',
      order: 1,
    },
  ],
}))

const chartOptions = computed(() => ({
  maintainAspectRatio: false,
  animation: { duration: 500 },
  plugins: {
    legend: { display: true, labels: { color: '#8a9099', boxWidth: 10, font: { size: 11 } } },
    tooltip: {
      callbacks: {
        label: (ctx) => {
          const unit = ctx.dataset.yAxisID === 'y1' ? props.lineUnit : props.barUnit
          return `${ctx.dataset.label}: ${ctx.parsed.y}${unit}`
        },
      },
    },
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: '#8a9099', font: { size: 10 } } },
    y: { position: 'left', grid: { color: '#e7e8ea' }, ticks: { color: '#8a9099', font: { size: 10 } } },
    y1: { position: 'right', grid: { display: false }, ticks: { color: '#8a9099', font: { size: 10 } } },
  },
}))
</script>

<style scoped>
.widget-card { display: flex; flex-direction: column; }
.chart-wrap { position: relative; }
</style>
