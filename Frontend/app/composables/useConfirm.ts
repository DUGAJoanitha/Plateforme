import { useState } from '#imports'

export interface ConfirmOptions {
  title: string
  description?: string
  confirmLabel?: string
  cancelLabel?: string
  // 'danger' swaps the confirm button to the destructive/red style — use it
  // for anything irreversible (delete, force-delete, reject).
  color?: 'neutral' | 'danger'
}

interface ConfirmState extends Required<Omit<ConfirmOptions, 'description'>> {
  open: boolean
  description: string
}

// Kept outside useState (see useToast.ts for the same reasoning around
// keeping non-serializable values off client-only reactive state) — a
// pending Promise resolver has no business being reactive, and only ever
// exists between a confirm() call and the matching respond() click, both
// always on the client.
let resolveFn: ((value: boolean) => void) | null = null

/**
 * Promise-based confirm dialog, replacing native confirm() app-wide — mirrors
 * Nuxt UI's useOverlay "Confirm Dialog" recipe (ui.nuxt.com/docs/composables/
 * use-overlay#confirm-dialog), adapted to a single global singleton instance
 * (ConfirmDialogContainer.vue, mounted once in layouts/default.vue) instead
 * of useOverlay's per-call dynamic component mount, since @nuxt/ui isn't a
 * dependency of this app.
 *
 * Usage: const confirmed = await useConfirm().confirm({ title, description })
 */
export const useConfirm = () => {
  const state = useState<ConfirmState>('confirm_dialog', () => ({
    open: false,
    title: '',
    description: '',
    confirmLabel: 'Confirmer',
    cancelLabel: 'Annuler',
    color: 'neutral',
  }))

  const confirm = (options: ConfirmOptions): Promise<boolean> => {
    // A second confirm() firing while one is already open (shouldn't happen
    // in practice — the triggering button is mid-click) resolves the first
    // as cancelled rather than leaking its Promise forever.
    resolveFn?.(false)

    return new Promise((resolve) => {
      resolveFn = resolve
      state.value = {
        open: true,
        title: options.title,
        description: options.description || '',
        confirmLabel: options.confirmLabel || 'Confirmer',
        cancelLabel: options.cancelLabel || 'Annuler',
        color: options.color || 'neutral',
      }
    })
  }

  const respond = (value: boolean) => {
    state.value.open = false
    resolveFn?.(value)
    resolveFn = null
  }

  return { state, confirm, respond }
}
