<template>
  <div>
    <label class="block text-xs font-semibold text-on-surface mb-1.5">{{ field.label }}</label>

    <input
      v-if="field.type === 'text'"
      :value="modelValue"
      class="input-field"
      :placeholder="field.label"
      @input="emit('update:modelValue', $event.target.value)"
    />

    <input
      v-else-if="field.type === 'number'"
      type="number"
      :value="modelValue"
      class="input-field"
      :placeholder="field.label"
      @input="emit('update:modelValue', $event.target.value === '' ? null : Number($event.target.value))"
    />

    <select
      v-else-if="field.type === 'select'"
      :value="modelValue"
      class="input-field"
      @change="emit('update:modelValue', $event.target.value)"
    >
      <option value="" disabled>Choisir...</option>
      <option v-for="option in field.options || []" :key="option" :value="option">{{ option }}</option>
    </select>

    <input
      v-else-if="field.type === 'date'"
      type="date"
      :value="modelValue"
      class="input-field"
      @input="emit('update:modelValue', $event.target.value)"
    />

    <div v-else-if="field.type === 'boolean'" class="flex items-center gap-2 pt-1">
      <input
        type="checkbox"
        :id="`dff-${field.name}`"
        :checked="!!modelValue"
        @change="emit('update:modelValue', $event.target.checked)"
      />
      <label :for="`dff-${field.name}`" class="text-xs" style="color:#8a9099">{{ field.label }}</label>
    </div>

    <p v-else class="text-xs" style="color:#ba1a1a">Type de champ non supporté : {{ field.type }}</p>
  </div>
</template>

<script setup>
/**
 * Renders one field from a schema_json-style definition
 * ({ name, type, label, options? }) — same convention already used for
 * FieldForm.schema_json (field-collection module) and mirrored from the
 * Flutter field-form renderer's type list (text/number/select/boolean/date),
 * so a schema written once reads the same way on web and mobile.
 */
defineProps({
  field: { type: Object, required: true },
  modelValue: { type: [String, Number, Boolean, null], default: null },
})

const emit = defineEmits(['update:modelValue'])
</script>
