<template>
  <div class="relative" data-purpose="create-menu">
    <button class="btn-primary create-btn" type="button" @click="open = !open">
      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
      </svg>
      Créer
    </button>

    <Transition name="menu">
      <div v-if="open" class="create-panel card-sm" @click.stop>
        <p class="font-mono-label text-[11px] uppercase tracking-wider px-2 mb-1" style="color:#8a9099">Projet</p>
        <button class="menu-item" type="button" @click="goCreateProject">
          <LucideIcon name="Folder" class="w-4 h-4" />
          <span>Nouveau projet</span>
        </button>
        <button class="menu-item" type="button" @click="goCreateActivity">
          <LucideIcon name="CheckSquare" class="w-4 h-4" />
          <span>Nouvelle activité</span>
          <kbd class="shortcut">⇧A</kbd>
        </button>
        <button class="menu-item menu-item--disabled" type="button" disabled title="Bientôt disponible">
          <LucideIcon name="FileText" class="w-4 h-4" />
          <span>Nouveau document</span>
          <span class="shortcut">Bientôt</span>
        </button>

        <p class="font-mono-label text-[11px] uppercase tracking-wider px-2 mt-3 mb-1" style="color:#8a9099">Personnel</p>
        <button class="menu-item" type="button" @click="openTaskForm">
          <LucideIcon name="CheckSquare" class="w-4 h-4" />
          <span>Tâche personnelle</span>
        </button>
        <button class="menu-item" type="button" @click="openNoteForm">
          <LucideIcon name="MessageSquare" class="w-4 h-4" />
          <span>Note rapide</span>
        </button>
      </div>
    </Transition>

    <!-- Quick "personal task" modal -->
    <div v-if="taskFormOpen" class="quick-modal-backdrop" @click="taskFormOpen = false">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Nouvelle tâche personnelle</h3>
        <input v-model="taskTitle" class="input-field mb-3" placeholder="Titre de la tâche" @keyup.enter="submitTask" />
        <input v-model="taskDueDate" type="date" class="input-field mb-3" :min="todayInput" />
        <p v-if="quickError" class="text-xs font-medium mb-2" style="color:#ba1a1a">{{ quickError }}</p>
        <div class="flex gap-2 justify-end">
          <button class="btn-secondary" type="button" @click="taskFormOpen = false">Annuler</button>
          <button class="btn-primary" type="button" :disabled="submitting" @click="submitTask">
            {{ submitting ? 'Création...' : 'Créer' }}
          </button>
        </div>
      </div>
    </div>

    <!-- Quick "note" modal -->
    <div v-if="noteFormOpen" class="quick-modal-backdrop" @click="noteFormOpen = false">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Note rapide</h3>
        <textarea v-model="noteContent" class="input-field mb-3" rows="4" placeholder="Écrivez votre note..."></textarea>
        <p v-if="quickError" class="text-xs font-medium mb-2" style="color:#ba1a1a">{{ quickError }}</p>
        <div class="flex gap-2 justify-end">
          <button class="btn-secondary" type="button" @click="noteFormOpen = false">Annuler</button>
          <button class="btn-primary" type="button" :disabled="submitting" @click="submitNote">
            {{ submitting ? 'Enregistrement...' : 'Enregistrer' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'

const router = useRouter()
const open = ref(false)
const taskFormOpen = ref(false)
const noteFormOpen = ref(false)
const taskTitle = ref('')
const taskDueDate = ref('')
const noteContent = ref('')
const submitting = ref(false)
const quickError = ref('')
const todayInput = new Date().toISOString().slice(0, 10)

const closeOnOutsideClick = (e) => {
  if (open.value && !e.target.closest('[data-purpose="create-menu"]')) open.value = false
}

const onKeydown = (e) => {
  const tag = document.activeElement?.tagName
  const typing = tag === 'INPUT' || tag === 'TEXTAREA' || document.activeElement?.isContentEditable
  if (!typing && e.shiftKey && e.key.toLowerCase() === 'a') {
    e.preventDefault()
    goCreateActivity()
  }
}

onMounted(() => {
  document.addEventListener('click', closeOnOutsideClick)
  document.addEventListener('keydown', onKeydown)
})
onBeforeUnmount(() => {
  document.removeEventListener('click', closeOnOutsideClick)
  document.removeEventListener('keydown', onKeydown)
})

const goCreateProject = () => {
  open.value = false
  router.push('/projects?create=1')
}

const goCreateActivity = () => {
  open.value = false
  // No single project is implied by a global menu click — activity creation
  // now lives in the project page's Objectifs & Activités tab, so send the
  // user to pick a project first rather than through the retired /activities page.
  router.push('/projects')
}

const openTaskForm = () => {
  open.value = false
  quickError.value = ''
  taskTitle.value = ''
  taskDueDate.value = ''
  taskFormOpen.value = true
}

const openNoteForm = () => {
  open.value = false
  quickError.value = ''
  noteContent.value = ''
  noteFormOpen.value = true
}

const submitTask = async () => {
  if (!taskTitle.value.trim()) {
    quickError.value = 'Le titre est requis.'
    return
  }
  submitting.value = true
  quickError.value = ''
  try {
    await apiFetch('/v1/personal-tasks', {
      method: 'POST',
      body: { title: taskTitle.value, due_date: taskDueDate.value || undefined },
    })
    taskFormOpen.value = false
  } catch (error) {
    quickError.value = error?.data?.message || 'Impossible de créer la tâche.'
  } finally {
    submitting.value = false
  }
}

const submitNote = async () => {
  if (!noteContent.value.trim()) {
    quickError.value = 'La note ne peut pas être vide.'
    return
  }
  submitting.value = true
  quickError.value = ''
  try {
    await apiFetch('/v1/notes', { method: 'POST', body: { content: noteContent.value } })
    noteFormOpen.value = false
  } catch (error) {
    quickError.value = error?.data?.message || "Impossible d'enregistrer la note."
  } finally {
    submitting.value = false
  }
}
</script>

<style scoped>
.create-btn { padding: 8px 18px; font-size: 13px; }

.create-panel {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  width: 240px;
  z-index: 40;
  padding: 8px;
}

.menu-item {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 8px 10px;
  border-radius: 10px;
  font-size: 13px;
  font-weight: 500;
  color: #16215a;
  background: transparent;
  border: none;
  text-align: left;
  cursor: pointer;
  transition: background 0.15s ease, transform 0.15s ease;
}
.menu-item:hover {
  background: rgba(74, 143, 168, 0.08);
  transform: translateX(3px);
}
.menu-item--disabled {
  color: #8a9099;
  cursor: not-allowed;
}
.menu-item--disabled:hover {
  background: transparent;
  transform: none;
}
.shortcut {
  margin-left: auto;
  font-size: 10px;
  font-family: ui-monospace, monospace;
  color: #8a9099;
  background: #e7e8ea;
  padding: 2px 6px;
  border-radius: 5px;
}

.menu-enter-active, .menu-leave-active {
  transition: opacity 0.18s ease, transform 0.18s cubic-bezier(0.34,1.56,0.64,1);
}
.menu-enter-from, .menu-leave-to {
  opacity: 0;
  transform: translateY(-8px) scale(0.96);
}

.quick-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 50;
}
.quick-modal {
  width: 100%;
  max-width: 400px;
  margin: 16px;
  background: #ffffff;
}

@media (prefers-reduced-motion: reduce) {
  .menu-enter-active, .menu-leave-active, .menu-item { transition: none !important; }
}
</style>
