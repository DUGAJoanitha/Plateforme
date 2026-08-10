<template>
  <div class="ai-widget" data-purpose="ai-widget">
    <button class="ai-trigger" type="button" @click="openDrawer">
      <LucideIcon name="Sparkles" class="w-4 h-4 ai-sparkle" />
      <span>{{ label }}</span>
    </button>

    <Transition name="ai-fade">
      <div v-if="open" class="ai-drawer-backdrop" @click.self="open = false">
        <Transition name="ai-slide" appear>
          <aside class="ai-drawer card">
            <header class="ai-drawer-header">
              <div class="flex items-center gap-2">
                <div class="ai-drawer-icon">
                  <LucideIcon name="Sparkles" class="w-4 h-4" />
                </div>
                <h3 class="font-display font-semibold text-sm" style="color:#16215a">{{ label }}</h3>
              </div>
              <button class="ai-close" type="button" @click="open = false">
                <LucideIcon name="X" class="w-4 h-4" />
              </button>
            </header>

            <div ref="bodyRef" class="ai-drawer-body">
              <div v-if="!messages.length && !loading" class="ai-empty">
                <LucideIcon name="Sparkles" class="w-6 h-6 mb-2" style="color:#e7e8ea" />
                <p>Lancez une analyse IA pour ce contexte, ou posez directement votre question.</p>
              </div>
              <div v-for="(m, i) in messages" :key="i" class="flex w-full" :class="m.role === 'user' ? 'justify-end' : 'justify-start'">
                <div class="ai-bubble" :class="m.role === 'user' ? 'ai-bubble--user' : 'ai-bubble--assistant'">
                  <p style="white-space: pre-wrap">{{ m.content }}</p>
                </div>
              </div>
              <div v-if="loading" class="flex w-full justify-start">
                <div class="ai-bubble ai-bubble--assistant ai-thinking">
                  <span></span><span></span><span></span>
                  L'IA analyse...
                </div>
              </div>
            </div>

            <div class="ai-drawer-footer">
              <input
                v-model="question"
                type="text"
                class="input-field"
                :placeholder="messages.length ? 'Poser une autre question...' : 'Question (optionnel)...'"
                :disabled="loading"
                @keyup.enter="send"
              />
              <button class="btn-primary ai-send-btn" type="button" :disabled="loading" @click="send">
                {{ messages.length ? 'Envoyer' : "Analyser" }}
              </button>
            </div>
          </aside>
        </Transition>
      </div>
    </Transition>
  </div>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'

const props = defineProps({
  contextType: { type: String, required: true },
  contextId: { type: [Number, String], default: null },
  label: { type: String, default: null },
})

const defaultLabels = {
  project: 'Analyser ce projet avec l’IA',
  budget: 'Analyser cet écart budgétaire',
  kpi: 'Pourquoi ce résultat ?',
  activity: 'Comment rattraper ce retard ?',
  risk: 'Recommandation IA',
  dashboard: 'Discuter avec l’assistant IA',
  onboarding: 'Suggestion IA',
}

const label = computed(() => props.label || defaultLabels[props.contextType] || 'Analyser avec l’IA')

const open = ref(false)
const messages = ref([])
const question = ref('')
const loading = ref(false)
const bodyRef = ref(null)

const scrollToBottom = () => {
  nextTick(() => {
    if (bodyRef.value) bodyRef.value.scrollTop = bodyRef.value.scrollHeight
  })
}

const send = async () => {
  if (loading.value) return
  loading.value = true
  const askedQuestion = question.value.trim() || null
  scrollToBottom()
  try {
    const res = await apiFetch('/v1/ai/analyze', {
      method: 'POST',
      body: {
        context_type: props.contextType,
        context_id: props.contextId ?? undefined,
        user_question: askedQuestion ?? undefined,
      },
    })
    messages.value = res.data?.messages || []
    question.value = ''
  } catch (error) {
    messages.value.push({ role: 'assistant', content: "Le service IA est temporairement indisponible." })
  } finally {
    loading.value = false
    scrollToBottom()
  }
}

const openDrawer = () => {
  open.value = true
  if (!messages.value.length) send()
}
</script>

