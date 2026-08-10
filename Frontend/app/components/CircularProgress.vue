<template>
  <div class="circular-progress" :style="`width:${size}px;height:${size}px`">
    <svg :width="size" :height="size" :viewBox="`0 0 ${size} ${size}`">
      <circle
        :cx="size / 2" :cy="size / 2" :r="radius"
        fill="none" :stroke="trackColor" :stroke-width="strokeWidth"
      />
      <circle
        :cx="size / 2" :cy="size / 2" :r="radius"
        fill="none" :stroke="color" :stroke-width="strokeWidth"
        stroke-linecap="round"
        :stroke-dasharray="circumference"
        :stroke-dashoffset="offset"
        :transform="`rotate(-90 ${size / 2} ${size / 2})`"
        class="circular-progress-arc"
      />
    </svg>
    <div class="circular-progress-label">
      <span class="font-mono-label font-bold tabular-nums" :style="`font-size:${size / 4.2}px;color:${color}`">{{ Math.round(value) }}%</span>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  value: { type: Number, default: 0 },
  size: { type: Number, default: 72 },
  strokeWidth: { type: Number, default: 6 },
  color: { type: String, default: '#16215a' },
  trackColor: { type: String, default: '#e7e8ea' },
})

const radius = computed(() => (props.size - props.strokeWidth) / 2)
const circumference = computed(() => 2 * Math.PI * radius.value)
const offset = computed(() => circumference.value * (1 - Math.min(props.value, 100) / 100))
</script>

<style scoped>
.circular-progress {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.circular-progress-arc {
  transition: stroke-dashoffset 0.6s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.circular-progress-label {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}

@media (prefers-reduced-motion: reduce) {
  .circular-progress-arc { transition: none !important; }
}
</style>
