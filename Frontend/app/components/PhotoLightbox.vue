<template>
  <Teleport to="body">
    <Transition name="lightbox-fade">
      <div
        v-if="modelValue !== null"
        class="lightbox-backdrop"
        role="dialog"
        aria-modal="true"
        :aria-label="`Photo ${current + 1} sur ${images.length}`"
        @click.self="close"
      >
        <button ref="closeRef" class="lightbox-close" type="button" aria-label="Fermer" @click="close">
          <LucideIcon name="X" class="w-5 h-5" />
        </button>

        <button
          v-if="images.length > 1"
          class="lightbox-nav lightbox-nav--prev"
          type="button"
          aria-label="Photo précédente"
          @click="prev"
        >
          <LucideIcon name="ChevronLeft" class="w-6 h-6" />
        </button>

        <div class="lightbox-stage">
          <Transition name="lightbox-slide" mode="out-in">
            <img :key="current" :src="images[current]" class="lightbox-image" :alt="`Photo ${current + 1}`" />
          </Transition>
        </div>

        <button
          v-if="images.length > 1"
          class="lightbox-nav lightbox-nav--next"
          type="button"
          aria-label="Photo suivante"
          @click="next"
        >
          <LucideIcon name="ChevronRight" class="w-6 h-6" />
        </button>

        <div v-if="images.length > 1" class="lightbox-footer">
          <button
            v-for="(img, i) in images"
            :key="i"
            class="lightbox-dot"
            :class="{ 'lightbox-dot--active': i === current }"
            type="button"
            :aria-label="`Aller à la photo ${i + 1}`"
            @click="current = i"
          />
          <span class="lightbox-counter">{{ current + 1 }} / {{ images.length }}</span>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup>
// Lightweight lightbox/carousel for viewing a set of field-submission
// photos inline instead of navigating away via target="_blank" — inspired
// by Nuxt UI's Carousel (ui.nuxt.com/docs/components/carousel: prev/next
// arrows + dots), reimplemented without the @nuxt/ui dependency (not
// installed in this app).
import { ref, watch, onMounted, onBeforeUnmount } from 'vue'

const props = defineProps({
  images: { type: Array, required: true },
  // Index of the photo to show, or null when the lightbox is closed —
  // v-model'd from the parent (e.g. `lightboxIndex`).
  modelValue: { type: Number, default: null },
})
const emit = defineEmits(['update:modelValue'])

const current = ref(props.modelValue ?? 0)
const closeRef = ref(null)

watch(() => props.modelValue, (v) => {
  if (v !== null) current.value = v
})

const close = () => emit('update:modelValue', null)
const next = () => { current.value = (current.value + 1) % props.images.length }
const prev = () => { current.value = (current.value - 1 + props.images.length) % props.images.length }

const onKeydown = (event) => {
  if (props.modelValue === null) return
  if (event.key === 'Escape') close()
  else if (event.key === 'ArrowRight') next()
  else if (event.key === 'ArrowLeft') prev()
}

onMounted(() => document.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))
</script>

<style scoped>
.lightbox-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(10, 12, 20, 0.92);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 80;
  padding: 24px;
}

.lightbox-stage {
  max-width: min(88vw, 1100px);
  max-height: 78vh;
  display: flex;
  align-items: center;
  justify-content: center;
}
.lightbox-image {
  max-width: 100%;
  max-height: 78vh;
  object-fit: contain;
  border-radius: 12px;
  box-shadow: 0 20px 60px rgba(0, 0, 0, 0.5);
}

.lightbox-close {
  position: absolute;
  top: 20px;
  right: 20px;
  color: #ffffff;
  background: rgba(255, 255, 255, 0.12);
  border: none;
  border-radius: 9999px;
  padding: 8px;
  cursor: pointer;
  transition: background 0.15s ease;
}
.lightbox-close:hover { background: rgba(255, 255, 255, 0.22); }

.lightbox-nav {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  color: #ffffff;
  background: rgba(255, 255, 255, 0.12);
  border: none;
  border-radius: 9999px;
  padding: 10px;
  cursor: pointer;
  transition: background 0.15s ease;
}
.lightbox-nav:hover { background: rgba(255, 255, 255, 0.22); }
.lightbox-nav--prev { left: 20px; }
.lightbox-nav--next { right: 20px; }

.lightbox-footer {
  position: absolute;
  bottom: 20px;
  left: 0;
  right: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
}
.lightbox-dot {
  width: 7px;
  height: 7px;
  border-radius: 9999px;
  background: rgba(255, 255, 255, 0.35);
  border: none;
  padding: 0;
  cursor: pointer;
  transition: background 0.15s ease, transform 0.15s ease;
}
.lightbox-dot--active { background: #ffffff; transform: scale(1.3); }
.lightbox-counter {
  margin-left: 10px;
  font-size: 11px;
  font-family: monospace;
  color: rgba(255, 255, 255, 0.7);
}

.lightbox-fade-enter-active, .lightbox-fade-leave-active { transition: opacity 0.2s ease; }
.lightbox-fade-enter-from, .lightbox-fade-leave-to { opacity: 0; }

.lightbox-slide-enter-active, .lightbox-slide-leave-active { transition: opacity 0.15s ease; }
.lightbox-slide-enter-from, .lightbox-slide-leave-to { opacity: 0; }

@media (prefers-reduced-motion: reduce) {
  .lightbox-fade-enter-active, .lightbox-fade-leave-active,
  .lightbox-slide-enter-active, .lightbox-slide-leave-active {
    transition: none !important;
  }
}
</style>
