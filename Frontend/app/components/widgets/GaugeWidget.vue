<template>
  <div class="card widget-card">
    <p class="font-display font-bold text-sm mb-1" style="color:#16215a">{{ title }}</p>
    <p v-if="subtitle" class="text-xs mb-2" style="color:#8a9099">{{ subtitle }}</p>
    <div class="gauge-wrap">
      <Doughnut :data="chartData" :options="chartOptions" />
      <div class="gauge-center">
        <span class="gauge-value" :style="`color:${color}`">{{ displayValue }}</span>
        <span class="gauge-unit">{{ unit }}</span>
      </div>
    </div>
  </div>
</template>

<script setup>
/**
 * Half-donut gauge (Chart.js has no native gauge type) — a Doughnut chart
 * clipped to a half-circle via circumference/rotation, with the numeric
 * value overlaid as HTML rather than a canvas plugin, so it stays crisp and
 * theme-consistent (font-display, tabular-nums) with the rest of the app.
 */
import { computed } from 'vue'
import { Doughnut } from 'vue-chartjs'

const props = defineProps({
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
  value: { type: Number, required: true },
  max: { type: Number, default: 100 },
  unit: { type: String, default: '%' },
  decimals: { type: Number, default: 0 },
  // Ascending list of { upTo, color }; the first bucket whose `upTo` is >=
  // the value wins. Last entry should use Infinity to catch everything above.
  thresholds: {
    type: Array,
    default: () => [
      { upTo: 50, color: '#ba1a1a' },
      { upTo: 70, color: '#c9963a' },
      { upTo: Infinity, color: '#2e7d32' },
    ],
  },
})

const clampedValue = computed(() => Math.max(0, Math.min(props.value, props.max)))
const displayValue = computed(() => props.value.toFixed(props.decimals))

const color = computed(() => {
  const bucket = props.thresholds.find((t) => props.value <= t.upTo)
  return bucket ? bucket.color : props.thresholds[props.thresholds.length - 1].color
})

const chartData = computed(() => ({
  datasets: [
    {
      data: [clampedValue.value, props.max - clampedValue.value],
      backgroundColor: [color.value, '#e7e8ea'],
      borderWidth: 0,
    },
  ],
}))

const chartOptions = {
  circumference: 180,
  rotation: 270,
  cutout: '75%',
  plugins: { legend: { display: false }, tooltip: { enabled: false } },
  maintainAspectRatio: false,
  animation: { duration: 600 },
}
</script>

<style scoped>
.widget-card { display: flex; flex-direction: column; }
.gauge-wrap {
  position: relative;
  height: 140px;
  margin-top: auto;
}
.gauge-center {
  position: absolute;
  inset: 0;
  top: 40%;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}
.gauge-value {
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 1.75rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  line-height: 1;
}
.gauge-unit {
  font-size: 11px;
  color: #8a9099;
  margin-top: 2px;
}
</style>
