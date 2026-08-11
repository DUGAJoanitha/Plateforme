<template>
  <Transition name="ai-text-fade" mode="out-in">
    <span :key="currentIndex" class="ai-shimmer-text">{{ texts[currentIndex] }}</span>
  </Transition>
</template>

<script setup>
import { ref, onMounted, onUnmounted } from 'vue'

const props = defineProps({
  texts: {
    type: Array,
    default: () => ["Réflexion...", "Analyse...", "Traitement...", "Presque..."],
  },
  interval: {
    type: Number,
    default: 1500,
  },
})

const currentIndex = ref(0)
let timer = null

onMounted(() => {
  timer = setInterval(() => {
    currentIndex.value = (currentIndex.value + 1) % props.texts.length
  }, props.interval)
})

onUnmounted(() => {
  if (timer) clearInterval(timer)
})
</script>

<style scoped>
.ai-shimmer-text {
  display: inline-block;
  white-space: nowrap;
  font-weight: 700;
  font-size: 14.5px;
  background-image: linear-gradient(90deg, #16215a 0%, #b9bfd6 50%, #16215a 100%);
  background-size: 200% 100%;
  background-clip: text;
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  color: transparent;
  animation: ai-shimmer 2.5s linear infinite;
}

@keyframes ai-shimmer {
  0% {
    background-position: 200% center;
  }
  100% {
    background-position: -200% center;
  }
}

.ai-text-fade-enter-active,
.ai-text-fade-leave-active {
  transition: opacity 0.3s ease, transform 0.3s ease;
}
.ai-text-fade-enter-from {
  opacity: 0;
  transform: translateY(20px);
}
.ai-text-fade-leave-to {
  opacity: 0;
  transform: translateY(-20px);
}
</style>
