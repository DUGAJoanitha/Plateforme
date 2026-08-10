<template>
  <div class="bg-surface-container h-screen w-screen overflow-hidden flex items-center justify-center p-4 font-display">
    <!-- BEGIN: Main Login Container -->
    <main class="login-card w-full max-w-[960px] h-full max-h-[600px] rounded-[2rem] shadow-xl overflow-hidden flex flex-col md:flex-row" data-purpose="login-card">

      <!-- BEGIN: Left Column (Brand / Illustration) -->
      <section class="hero-panel flex-1 relative overflow-hidden hidden md:flex flex-col justify-center px-12" data-purpose="visual-section">
        <!-- Decorative shapes -->
        <div class="dot-grid" aria-hidden="true"></div>
        <div class="blob blob-1" aria-hidden="true"></div>
        <div class="blob blob-2" aria-hidden="true"></div>
        <div class="blob blob-3" aria-hidden="true"></div>
        <div class="ring-shape" aria-hidden="true"></div>

        <div class="relative z-10 entrance-fade" style="animation-delay:0.1s">
          <h1 class="text-white text-4xl md:text-[42px] font-bold leading-tight mb-4" style="text-wrap: balance;">
            Pilotez l'impact.<br />Partout, simplement.
          </h1>
          <p class="text-white/75 text-sm max-w-xs leading-relaxed">
            Suivi de terrain, KPIs, budgets et activités réunis dans une seule plateforme pensée pour les organisations à impact.
          </p>
        </div>
      </section>
      <!-- END: Left Column -->

      <!-- BEGIN: Right Column (Form) -->
      <section class="flex-1 bg-surface-container-lowest flex flex-col justify-center px-8 md:px-14 py-10" data-purpose="form-section">
        <div class="w-full max-w-[360px] mx-auto">
          <!-- Brand -->
          <div class="flex flex-col items-center mb-6 entrance-fade" data-purpose="brand-logo">
            <div class="w-14 h-14 mb-3">
              <img src="/logo.jpg" alt="NEXOVA" class="w-full h-full shadow-glow rounded-2xl" />
            </div>
            <span class="font-display font-bold text-on-surface text-sm tracking-tight">NEXOVA</span>
          </div>

          <Transition name="step" mode="out-in">
          <div :key="step">
          <!-- ── Step 1: Credentials ─────────────────────────────── -->
          <template v-if="step === 'credentials'">
            <h2 class="text-lg font-bold text-on-surface text-center mb-6">Bon retour parmi nous</h2>

            <form class="space-y-4 entrance-fade" style="animation-delay:0.08s" data-purpose="login-form" @submit.prevent="submitCredentials">
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5" for="email">Adresse e-mail</label>
                <div class="relative">
                  <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-on-surface-variant">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                      <path d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"></path>
                    </svg>
                  </span>
                  <input v-model="email" class="input-field pl-10" id="email" name="email" placeholder="Entrez votre adresse e-mail" required type="email" autocomplete="username" />
                </div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5" for="password">Mot de passe</label>
                <div class="relative">
                  <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-on-surface-variant">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                      <path d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"></path>
                    </svg>
                  </span>
                  <input v-model="password" class="input-field pl-10" id="password" name="password" placeholder="Entrez votre mot de passe" required type="password" autocomplete="current-password" />
                </div>
              </div>

              <p v-if="errorMessage" class="text-xs font-medium" style="color:#ba1a1a">{{ errorMessage }}</p>

              <div class="flex items-center justify-between text-xs">
                <label class="flex items-center gap-2 cursor-pointer" style="color:#8a9099">
                  <input type="checkbox" class="w-4 h-4 rounded" style="accent-color:#0b1a2b" />
                  Se souvenir de moi
                </label>
                <a href="#" class="font-semibold text-brand-mid hover:underline">Mot de passe oublié ?</a>
              </div>

              <button class="btn-primary w-full justify-center" type="submit" :disabled="loading">
                {{ loading ? 'Connexion...' : 'Se connecter' }}
              </button>
            </form>

            <div class="mt-5" data-purpose="social-login">
              <div class="relative flex items-center justify-center mb-4">
                <div class="border-t border-outline-variant w-full absolute"></div>
                <span class="bg-surface-container-lowest px-4 text-[10px] font-medium text-on-surface-variant relative z-10 uppercase tracking-wider">ou</span>
              </div>
              <button class="w-full h-10 flex items-center justify-center gap-2 border border-outline-variant rounded-xl hover:bg-surface-container-low transition-colors text-xs font-semibold text-on-surface">
                <svg class="w-4 h-4" viewBox="0 0 48 48" aria-hidden="true">
                  <path fill="#FFC107" d="M43.611,20.083H42V20H24v8h11.303c-1.649,4.657-6.08,8-11.303,8c-6.627,0-12-5.373-12-12c0-6.627,5.373-12,12-12c3.059,0,5.842,1.154,7.961,3.039l5.657-5.657C34.046,6.053,29.268,4,24,4C12.955,4,4,12.955,4,24c0,11.045,8.955,20,20,20c11.045,0,20-8.955,20-20C44,22.659,43.862,21.35,43.611,20.083z"/>
                  <path fill="#FF3D00" d="M6.306,14.691l6.571,4.819C14.655,15.108,18.961,12,24,12c3.059,0,5.842,1.154,7.961,3.039l5.657-5.657C34.046,6.053,29.268,4,24,4C16.318,4,9.656,8.337,6.306,14.691z"/>
                  <path fill="#4CAF50" d="M24,44c5.166,0,9.86-1.977,13.409-5.192l-6.19-5.238C29.211,35.091,26.715,36,24,36c-5.202,0-9.619-3.317-11.283-7.946l-6.522,5.025C9.505,39.556,16.227,44,24,44z"/>
                  <path fill="#1976D2" d="M43.611,20.083H42V20H24v8h11.303c-0.792,2.237-2.231,4.166-4.087,5.571c0.001-0.001,0.002-0.001,0.003-0.002l6.19,5.238C36.971,39.205,44,34,44,24C44,22.659,43.862,21.35,43.611,20.083z"/>
                </svg>
                Se connecter avec Google
              </button>
            </div>
          </template>

          <!-- ── Step 2: forced password change (temporary password) ── -->
          <template v-else-if="step === 'change_password'">
            <h2 class="text-lg font-bold text-on-surface text-center mb-2">Choisissez un nouveau mot de passe</h2>
            <p class="text-xs text-center text-on-surface-variant mb-6">
              Votre mot de passe actuel est temporaire — définissez-en un nouveau pour continuer.
            </p>

            <form class="space-y-4 entrance-fade" style="animation-delay:0.08s" @submit.prevent="submitPasswordChange">
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5" for="new-password">Nouveau mot de passe</label>
                <input v-model="newPassword" class="input-field" id="new-password" type="password" placeholder="8 caractères min., majuscule, chiffre, caractère spécial" required autocomplete="new-password" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5" for="new-password-confirm">Confirmez le mot de passe</label>
                <input v-model="newPasswordConfirm" class="input-field" id="new-password-confirm" type="password" required autocomplete="new-password" />
              </div>

              <p v-if="errorMessage" class="text-xs font-medium" style="color:#ba1a1a">{{ errorMessage }}</p>

              <button class="btn-primary w-full justify-center" type="submit" :disabled="loading">
                {{ loading ? 'Enregistrement...' : 'Valider et continuer' }}
              </button>
            </form>
          </template>

          <!-- ── Step 3: OTP (2FA) ───────────────────────────────── -->
          <template v-else>
            <h2 class="text-lg font-bold text-on-surface text-center mb-2">Vérification en deux étapes</h2>
            <p class="text-xs text-center text-on-surface-variant mb-6">
              Un code à 6 chiffres a été envoyé à<br /><span class="font-semibold text-on-surface">{{ email }}</span>
            </p>

            <form class="space-y-4 entrance-fade" style="animation-delay:0.08s" @submit.prevent="submitOtp">
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5" for="otp">Code de vérification</label>
                <input v-model="otp" class="input-field text-center tracking-[0.5em] font-semibold" id="otp" maxlength="6" inputmode="numeric" placeholder="000000" required autocomplete="one-time-code" />
              </div>

              <label class="flex items-center gap-2 text-xs text-on-surface-variant">
                <input v-model="rememberDevice" type="checkbox" class="rounded" />
                Se souvenir de cet appareil pendant 30 jours
              </label>

              <p v-if="errorMessage" class="text-xs font-medium" style="color:#ba1a1a">{{ errorMessage }}</p>
              <p v-if="resendMessage" class="text-xs font-medium text-brand-mid">{{ resendMessage }}</p>

              <button class="btn-primary w-full justify-center" type="submit" :disabled="loading">
                {{ loading ? 'Vérification...' : 'Vérifier' }}
              </button>

              <div class="flex items-center justify-between text-xs">
                <button type="button" class="font-semibold text-brand-mid hover:underline" @click="backToCredentials">
                  ← Retour
                </button>
                <button type="button" class="font-semibold text-brand-mid hover:underline" @click="resend" :disabled="resending">
                  {{ resending ? 'Envoi...' : 'Renvoyer le code' }}
                </button>
              </div>
            </form>
          </template>
          </div>
          </Transition>
        </div>
      </section>
      <!-- END: Right Column -->
    </main>
    <!-- END: Main Login Container -->
  </div>
