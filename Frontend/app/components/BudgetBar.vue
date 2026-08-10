<template>
  <div>
    <div class="flex justify-between text-xs mb-1">
      <span style="color:#8a9099">{{ label }}</span>
      <span class="font-semibold font-mono-label tabular-nums" style="color:#16215a">
        {{ formatMoney(spent) }} / {{ formatMoney(allocated) }}
      </span>
    </div>
    <div class="progress-track h-2">
      <div class="progress-fill h-2" :style="`width:${pct}%;${over ? 'background:linear-gradient(90deg,#93000a,#ba1a1a)' : ''}`"></div>
    </div>
    <p v-if="over" class="font-mono-label text-xs mt-1" style="color:#93000a">Dépassement budgétaire</p>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  label: { type: String, default: 'Budget' },
  allocated: { type: [Number, String], default: 0 },
  spent: { type: [Number, String], default: 0 },
})

const pct = computed(() => {
  const a = Number(props.allocated) || 0
  const s = Number(props.spent) || 0
  return a > 0 ? Math.min(100, Math.round((s / a) * 100)) : 0
})
const over = computed(() => Number(props.spent) > Number(props.allocated))
const formatMoney = (v) => v ? `${(Number(v) / 1000000).toFixed(1)}M FCFA` : '0 FCFA'
</script>
