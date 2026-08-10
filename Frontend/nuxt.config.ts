// https://nuxt.com/docs/api/configuration/nuxt-config
export default defineNuxtConfig({
  compatibilityDate: '2025-07-15',
  devtools: { enabled: true },
  modules: [
    '@nuxtjs/tailwindcss',
    '@nuxtjs/google-fonts'
  ],
  googleFonts: {
    families: {
      'Hanken Grotesk': [300, 400, 500, 600, 700],
    },
    display: 'swap',
    preload: true,
  },
  css: ['~/assets/css/main.css'],
  // No marketing landing page on the web — only the mobile app has one
  // (and it's the one getting design work). The web root goes straight to
  // login, matching how a logged-out user actually needs to enter the app.
  routeRules: {
    '/': { redirect: '/login' },
  },
  runtimeConfig: {
    public: {
      apiBase: process.env.NUXT_PUBLIC_API_BASE || 'http://localhost:8000/api',
      // Laravel Reverb (WebSocket server) connection — same defaults as a
      // fresh `php artisan reverb:install`. reverbKey must match the
      // backend's REVERB_APP_KEY (config/reverb.php); it is public by design,
      // the same way a Pusher app key is public.
      reverbKey: process.env.NUXT_PUBLIC_REVERB_APP_KEY || '',
      reverbHost: process.env.NUXT_PUBLIC_REVERB_HOST || 'localhost',
      reverbPort: process.env.NUXT_PUBLIC_REVERB_PORT || '8080',
      reverbScheme: process.env.NUXT_PUBLIC_REVERB_SCHEME || 'http',
    },
  },
  app: {
    head: {
      link: [
        { rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }
      ]
    },
    pageTransition: { name: 'page', mode: 'out-in' },
  }
})