<style scoped>
.ai-trigger {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 10px 18px;
  border-radius: 9999px;
  font-size: 14px;
  font-weight: 600;
  color: #2c6b82;
  background: #eaf3f6;
  border: 1px solid #bfdde6;
  cursor: pointer;
  transition: transform 0.2s cubic-bezier(0.34,1.56,0.64,1), box-shadow 0.2s ease;
}
.ai-trigger:hover {
  transform: translateY(-1px) scale(1.03);
  box-shadow: 0 4px 14px rgba(74, 143, 168,0.25);
}
.ai-sparkle {
  animation: aiSparklePulse 2.4s ease-in-out infinite;
}
@keyframes aiSparklePulse {
  0%, 100% { transform: scale(1) rotate(0deg); }
  50% { transform: scale(1.15) rotate(12deg); }
}

.ai-drawer-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.4);
  backdrop-filter: blur(2px);
  display: flex;
  justify-content: flex-end;
  z-index: 60;
}

.ai-drawer {
  width: 100%;
  max-width: 620px;
  height: 100%;
  display: flex;
  flex-direction: column;
  border-radius: 0;
  background: #ffffff;
  box-shadow: -12px 0 40px rgba(0, 0, 0,0.25);
}

.ai-drawer-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 18px 20px;
  border-bottom: 1px solid #e7e8ea;
  flex-shrink: 0;
}
.ai-drawer-icon {
  width: 30px;
  height: 30px;
  border-radius: 9999px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #16215a, #4a8fa8);
  color: #ffffff;
}
.ai-close {
  color: #8a9099;
  background: transparent;
  border: none;
  cursor: pointer;
  padding: 4px;
  border-radius: 8px;
  transition: background 0.15s ease, color 0.15s ease;
}
.ai-close:hover { background: rgba(186,26,26,0.08); color: #ba1a1a; }

.ai-drawer-body {
  flex: 1;
  overflow-y: auto;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.ai-empty {
  margin: auto;
  text-align: center;
  max-width: 260px;
  font-size: 13px;
  color: #8a9099;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.ai-bubble {
  max-width: 96%;
  padding: 14px 16px;
  border-radius: 14px;
  font-size: 14.5px;
  line-height: 1.65;
}
.ai-bubble--assistant {
  background: #ffffff;
  color: #16215a;
  border-bottom-left-radius: 4px;
  box-shadow: 0 1px 4px rgba(0, 0, 0,0.06);
}
.ai-bubble--user {
  background: #16215a;
  color: #ffffff;
  border-bottom-right-radius: 4px;
}

.ai-thinking {
  display: flex;
  align-items: center;
  gap: 6px;
  color: #8a9099;
}
.ai-thinking span {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: #4a8fa8;
  animation: aiDotBounce 1.2s ease-in-out infinite;
}
.ai-thinking span:nth-child(2) { animation-delay: 0.15s; }
.ai-thinking span:nth-child(3) { animation-delay: 0.3s; }
@keyframes aiDotBounce {
  0%, 80%, 100% { transform: translateY(0); opacity: 0.5; }
  40% { transform: translateY(-4px); opacity: 1; }
}

.ai-drawer-footer {
  display: flex;
  gap: 8px;
  padding: 16px 20px;
  border-top: 1px solid #e7e8ea;
  flex-shrink: 0;
}
.ai-drawer-footer .input-field {
  flex: 1;
  padding-top: 9px;
  padding-bottom: 9px;
  font-size: 13px;
}
.ai-send-btn {
  padding: 8px 16px;
  font-size: 13px;
  flex-shrink: 0;
}

.ai-fade-enter-active, .ai-fade-leave-active { transition: opacity 0.2s ease; }
.ai-fade-enter-from, .ai-fade-leave-to { opacity: 0; }

.ai-slide-enter-active { transition: transform 0.32s cubic-bezier(0.34,1.56,0.64,1); }
.ai-slide-leave-active { transition: transform 0.22s ease; }
.ai-slide-enter-from, .ai-slide-leave-to { transform: translateX(100%); }

@media (prefers-reduced-motion: reduce) {
  .ai-sparkle, .ai-thinking span { animation: none !important; }
  .ai-trigger, .ai-fade-enter-active, .ai-fade-leave-active, .ai-slide-enter-active, .ai-slide-leave-active {
    transition: none !important;
  }
}
</style>
