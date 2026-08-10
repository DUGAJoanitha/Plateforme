import { useRuntimeConfig, useFetch, useCookie, navigateTo, type UseFetchOptions } from '#imports'

/**
 * Generic API Composable
 * Wraps useFetch to automatically handle:
 * - Base URL resolution (RuntimeConfig)
 * - Authorization Headers (Bearer Tokens)
 * - Error interception
 */
export const useApi = <T>(request: string, opts?: UseFetchOptions<T>) => {
  const config = useRuntimeConfig()
  const token = useCookie('auth_token')

  return useFetch<T>(request, {
    baseURL: config.public.apiBase || '',
    ...opts,
    onRequest({ options }) {
      if (token.value) {
        options.headers = {
          ...options.headers,
          Authorization: `Bearer ${token.value}`,
        }
      }
    },
    onResponseError({ response }) {
      if (response.status === 401) {
        token.value = null
        navigateTo('/login')
      }
    },
  })
}

/**
 * Plain (non-reactive) API client for use outside component setup —
 * event handlers, composables like useAuth, etc. — where useFetch/useApi
 * can't be called.
 */
export const apiFetch = <T>(request: string, opts?: Record<string, any>): Promise<T> => {
  const config = useRuntimeConfig()
  const token = useCookie('auth_token')

  return $fetch<T>(request, {
    baseURL: config.public.apiBase || '',
    ...opts,
    headers: {
      ...(opts?.headers || {}),
      ...(token.value ? { Authorization: `Bearer ${token.value}` } : {}),
    },
  }).catch((error) => {
    if (error?.response?.status === 401) {
      token.value = null
      navigateTo('/login')
    }
    throw error
  })
}
