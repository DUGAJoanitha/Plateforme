<template>
  <div class="h-full flex flex-col" style="background:#ffffff">
    <!-- Top header -->
    <header class="flex items-center justify-between px-6 py-4 glass border-b shrink-0" style="border-color:#e7e8ea">
      <div class="flex items-center gap-3">
        <h1 class="text-on-surface text-[17px] font-bold font-display tracking-tight">Assistant IA</h1>
        <div class="h-4 w-[1px]" style="background:#e7e8ea"></div>
        <select v-model="selectedProjectId" class="text-sm font-medium bg-transparent border-none outline-none" style="color:#8a9099">
          <option :value="null">Aucun projet (général)</option>
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>
    </header>

    <!-- Chat Area -->
    <div ref="chatArea" class="flex-1 overflow-y-auto p-6 md:p-8 flex flex-col gap-6" style="scroll-behavior: smooth;">
      <div v-if="!messages.length" class="text-sm text-center mt-10" style="color:#8a9099">
        Posez une question sur vos projets, budgets ou activités.
      </div>
      <div v-for="(msg, i) in messages" :key="i" :class="['flex w-full', msg.isBot ? 'justify-start' : 'justify-end']">
        <div :class="['rounded-b-xl px-5 py-3.5 max-w-[80%] md:max-w-[70%] shadow-sm leading-[1.6] text-[14.5px]', msg.isBot ? 'rounded-tr-xl' : 'rounded-tl-xl text-white']"
             :style="msg.isBot ? 'background:#ffffff;color:#16215a' : 'background:#16215a'">
          <p style="white-space: pre-wrap;">{{ msg.text }}</p>
          <!-- A10 — graphique optionnel joint par le modèle (bloc ```chart```
               détecté et retiré du texte affiché ci-dessus). -->
          <div v-if="msg.chart" class="mt-3 -mx-1" style="min-width:260px">
            <BarChartWidget
              v-if="msg.chart.type !== 'line'"
              :title="msg.chart.datasets?.[0]?.label || 'Graphique'"
              :labels="msg.chart.labels"
              :datasets="msg.chart.datasets"
            />
            <LineChartWidget
              v-else
              :title="msg.chart.datasets?.[0]?.label || 'Graphique'"
              :labels="msg.chart.labels"
              :data="msg.chart.datasets?.[0]?.data || []"
            />
          </div>
          <span class="text-[10px] mt-2 block" :style="msg.isBot ? 'color:#8a9099' : 'color:rgba(255,255,255,0.7)'">{{ msg.timestamp }}</span>
        </div>
      </div>
      <div v-if="isLoading" class="flex w-full justify-start">
        <div class="rounded-b-xl rounded-tr-xl px-5 py-3.5 shadow-sm" style="background:#ffffff;color:#8a9099">
          <AiTextLoading :texts="loadingTexts" />
        </div>
      </div>
    </div>

    <!-- Input Area -->
    <div class="p-6 pt-2 shrink-0">
      <div class="w-full relative mx-auto max-w-5xl">
        <div class="rounded-[1.25rem] shadow-sm border flex items-center p-1.5 pr-2" style="background:#ffffff;border-color:#e7e8ea">
          <input v-model="newMessage" @keyup.enter="sendMessage" type="text" placeholder="Posez une question sur vos projets..." class="flex-1 bg-transparent border-none py-3 px-4 focus:outline-none text-[14.5px] font-medium" style="color:#8a9099" :disabled="isLoading" />

          <button @click="sendMessage" :disabled="isLoading || !newMessage.trim()" class="rounded-[14px] p-3.5 flex items-center justify-center text-white shadow-md disabled:opacity-50 transition-colors" style="background:#16215a">
            <svg class="w-5 h-5 text-white ml-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"></path></svg>
          </button>
        </div>

        <div class="text-center mt-5 mb-2">
          <p class="text-[9px] font-bold uppercase tracking-[0.2em]" style="color:rgba(134,115,109,0.8)">Sécurisé par NEXOVA</p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted, nextTick } from 'vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import LineChartWidget from '~/components/widgets/LineChartWidget.vue'

definePageMeta({ layout: 'default' })

useHead({
  title: 'IA Assistant - NEXOVA'
})

const projects = ref([])
const selectedProjectId = ref(null)
const messages = ref([])
const newMessage = ref('')
const isLoading = ref(false)
const chatArea = ref(null)
const loadingTexts = ['Réflexion...', 'Analyse de votre demande...', 'Traitement...', 'Presque...']

const timestamp = () => new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })

// A10 — le modèle joint parfois un bloc ```chart``` (voir AIService::
// buildPlatformSystemPrompt) à la toute fin de sa réponse ; on l'extrait ici
// pour l'afficher comme un vrai graphique plutôt que du JSON brut dans la bulle.
const CHART_FENCE = /```chart\s*([\s\S]*?)```/

const extractChart = (text) => {
  const match = text.match(CHART_FENCE)
  if (!match) return { text, chart: null }

  try {
    const chart = JSON.parse(match[1].trim())
    if (!chart?.labels || !chart?.datasets) return { text, chart: null }
    return { text: text.replace(CHART_FENCE, '').trim(), chart }
  } catch {
    return { text, chart: null }
  }
}

const scrollToBottom = () => {
  nextTick(() => {
    if (chatArea.value) chatArea.value.scrollTop = chatArea.value.scrollHeight
  })
}

const sendMessage = async () => {
  const text = newMessage.value.trim()
  if (!text || isLoading.value) return

  // Snapshot the conversation so far (before pushing this new message) so the
  // backend can replay it to the model — without this, each message was
  // answered with no memory of what was just discussed, even though this UI
  // displays a continuous thread.
  const history = messages.value.slice(-10).map(m => ({ role: m.isBot ? 'assistant' : 'user', content: m.text }))

  messages.value.push({ isBot: false, text, timestamp: timestamp() })
  newMessage.value = ''
  isLoading.value = true
  scrollToBottom()

  try {
    const res = await apiFetch('/v1/ai/chat', {
      method: 'POST',
      body: {
        message: text,
        project_id: selectedProjectId.value,
        history,
      },
    })
    const raw = res.data?.response || 'Désolé, je n\'ai pas pu générer de réponse.'
    const { text: cleanText, chart } = extractChart(raw)
    messages.value.push({ isBot: true, text: cleanText, chart, timestamp: timestamp() })
  } catch (error) {
    messages.value.push({ isBot: true, text: 'Le service IA est temporairement indisponible.', timestamp: timestamp() })
  } finally {
    isLoading.value = false
    scrollToBottom()
  }
}

onMounted(async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
  } catch {
    projects.value = []
  }
})
</script>
