import { useCookie, useRuntimeConfig, useState } from '#imports'

/**
 * Auth composable: login (with 2FA challenge support), OTP verification,
 * logout and the current user's profile. Mirrors mobile/lib/core/services/auth_service.dart.
 */
export const useAuth = () => {
  const config = useRuntimeConfig()
  const baseURL = config.public.apiBase || ''

  // Final access token, used by every authenticated request.
  const token = useCookie('auth_token', { sameSite: 'lax' })
  // Short-lived token issued between password check and OTP verification.
  const tempToken = useCookie('auth_temp_token', { sameSite: 'lax', maxAge: 60 * 10 })
  // Adaptive 2FA: set once "remember this device" is checked at OTP
  // verification (see TrustedDeviceService server-side) — sent back on every
  // subsequent login so a recognized device skips the OTP step for 30 days.
  const deviceToken = useCookie('device_token', { sameSite: 'lax', maxAge: 60 * 60 * 24 * 30 })
  const currentUser = useState<any>('auth_user', () => null)

  const login = async (email: string, password: string) => {
    const res: any = await $fetch('/v1/auth/login', {
      baseURL,
      method: 'POST',
      body: { email, password, device_token: deviceToken.value || undefined },
    })

    // Three gates can pre-empt a full login — a temporary password still in
    // use, a super_admin whose organisation hasn't finished onboarding, or
    // 2FA — each hands back a narrowly-scoped token instead of the full one.
    if (res.must_change_password) {
      tempToken.value = res.access_token
      currentUser.value = res.user
      return { status: 'must_change_password' as const }
    }
    if (res.requires_onboarding) {
      tempToken.value = res.access_token
      currentUser.value = res.user
      return { status: 'requires_onboarding' as const }
    }
    if (res.requires_2fa) {
      tempToken.value = res.temp_token
      return { status: 'requires_2fa' as const }
    }

    token.value = res.access_token
    currentUser.value = res.user
    return { status: 'ok' as const }
  }

  /** Exchanges the password_change_only-scoped token for a full one. */
  const changeTemporaryPassword = async (currentPassword: string, newPassword: string) => {
    const res: any = await $fetch('/v1/auth/change-password', {
      baseURL,
      method: 'POST',
      headers: { Authorization: `Bearer ${tempToken.value}` },
      body: {
        current_password: currentPassword,
        password: newPassword,
        password_confirmation: newPassword,
      },
    })

    token.value = res.access_token
    tempToken.value = null
    currentUser.value = res.user
  }

  /** Sector options + pending status, fetched with the onboarding_only-scoped token. */
  const getOnboardingStatus = async () => {
    const res: any = await $fetch('/v1/onboarding/status', {
      baseURL,
      headers: { Authorization: `Bearer ${tempToken.value}` },
    })
    return res.data
  }

  /** Exchanges the onboarding_only-scoped token for a full one. */
  const completeOnboarding = async (payload: { sector: string; sector_description?: string; project_description?: string }) => {
    const res: any = await $fetch('/v1/onboarding/complete', {
      baseURL,
      method: 'POST',
      headers: { Authorization: `Bearer ${tempToken.value}` },
      body: payload,
    })

    token.value = res.access_token
    tempToken.value = null
    currentUser.value = res.user
  }

  const verifyOtp = async (code: string, rememberDevice = false) => {
    const res: any = await $fetch('/v1/auth/2fa/verify', {
      baseURL,
      method: 'POST',
      headers: { Authorization: `Bearer ${tempToken.value}` },
      body: { code, remember_device: rememberDevice },
    })

    token.value = res.access_token
    tempToken.value = null
    currentUser.value = res.user
    if (res.device_token) {
      deviceToken.value = res.device_token
    }
  }

  const resendOtp = async () => {
    await $fetch('/v1/auth/2fa/resend', {
      baseURL,
      method: 'POST',
      headers: { Authorization: `Bearer ${tempToken.value}` },
    })
  }

  const me = async () => {
    const res: any = await $fetch('/v1/auth/me', {
      baseURL,
      headers: { Authorization: `Bearer ${token.value}` },
    })
    currentUser.value = res.data
    return res.data
  }

  const logout = async () => {
    try {
      await $fetch('/v1/auth/logout', {
        baseURL,
        method: 'POST',
        headers: { Authorization: `Bearer ${token.value}` },
      })
    } catch {
      // Even if the network call fails, still clear local session state below.
    }
    token.value = null
    tempToken.value = null
    currentUser.value = null
  }

  return { token, tempToken, deviceToken, currentUser, login, verifyOtp, resendOtp, changeTemporaryPassword, getOnboardingStatus, completeOnboarding, me, logout }
}
