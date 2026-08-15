<template>
  <!-- Quill doesn't nest its toolbar inside the target element — it turns
       the target itself into .ql-container and inserts .ql-toolbar as a
       PRECEDING SIBLING of it, not a child. Every scoped `.rich-text-editor
       :deep(...)` selector below needs an ancestor that actually wraps
       both, or it silently matches nothing (which is exactly what happened
       before this wrapper existed). -->
  <div class="rich-text-editor">
    <div ref="editorEl"></div>
  </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount, watch } from 'vue'
// Static import, not the previous `await import('quill/dist/quill.snow.css')`
// inside onMounted: that dynamic CSS import raced against Quill's own JS
// initialization (which runs synchronously right after), so the toolbar
// could render before its stylesheet applied — most visible on the header
// (H1/H2/H3/Normal) dropdown, whose options briefly render at native <h1>-
// <h3> sizes with no containing box, overlapping the fields below it. A
// static top-level import is resolved at build time, before this component
// ever mounts.
import 'quill/dist/quill.snow.css'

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
.rich-text-editor {
  /* Establishes a stacking context so the toolbar's floating dropdowns
     (.ql-picker-options below) z-index reliably above this field's own
     siblings, without depending on where in the page this component
     happens to be mounted. */
  position: relative;
}
.rich-text-editor :deep(.ql-container) {
  min-height: v-bind(minHeight + 'px');
  font-size: 13.5px;
  font-family: inherit;
}
.rich-text-editor :deep(.ql-editor) {
  min-height: v-bind(minHeight + 'px');
}

/* The header (H1/H2/H3/Normal) picker's flyout — Quill's snow theme's own
   rules (e.g. `.ql-snow .ql-picker.ql-expanded .ql-picker-options`, 4
   classes deep) outrank a plain `.rich-text-editor .ql-picker-options`
   override on specificity alone, regardless of source order, so the
   properties that actually matter here (background/border/shadow/size) are
   pinned with !important — a deliberate, narrow exception for overriding a
   third-party library's built-in theme, not a habit to repeat elsewhere.
   Unstyled, this flyout floated over the field below it with no border or
   shadow to mark it as a menu rather than page content — read as
   "overlapping/broken" rather than an intentional dropdown. */
.rich-text-editor :deep(.ql-picker-options) {
  z-index: 20 !important;
  background: #ffffff !important;
  border: 1px solid #e7e8ea !important;
  border-radius: 10px !important;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.18) !important;
  padding: 6px !important;
  min-width: 160px;
}
.rich-text-editor :deep(.ql-picker-item) {
  padding: 6px 10px !important;
  border-radius: 6px;
}
/* The actual visible label ("Heading 1", "Normal"...) isn't text content of
   .ql-picker-item — it's a `content: attr(data-label)`/literal string on
   this ::before pseudo-element, with its OWN explicit font-size set by
   quill.snow.css (`[data-value="1"]::before{font-size:2em}` etc., to
   preview each heading at its real size). That's a fine idea in a full
   editor toolbar; cramped next to a form field, 2em (32px) made one item
   taller than the whole toolbar and swallowed "Budget total" beneath it.
   Setting font-size on .ql-picker-item itself (as opposed to its ::before)
   does nothing here — inheritance never gets a chance to apply when the
   child already has its own explicit value. */
.rich-text-editor :deep(.ql-picker.ql-header .ql-picker-item::before) {
  font-size: 13px !important;
}
.rich-text-editor :deep(.ql-picker-item[data-value="1"]::before) { font-weight: 700 !important; }
.rich-text-editor :deep(.ql-picker-item[data-value="2"]::before) { font-weight: 600 !important; }
.rich-text-editor :deep(.ql-picker-item[data-value="3"]::before) { font-weight: 500 !important; }
.rich-text-editor :deep(.ql-picker-item:hover) {
  background: #eef1f5;
  color: #16215a;
}
</style>
