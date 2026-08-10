<template>
  <div class="risk-matrix">
    <div class="risk-matrix-grid">
      <div class="risk-matrix-corner">Probabilité \ Impact</div>
      <div v-for="impact in 5" :key="`col-${impact}`" class="risk-matrix-axis-label">{{ impact }}</div>

      <template v-for="probability in [5, 4, 3, 2, 1]" :key="`row-${probability}`">
        <div class="risk-matrix-axis-label risk-matrix-axis-label--row">{{ probability }}</div>
        <div
          v-for="impact in 5"
          :key="`${probability}-${impact}`"
          class="risk-matrix-cell"
          :class="cellClass(probability, impact)"
        >
          <span
            v-for="risk in risksAt(probability, impact)"
            :key="risk.id"
            class="risk-matrix-chip"
            :title="`${risk.title || risk.description} — ${risk.risk_level}`"
          >
            {{ (risk.title || risk.description || '').slice(0, 16) }}
          </span>
        </div>
      </template>
    </div>

    <div class="risk-matrix-axis-caption">
      <span>Impact →</span>
      <span class="risk-matrix-axis-caption--row">Probabilité ↑</span>
    </div>

    <div class="risk-matrix-legend">
      <span class="risk-matrix-legend-item"><span class="dot dot--low"></span> Faible</span>
      <span class="risk-matrix-legend-item"><span class="dot dot--medium"></span> Moyen</span>
      <span class="risk-matrix-legend-item"><span class="dot dot--high"></span> Élevé</span>
      <span class="risk-matrix-legend-item"><span class="dot dot--critical"></span> Critique</span>
    </div>
  </div>
</template>

<script setup>
/**
 * 5×5 probability × impact grid. Risks are grouped into cells by their own
 * (probability, impact) pair — every risk sharing a cell necessarily shares
 * the same risk_level (it's deterministic from probability × impact), so
 * the cell's color comes straight from the risks placed in it rather than
 * duplicating Risk::CRITICAL_THRESHOLD/etc. as frontend magic numbers.
 * Empty cells stay neutral.
 */
const props = defineProps({
  risks: { type: Array, default: () => [] },
})

const risksAt = (probability, impact) =>
  props.risks.filter((r) => r.probability === probability && r.impact === impact)

const levelClass = {
  LOW: 'risk-matrix-cell--low',
  MEDIUM: 'risk-matrix-cell--medium',
  HIGH: 'risk-matrix-cell--high',
  CRITICAL: 'risk-matrix-cell--critical',
}

const cellClass = (probability, impact) => {
  const occupants = risksAt(probability, impact)
  return occupants.length ? levelClass[occupants[0].risk_level] || '' : 'risk-matrix-cell--empty'
}
</script>

<style scoped>
.risk-matrix {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.risk-matrix-grid {
  display: grid;
  grid-template-columns: 120px repeat(5, 1fr);
  gap: 4px;
}

.risk-matrix-corner {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 10px;
  font-weight: 600;
  color: #8a9099;
  text-align: center;
  padding: 6px;
}

.risk-matrix-axis-label {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  font-weight: 700;
  color: #16215a;
}

.risk-matrix-axis-label--row {
  justify-content: flex-end;
  padding-right: 10px;
}

.risk-matrix-cell {
  min-height: 72px;
  border-radius: 10px;
  padding: 6px;
  display: flex;
  flex-wrap: wrap;
  align-content: flex-start;
  gap: 4px;
  border: 1px solid rgba(0, 0, 0, 0.06);
}

.risk-matrix-cell--empty { background: #ffffff; }
.risk-matrix-cell--low { background: rgba(46, 125, 50, 0.16); }
.risk-matrix-cell--medium { background: rgba(201, 150, 58, 0.22); }
.risk-matrix-cell--high { background: rgba(224, 138, 60, 0.28); }
.risk-matrix-cell--critical { background: rgba(186, 26, 26, 0.24); }

.risk-matrix-chip {
  font-size: 10px;
  font-weight: 600;
  background: rgba(255, 255, 255, 0.85);
  border-radius: 6px;
  padding: 2px 6px;
  color: #16215a;
  cursor: default;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.risk-matrix-axis-caption {
  display: flex;
  justify-content: space-between;
  font-size: 11px;
  color: #8a9099;
  padding-left: 120px;
}

.risk-matrix-legend {
  display: flex;
  gap: 16px;
  flex-wrap: wrap;
}
.risk-matrix-legend-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: #8a9099;
}
.dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }
.dot--low { background: #2e7d32; }
.dot--medium { background: #c9963a; }
.dot--high { background: #e08a3c; }
.dot--critical { background: #ba1a1a; }
</style>
