<template>
  <div class="p-6 md:p-8 space-y-6">
    <div class="page-header">
      <div>
        <h1 class="page-title">Boîte de réception</h1>
        <p class="page-subtitle">Tout ce qui vous concerne : attributions, mentions, partages, retards et rappels</p>
      </div>
      <button v-if="unreadCount > 0" class="btn-secondary" @click="markAllReadAndReload">
        Tout marquer comme lu
      </button>
    </div>

    <!-- Tabs -->
    <div class="flex items-center gap-2 flex-wrap">
      <button
        v-for="tab in tabs"
        :key="tab.key"
        class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
        :style="activeTab === tab.key
          ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
          : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
        @click="selectTab(tab.key)"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- List -->
    <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!notifications.length" class="card text-center py-10">
      <LucideIcon name="CheckCircle" class="w-6 h-6 mb-2 mx-auto" style="color:#e7e8ea" />
      <p class="text-sm font-semibold" style="color:#16215a">Rien à signaler</p>
      <p class="text-xs mt-1" style="color:#8a9099">Aucun élément dans cet onglet.</p>
    </div>
    <div v-else class="space-y-2">
      <button
        v-for="n in notifications"
        :key="n.id"
        class="inbox-item card-sm w-full text-left flex items-start gap-3"
        :class="{ 'inbox-item--unread': !n.read_at }"
        @click="openNotification(n)"
      >
        <div class="inbox-icon flex-shrink-0" :style="`background:${typeMeta(n.type).bg};color:${typeMeta(n.type).color}`">
          <LucideIcon :name="typeMeta(n.type).icon" class="w-4 h-4" />
        </div>
        <div class="flex-1 min-w-0">
          <div class="flex items-center gap-2">
            <p class="text-sm font-semibold" style="color:#16215a">{{ n.title }}</p>
            <span v-if="!n.read_at" class="unread-dot"></span>
          </div>
          <p class="text-xs mt-0.5 line-clamp-2" style="color:#8a9099">{{ n.body }}</p>
          <p class="text-[10px] mt-1" style="color:#8a9099">{{ formatDate(n.created_at) }}</p>
        </div>
      </button>
      <!-- Plan §4.2 — bouton "Voir plus" (backend pagine déjà, page incrémentée ici). -->
      <div v-if="hasMore" class="flex justify-center pt-2">
        <button class="btn-secondary" style="padding:6px 16px;font-size:12px" :disabled="loadingMore" @click="loadMore">
          {{ loadingMore ? 'Chargement...' : 'Voir plus' }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue'

definePageMeta({ layout: 'default' })

const router = useRouter()
// Same composable/subscription as the bell (Partie 1 of the Inbox fixes) —
// no separate Echo listener here, just a callback registered on the one
// already opened in layouts/default.vue, so the two views can't structurally
// diverge on what "a new notification arrived" means.
const { markRead: markReadShared, markAllRead: markAllReadShared, onNotificationCreated } = useNotifications()

const tabs = [
  { key: null, label: 'Toute' },
  { key: 'assigned', label: 'Attribué' },
  { key: 'mentioned', label: 'Mentionné' },
  { key: 'shared', label: 'Partagé' },
  { key: 'overdue', label: 'En retard' },
  { key: 'reminder', label: 'Rappels' },
]
const activeTab = ref(null)
const notifications = ref([])
const loading = ref(true)
const loadingMore = ref(false)
// Plan §4.2 — pagination incrémentale (backend déjà paginé, per_page 50).
const page = ref(1)
const meta = reactive({ total: 0, current_page: 1, last_page: 1 })
const hasMore = computed(() => meta.current_page < meta.last_page)
// Derived straight from this page's own list — always consistent with what's
// actually displayed, no separate count to keep manually in sync.
const unreadCount = computed(() => notifications.value.filter(n => !n.read_at).length)

const typeMetaMap = {
  assigned: { icon: 'CheckSquare', color: '#16215a', bg: 'rgba(136,69,49,0.1)' },
  mentioned: { icon: 'MessageSquare', color: '#4a8fa8', bg: 'rgba(116,83,0,0.1)' },
  shared: { icon: 'Users', color: '#4a8fa8', bg: 'rgba(74, 143, 168,0.1)' },
  overdue: { icon: 'AlertTriangle', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  reminder: { icon: 'Clock', color: '#4a8fa8', bg: 'rgba(116,83,0,0.1)' },
  budget_alert: { icon: 'Wallet', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  kpi_milestone: { icon: 'BarChart3', color: '#4a8fa8', bg: 'rgba(74, 143, 168,0.1)' },
  risk_alert: { icon: 'ShieldAlert', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  activity_update: { icon: 'Activity', color: '#16215a', bg: 'rgba(136,69,49,0.1)' },
  overdue_manual: { icon: 'AlertTriangle', color: '#ba1a1a', bg: 'rgba(186,26,26,0.1)' },
  activity_completed: { icon: 'CheckCircle', color: '#2e7d32', bg: 'rgba(46,125,50,0.1)' },
  stale_activity: { icon: 'AlarmClock', color: '#4a8fa8', bg: 'rgba(74, 143, 168,0.1)' },
  // A9 — alerte poussée à partir d'une AIRecommendation CRITIQUE/ÉLEVÉE
  // nouvellement détectée (App\Console\Commands\ScanProjectPredictions).
  ai_suggestion: { icon: 'Sparkles', color: '#16215a', bg: 'rgba(136,69,49,0.1)' },
}
const typeMeta = (type) => typeMetaMap[type] || { icon: 'Bell', color: '#8a9099', bg: '#ffffff' }

const formatDate = (v) => v ? new Date(v).toLocaleString('fr-FR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''

const load = async () => {
  loading.value = true
  page.value = 1
  try {
    const params = new URLSearchParams({ per_page: '50' })
    if (activeTab.value) params.set('type', activeTab.value)
    const res = await apiFetch(`/v1/notifications?${params.toString()}`)
    notifications.value = res.data || []
    if (res.meta) Object.assign(meta, res.meta)
  } catch {
    notifications.value = []
  } finally {
    loading.value = false
  }
}

const loadMore = async () => {
  loadingMore.value = true
  try {
    const params = new URLSearchParams({ per_page: '50', page: String(page.value + 1) })
    if (activeTab.value) params.set('type', activeTab.value)
    const res = await apiFetch(`/v1/notifications?${params.toString()}`)
    notifications.value = [...notifications.value, ...(res.data || [])]
    if (res.meta) Object.assign(meta, res.meta)
  } catch {
    // Keep the current list intact on failure.
  } finally {
    loadingMore.value = false
  }
}

const selectTab = (key) => {
  activeTab.value = key
  load()
}

const openNotification = async (n) => {
  if (!n.read_at) {
    await markReadShared(n.id)
    n.read_at = new Date().toISOString()
  }
  if (n.link) router.push(n.link)
}

const markAllReadAndReload = async () => {
  await markAllReadShared()
  await load()
}

let unregisterCreatedListener = null

onMounted(() => {
  load()

  // Real-time sync (Partie 1): a new notification arrives via the shared
  // Reverb subscription (layouts/default.vue) and is prepended here only if
  // it matches the currently active tab — an unrelated type quietly stays
  // out of view until the user switches tabs, same as a manual reload would
  // already do server-side.
  unregisterCreatedListener = onNotificationCreated((n) => {
    if (activeTab.value && n.type !== activeTab.value) return
    notifications.value = [{ ...n, read_at: null }, ...notifications.value]
  })
})

onBeforeUnmount(() => {
  unregisterCreatedListener?.()
})
</script>

<style scoped>
.inbox-item {
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}
.inbox-item:hover {
  transform: translateX(3px);
}
.inbox-item--unread {
  background: rgba(74, 143, 168, 0.05);
  border-left: 3px solid #16215a;
}
.inbox-icon {
  width: 34px;
  height: 34px;
  border-radius: 9999px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.unread-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #16215a;
  flex-shrink: 0;
}
</style>