</template>

<script setup>
import { ref } from 'vue'

definePageMeta({ layout: false })

const router = useRouter()
const { login, verifyOtp, resendOtp, changeTemporaryPassword } = useAuth()

const step = ref('credentials')
const email = ref('')
const password = ref('')
const otp = ref('')
const rememberDevice = ref(false)
const newPassword = ref('')
const newPasswordConfirm = ref('')
const loading = ref(false)
const resending = ref(false)
const errorMessage = ref('')
const resendMessage = ref('')

const submitCredentials = async () => {
  errorMessage.value = ''
  loading.value = true
  try {
    const result = await login(email.value, password.value)
    if (result.status === 'must_change_password') {
      step.value = 'change_password'
    } else if (result.status === 'requires_onboarding') {
      router.push('/onboarding')
    } else if (result.status === 'requires_2fa') {
      step.value = 'otp'
    } else {
      router.push('/dashboard')
    }
  } catch (error) {
    errorMessage.value = error?.data?.message || error?.data?.errors?.email?.[0] || 'Identifiants incorrects.'
  } finally {
    loading.value = false
  }
}

const submitPasswordChange = async () => {
  errorMessage.value = ''
  if (newPassword.value !== newPasswordConfirm.value) {
    errorMessage.value = 'Les mots de passe ne correspondent pas.'
    return
  }
  loading.value = true
  try {
    await changeTemporaryPassword(password.value, newPassword.value)
    router.push('/dashboard')
  } catch (error) {
    errorMessage.value = error?.data?.message
      || error?.data?.errors?.password?.[0]
      || error?.data?.errors?.current_password?.[0]
      || 'Impossible de changer le mot de passe.'
  } finally {
    loading.value = false
  }
}

