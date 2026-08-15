<template>
  <div class="card-sm">
    <h2 class="font-semibold text-on-surface mb-4">Discussion</h2>

    <div class="flex gap-2 mb-4">
      <input v-model="draft" type="text" placeholder="Écrire un commentaire..." class="input-field flex-1 text-sm" @keyup.enter="post" />
      <button class="btn-primary" :disabled="!draft.trim() || posting" @click="post">Envoyer</button>
    </div>

    <div v-if="loading" class="text-xs" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!comments.length" class="text-xs" style="color:#8a9099">Aucun commentaire pour le moment.</div>
    <div v-else class="space-y-3 max-h-96 overflow-y-auto">
      <div v-for="c in comments" :key="c.id" class="flex items-start gap-3 p-3 rounded-xl" style="border:1px solid #e7e8ea">
        <div class="avatar-sm">{{ initials(c.author.name) }}</div>
        <div class="flex-1 min-w-0">
          <div class="flex items-center justify-between">
            <p class="text-xs font-semibold text-on-surface">{{ c.author.name }}</p>
            <button v-if="canDelete(c)" class="text-[10px] hover:underline" style="color:#ba1a1a" @click="remove(c)">Supprimer</button>
          </div>
          <p class="text-xs mt-1" style="color:#8a9099">{{ c.content }}</p>
          <p class="text-[10px] mt-1" style="color:#8a9099">{{ formatDate(c.created_at) }}</p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted, watch } from 'vue'

const props = defineProps({
  endpoint: { type: String, required: true },
})

const { currentUser } = useAuth()

const comments = ref([])
const loading = ref(true)
const draft = ref('')
const posting = ref(false)

const initials = (name) => (name || '?').split(' ').map(p => p[0]).join('').slice(0, 2).toUpperCase()
const formatDate = (v) => v ? new Date(v).toLocaleString('fr-FR') : ''
const canDelete = (c) => c.author.id === currentUser.value?.id || ['coordinator', 'super_admin'].includes(currentUser.value?.role)

const load = async () => {
  loading.value = true
  try {
    const res = await apiFetch(props.endpoint)
    comments.value = res.data || []
  } catch {
    comments.value = []
  } finally {
    loading.value = false
  }
}

const post = async () => {
  if (!draft.value.trim()) return
  posting.value = true
  try {
    await apiFetch(props.endpoint, { method: 'POST', body: { content: draft.value } })
    draft.value = ''
    await load()
  } finally {
    posting.value = false
  }
}

const remove = async (c) => {
  const confirmed = await useConfirm().confirm({
    title: 'Supprimer ce commentaire ?',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  await apiFetch(`/v1/comments/${c.id}`, { method: 'DELETE' })
  await load()
}

watch(() => props.endpoint, load)
onMounted(load)
</script>
