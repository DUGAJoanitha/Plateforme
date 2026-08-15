<template>
  <div ref="rootEl">
    <label v-if="label" class="block text-xs font-semibold text-on-surface mb-1.5">{{ label }}</label>

    <!-- Mono-sélection avec recherche (Plan §3.2 — responsable d'objectif). -->
    <template v-if="single">
      <div class="relative">
        <input
          :value="open ? search : selectedName"
          class="input-field"
          :placeholder="placeholder || 'Rechercher un membre...'"
          @focus="open = true"
          @input="search = $event.target.value; open = true"
        />
        <svg v-if="!open && selectedName" class="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 cursor-pointer" fill="none" stroke="#8a9099" viewBox="0 0 24 24" @click="clearSingle">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
        <div v-if="open" class="user-select-dropdown card">
          <p v-if="!filtered.length" class="text-xs p-3" style="color:#8a9099">Aucun membre trouvé.</p>
          <button
            v-for="u in filtered"
            :key="u.id"
            type="button"
            class="w-full text-left px-3 py-2 text-xs hover:bg-brand-tinted transition-colors flex items-center gap-2"
            :class="{ 'font-semibold': isSelected(u.id) }"
            @mousedown.prevent="pickSingle(u)"
          >
            <span class="flex-1">{{ u.name }}</span>
            <span v-if="u.role" class="font-mono-label text-[10px] uppercase" style="color:#8a9099">{{ u.role }}</span>
          </button>
        </div>
      </div>
    </template>

    <!-- Multi-sélection avec recherche (Plan §1.3 — équipe projet). -->
    <template v-else>
      <div class="flex flex-wrap gap-2 mb-2">
        <span
          v-for="u in selectedUsers"
          :key="u.id"
          class="inline-flex items-center gap-1.5 text-xs px-3 py-1 rounded-full font-semibold"
          style="background:rgba(136,69,49,0.12);color:#16215a;border:1px solid rgba(136,69,49,0.4)"
        >
          {{ u.name }}
          <button type="button" class="hover:opacity-70" @click="remove(u.id)">
            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </span>
      </div>
      <div class="relative">
        <input
          v-model="search"
          class="input-field"
          :placeholder="placeholder || 'Rechercher un membre...'"
          @focus="open = true"
          @input="open = true"
        />
        <div v-if="open" class="user-select-dropdown card">
          <p v-if="!filtered.length" class="text-xs p-3" style="color:#8a9099">Aucun membre trouvé.</p>
          <button
            v-for="u in filtered"
            :key="u.id"
            type="button"
            class="w-full flex items-center gap-2 px-3 py-2 text-xs hover:bg-brand-tinted transition-colors"
            @mousedown.prevent="toggle(u.id)"
          >
            <input type="checkbox" :checked="isSelected(u.id)" class="accent-brand pointer-events-none" tabindex="-1" />
            <span class="flex-1 text-left">{{ u.name }}</span>
            <span v-if="u.role" class="font-mono-label text-[10px] uppercase" style="color:#8a9099">{{ u.role }}</span>
          </button>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'

/**
 * Plan §1.3 / §3.2 — sélection d'utilisateurs avec recherche :
 * - multi (défaut) : badges + checkboxes, v-model = array d'ids (équipe projet).
 * - single : mono-sélection avec recherche, v-model = id unique (responsable).
 * Ne change pas le contrat d'API (member_ids / owner_id restent inchangés),
 * uniquement l'UI — remplace les anciennes cases à cocher / <select>.
 */
const props = defineProps({
  users: { type: Array, default: () => [] },
  modelValue: { type: [Array, Number, String, null], default: () => [] },
  single: { type: Boolean, default: false },
  label: { type: String, default: '' },
  placeholder: { type: String, default: '' },
})

const emit = defineEmits(['update:modelValue'])

const search = ref('')
const open = ref(false)
const rootEl = ref(null)

const close = () => {
  open.value = false
  search.value = ''
}
// Only close on a click that actually lands outside this component — a bare
// document listener with no containment check was closing the dropdown on
// every click inside it too (row selection, scrollbar), including on the
// multi-select rows below before they switched to @mousedown.prevent.
const onDocumentClick = (event) => {
  if (rootEl.value && !rootEl.value.contains(event.target)) close()
}
onMounted(() => {
  document.addEventListener('click', onDocumentClick)
})
onBeforeUnmount(() => {
  document.removeEventListener('click', onDocumentClick)
})

const selectedIds = computed(() =>
  props.single
    ? (props.modelValue == null ? [] : [props.modelValue])
    : (props.modelValue || [])
)

const isSelected = (id) => selectedIds.value.includes(id)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  const list = q
    ? props.users.filter((u) => u.name.toLowerCase().includes(q))
    : props.users
  return list
})

const selectedUsers = computed(() =>
  props.users.filter((u) => selectedIds.value.includes(u.id))
)

const selectedName = computed(() => {
  const u = props.users.find((x) => x.id === props.modelValue)
  return u ? u.name : ''
})

const toggle = (id) => {
  const current = selectedIds.value
  emit('update:modelValue', current.includes(id) ? current.filter((x) => x !== id) : [...current, id])
}

const remove = (id) => emit('update:modelValue', selectedIds.value.filter((x) => x !== id))

const pickSingle = (u) => {
  emit('update:modelValue', u.id)
  search.value = ''
  open.value = false
}

const clearSingle = () => {
  emit('update:modelValue', null)
  search.value = ''
  open.value = false
}
</script>

<style scoped>
.user-select-dropdown {
  position: absolute;
  left: 0;
  right: 0;
  top: calc(100% + 4px);
  max-height: 220px;
  overflow-y: auto;
  z-index: 30;
  padding: 4px 0;
  box-shadow: 0 12px 32px rgba(0, 0, 0, 0.12);
}
</style>
