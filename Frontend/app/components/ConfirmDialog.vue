<template>
  <Teleport to="body">
    <Transition name="confirm-fade">
      <!-- No @click.self-to-close here: mirrors the reference ConfirmDialog's
           :dismissible="false" — an accidental outside click must never be
           interpreted as either "confirm" or "cancel" on a prompt that's
           often guarding a destructive action. Escape still maps to Cancel
           below since that's unambiguous (same outcome as clicking Cancel). -->
      <div v-if="state.open" class="confirm-backdrop" role="alertdialog" aria-modal="true" :aria-label="state.title">
        <Transition name="confirm-scale" appear @after-enter="focusCancel">
          <div ref="panelRef" class="confirm-panel card" role="document">
            <h3 class="font-display confirm-title">{{ state.title }}</h3>
            <p v-if="state.description" class="confirm-description">{{ state.description }}</p>
            <div class="confirm-footer">
              <button ref="cancelRef" class="btn-secondary" type="button" @click="respond(false)">{{ state.cancelLabel }}</button>
              <button
                class="btn-primary"
                :class="{ 'confirm-btn--danger': state.color === 'danger' }"
                type="button"
                @click="respond(true)"
              >{{ state.confirmLabel }}</button>
            </div>
          </div>
        </Transition>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'

const { state, respond } = useConfirm()
const cancelRef = ref(null)

const focusCancel = () => { cancelRef.value?.focus() }

const onKeydown = (event) => {
  if (!state.value.open) return
  if (event.key === 'Escape') respond(false)
}

onMounted(() => document.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))
</script>

<style scoped>
.confirm-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  z-index: 70;
}

.confirm-panel {
  width: 100%;
  max-width: 420px;
  background: #ffffff;
  border-radius: 20px;
  padding: 24px;
  box-shadow: 0 20px 60px rgba(0, 0, 0, 0.35);
}

.confirm-title {
  font-weight: 600;
  font-size: 15px;
  color: #16215a;
}

.confirm-description {
  margin-top: 8px;
  font-size: 13px;
  line-height: 1.6;
  color: #8a9099;
}

.confirm-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  margin-top: 22px;
}

.confirm-btn--danger {
  background: #ba1a1a;
  border-color: #ba1a1a;
}
.confirm-btn--danger:hover {
  background: #9c1616;
}

.confirm-fade-enter-active, .confirm-fade-leave-active { transition: opacity 0.2s ease; }
.confirm-fade-enter-from, .confirm-fade-leave-to { opacity: 0; }

.confirm-scale-enter-active { transition: transform 0.28s cubic-bezier(0.34,1.56,0.64,1), opacity 0.2s ease; }
.confirm-scale-leave-active { transition: transform 0.18s ease, opacity 0.18s ease; }
.confirm-scale-enter-from, .confirm-scale-leave-to { transform: scale(0.95) translateY(8px); opacity: 0; }

@media (prefers-reduced-motion: reduce) {
  .confirm-fade-enter-active, .confirm-fade-leave-active,
  .confirm-scale-enter-active, .confirm-scale-leave-active {
    transition: none !important;
  }
}
</style>
