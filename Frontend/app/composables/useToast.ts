import { useState } from '#imports'

export interface ToastItem {
  id: number
  title: string
  body?: string
  link?: string
}

let counter = 0

/**
 * Minimal global toast queue — no dedicated toast library exists in this
 * app yet. Used for real-time notification pushes (see useNotifications.ts'
 * subscribeRealtime()); auto-dismisses after 6s or on manual click.
 */
export const useToast = () => {
  const toasts = useState<ToastItem[]>('toast_items', () => [])

  const push = (title: string, body?: string, link?: string) => {
    const id = ++counter
    toasts.value.push({ id, title, body, link })
    setTimeout(() => dismiss(id), 6000)
  }

  const dismiss = (id: number) => {
    toasts.value = toasts.value.filter((t) => t.id !== id)
  }

  return { toasts, push, dismiss }
}
