<template>
  <div ref="editorEl" class="rich-text-editor"></div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount, watch } from 'vue'

/**
 * Plan §3.6 — éditeur de texte enrichi encapsulant Quill, v-model compatible
 * avec les anciens textarea (même binding string). Le champ stocké reste une
 * chaîne en base (HTML) — aucune migration backend. Migration progressive :
 * les textareas sont remplacés un par un, le contenu texte brut existant
 * s'affiche sans balises (rétrocompatible).
 */
const props = defineProps({
  modelValue: { type: String, default: '' },
  placeholder: { type: String, default: '' },
  minHeight: { type: Number, default: 120 },
})

const emit = defineEmits(['update:modelValue'])

const editorEl = ref(null)
let quill = null
let updating = false

onMounted(async () => {
  const Quill = (await import('quill')).default
  await import('quill/dist/quill.snow.css')

  quill = new Quill(editorEl.value, {
    theme: 'snow',
    placeholder: props.placeholder,
    modules: {
      toolbar: [
        [{ header: [1, 2, 3, false] }],
        ['bold', 'italic', 'underline', 'strike'],
        [{ list: 'ordered' }, { list: 'bullet' }],
        ['link', 'clean'],
      ],
    },
  })

  // Initial value (plain text or stored HTML).
  quill.clipboard.dangerouslyPasteHTML(0, props.modelValue || '')
  updating = true
  quill.on('text-change', () => {
    if (updating) return
    emit('update:modelValue', quill.root.innerHTML)
  })
  updating = false

  watch(() => props.modelValue, (value) => {
    if (quill && quill.root.innerHTML !== (value || '')) {
      updating = true
      quill.clipboard.dangerouslyPasteHTML(0, value || '')
      updating = false
    }
  })
})

onBeforeUnmount(() => {
  quill = null
})
</script>

<style scoped>
.rich-text-editor :deep(.ql-container) {
  min-height: v-bind(minHeight + 'px');
  font-size: 13.5px;
  font-family: inherit;
}
.rich-text-editor :deep(.ql-editor) {
  min-height: v-bind(minHeight + 'px');
}
</style>
