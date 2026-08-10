import type { Config } from 'tailwindcss'

export default {
  darkMode: 'class',
  content: [
    './components/**/*.{js,vue,ts}',
    './layouts/**/*.vue',
    './pages/**/*.vue',
    './plugins/**/*.{js,ts}',
    './app.vue',
  ],
  theme: {
    extend: {
      colors: {
        /* ── 60-30-10 — palette de référence utilisateur ──────────────
           60% Fond neutre #f1f2f5 (gris clair), 30% Marine #16215a
           (primaire/texte — un indigo plus saturé que l'ancien
           quasi-noir #0b1a2b), 10% Accent CTA #4a8fa8 (bleu-acier sourd,
           remplace le cyan #1fb6c9 trop "néon" pour un rendu pro), plus
           Ambre #c9963a (tertiaire), Vert #2e7d32 (succès), Gris moyen
           #8a9099 (texte secondaire), Gris clair #e7e8ea (bordures). */
        surface: '#ffffff',
        'surface-dim': '#dbdad6',
        'surface-bright': '#ffffff',
        'surface-container-lowest': '#ffffff',
        'surface-container-low': '#ffffff',
        'surface-container': '#e7e8ea',
        'surface-container-high': '#eae8e4',
        'surface-container-highest': '#e4e2de',
        'surface-variant': '#e4e2de',
        'on-surface': '#16215a',
        'on-surface-variant': '#8a9099',
        'inverse-surface': '#16215a',
        'inverse-on-surface': '#ffffff',
        outline: '#8a9099',
        'outline-variant': '#e7e8ea',
        'surface-tint': '#16215a',

        primary: '#16215a',
        'on-primary': '#ffffff',
        'primary-container': '#16215a',
        'on-primary-container': '#ffffff',
        'inverse-primary': '#4a8fa8',
        'primary-fixed': '#d2e6ee',
        'primary-fixed-dim': '#4a8fa8',
        'on-primary-fixed': '#16215a',
        'on-primary-fixed-variant': '#16215a',

        secondary: '#4a8fa8',
        'on-secondary': '#ffffff',
        'secondary-container': '#d2e6ee',
        'on-secondary-container': '#16215a',
        'secondary-fixed': '#d2e6ee',
        'secondary-fixed-dim': '#4a8fa8',
        'on-secondary-fixed': '#16215a',
        'on-secondary-fixed-variant': '#16215a',

        tertiary: '#c9963a',
        'on-tertiary': '#ffffff',
        'tertiary-container': '#fbeed7',
        'on-tertiary-container': '#5c4108',
        'tertiary-fixed': '#fbeed7',
        'tertiary-fixed-dim': '#c9963a',
        'on-tertiary-fixed': '#5c4108',
        'on-tertiary-fixed-variant': '#5c4108',

        success: '#2e7d32',
        'on-success': '#ffffff',
        'success-container': '#dcedc8',
        'on-success-container': '#1b4d1e',

        warning: '#c9963a',
        'on-warning': '#ffffff',
        'warning-container': '#fbeed7',
        'on-warning-container': '#5c4108',

        error: '#ba1a1a',
        'on-error': '#ffffff',
        'error-container': '#ffdad6',
        'on-error-container': '#93000a',

        background: '#f1f2f5',
        'on-background': '#16215a',

        /* ── Documented accents (explicit hex from style guide) — each is
           now a genuinely distinct hue instead of all three aliasing the
           same primary/secondary pair. */
        'accent-terracotta': '#16215a',
        'accent-sage': '#2e7d32',
        'accent-bronze': '#c9963a',
      },
      fontFamily: {
        display: ['Hanken Grotesk', 'sans-serif'],
        sans: ['Hanken Grotesk', 'sans-serif'],
      },
      fontSize: {
        'display-lg': ['48px', { lineHeight: '56px', letterSpacing: '-0.02em', fontWeight: '300' }],
        'headline-lg': ['32px', { lineHeight: '40px', letterSpacing: '-0.01em', fontWeight: '400' }],
        'headline-lg-mobile': ['28px', { lineHeight: '36px', fontWeight: '400' }],
        'headline-md': ['24px', { lineHeight: '32px', fontWeight: '500' }],
        'body-lg': ['18px', { lineHeight: '28px', fontWeight: '400' }],
        'body-md': ['16px', { lineHeight: '24px', fontWeight: '400' }],
        'label-md': ['14px', { lineHeight: '20px', fontWeight: '600', letterSpacing: '0.05em' }],
        caption: ['12px', { lineHeight: '16px', fontWeight: '400' }],
      },
      borderRadius: {
        DEFAULT: '1rem',
        sm: '0.5rem',
        md: '1.5rem',
        lg: '2rem',
        xl: '3rem',
        full: '9999px',
      },
      spacing: {
        xs: '8px',
        sm: '16px',
        md: '24px',
        lg: '40px',
        xl: '64px',
        '2xl': '80px',
        '3xl': '120px',
      },
      maxWidth: {
        container: '1200px',
      },
      boxShadow: {
        glow: '0 8px 32px rgba(22, 33, 90, 0.08)',
        'glow-hover': '0 12px 40px rgba(22, 33, 90, 0.14)',
        card: '0 8px 32px rgba(22, 33, 90, 0.08)',
        'card-hover': '0 12px 40px rgba(22, 33, 90, 0.14)',
        'focus-bronze': '0 0 0 3px rgba(74, 143, 168, 0.2)',
      },
      backdropBlur: {
        glass: '12px',
      },
      backgroundImage: {
        'brand-gradient': 'linear-gradient(135deg, #16215a 0%, #4a8fa8 100%)',
        'brand-gradient-v': 'linear-gradient(180deg, #16215a 0%, #4a8fa8 100%)',
        'brand-gradient-bar': 'linear-gradient(90deg, #16215a 0%, #4a8fa8 100%)',
      },
    }
  }
} satisfies Config
