import { ref, useState } from '#imports'

interface NotificationPayload {
  id: number
  type: string
  title: string
  body: string
  link: string | null
  created_at: string
}

// Module-level, not useState: a plain callback registry so a page (inbox.vue)
// can react to the exact same Reverb broadcast the bell already listens to,
// without opening a second `.private('user.{id}').listen(...)` subscription.
// One subscription, multiple consumers — keeps the bell badge and the inbox
// list from structurally diverging on what "a new notification arrived" means.
const createdListeners = new Set<(n: NotificationPayload) => void>()

export const useNotifications = () => {
  const notifications = useState<any[]>('notifications_list', () => [])
  const unreadCount = useState<number>('notifications_unread_count', () => 0)
  const subscribed = useState<boolean>('notifications_subscribed', () => false)
  const loading = ref(false)

  /**
   * Backs both the bell's small recent list (no args — top 10, every type)
   * and a page-level filtered list (inbox.vue passes `type`/`perPage`).
   */
  const refresh = async (params: { type?: string | null; perPage?: number } = {}) => {
    loading.value = true
    try {
      const query = new URLSearchParams({ per_page: String(params.perPage ?? 10) })
      if (params.type) query.set('type', params.type)

      const [listRes, countRes] = await Promise.all([
        apiFetch(`/v1/notifications?${query.toString()}`),
        apiFetch('/v1/notifications/unread-count'),
      ])
      notifications.value = listRes.data || []
      unreadCount.value = countRes.unread_count || 0
    } catch {
      notifications.value = []
      unreadCount.value = 0
    } finally {
      loading.value = false
    }
  }

  const markRead = async (id: number) => {
    await apiFetch(`/v1/notifications/${id}/read`, { method: 'POST' })
    await refresh()
  }

  const markAllRead = async () => {
    await apiFetch('/v1/notifications/read-all', { method: 'POST' })
    await refresh()
  }

  /**
   * Registers a callback fired for every notification broadcast over the
   * shared Reverb subscription below. Returns an unregister function — call
   * it on unmount so a page's callback doesn't keep firing after it's gone.
   */
  const onNotificationCreated = (callback: (n: NotificationPayload) => void) => {
    createdListeners.add(callback)
    return () => createdListeners.delete(callback)
  }

  /**
   * Live push: subscribes to the user's private Reverb channel once per
   * session (idempotent — safe to call from every page/layout mount). A new
   * notification is prepended to the bell's list, bumps the unread badge
   * instantly, surfaces a toast, and notifies any onNotificationCreated
   * listeners (e.g. inbox.vue) — no more waiting for the bell to be opened,
   * or for the next full page load, to find out about it. Falls back
   * silently to the existing REST polling-on-open behavior if Echo can't
   * connect (no reverbKey configured, or the user isn't authenticated yet).
   */
  const subscribeRealtime = (userId: number | string) => {
    if (subscribed.value || !userId) return

    const { getEcho } = useEcho()
    const echo = getEcho()
    if (!echo) return

    echo.private(`user.${userId}`).listen('.notification.created', (payload: any) => {
      const notification: NotificationPayload = {
        id: payload.id,
        type: payload.type,
        title: payload.title,
        body: payload.body,
        link: payload.link,
        created_at: payload.created_at,
      }

      notifications.value = [{ ...notification, read_at: null }, ...notifications.value]
      unreadCount.value += 1

      const { push } = useToast()
      push(payload.title, payload.body, payload.link)

      createdListeners.forEach((callback) => callback(notification))
    })

    subscribed.value = true
  }

  return { notifications, unreadCount, loading, refresh, markRead, markAllRead, subscribeRealtime, onNotificationCreated }
}
