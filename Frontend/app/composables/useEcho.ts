import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { useRuntimeConfig, useCookie } from '#imports'

/**
 * Laravel Reverb connection (Pusher-protocol WebSocket), lazily created and
 * shared across the app — a single socket, not one per component. Requires
 * an auth_token cookie (Sanctum Bearer token, same one useApi.ts attaches to
 * REST calls) since /broadcasting/auth is Sanctum-protected, not session-based.
 */
let echoInstance: Echo<'reverb'> | null = null

export const useEcho = () => {
  const config = useRuntimeConfig()
  const token = useCookie('auth_token')

  const getEcho = (): Echo<'reverb'> | null => {
    if (echoInstance) return echoInstance
    if (!token.value || !config.public.reverbKey) return null

    // laravel-echo's reverb/pusher broadcasters expect a global Pusher
    // constructor rather than an import binding.
    ;(window as any).Pusher = Pusher

    echoInstance = new Echo({
      broadcaster: 'reverb',
      key: config.public.reverbKey,
      wsHost: config.public.reverbHost,
      wsPort: Number(config.public.reverbPort),
      wssPort: Number(config.public.reverbPort),
      forceTLS: config.public.reverbScheme === 'https',
      enabledTransports: ['ws', 'wss'],
      authEndpoint: `${config.public.apiBase}/broadcasting/auth`,
      auth: {
        headers: {
          Authorization: `Bearer ${token.value}`,
        },
      },
    })

    return echoInstance
  }

  const disconnect = () => {
    echoInstance?.disconnect()
    echoInstance = null
  }

  return { getEcho, disconnect }
}