const submitOtp = async () => {
  errorMessage.value = ''
  loading.value = true
  try {
    await verifyOtp(otp.value, rememberDevice.value)
    router.push('/dashboard')
  } catch (error) {
    errorMessage.value = error?.data?.error || 'Code invalide ou expiré.'
  } finally {
    loading.value = false
  }
}

const resend = async () => {
  resendMessage.value = ''
  resending.value = true
  try {
    await resendOtp()
    resendMessage.value = 'Un nouveau code a été envoyé.'
  } catch {
    errorMessage.value = "Impossible d'envoyer un nouveau code."
  } finally {
    resending.value = false
  }
}

const backToCredentials = () => {
  step.value = 'credentials'
  otp.value = ''
  errorMessage.value = ''
  resendMessage.value = ''
}
</script>

<style scoped>
.login-card {
  animation: cardPopIn 0.8s cubic-bezier(0.34,1.56,0.64,1) both;
}

.entrance-fade {
  animation: fadeSlideUp 0.7s cubic-bezier(0.34,1.56,0.64,1) both;
}

@keyframes cardPopIn {
  from { opacity: 0; transform: translateY(50px) scale(0.88); }
  to   { opacity: 1; transform: translateY(0) scale(1); }
}

/* Step switch (credentials <-> OTP) */
.step-enter-active,
.step-leave-active {
  transition: opacity 0.35s ease, transform 0.35s cubic-bezier(0.34,1.56,0.64,1);
}
.step-enter-from {
  opacity: 0;
  transform: translateX(40px) scale(0.96);
}
.step-leave-to {
  opacity: 0;
  transform: translateX(-40px) scale(0.96);
}

@media (prefers-reduced-motion: reduce) {
  .login-card, .entrance-fade, .blob, .ring-shape,
  .step-enter-active, .step-leave-active {
    animation: none !important;
    transition: none !important;
  }
}

.hero-panel {
  background: linear-gradient(160deg, #0b1a2b 0%, #0b1a2b 100%);
}

.dot-grid {
  position: absolute;
  inset: 0;
  background-image: radial-gradient(rgba(255,255,255,0.25) 1.5px, transparent 1.5px);
  background-size: 16px 16px;
  -webkit-mask-image: radial-gradient(circle at 20% 25%, black 0%, transparent 45%);
  mask-image: radial-gradient(circle at 20% 25%, black 0%, transparent 45%);
  pointer-events: none;
}

.blob {
  position: absolute;
  border-radius: 9999px;
  pointer-events: none;
}

.blob-1 {
  width: 90px;
  height: 90px;
  top: 8%;
  left: 55%;
  background: rgba(255,255,255,0.16);
  animation: blobFloat 4.5s ease-in-out infinite;
}

.blob-2 {
  width: 14px;
  height: 14px;
  top: 18%;
  left: 72%;
  background: #1fb6c9;
  animation: blobFloat 3.2s ease-in-out infinite;
  animation-delay: 0.4s;
}

.blob-3 {
  width: 18px;
  height: 18px;
  bottom: 14%;
  left: 10%;
  background: #ecdfb8;
  animation: blobFloat 3.8s ease-in-out infinite;
  animation-delay: 0.8s;
}

.ring-shape {
  position: absolute;
  width: 220px;
  height: 220px;
  right: -70px;
  bottom: -90px;
  border-radius: 9999px;
  border: 18px solid rgba(255,255,255,0.14);
  pointer-events: none;
  animation: ringPulse 5s ease-in-out infinite;
}

@keyframes blobFloat {
  0%, 100% { transform: translate(0, 0) scale(1); }
  50% { transform: translate(-22px, -42px) scale(1.25); }
}

@keyframes ringPulse {
  0%, 100% { transform: scale(1) rotate(0deg); opacity: 1; }
  50% { transform: scale(1.18) rotate(8deg); opacity: 0.65; }
}
</style>
