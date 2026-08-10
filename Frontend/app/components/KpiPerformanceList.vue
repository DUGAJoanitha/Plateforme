<template>
  <div>
    <div v-if="!items.length" class="text-xs" style="color:#8a9099">{{ emptyText }}</div>
    <template v-else>
      <div class="kpi-grid">
        <div v-for="item in items" :key="item.id || item.project_id" class="kpi-gauge">
          <div class="kpi-gauge-canvas">
            <Doughnut :data="chartData(item.performance)" :options="chartOptions" />
            <div class="kpi-gauge-center">
              <span class="kpi-gauge-value" :style="`color:${perfColor(item.performance)}`">{{ item.performance }}%</span>
            </div>
          </div>
          <p class="kpi-gauge-label" :title="item.name || item.project_name">{{ item.name || item.project_name }}</p>
        </div>
      </div>

      <div class="kpi-legend">
        <span class="kpi-legend-item"><i style="background:#ba1a1a" />Critique (&lt; 50%)</span>
        <span class="kpi-legend-item"><i style="background:#c9963a" />À surveiller (50-70%)</span>
        <span class="kpi-legend-item"><i style="background:#2e7d32" />Bon (&ge; 70%)</span>
      </div>
    </template>
  </div>
</template>

<script setup>
/**
 * Per-project/per-KPI performance as circular gauges instead of a linear
 * progress-bar list — same traffic-light thresholds as GaugeWidget.vue's
 * default (so a KPI reads the same "red/gold/green" language everywhere on
 * the dashboard), with a shared legend since the ring color alone doesn't
 * say what it means.
 */
import { computed } from 'vue'
import { Doughnut } from 'vue-chartjs'

const props = defineProps({
  items: { type: Array, default: () => [] },
  emptyText: { type: String, default: 'Aucune donnée disponible.' },
})

const perfColor = (p) => {
  if (p >= 70) return '#2e7d32'
  if (p >= 50) return '#c9963a'
  return '#ba1a1a'
}

const chartData = (performance) => {
  const value = Math.max(0, Math.min(100, performance || 0))
  return {
    datasets: [
      {
        data: [value, 100 - value],
        backgroundColor: [perfColor(performance), '#e7e8ea'],
        borderWidth: 0,
      },
    ],
  }
}

const chartOptions = {
  cutout: '72%',
  plugins: { legend: { display: false }, tooltip: { enabled: false } },
  maintainAspectRatio: false,
  animation: { duration: 500 },
}
</script>

<style scoped>
.kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  gap: 24px;
  justify-items: center;
}
.kpi-gauge {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}
.kpi-gauge-canvas {
  position: relative;
  width: 128px;
  height: 128px;
}
.kpi-gauge-center {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}
.kpi-gauge-value {
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 22px;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
}
.kpi-gauge-label {
  margin-top: 10px;
  font-size: 12.5px;
  font-weight: 600;
  color: #8a9099;
  max-width: 130px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.kpi-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 16px;
  margin-top: 18px;
  padding-top: 14px;
  border-top: 1px solid #e7e8ea;
}
.kpi-legend-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  font-weight: 600;
  color: #8a9099;
}
.kpi-legend-item i {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}
</style>
