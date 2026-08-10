<template>
  <div class="relative">
    <button class="relative transition-colors" style="color:rgba(255,255,255,0.5)" @click="toggle">
      <LucideIcon name="Bell" class="w-4 h-4" />
      <span v-if="unreadCount > 0" class="absolute -top-1.5 -right-1.5 min-w-[15px] h-[15px] px-0.5 rounded-full text-[9px] font-bold flex items-center justify-center text-white" style="background:#ba1a1a">
        {{ unreadCount > 9 ? '9+' : unreadCount }}
      </span>
    </button>

    <div v-if="open" class="absolute left-0 bottom-full mb-2 w-80 rounded-2xl shadow-xl z-50 overflow-hidden" style="background:#ffffff">
      <div class="px-4 py-3 flex items-center justify-between" style="border-bottom:1px solid #e7e8ea">
        <span class="text-xs font-semibold text-on-surface">Notifications</span>
        <button v-if="unreadCount > 0" class="text-[10px] font-semibold text-brand-mid hover:underline" @click="markAllRead">
          Tout marquer comme lu
        </button>
      </div>
      <div class="max-h-80 overflow-y-auto">
        <div v-if="loading" class="px-4 py-6 text-xs text-center" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!notifications.length" class="px-4 py-6 text-xs text-center" style="color:#8a9099">Aucune notification.</div>
        <button v-for="n in notifications" :key="n.id"
                class="w-full text-left px-4 py-3 transition-colors hover:bg-surface-container-low"
                :style="!n.read_at ? 'background:rgba(31, 182, 201,0.06)' : ''"
                @click="!n.read_at && markRead(n.id)">
          <p class="text-xs font-semibold text-on-surface">{{ n.title }}</p>
          <p class="text-[11px] mt-0.5" style="color:#8a9099">{{ n.body }}</p>
          <p class="text-[10px] mt-1" style="color:#8a9099">{{ formatDate(n.created_at) }}</p>
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'

const { notifications, unreadCount, loading, refresh, markRead, markAllRead } = useNotifications()
const open = ref(false)

const formatDate = (v) => v ? new Date(v).toLocaleString('fr-FR') : ''

const toggle = async () => {
  open.value = !open.value
  if (open.value) await refresh()
}

onMounted(refresh)
</script>
