import { useState } from '#imports'

export interface PromptOptions {
  title: string
  description?: string
  placeholder?: string
  confirmLabel?: string
  cancelLabel?: string
  // 'danger' swaps the confirm button to the destructive/red style, same
  // convention as ConfirmDialog.vue's `color` option.
  color?: 'neutral' | 'danger'
  // Set true for a required, non-empty answer (e.g. "motif du blocage") —
  // the dialog blocks Confirm and shows an inline error instead of letting
  // an empty string through, mirroring the callers' own prior `if
  // (!reason.trim())` checks so that validation isn't lost in the move
  // away from window.prompt().
  required?: boolean
}

interface PromptState extends Required<Omit<PromptOptions, 'description'>> {
  open: boolean
  description: string
  value: string
  error: string
}

// Same reasoning as useConfirm.ts: the pending resolver is plain module
// state, not reactive — it never needs to be, and only ever lives between
// one prompt() call and the matching submit/cancel click.
let resolveFn: ((value: string | null) => void) | null = null

/**
 * Promise-based text prompt, replacing native prompt() app-wide — same
 * "UModal-inspired singleton" approach as useConfirm.ts (no @nuxt/ui
 * dependency in this app). Resolves the entered string, or `null` if
 * cancelled/dismissed — exactly window.prompt()'s own return contract, so
 * callers that used to check `if (reason === null) return` port over with
 * only the call site changed to `await usePrompt().prompt({...})`.
 */
export const usePrompt = () => {
  const state = useState<PromptState>('prompt_dialog', () => ({
    open: false,
    title: '',
    description: '',
    placeholder: '',
    confirmLabel: 'Confirmer',
    cancelLabel: 'Annuler',
    color: 'neutral',
    required: false,
    value: '',
    error: '',
  }))

  const prompt = (options: PromptOptions): Promise<string | null> => {
    resolveFn?.(null)

    return new Promise((resolve) => {
      resolveFn = resolve
      state.value = {
        open: true,
        title: options.title,
        description: options.description || '',
        placeholder: options.placeholder || '',
        confirmLabel: options.confirmLabel || 'Confirmer',
        cancelLabel: options.cancelLabel || 'Annuler',
        color: options.color || 'neutral',
        required: options.required ?? false,
        value: '',
        error: '',
      }
    })
  }

  const submit = () => {
    if (state.value.required && !state.value.value.trim()) {
      state.value.error = 'Ce champ est obligatoire.'
      return
    }
    state.value.open = false
    resolveFn?.(state.value.value)
    resolveFn = null
  }

  const cancel = () => {
    state.value.open = false
    resolveFn?.(null)
    resolveFn = null
  }

  return { state, prompt, submit, cancel }
}
