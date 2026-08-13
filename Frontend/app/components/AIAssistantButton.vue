<template>
  <div class="ai-widget" data-purpose="ai-widget">
    <button class="ai-trigger" type="button" @click="openDrawer">
      <LucideIcon name="Sparkles" class="w-4 h-4 ai-sparkle" />
      <span>{{ label }}</span>
    </button>

    <!-- UModal portals to <body> by default (the `portal` prop) precisely to
         avoid this: this component is instantiated inline inside a project
         card, and .card:hover applies a `transform` (see main.css) — any
         transformed ancestor becomes the containing block for its
         `position: fixed` descendants, which silently shrinks a full-viewport
         modal down to that card's own box the moment the cursor is still
         over it (exactly what happens right after clicking the trigger
         button inside that same card). Teleporting escapes the DOM subtree
         entirely, so no ancestor's transform can ever intercept it. -->
    <Teleport to="body">
      <Transition name="ai-fade">
        <div v-if="open" class="ai-drawer-backdrop" role="dialog" aria-modal="true" :aria-label="label" @click.self="onDismiss">
          <Transition name="ai-slide" appear @after-enter="focusClose">
            <aside ref="panelRef" class="ai-drawer card" role="document">
              <button ref="closeRef" class="ai-close" type="button" aria-label="Fermer" @click="close">
                <LucideIcon name="X" class="w-4 h-4" />
              </button>
              <header class="ai-drawer-header">
                <div class="ai-drawer-icon">
                  <LucideIcon name="Sparkles" class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <h3 class="font-display font-semibold text-sm ai-drawer-title">{{ label }}</h3>
                  <p v-if="description" class="ai-drawer-description">{{ description }}</p>
                </div>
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
    </Teleport>
  </div>
</template>

<script setup>
import { ref, computed, nextTick, onBeforeUnmount, watch } from 'vue'

const props = defineProps({
  contextType: { type: String, required: true },
  contextId: { type: [Number, String], default: null },
  label: { type: String, default: null },
  // Optional override for the header's subtitle line — falls back to
  // defaultDescriptions[contextType] below, matching how `label` already
  // falls back to defaultLabels.
  description: { type: String, default: null },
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

// UModal-style title + description pairing (see Nuxt UI's Modal docs) — a
// short subtitle under the title explaining what this specific analysis
// covers, distinct per context so the same component reads correctly
// whether it's opened from a project, a budget line, a KPI, etc.
const defaultDescriptions = {
  project: 'Analyse basée sur les activités, le budget, les KPI et les risques actuels du projet.',
  budget: "Explication de l'écart entre le montant alloué et le montant dépensé sur cette ligne.",
  kpi: 'Facteurs expliquant la performance actuelle de cet indicateur.',
  activity: 'Suggestions concrètes pour rattraper le retard sur cette activité.',
  risk: 'Recommandation pour la gestion de ce risque.',
  dashboard: "Posez une question sur l'ensemble de vos projets et indicateurs.",
  onboarding: 'Suggestion générée automatiquement pour configurer votre organisation.',
}

const label = computed(() => props.label || defaultLabels[props.contextType] || 'Analyser avec l’IA')
const description = computed(() => props.description || defaultDescriptions[props.contextType] || null)

const open = ref(false)
const messages = ref([])
const question = ref('')
const loading = ref(false)
const bodyRef = ref(null)
const panelRef = ref(null)
const closeRef = ref(null)
let triggerEl = null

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

// UModal defaults to dismissible: true — closable by clicking the overlay
// (already handled by @click.self on the backdrop) or pressing Escape.
const onKeydown = (event) => {
  if (event.key === 'Escape') close()
}

const close = () => { open.value = false }
const onDismiss = () => close()

// Reka UI's Dialog (which UModal wraps) moves focus into the panel on open
// and returns it to the trigger on close, so keyboard/screen-reader users
// never lose their place. Mirrored manually here since this component
// doesn't use that primitive: focus the close button once the open
// transition finishes, and hand focus back to whichever button opened the
// dialog once it's closed.
const focusClose = () => { closeRef.value?.focus() }

watch(open, (isOpen, wasOpen) => {
  if (isOpen) {
    document.addEventListener('keydown', onKeydown)
  } else {
    document.removeEventListener('keydown', onKeydown)
    if (wasOpen) triggerEl?.focus()
  }
})

onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))

const openDrawer = (event) => {
  triggerEl = event?.currentTarget || null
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

/* Modal (centré), pas un tiroir latéral : même famille visuelle que
   .quick-modal-backdrop (kpis.vue, projects/[id].vue) — fond assombri,
   contenu centré et borné, fermeture au clic sur le fond ou sur ✕. */
.ai-drawer-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  z-index: 60;
}

.ai-drawer {
  position: relative;
  width: 100%;
  max-width: min(90vw, 900px);
  height: min(85vh, 720px);
  max-height: 100%;
  display: flex;
  flex-direction: column;
  border-radius: 20px;
  background: #ffffff;
  box-shadow: 0 20px 60px rgba(0, 0, 0, 0.35);
  overflow: hidden;
}

/* UModal's header layout: icon + stacked title/description, close button
   absolutely positioned top-right (theme.ts: `close: 'absolute top-4
   end-4'`) so it never competes with the title block for width/wrapping. */
.ai-drawer-header {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 18px 52px 18px 20px;
  border-bottom: 1px solid #e7e8ea;
  flex-shrink: 0;
}
.ai-drawer-icon {
  width: 30px;
  height: 30px;
  flex-shrink: 0;
  border-radius: 9999px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #16215a, #4a8fa8);
  color: #ffffff;
}
.ai-drawer-title {
  color: #16215a;
}
.ai-drawer-description {
  margin-top: 2px;
  font-size: 12.5px;
  line-height: 1.5;
  color: #8a9099;
}
.ai-close {
  position: absolute;
  top: 16px;
  right: 16px;
  z-index: 1;
  color: #8a9099;
  background: transparent;
  border: none;
  cursor: pointer;
  padding: 6px;
  border-radius: 8px;
  transition: background 0.15s ease, color 0.15s ease;
}
.ai-close:hover { background: rgba(186,26,26,0.08); color: #ba1a1a; }
.ai-close:focus-visible { outline: 2px solid #4a8fa8; outline-offset: 1px; }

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

.ai-slide-enter-active { transition: transform 0.28s cubic-bezier(0.34,1.56,0.64,1), opacity 0.2s ease; }
.ai-slide-leave-active { transition: transform 0.18s ease, opacity 0.18s ease; }
.ai-slide-enter-from, .ai-slide-leave-to { transform: scale(0.95) translateY(8px); opacity: 0; }

@media (prefers-reduced-motion: reduce) {
  .ai-sparkle, .ai-thinking span { animation: none !important; }
  .ai-trigger, .ai-fade-enter-active, .ai-fade-leave-active, .ai-slide-enter-active, .ai-slide-leave-active {
    transition: none !important;
  }
}
</style>
