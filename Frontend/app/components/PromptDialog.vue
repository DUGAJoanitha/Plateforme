<template>
  <Teleport to="body">
    <Transition name="confirm-fade">
      <div v-if="state.open" class="confirm-backdrop" role="dialog" aria-modal="true" :aria-label="state.title">
        <Transition name="confirm-scale" appear @after-enter="focusInput">
          <div class="confirm-panel card" role="document">
            <h3 class="font-display confirm-title">{{ state.title }}</h3>
            <p v-if="state.description" class="confirm-description">{{ state.description }}</p>
            <input
              ref="inputRef"
              v-model="state.value"
              type="text"
              class="input-field prompt-input"
              :placeholder="state.placeholder"
              @keyup.enter="submit"
              @keyup.escape="cancel"
            />
            <p v-if="state.error" class="prompt-error">{{ state.error }}</p>
            <div class="confirm-footer">
              <button class="btn-secondary" type="button" @click="cancel">{{ state.cancelLabel }}</button>
              <button class="btn-primary" :class="{ 'confirm-btn--danger': state.color === 'danger' }" type="button" @click="submit">{{ state.confirmLabel }}</button>
            </div>
          </div>
        </Transition>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup>
import { ref, nextTick } from 'vue'

const { state, submit, cancel } = usePrompt()
const inputRef = ref(null)

const focusInput = () => nextTick(() => inputRef.value?.focus())
</script>

<style scoped>
/* Same visual family as ConfirmDialog.vue (.confirm-backdrop/.confirm-panel/
   .confirm-title/.confirm-description/.confirm-footer) — this is the same
   dialog shape with one added field, not a different design language. */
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
.prompt-input {
  margin-top: 14px;
  width: 100%;
}
.prompt-error {
  margin-top: 6px;
  font-size: 12px;
  font-weight: 500;
  color: #ba1a1a;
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
