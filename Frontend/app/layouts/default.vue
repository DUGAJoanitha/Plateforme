<template>
  <div class="app-shell">
   <ToastContainer />
   <ConfirmDialog />
   <PromptDialog />
   <div class="app-card">
    <!-- ── Sidebar ──────────────────────────────────────── -->
    <aside class="sidebar-root w-64 flex flex-col flex-shrink-0">

      <!-- Logo zone -->
      <div class="px-6 pt-6 pb-4">
        <div class="flex items-center gap-2.5">
          <img src="/logo.jpg" alt="NEXOVA Logo" class="w-8 h-8 object-contain rounded-full sidebar-logo-spin" />
          <span class="font-display font-semibold text-white text-sm tracking-tight">NEXOVA</span>
        </div>
      </div>

      <!-- Quick-create — distinct from the topbar's "+ Créer" dropdown: a
           single-purpose shortcut straight to the most common action.
           Hidden for roles that don't create projects (ProjectPolicy::create). -->
      <div v-if="canCreateProject" class="px-4 pb-4">
        <button type="button" class="new-project-btn" @click="router.push('/projects?create=1')">
          <span class="text-base leading-none">+</span>
          <span>Nouveau projet</span>
        </button>
      </div>

      <!-- Nav label -->
      <div class="px-5 pb-2">
        <span class="nav-group-label">Navigation</span>
      </div>

      <!-- Navigation links, groupées par thème plutôt qu'en liste plate —
           reflète le modèle Programme > Projet > (Objectifs/Activités,
           KPIs, Risques, Terrain) > Finance déjà utilisé dans l'appli. -->
      <nav class="flex-1 px-3 space-y-3 overflow-y-auto nav-stagger">
        <NuxtLink to="/dashboard" class="nav-link" :class="{ 'nav-link--active': $route.path === '/dashboard' }">
          <LucideIcon name="LayoutDashboard" class="w-4 h-4 flex-shrink-0" />
          <span>Dashboard</span>
        </NuxtLink>

        <!-- Super Admin : espace de travail opérationnel totalement masqué
             (Mon espace/Projets/Suivi-évaluation/Finance) — son périmètre
             est la plateforme elle-même, pas le suivi d'un projet donné. -->
        <div v-if="isSuperAdmin" class="nav-group">
          <p class="nav-group-label">Administration</p>
          <NuxtLink to="/settings?tab=organisation" class="nav-link" :class="{ 'nav-link--active': $route.path === '/settings' && $route.query.tab === 'organisation' }">
            <LucideIcon name="Database" class="w-4 h-4 flex-shrink-0" />
            <span>Gestion des organisations</span>
          </NuxtLink>
          <NuxtLink to="/settings?tab=team" class="nav-link" :class="{ 'nav-link--active': $route.path === '/settings' && $route.query.tab === 'team' }">
            <LucideIcon name="Users" class="w-4 h-4 flex-shrink-0" />
            <span>Gestion des utilisateurs</span>
          </NuxtLink>
          <NuxtLink to="/settings?tab=audit" class="nav-link" :class="{ 'nav-link--active': $route.path === '/settings' && $route.query.tab === 'audit' }">
            <LucideIcon name="Clock" class="w-4 h-4 flex-shrink-0" />
            <span>Journal d'audit</span>
          </NuxtLink>
        </div>

        <!-- Bailleur/Partenaire (partner) : accès restreint à Dashboard,
             Finance (lecture seule), Rapports et Paramètres — pas d'espace
             de travail personnel, pas de gestion projets, pas de
             suivi-évaluation opérationnel (mêmes limites que les policies
             backend : KPIPolicy/RiskPolicy/FieldSubmissionPolicy
             n'accordent à ce rôle aucun accès direct à ces modules). -->
        <div v-if="!['partner', 'super_admin'].includes(currentUser?.role)" class="nav-group">
          <p class="nav-group-label">Mon espace</p>
          <NuxtLink to="/my-work" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/my-work') }">
            <LucideIcon name="CheckCircle" class="w-4 h-4 flex-shrink-0" />
            <span>Mon travail</span>
          </NuxtLink>
          <NuxtLink to="/inbox" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/inbox') }">
            <LucideIcon name="Bell" class="w-4 h-4 flex-shrink-0" />
            <span>Boîte de réception</span>
          </NuxtLink>
          <NuxtLink to="/ai-assistant" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/ai-assistant') }">
            <LucideIcon name="Sparkles" class="w-4 h-4 flex-shrink-0" />
            <span>IA Assistant</span>
          </NuxtLink>
        </div>

        <div v-if="!['accountant', 'partner', 'super_admin'].includes(currentUser?.role)" class="nav-group">
          <p class="nav-group-label">Projets</p>
          <NuxtLink to="/programmes" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/programmes') }">
            <LucideIcon name="Database" class="w-4 h-4 flex-shrink-0" />
            <span>Programmes</span>
          </NuxtLink>
          <NuxtLink to="/projects" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/projects') }">
            <LucideIcon name="Folder" class="w-4 h-4 flex-shrink-0" />
            <span>Projets</span>
          </NuxtLink>
        </div>

        <!-- Suivi-évaluation : masqué en entier pour le comptable — sans le
             module Terrain (désormais masqué pour ce rôle), il ne lui
             restait déjà plus que KPIs/Risques, déjà masqués auparavant. -->
        <div v-if="!['partner', 'super_admin', 'accountant'].includes(currentUser?.role)" class="nav-group">
          <p class="nav-group-label">Suivi-évaluation</p>
          <NuxtLink to="/kpis" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/kpis') }">
            <LucideIcon name="BarChart3" class="w-4 h-4 flex-shrink-0" />
            <span>KPIs</span>
          </NuxtLink>
          <NuxtLink to="/risks" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/risks') }">
            <LucideIcon name="ShieldAlert" class="w-4 h-4 flex-shrink-0" />
            <span>Risques</span>
          </NuxtLink>
          <NuxtLink
            v-if="currentUser?.role !== 'field_agent'"
            to="/field"
            class="nav-link"
            :class="{ 'nav-link--active': $route.path === '/field' || $route.path.startsWith('/field/review') }"
          >
            <LucideIcon name="Map" class="w-4 h-4 flex-shrink-0" />
            <span>Terrain</span>
          </NuxtLink>
          <NuxtLink
            v-if="currentUser?.role === 'field_agent'"
            to="/field/collect"
            class="nav-link"
            :class="{ 'nav-link--active': $route.path.startsWith('/field/collect') }"
          >
            <LucideIcon name="ClipboardList" class="w-4 h-4 flex-shrink-0" />
            <span>Collecte terrain</span>
          </NuxtLink>
        </div>

        <!-- Finance : le bailleur y a un accès lecture seule (budget +
             dépenses faites) côté backend (BudgetLinePolicy/
             ExpensePolicy::viewAny) — masqué pour le super admin, dont le
             périmètre est désormais uniquement plateforme/organisations. -->
        <div v-if="currentUser?.role !== 'super_admin'" class="nav-group">
          <p class="nav-group-label">Finance</p>
          <NuxtLink to="/finance" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/finance') }">
            <LucideIcon name="CreditCard" class="w-4 h-4 flex-shrink-0" />
            <span>Finance</span>
          </NuxtLink>
        </div>

        <!-- Rapports : réservé au Bailleur (téléchargement/consultation des
             rapports d'activité/financiers/globaux par projet) — masqué
             pour tous les autres rôles. -->
        <div v-if="currentUser?.role === 'partner'" class="nav-group">
          <p class="nav-group-label">Rapports</p>
          <NuxtLink to="/reports" class="nav-link" :class="{ 'nav-link--active': $route.path.startsWith('/reports') }">
            <LucideIcon name="FileText" class="w-4 h-4 flex-shrink-0" />
            <span>Rapports</span>
          </NuxtLink>
        </div>

        <div class="nav-group">
          <p class="nav-group-label">Compte</p>
          <NuxtLink to="/settings" class="nav-link" :class="{ 'nav-link--active': $route.path === '/settings' && !$route.query.tab }">
            <LucideIcon name="Settings" class="w-4 h-4 flex-shrink-0" />
            <span>Paramètres</span>
          </NuxtLink>
        </div>
      </nav>

      <!-- User profile -->
      <div class="px-4 py-4 sidebar-footer">
        <div class="flex items-center gap-3">
          <div class="w-8 h-8 rounded-full flex items-center justify-center flex-shrink-0 font-mono-label text-xs font-semibold avatar-glow"
               style="background:#4a8fa8;color:#ffffff">
            {{ initials }}
          </div>
          <div class="flex-1 min-w-0">
            <p class="text-xs font-semibold text-white truncate">{{ currentUser?.name || '...' }}</p>
            <p class="text-[10px] truncate" style="color:#8b95c4">{{ currentUser?.email || '' }}</p>
          </div>
          <NotificationBell />
          <button @click="logout" class="transition-colors" style="color:rgba(255,255,255,0.35)"
                  @mouseenter="e => e.target.style.color='#ba1a1a'"
                  @mouseleave="e => e.target.style.color='rgba(255,255,255,0.35)'">
            <LucideIcon name="LogOut" class="w-4 h-4" />
          </button>
        </div>
      </div>
    </aside>

    <!-- ── Main content ─────────────────────────────────── -->
    <div class="flex-1 flex flex-col min-w-0">
      <!-- Topbar: present on every page, hosts the centralized "+ Créer" button
           (hidden for roles that don't create projects — same list as the
           sidebar shortcut above, ProjectPolicy::create). -->
      <header class="topbar flex items-center justify-end px-6 py-3 flex-shrink-0">
        <CreateMenu v-if="canCreateProject" />
      </header>
      <main class="flex-1 overflow-y-auto content-pane">
        <slot />
      </main>
    </div>
  </div>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'

const router = useRouter()
const { currentUser, me, logout: authLogout } = useAuth()
const { subscribeRealtime } = useNotifications()

const isSuperAdmin = computed(() => currentUser.value?.role === 'super_admin')

// Project creation is a planning decision (ProjectPolicy::create — backend
// enforces the same list) — these roles keep every other capability, just
// not initiating a brand new project.
const canCreateProject = computed(() => !['super_admin', 'se_manager', 'accountant', 'partner'].includes(currentUser.value?.role))

const initials = computed(() => {
  const name = currentUser.value?.name
  if (!name) return '?'
  return name.split(' ').map(p => p[0]).join('').slice(0, 2).toUpperCase()
})

onMounted(async () => {
  if (!currentUser.value) {
    try {
      await me()
    } catch {
      router.push('/login')
      return
    }
  }
  if (currentUser.value?.id) {
    subscribeRealtime(currentUser.value.id)
  }
})

const logout = async () => {
  await authLogout()
  router.push('/login')
}
</script>

<style scoped>
/* 60-30-10 shell: neutral grey backdrop (60%) the rounded app frame floats
   on — see claude.ai/design/p/6f352b94-e43b-4f76-9aa3-88868e632e3c. */
.app-shell {
  height: 100vh;
  width: 100vw;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 28px;
  background: #e4e4ec;
  overflow: hidden;
  box-sizing: border-box;
}

.app-card {
  width: 100%;
  height: 100%;
  max-width: 1680px;
  display: flex;
  border-radius: 36px;
  overflow: hidden;
  box-shadow: 0 20px 60px rgba(22, 33, 90, 0.15);
  background: #f2f2f0;
}

.sidebar-root {
  background: #16215a;
}
.sidebar-root nav {
  scrollbar-width: thin;
  scrollbar-color: rgba(255,255,255,0.2) transparent;
}
.sidebar-root nav::-webkit-scrollbar {
  width: 6px;
}
.sidebar-root nav::-webkit-scrollbar-track {
  background: transparent;
}
.sidebar-root nav::-webkit-scrollbar-thumb {
  background: rgba(255,255,255,0.2);
  border-radius: 9999px;
}

.new-project-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  width: 100%;
  background: #ffffff;
  color: #16215a;
  border: none;
  padding: 12px;
  border-radius: 9999px;
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 13.5px;
  font-weight: 700;
  cursor: pointer;
  transition: transform 0.2s cubic-bezier(0.34,1.56,0.64,1), box-shadow 0.2s ease;
}
.new-project-btn:hover {
  transform: translateY(-1px) scale(1.02);
  box-shadow: 0 6px 16px rgba(0, 0, 0, 0.18);
}

.topbar {
  background: #ededf3;
  border-bottom: 1px solid #e0e0e8;
}

.content-pane {
  background: #f2f2f0;
  scrollbar-width: thin;
  scrollbar-color: #c7c7d1 transparent;
}
.content-pane::-webkit-scrollbar {
  width: 8px;
}
.content-pane::-webkit-scrollbar-track {
  background: transparent;
}
.content-pane::-webkit-scrollbar-thumb {
  background: #c7c7d1;
  border-radius: 9999px;
}
.content-pane::-webkit-scrollbar-thumb:hover {
  background: #a8a8b8;
}

.sidebar-footer {
  border-top: 1px solid #2a3670;
}

.nav-group {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.nav-group-label {
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #7c87b8;
  padding: 0 12px 4px;
}

.nav-link {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  border-radius: 9999px;
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 14px;
  font-weight: 500;
  color: #c7cde8;
  text-decoration: none;
  transition: transform 0.25s cubic-bezier(0.34,1.56,0.64,1), color 0.18s ease, background 0.18s ease;
  position: relative;
}

.nav-link :deep(svg) {
  transition: transform 0.3s cubic-bezier(0.34,1.56,0.64,1);
}

.nav-link:hover {
  color: #ffffff;
  background: rgba(74, 143, 168, 0.25);
  transform: translateX(4px);
}

.nav-link:hover :deep(svg) {
  transform: scale(1.15) rotate(-6deg);
}

.nav-link--active {
  color: #ffffff;
  background: #4a8fa8;
  font-weight: 600;
}

.nav-link--active :deep(svg) {
  color: #ffffff;
}

/* Sidebar entrance: logo spins in once, nav links cascade in from the left */
.sidebar-logo-spin {
  animation: logoSpinIn 0.8s cubic-bezier(0.34,1.56,0.64,1) both;
}
@keyframes logoSpinIn {
  from { opacity: 0; transform: rotate(-180deg) scale(0.4); }
  to { opacity: 1; transform: rotate(0deg) scale(1); }
}

.nav-stagger > * {
  animation: navSlideIn 0.5s cubic-bezier(0.34,1.56,0.64,1) both;
}
.nav-stagger > *:nth-child(1) { animation-delay: 0.05s; }
.nav-stagger > *:nth-child(2) { animation-delay: 0.1s; }
.nav-stagger > *:nth-child(3) { animation-delay: 0.15s; }
.nav-stagger > *:nth-child(4) { animation-delay: 0.2s; }
.nav-stagger > *:nth-child(5) { animation-delay: 0.25s; }
.nav-stagger > *:nth-child(6) { animation-delay: 0.3s; }
.nav-stagger > *:nth-child(7) { animation-delay: 0.35s; }
.nav-stagger > *:nth-child(8) { animation-delay: 0.4s; }
.nav-stagger > *:nth-child(9) { animation-delay: 0.45s; }

@keyframes navSlideIn {
  from { opacity: 0; transform: translateX(-24px); }
  to { opacity: 1; transform: translateX(0); }
}

.avatar-glow {
  animation: avatarPulse 2.6s ease-in-out infinite;
}
@keyframes avatarPulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(74, 143, 168, 0.5); }
  50% { box-shadow: 0 0 0 5px rgba(74, 143, 168, 0); }
}

@media (prefers-reduced-motion: reduce) {
  .nav-link, .nav-link :deep(svg), .nav-link--active,
  .sidebar-logo-spin, .nav-stagger > *, .avatar-glow {
    animation: none !important;
    transition: none !important;
  }
}
</style>
