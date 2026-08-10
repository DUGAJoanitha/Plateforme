<template>
  <div class="onboarding-bg min-h-screen w-full flex items-center justify-center p-4 font-display">
    <div class="onboarding-card w-full max-w-2xl rounded-[2rem] shadow-xl bg-surface-container-lowest p-8 md:p-12">
      <div class="flex flex-col items-center text-center mb-8 entrance-fade">
        <div class="w-12 h-12 mb-4">
          <img src="/logo.jpg" alt="NEXOVA" class="w-full h-full rounded-2xl" />
        </div>
        <h1 class="text-xl md:text-2xl font-bold text-on-surface" style="text-wrap: balance;">
          Bonjour {{ firstName }} 👋
        </h1>
        <p class="text-sm text-on-surface-variant mt-1">À quoi allez-vous utiliser la plateforme ?</p>
      </div>

      <div v-if="loadingStatus" class="text-center text-sm py-10" style="color:#8a9099">Chargement...</div>

      <template v-else>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-6 entrance-fade" style="animation-delay:0.08s">
          <button
            v-for="option in sectors"
            :key="option.key"
            type="button"
            class="sector-card text-left"
            :class="{ 'sector-card--selected': selectedSector === option.key }"
            @click="selectedSector = option.key"
          >
            <span class="text-sm font-semibold text-on-surface">{{ option.label }}</span>
          </button>
        </div>

        <div v-if="selectedSector === 'other'" class="mb-6 entrance-fade">
          <label class="block text-xs font-semibold text-on-surface mb-1.5" for="sector-description">Décrivez votre activité</label>
          <textarea
            id="sector-description"
            v-model="sectorDescription"
            class="input-field"
            rows="2"
            placeholder="ex. plateforme de médiation communautaire"
          ></textarea>
        </div>

        <div class="mb-6 entrance-fade" style="animation-delay:0.16s">
          <label class="block text-xs font-semibold text-on-surface mb-1.5" for="project-description">
            Décrivez votre projet (optionnel)
          </label>
          <textarea
            id="project-description"
            v-model="projectDescription"
            class="input-field"
            rows="3"
            placeholder="par ex., programme d'autonomisation des femmes rurales"
          ></textarea>
          <p class="text-[11px] mt-1" style="color:#8a9099">
            Cette description pourra servir à l'assistant IA pour vous suggérer une structure de projet.
          </p>
        </div>

        <p v-if="errorMessage" class="text-xs font-medium mb-4" style="color:#ba1a1a">{{ errorMessage }}</p>

        <button
          class="btn-primary w-full justify-center entrance-fade"
          style="animation-delay:0.22s"
          type="button"
          :disabled="!selectedSector || submitting"
          @click="submit"
        >
          {{ submitting ? 'Configuration en cours...' : 'Commencer' }}
        </button>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'

definePageMeta({ layout: false })

const router = useRouter()
const { currentUser, tempToken, getOnboardingStatus, completeOnboarding } = useAuth()

const loadingStatus = ref(true)
const submitting = ref(false)
const errorMessage = ref('')
const sectors = ref([])
const selectedSector = ref('')
const sectorDescription = ref('')
const projectDescription = ref('')

const firstName = computed(() => (currentUser.value?.name || '').split(' ')[0] || '')

onMounted(async () => {
  if (!tempToken.value) {
    router.replace('/login')
    return
  }

  try {
    const data = await getOnboardingStatus()
    if (!data.pending) {
      router.replace('/dashboard')
      return
    }
    sectors.value = data.sectors
  } catch {
    router.replace('/login')
  } finally {
    loadingStatus.value = false
  }
})

const submit = async () => {
  errorMessage.value = ''
  submitting.value = true
  try {
    await completeOnboarding({
      sector: selectedSector.value,
      sector_description: selectedSector.value === 'other' ? sectorDescription.value : undefined,
      project_description: projectDescription.value || undefined,
    })
    router.push('/dashboard')
  } catch (error) {
    errorMessage.value = error?.data?.message || "Impossible de terminer la configuration."
  } finally {
    submitting.value = false
  }
}
</script>

<style scoped>
.onboarding-bg {
  background: linear-gradient(160deg, #16215a 0%, #16215a 100%);
}

.onboarding-card {
  animation: cardPopIn 0.7s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

.entrance-fade {
  animation: fadeSlideUp 0.6s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

@keyframes cardPopIn {
  from { opacity: 0; transform: translateY(40px) scale(0.92); }
  to   { opacity: 1; transform: translateY(0) scale(1); }
}

.sector-card {
  padding: 16px;
  border-radius: 1rem;
  border: 1px solid rgba(22, 33, 90, 0.6);
  background: rgba(255, 255, 255, 0.6);
  transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), box-shadow 0.25s ease, border-color 0.2s ease;
  cursor: pointer;
}
.sector-card:hover {
  transform: translateY(-3px);
  box-shadow: 0 10px 26px rgba(74, 143, 168, 0.14);
}
.sector-card--selected {
  border-color: #16215a;
  background: rgba(74, 143, 168, 0.08);
  box-shadow: 0 8px 22px rgba(74, 143, 168, 0.18);
}

@media (prefers-reduced-motion: reduce) {
  .onboarding-card, .entrance-fade, .sector-card {
    animation: none !important;
    transition: none !important;
  }
}
</style>
