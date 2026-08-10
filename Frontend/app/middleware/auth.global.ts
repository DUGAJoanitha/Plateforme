import { defineNuxtRouteMiddleware, useCookie, navigateTo } from '#imports'

export default defineNuxtRouteMiddleware((to, from) => {
  // Only protect routes if we are on the client side, or safely on server
  // Actually, Nuxt universal middleware runs on both.
  const token = useCookie('auth_token')

  // /onboarding is reachable with only the onboarding_only-scoped token (not
  // the full auth_token this middleware checks below) — the page itself
  // guards against a missing scoped token. '/' is never actually rendered —
  // it's redirected to /login at the routeRules level (nuxt.config.ts).
  const publicRoutes = ['/login', '/onboarding']
  
  if (!token.value && !publicRoutes.includes(to.path)) {
    // If no token and trying to access a protected route, redirect to login
    return navigateTo('/login')
  }
  
  if (token.value && publicRoutes.includes(to.path)) {
    // If token exists and trying to access login/signup, redirect to dashboard
    return navigateTo('/dashboard')
  }
})
