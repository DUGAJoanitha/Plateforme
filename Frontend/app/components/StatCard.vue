<template>
  <div class="card stat-card hover:shadow-card-hover transition-all duration-200">
    <div class="flex items-start justify-between mb-3">
      <div class="kpi-icon stat-icon-pulse">
        <LucideIcon :name="icon" class="w-5 h-5" style="color:#16215a" />
      </div>
      <span v-if="badge" class="badge text-xs stat-badge-pop" :class="badgeClass">{{ badge }}</span>
    </div>
    <p class="text-2xl font-medium font-display tabular-nums" style="color:#16215a">{{ displayValue }}</p>
    <p class="text-xs mt-1" style="color:#8a9099">{{ label }}</p>
  </div>
</template>

<script setup>
import { ref, watch, onMounted } from 'vue'

const props = defineProps({
  icon: { type: String, default: 'Activity' },
  value: { type: [String, Number], required: true },
  label: { type: String, required: true },
  badge: { type: [String, Number], default: null },
  badgeClass: { type: String, default: 'badge-neutral' },
})

const displayValue = ref(props.value)

// Animates the numeric portion of `value` counting up from 0 — value can be
// a plain number or a string like "68%" / "1.2M FCFA"; the non-numeric
// prefix/suffix is preserved as-is around the animated digits.
function animateValue(target) {
  const str = String(target)
  const match = str.match(/^(\D*)(-?[\d.,]+)(.*)$/)
  if (!match) {
    displayValue.value = target
    return
  }
  const [, prefix, numStr, suffix] = match
  const cleanNum = numStr.replace(/,/g, '')
  const end = parseFloat(cleanNum)
  if (Number.isNaN(end)) {
    displayValue.value = target
    return
  }
  const decimals = (cleanNum.split('.')[1] || '').length
  const duration = 900
  const startTime = performance.now()

  function step(now) {
    const progress = Math.min((now - startTime) / duration, 1)
    const eased = 1 - Math.pow(1 - progress, 3)
    const current = end * eased
    displayValue.value = `${prefix}${current.toFixed(decimals)}${suffix}`
    if (progress < 1) requestAnimationFrame(step)
    else displayValue.value = target
  }
  requestAnimationFrame(step)
}

onMounted(() => animateValue(props.value))
watch(() => props.value, (v) => animateValue(v))
</script>

<style scoped>
.stat-icon-pulse {
  animation: statIconPulse 2.2s ease-in-out infinite;
}
@keyframes statIconPulse {
  0%, 100% { transform: scale(1) rotate(0deg); }
  50% { transform: scale(1.15) rotate(-6deg); }
}

.stat-badge-pop {
  animation: statBadgePop 0.6s cubic-bezier(0.34,1.56,0.64,1) both;
  animation-delay: 0.3s;
}
@keyframes statBadgePop {
  from { opacity: 0; transform: scale(0.5); }
  to { opacity: 1; transform: scale(1); }
}

@media (prefers-reduced-motion: reduce) {
  .stat-icon-pulse, .stat-badge-pop {
    animation: none !important;
  }
}
</style>
