import { defineVitestConfig } from '@nuxt/test-utils/config'

export default defineVitestConfig({
  test: {
    environment: 'nuxt',
    // tests/e2e/**/*.spec.ts are Playwright specs (run via `npx playwright
    // test`, see playwright.config.ts) — vitest's default glob would
    // otherwise also try to execute them itself and fail on the
    // `@playwright/test` import.
    exclude: ['tests/e2e/**', 'node_modules/**'],
  }
})
