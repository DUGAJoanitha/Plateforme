<template>
  <div class="max-w-5xl mx-auto p-6 md:p-8 space-y-6">
    <header class="mb-6">
      <h1 class="text-2xl font-bold text-on-surface">Paramètres de l'espace de travail</h1>
      <p class="text-sm mt-1" style="color:#8a9099">Gérez vos préférences personnelles et les configurations de l'organisation.</p>
    </header>

    <div class="grid grid-cols-1 md:grid-cols-12 gap-8">
      <!-- Secondary Vertical Sub-Nav -->
      <aside class="md:col-span-3">
        <div class="sticky top-6 space-y-5">
          <!-- Profile header card — matches the mobile app's Paramètres screen exactly. -->
          <div class="profile-header-card">
            <div class="profile-avatar-ring">
              <div class="profile-avatar">{{ initials }}</div>
            </div>
            <p class="profile-name">{{ profile.name || '...' }}</p>
            <p v-if="profile.email" class="profile-email">{{ profile.email }}</p>
            <span v-if="profile.role" class="profile-role-badge">{{ roleLabel(profile.role) }}</span>
          </div>

          <nav class="settings-tile-card">
            <button
              v-for="(tab, i) in visibleTabs"
              :key="tab.id"
              @click="activeTab = tab.id"
              class="settings-tile"
              :class="{ 'settings-tile--active': activeTab === tab.id, 'settings-tile--divider': i > 0 }"
            >
              <span class="settings-tile-icon" :class="{ 'settings-tile-icon--active': activeTab === tab.id }">
                <LucideIcon :name="tab.icon" class="w-[18px] h-[18px]" />
              </span>
              <span class="settings-tile-label" :class="{ 'settings-tile-label--active': activeTab === tab.id }">{{ tab.name }}</span>
              <LucideIcon name="ChevronRight" class="w-4 h-4 flex-shrink-0" style="color:#8a9099" />
            </button>
          </nav>
        </div>
      </aside>

      <!-- Content Area -->
      <div class="md:col-span-9 space-y-6">
        <!-- Section: Profile -->
        <section v-if="activeTab === 'profile'" class="card space-y-6">
          <div class="flex items-center justify-between">
            <h2 class="text-lg font-bold text-on-surface">Profil Personnel</h2>
            <button class="btn-primary" :disabled="profileSaving" @click="saveProfile">
              {{ profileSaving ? 'Enregistrement...' : 'Enregistrer' }}
            </button>
          </div>
          <p v-if="profileMessage" class="text-xs font-medium text-brand-mid">{{ profileMessage }}</p>

          <div class="flex items-center gap-6 pb-6" style="border-bottom:1px solid #e7e8ea">
            <div class="w-20 h-20 rounded-full overflow-hidden border-2 flex items-center justify-center" style="border-color:#e7e8ea;background:#ffffff">
              <img v-if="profile.avatar_url" :src="profile.avatar_url" alt="Photo de profil" class="w-full h-full object-cover">
              <LucideIcon v-else name="User" class="w-8 h-8" style="color:#8a9099" />
            </div>
            <div class="space-y-1">
              <h4 class="text-sm font-semibold text-on-surface">{{ profile.name }}</h4>
              <p class="text-xs" style="color:#8a9099">{{ profile.email }} — {{ roleLabel(profile.role) }}</p>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div class="space-y-1.5">
              <label class="text-xs font-semibold" style="color:#8a9099">Nom complet</label>
              <input v-model="profile.name" type="text" class="input-field" />
            </div>
            <div class="space-y-1.5">
              <label class="text-xs font-semibold" style="color:#8a9099">Adresse e-mail</label>
              <input :value="profile.email" type="email" class="input-field" disabled />
            </div>
            <div class="space-y-1.5">
              <label class="text-xs font-semibold" style="color:#8a9099">Téléphone</label>
              <input v-model="profile.phone" type="text" class="input-field" />
            </div>
            <div class="col-span-1 md:col-span-2 space-y-1.5">
              <label class="text-xs font-semibold" style="color:#8a9099">Bio professionnelle</label>
              <textarea v-model="profile.bio" rows="3" class="input-field"></textarea>
            </div>
          </div>
        </section>

        <!-- Section: Security -->
        <section v-if="activeTab === 'security'" class="card space-y-6">
          <h2 class="text-lg font-bold text-on-surface">Sécurité & Authentification</h2>

          <!-- Password change -->
          <div class="p-4 rounded-xl space-y-3" style="background:#ffffff;border:1px solid #e7e8ea">
            <div class="flex items-center gap-4">
              <div class="kpi-icon"><LucideIcon name="Key" class="w-5 h-5" /></div>
              <p class="text-sm font-semibold text-on-surface">Mot de passe</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
              <input v-model="passwordForm.current_password" type="password" placeholder="Mot de passe actuel" class="input-field" />
              <input v-model="passwordForm.password" type="password" placeholder="Nouveau mot de passe" class="input-field" />
              <input v-model="passwordForm.password_confirmation" type="password" placeholder="Confirmer" class="input-field" />
            </div>
            <p v-if="passwordMessage" class="text-xs font-medium" :style="passwordError ? 'color:#ba1a1a' : 'color:#166534'">{{ passwordMessage }}</p>
            <button class="btn-secondary" style="padding:8px 16px;font-size:12px" :disabled="passwordSaving" @click="changePassword">
              {{ passwordSaving ? 'Mise à jour...' : 'Mettre à jour' }}
            </button>
          </div>

          <!-- 2FA -->
          <div class="p-4 rounded-xl space-y-3" style="background:#ffffff;border:1px solid #e7e8ea">
            <div class="flex items-center justify-between">
              <div class="flex items-center gap-4">
                <div class="p-2.5 rounded-xl flex items-center justify-center" style="background:rgba(74, 143, 168,0.1);color:#4a8fa8">
                  <LucideIcon name="Smartphone" class="w-5 h-5" />
                </div>
                <div>
                  <p class="text-sm font-semibold text-on-surface">Authentification à deux facteurs (2FA)</p>
                  <p class="text-xs" style="color:#8a9099">Code à usage unique envoyé par e-mail à chaque connexion</p>
                </div>
              </div>
              <div class="flex items-center gap-3">
                <span class="text-xs font-semibold" :class="security.twoFactorEnabled ? 'text-brand-mid' : ''" :style="!security.twoFactorEnabled ? 'color:#8a9099' : ''">
                  {{ security.twoFactorEnabled ? 'Activé' : 'Désactivé' }}
                </span>
                <button
                  @click="toggleTwoFactor"
                  class="toggle"
                  :class="security.twoFactorEnabled ? 'toggle-on' : 'toggle-off'"
                >
                  <div class="toggle-thumb" :style="security.twoFactorEnabled ? 'transform:translateX(20px)' : ''"></div>
                </button>
              </div>
            </div>

            <!-- Enable-2FA OTP step -->
            <div v-if="twoFactorSetupPending" class="flex items-center gap-2 pt-2" style="border-top:1px solid #e7e8ea">
              <input v-model="twoFactorSetupCode" maxlength="6" placeholder="Code reçu par e-mail" class="input-field" style="max-width:180px" />
              <button class="btn-primary" style="padding:8px 16px;font-size:12px" @click="confirmTwoFactorSetup">Confirmer</button>
            </div>

            <!-- Disable-2FA password step -->
            <div v-if="twoFactorDisablePending" class="flex items-center gap-2 pt-2" style="border-top:1px solid #e7e8ea">
              <input v-model="twoFactorDisablePassword" type="password" placeholder="Mot de passe actuel" class="input-field" style="max-width:220px" />
              <button class="btn-secondary" style="padding:8px 16px;font-size:12px" @click="confirmTwoFactorDisable">Désactiver</button>
            </div>
            <p v-if="twoFactorMessage" class="text-xs font-medium" style="color:#ba1a1a">{{ twoFactorMessage }}</p>
          </div>

          <!-- Trusted devices -->
          <div v-if="trustedDevices.length" class="p-4 rounded-xl space-y-3" style="background:#ffffff;border:1px solid #e7e8ea">
            <p class="text-sm font-semibold text-on-surface">Appareils de confiance</p>
            <p class="text-xs" style="color:#8a9099">Ces appareils ont sauté l'étape 2FA lors de leur dernière connexion (30 jours).</p>
            <div v-for="device in trustedDevices" :key="device.id" class="flex items-center justify-between py-2" style="border-bottom:1px solid #e7e8ea">
              <div>
                <p class="text-xs font-semibold text-on-surface">{{ device.user_agent || 'Appareil inconnu' }}</p>
                <p class="text-xs" style="color:#8a9099">{{ device.ip_address }} — dernière utilisation {{ formatDate(device.last_used_at) }}</p>
              </div>
              <button class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="forgetDevice(device.id)">Oublier</button>
            </div>
          </div>

          <!-- Active sessions -->
          <div v-if="sessions.length" class="p-4 rounded-xl space-y-3" style="background:#ffffff;border:1px solid #e7e8ea">
            <p class="text-sm font-semibold text-on-surface">Sessions actives</p>
            <div v-for="s in sessions" :key="s.id" class="flex items-center justify-between py-2" style="border-bottom:1px solid #e7e8ea">
              <div>
                <p class="text-xs font-semibold text-on-surface">{{ s.name }} <span v-if="s.is_current" class="badge badge-brand" style="margin-left:6px">Session actuelle</span></p>
                <p class="text-xs" style="color:#8a9099">Dernière activité {{ formatDate(s.last_used_at) }}</p>
              </div>
              <button v-if="!s.is_current" class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="revokeSession(s.id)">Révoquer</button>
            </div>
          </div>
        </section>

        <!-- Section: Notifications -->
        <section v-if="activeTab === 'notifications'" class="card space-y-6">
          <h2 class="text-lg font-bold text-on-surface">Préférences de notifications</h2>
          <div class="space-y-4">
            <div v-for="notif in notificationPrefs" :key="notif.id" class="flex items-start justify-between py-3 last:border-0" style="border-bottom:1px solid #e7e8ea">
              <div class="space-y-1 pr-4">
                <p class="text-sm font-semibold text-on-surface">{{ notif.title }}</p>
                <p class="text-xs" style="color:#8a9099">{{ notif.description }}</p>
              </div>
              <button
                @click="toggleNotificationPref(notif.id)"
                class="toggle flex-shrink-0"
                :class="notif.enabled ? 'toggle-on' : 'toggle-off'"
              >
                <div class="toggle-thumb" :style="notif.enabled ? 'transform:translateX(20px)' : ''"></div>
              </button>
            </div>
          </div>
        </section>

        <!-- Section: Team & Permissions -->
        <section v-if="activeTab === 'team'" class="card space-y-6">
          <div class="flex items-center justify-between">
            <h2 class="text-lg font-bold text-on-surface">Membres de l'équipe</h2>
            <button class="btn-primary" style="padding:8px 16px;font-size:12px" @click="inviteFormOpen = !inviteFormOpen">
              <LucideIcon name="UserPlus" class="w-4 h-4" />
              Inviter un membre
            </button>
          </div>

          <div v-if="inviteFormOpen" class="p-4 rounded-xl space-y-3" style="background:#ffffff;border:1px solid #e7e8ea">
            <p class="text-xs" style="color:#8a9099">
              Un mot de passe temporaire sera généré automatiquement et envoyé par e-mail au nouveau membre, qui devra le changer dès sa première connexion.
            </p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
              <input v-model="inviteForm.name" placeholder="Nom complet" class="input-field" />
              <input v-model="inviteForm.email" type="email" placeholder="E-mail" class="input-field" />
              <select v-model="inviteForm.role" class="input-field">
                <option v-for="r in roleOptions" :key="r.value" :value="r.value">{{ r.label }}</option>
              </select>
            </div>
            <p v-if="inviteMessage" class="text-xs font-medium" :style="inviteError ? 'color:#ba1a1a' : 'color:#166534'">{{ inviteMessage }}</p>
            <button class="btn-primary" style="padding:8px 16px;font-size:12px" :disabled="inviteSaving" @click="inviteMember">
              {{ inviteSaving ? 'Envoi...' : "Envoyer l'invitation" }}
            </button>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div v-for="member in team" :key="member.id" class="p-4 rounded-xl flex items-center justify-between" style="background:#ffffff;border:1px solid #e7e8ea">
              <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-full flex items-center justify-center" style="background:#e7e8ea">
                  <LucideIcon name="User" class="w-5 h-5" style="color:#8a9099" />
                </div>
                <div>
                  <p class="text-sm font-semibold text-on-surface">{{ member.name }}</p>
                  <p class="text-xs" style="color:#8a9099">{{ member.email }}</p>
                </div>
              </div>
              <div class="flex items-center gap-2 flex-wrap justify-end">
                <select
                  class="input-field"
                  style="padding:4px 8px;font-size:11px"
                  :value="member.role"
                  @change="updateMemberRole(member, $event.target.value)"
                >
                  <option v-for="r in roleOptions" :key="r.value" :value="r.value">{{ r.label }}</option>
                </select>
                <button class="text-xs font-semibold hover:underline" style="color:#8a9099" @click="openEditMember(member)">
                  Modifier
                </button>
                <button
                  v-if="member.is_active"
                  class="text-xs font-semibold hover:underline"
                  style="color:#ba1a1a"
                  @click="deactivateMember(member)"
                >
                  Désactiver
                </button>
                <template v-else>
                  <span class="badge badge-neutral">Inactif</span>
                  <button class="text-xs font-semibold hover:underline" style="color:#166534" @click="reactivateMember(member)">
                    Réactiver
                  </button>
                </template>
              </div>
            </div>
          </div>
        </section>

        <!-- Edit member modal -->
        <div v-if="editMember" class="quick-modal-backdrop" @click="editMember = null">
          <div class="quick-modal card" @click.stop>
            <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Modifier — {{ editMember.name }}</h3>
            <div class="space-y-3">
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom complet</label>
                <input v-model="editForm.name" class="input-field" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5">E-mail</label>
                <input v-model="editForm.email" type="email" class="input-field" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-on-surface mb-1.5">Téléphone</label>
                <input v-model="editForm.phone" class="input-field" />
              </div>
            </div>
            <p v-if="editError" class="text-xs font-medium mt-2" style="color:#ba1a1a">{{ editError }}</p>
            <div class="flex gap-2 justify-end mt-4">
              <button class="btn-secondary" @click="editMember = null">Annuler</button>
              <button class="btn-primary" :disabled="savingEditMember" @click="submitEditMember">
                {{ savingEditMember ? 'Enregistrement...' : 'Enregistrer' }}
              </button>
            </div>
          </div>
        </div>

        <!-- Section: Organisation -->
        <section v-if="activeTab === 'organisation'" class="space-y-6">
          <div class="card space-y-4">
            <h3 class="text-base font-bold text-on-surface">Secteur & Logo</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
              <div class="space-y-1.5">
                <label class="text-xs font-semibold" style="color:#8a9099">Secteur d'activité</label>
                <select v-model="orgForm.sector" class="input-field" @change="saveSector">
                  <option v-for="opt in sectorOptions" :key="opt.key" :value="opt.key">{{ opt.label }}</option>
                </select>
              </div>
              <div class="space-y-1.5">
                <label class="text-xs font-semibold" style="color:#8a9099">Logo de l'organisation</label>
                <div class="flex items-center gap-3">
                  <div class="w-12 h-12 rounded-lg overflow-hidden flex items-center justify-center" style="background:#ffffff;border:1px solid #e7e8ea">
                    <img v-if="organisation.logo_url" :src="organisation.logo_url" alt="Logo" class="w-full h-full object-cover" />
                    <LucideIcon v-else name="FileImage" class="w-5 h-5" style="color:#8a9099" />
                  </div>
                  <input type="file" accept="image/*" @change="uploadLogo" class="text-xs" />
                </div>
              </div>
            </div>
            <p v-if="orgMessage" class="text-xs font-medium text-brand-mid">{{ orgMessage }}</p>
          </div>

          <div v-if="organisation.sector_preset" class="card space-y-3">
            <h3 class="text-base font-bold text-on-surface">Presets sectoriels suggérés</h3>
            <p class="text-xs" style="color:#8a9099">Points de départ suggérés pour « {{ organisation.sector_preset.label }} » — non contraignants.</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <p class="text-xs font-semibold mb-1.5" style="color:#8a9099">Modèles de KPI</p>
                <ul class="text-xs space-y-1" style="color:#8a9099">
                  <li v-for="k in organisation.sector_preset.kpi_templates" :key="k">• {{ k }}</li>
                </ul>
              </div>
              <div>
                <p class="text-xs font-semibold mb-1.5" style="color:#8a9099">Catégories de risques</p>
                <div class="flex flex-wrap gap-1.5">
                  <span v-for="c in organisation.sector_preset.risk_categories" :key="c" class="badge badge-neutral">{{ c }}</span>
                </div>
              </div>
            </div>
          </div>

          <div class="card space-y-4">
            <h3 class="text-base font-bold text-on-surface">Validation des dépenses</h3>
            <p class="text-xs" style="color:#8a9099">
              Seuil purement informationnel : au-delà de ce montant, le comptable reçoit une notification
              « pour information » dès la soumission. La validation reste, dans tous les cas, de son ressort exclusif.
            </p>
            <div class="flex items-center gap-3">
              <input v-model.number="validationRule.threshold_amount" type="number" step="25" class="input-field" style="max-width:200px" />
              <label class="flex items-center gap-2 text-xs">
                <input v-model="validationRule.active" type="checkbox" />
                Actif
              </label>
            </div>
            <!-- Plan §H — second, higher informational threshold: notifies
                 super_admin (direction) in addition to the accountant's own
                 heads-up above. Never a new approval step. -->
            <div class="pt-2" style="border-top:1px solid #e7e8ea">
              <p class="text-xs font-semibold mb-1" style="color:#16215a">Seuil d'alerte direction (optionnel)</p>
              <p class="text-xs mb-2" style="color:#8a9099">
                Au-delà de ce second montant, plus élevé, la direction (super-administrateurs) reçoit aussi une notification
                « pour information ». Laissez vide pour désactiver.
              </p>
              <input
                v-model.number="validationRule.director_alert_threshold"
                type="number"
                step="25"
                class="input-field"
                style="max-width:200px"
                placeholder="Désactivé"
              />
            </div>
            <button class="btn-secondary" style="padding:8px 16px;font-size:12px" @click="saveValidationRule">Enregistrer</button>
          </div>

          <div class="card space-y-3">
            <h3 class="text-base font-bold text-on-surface">Statut du moteur IA</h3>
            <div class="flex items-center gap-3">
              <span class="badge" :class="aiStatus.mock ? 'badge-neutral' : 'badge-brand'">
                {{ aiStatus.mock ? 'Mode démonstration (mock)' : 'Provider actif' }}
              </span>
              <span v-if="!aiStatus.mock" class="text-xs" style="color:#8a9099">{{ aiStatus.provider }} — {{ aiStatus.model }}</span>
            </div>
            <p class="text-xs" style="color:#8a9099">
              {{ aiStatus.mock ? "Aucune clé API IA configurée : les analyses utilisent des données de démonstration." : "Les analyses IA appellent réellement ce provider." }}
            </p>
            <!-- Module 4 — le détecteur d'objets (YOLOv8) est indépendant du
                 provider LLM : il conditionne à lui seul le comptage des
                 bénéficiaires sur photo et le floutage RGPD des visages. -->
            <p class="text-xs" style="color:#8a9099">
              Vision par ordinateur :
              <span :style="`color:${aiStatus.object_detector ? '#2e7d32' : '#c9963a'}`">
                {{ aiStatus.object_detector ? 'détecteur dédié configuré' : 'aucun détecteur dédié' }}
              </span>
              — {{ aiStatus.object_detector
                ? "comptage des bénéficiaires et floutage des visages assurés par le détecteur."
                : (aiStatus.mock
                  ? "sans détecteur ni clé IA, aucun comptage n'est produit et les visages ne sont pas floutés automatiquement."
                  : "le modèle de vision du provider prend le relais pour le comptage et le floutage.") }}
            </p>
          </div>
        </section>

        <!-- Section: Journal d'audit -->
        <section v-if="activeTab === 'audit'" class="card space-y-4">
          <h2 class="text-lg font-bold text-on-surface">Journal de connexions</h2>
          <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
            <select v-model="auditFilters.action" class="input-field" @change="loadAuditLogs">
              <option value="">Toutes les actions</option>
              <option value="login">Connexion</option>
              <option value="login_failed">Échec de connexion</option>
              <option value="logout">Déconnexion</option>
            </select>
            <input v-model="auditFilters.from" type="date" class="input-field" @change="loadAuditLogs" />
            <input v-model="auditFilters.to" type="date" class="input-field" @change="loadAuditLogs" />
            <button class="btn-secondary" @click="resetAuditFilters">Réinitialiser</button>
          </div>
          <div class="table-container">
            <table class="w-full text-left">
              <thead>
                <tr>
                  <th class="table-header">Utilisateur</th>
                  <th class="table-header">Action</th>
                  <th class="table-header">IP</th>
                  <th class="table-header">Date</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="log in auditLogs" :key="log.id">
                  <td class="px-4 py-2 text-sm">{{ log.user?.name || '—' }}</td>
                  <td class="px-4 py-2 text-sm">{{ log.action }}</td>
                  <td class="px-4 py-2 text-xs" style="color:#8a9099">{{ log.ip_address }}</td>
                  <td class="px-4 py-2 text-xs" style="color:#8a9099">{{ formatDate(log.created_at) }}</td>
                </tr>
                <tr v-if="!auditLogs.length">
                  <td colspan="4" class="px-4 py-6 text-center text-xs" style="color:#8a9099">Aucune entrée pour ces filtres.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'

definePageMeta({ layout: 'default' })

const { currentUser, me } = useAuth()
const isSuperAdmin = computed(() => currentUser.value?.role === 'super_admin')

// Profil/Sécurité/Notifications are personal — every role gets those
// (Settings Priority 3 widened this beyond super_admin-only, e.g. so the
// bailleur/partner has somewhere to see their own profile). Équipe/
// Organisation/Journal d'audit stay super_admin-only, unchanged.
const tabs = [
  { id: 'profile', name: 'Profil', icon: 'User' },
  { id: 'security', name: 'Sécurité', icon: 'Shield' },
  { id: 'notifications', name: 'Notifications', icon: 'Bell' },
  { id: 'team', name: 'Équipe & Droits', icon: 'Users', adminOnly: true },
  { id: 'organisation', name: 'Organisation', icon: 'Settings2', adminOnly: true },
  { id: 'audit', name: "Journal d'audit", icon: 'Clock', adminOnly: true },
]
const visibleTabs = computed(() => tabs.filter((t) => !t.adminOnly || isSuperAdmin.value))

// Allows a direct link to a specific tab, e.g. /settings?tab=team from the
// sidebar's admin nav links ("Gestion des utilisateurs", etc.) — but only
// ever lands on a tab this role can actually see (a non-admin hand-editing
// ?tab=team in the URL still only ever reaches Profil). Watched (not just
// read once) because Vue Router reuses this same page instance when
// navigating between ?tab= links while already on /settings — a plain
// ref() initial value would never update on those clicks.
const route = useRoute()
const validTabIds = computed(() => visibleTabs.value.map((t) => t.id))
const activeTab = ref(validTabIds.value.includes(route.query.tab) ? route.query.tab : 'profile')
watch(() => route.query.tab, (tab) => {
  activeTab.value = validTabIds.value.includes(tab) ? tab : 'profile'
})

const roleOptions = [
  { value: 'super_admin', label: 'Super administrateur' },
  { value: 'coordinator', label: 'Coordinateur' },
  { value: 'se_manager', label: 'Chargé S&E' },
  { value: 'field_agent', label: 'Agent terrain' },
  { value: 'accountant', label: 'Comptable' },
  { value: 'partner', label: 'Bailleur/Partenaire' },
]
const roleLabel = (value) => roleOptions.find((r) => r.value === value)?.label || value

// Same rule as the mobile app's SettingsScreen: first letter of the first
// two words of the name, uppercased, falling back to "NX" when unavailable.
const initials = computed(() => {
  const name = profile.value.name?.trim()
  if (!name) return 'NX'
  return name.split(/\s+/).map((p) => p[0]).slice(0, 2).join('').toUpperCase()
})

const formatDate = (value) => value ? new Date(value).toLocaleString('fr-FR', { dateStyle: 'medium', timeStyle: 'short' }) : '—'

// ── Profile ──────────────────────────────────────────────────────────────
const profile = ref({ id: null, name: '', email: '', phone: '', bio: '', avatar_url: '', role: '' })
const profileSaving = ref(false)
const profileMessage = ref('')

const saveProfile = async () => {
  profileSaving.value = true
  profileMessage.value = ''
  try {
    await apiFetch(`/v1/users/${profile.value.id}`, {
      method: 'PUT',
      body: { name: profile.value.name, phone: profile.value.phone, bio: profile.value.bio },
    })
    profileMessage.value = 'Profil enregistré.'
  } catch {
    profileMessage.value = "Erreur lors de l'enregistrement."
  } finally {
    profileSaving.value = false
  }
}

// ── Security ─────────────────────────────────────────────────────────────
const security = ref({ twoFactorEnabled: false })
const twoFactorSetupPending = ref(false)
const twoFactorSetupCode = ref('')
const twoFactorDisablePending = ref(false)
const twoFactorDisablePassword = ref('')
const twoFactorMessage = ref('')
const passwordForm = ref({ current_password: '', password: '', password_confirmation: '' })
const passwordSaving = ref(false)
const passwordMessage = ref('')
const passwordError = ref(false)
const sessions = ref([])
const trustedDevices = ref([])

const loadSecurity = async () => {
  const status = await apiFetch('/v1/auth/2fa/status')
  security.value.twoFactorEnabled = status.two_factor_enabled

  const sessionsRes = await apiFetch('/v1/auth/sessions')
  sessions.value = sessionsRes.sessions || []

  const devicesRes = await apiFetch('/v1/auth/trusted-devices')
  trustedDevices.value = devicesRes.data || []
}

const toggleTwoFactor = async () => {
  twoFactorMessage.value = ''
  if (security.value.twoFactorEnabled) {
    twoFactorDisablePending.value = true
    return
  }
  await apiFetch('/v1/auth/2fa/enable', { method: 'POST' })
  twoFactorSetupPending.value = true
}

const confirmTwoFactorSetup = async () => {
  try {
    await apiFetch('/v1/auth/2fa/verify-setup', { method: 'POST', body: { code: twoFactorSetupCode.value } })
    security.value.twoFactorEnabled = true
    twoFactorSetupPending.value = false
    twoFactorSetupCode.value = ''
  } catch {
    twoFactorMessage.value = 'Code invalide ou expiré.'
  }
}

const confirmTwoFactorDisable = async () => {
  try {
    await apiFetch('/v1/auth/2fa/disable', { method: 'POST', body: { password: twoFactorDisablePassword.value } })
    security.value.twoFactorEnabled = false
    twoFactorDisablePending.value = false
    twoFactorDisablePassword.value = ''
  } catch {
    twoFactorMessage.value = 'Mot de passe incorrect.'
  }
}

const changePassword = async () => {
  passwordSaving.value = true
  passwordMessage.value = ''
  passwordError.value = false
  try {
    await apiFetch('/v1/auth/change-password', { method: 'POST', body: passwordForm.value })
    passwordMessage.value = 'Mot de passe mis à jour.'
    passwordForm.value = { current_password: '', password: '', password_confirmation: '' }
  } catch (error) {
    passwordError.value = true
    passwordMessage.value = error?.data?.errors?.password?.[0] || error?.data?.errors?.current_password?.[0] || 'Impossible de changer le mot de passe.'
  } finally {
    passwordSaving.value = false
  }
}

const revokeSession = async (id) => {
  await apiFetch(`/v1/auth/sessions/${id}`, { method: 'DELETE' })
  sessions.value = sessions.value.filter((s) => s.id !== id)
}

const forgetDevice = async (id) => {
  await apiFetch(`/v1/auth/trusted-devices/${id}`, { method: 'DELETE' })
  trustedDevices.value = trustedDevices.value.filter((d) => d.id !== id)
}

// ── Notifications ────────────────────────────────────────────────────────
const notificationPrefs = ref([
  { id: 'email_alerts', title: 'Alertes budgétaires par e-mail', description: 'Recevoir un e-mail lorsque les dépenses dépassent 80 % du budget d\'un projet.', enabled: true },
  { id: 'weekly_report', title: 'Rapport hebdomadaire', description: 'Recevoir un résumé hebdomadaire de l\'avancement des projets et des dépenses par e-mail.', enabled: true },
  { id: 'push_tasks', title: 'Mises à jour des tâches', description: 'Recevoir des notifications push lorsque de nouvelles tâches vous sont attribuées.', enabled: false },
])

const applyStoredNotificationPrefs = (stored) => {
  if (!stored) return
  notificationPrefs.value.forEach((n) => {
    if (stored[n.id] !== undefined) n.enabled = stored[n.id]
  })
}

const toggleNotificationPref = async (id) => {
  const pref = notificationPrefs.value.find((n) => n.id === id)
  pref.enabled = !pref.enabled
  const payload = Object.fromEntries(notificationPrefs.value.map((n) => [n.id, n.enabled]))
  await apiFetch(`/v1/users/${profile.value.id}`, { method: 'PUT', body: { notification_preferences: payload } })
}

// ── Team ─────────────────────────────────────────────────────────────────
const team = ref([])
const inviteFormOpen = ref(false)
const inviteForm = ref({ name: '', email: '', role: 'field_agent' })
const inviteSaving = ref(false)
const inviteMessage = ref('')
const inviteError = ref(false)

const loadTeam = async () => {
  const res = await apiFetch('/v1/users?per_page=100')
  team.value = res.data || []
}

const inviteMember = async () => {
  inviteSaving.value = true
  inviteMessage.value = ''
  inviteError.value = false
  try {
    const res = await apiFetch('/v1/users', { method: 'POST', body: inviteForm.value })
    inviteMessage.value = res.message || 'Membre invité avec succès.'
    inviteForm.value = { name: '', email: '', role: 'field_agent' }
    await loadTeam()
  } catch (error) {
    inviteError.value = true
    inviteMessage.value = error?.data?.message || "Impossible d'inviter ce membre."
  } finally {
    inviteSaving.value = false
  }
}

const updateMemberRole = async (member, role) => {
  await apiFetch(`/v1/users/${member.id}`, { method: 'PUT', body: { role } })
  member.role = role
}

const deactivateMember = async (member) => {
  await apiFetch(`/v1/users/${member.id}`, { method: 'DELETE' })
  member.is_active = false
}

// Priority 5 of the Modifier/Supprimer audit correction: the role select
// above was the only "modifier" action — this adds the full profile fields,
// plus the missing reverse of "Désactiver".
const editMember = ref(null)
const editForm = reactive({ name: '', email: '', phone: '' })
const editError = ref('')
const savingEditMember = ref(false)

const openEditMember = (member) => {
  editMember.value = member
  editForm.name = member.name
  editForm.email = member.email
  editForm.phone = member.phone || ''
  editError.value = ''
}

const submitEditMember = async () => {
  savingEditMember.value = true
  editError.value = ''
  try {
    await apiFetch(`/v1/users/${editMember.value.id}`, { method: 'PUT', body: { ...editForm } })
    Object.assign(editMember.value, { ...editForm })
    editMember.value = null
  } catch (error) {
    editError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingEditMember.value = false
  }
}

const reactivateMember = async (member) => {
  await apiFetch(`/v1/users/${member.id}`, { method: 'PUT', body: { is_active: true } })
  member.is_active = true
}

// ── Organisation (sector, logo, presets, validation rule, AI status) ────
const organisation = ref({})
const orgForm = ref({ sector: '' })
const orgMessage = ref('')
const sectorOptions = ref([])
const validationRule = ref({ threshold_amount: 0, director_alert_threshold: null, active: true })
const aiStatus = ref({ provider: null, model: null, mock: true, object_detector: false })

const loadOrganisation = async () => {
  const orgId = currentUser.value.organisation?.id
  if (!orgId) return

  const res = await apiFetch(`/v1/organisations/${orgId}`)
  organisation.value = res.data
  orgForm.value.sector = res.data.sector

  const onboarding = await apiFetch('/v1/onboarding/status')
  sectorOptions.value = onboarding.data.sectors || []

  const rule = await apiFetch(`/v1/organisations/${orgId}/validation-rules`)
  validationRule.value = rule.data

  const ai = await apiFetch('/v1/ai/status')
  aiStatus.value = ai.data
}

const saveSector = async () => {
  const orgId = currentUser.value.organisation.id
  const res = await apiFetch(`/v1/organisations/${orgId}`, { method: 'PUT', body: { sector: orgForm.value.sector } })
  organisation.value = res.data
  orgMessage.value = 'Secteur mis à jour.'
}

const uploadLogo = async (event) => {
  const file = event.target.files?.[0]
  if (!file) return
  const orgId = currentUser.value.organisation.id
  const formData = new FormData()
  formData.append('logo', file)
  const res = await apiFetch(`/v1/organisations/${orgId}/logo`, { method: 'POST', body: formData })
  organisation.value = res.data
  orgMessage.value = 'Logo mis à jour.'
}

const saveValidationRule = async () => {
  const orgId = currentUser.value.organisation.id
  await apiFetch(`/v1/organisations/${orgId}/validation-rules`, { method: 'PUT', body: validationRule.value })
  orgMessage.value = 'Règle de validation enregistrée.'
}

// ── Audit log ────────────────────────────────────────────────────────────
const auditLogs = ref([])
const auditFilters = ref({ action: '', from: '', to: '' })

const loadAuditLogs = async () => {
  const orgId = currentUser.value.organisation?.id
  if (!orgId) return
  const params = new URLSearchParams()
  if (auditFilters.value.action) params.set('action', auditFilters.value.action)
  if (auditFilters.value.from) params.set('from', auditFilters.value.from)
  if (auditFilters.value.to) params.set('to', auditFilters.value.to)

  const res = await apiFetch(`/v1/organisations/${orgId}/audit-logs?${params.toString()}`)
  auditLogs.value = res.data || []
}

const resetAuditFilters = () => {
  auditFilters.value = { action: '', from: '', to: '' }
  loadAuditLogs()
}

onMounted(async () => {
  if (!currentUser.value) {
    await me().catch(() => {})
  }
  if (!currentUser.value) return

  // Profil/Sécurité/Notifications are personal — populate them for every
  // role. Team/Organisation/Journal d'audit stay super_admin-only, both in
  // visibleTabs (nav) and here (data fetch never happens for anyone else).
  profile.value = { ...currentUser.value }
  applyStoredNotificationPrefs(currentUser.value.notification_preferences)

  const loaders = [loadSecurity()]
  if (isSuperAdmin.value) {
    loaders.push(loadTeam(), loadOrganisation(), loadAuditLogs())
  }
  await Promise.all(loaders)
})
</script>

<style scoped>
/* Profile header card — mirrors mobile/lib/screens/settings_screen.dart:
   AppColors.brandTeal (#16215a) background, 24px radius, white-ringed
   avatar with the teal secondary color inside, same type scale. */
.profile-header-card {
  background: #16215a;
  border-radius: 24px;
  padding: 28px 20px;
  box-shadow: 0 8px 32px rgba(22, 33, 90, 0.18);
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}
.profile-avatar-ring {
  width: 76px;
  height: 76px;
  border-radius: 9999px;
  background: #ffffff;
  display: flex;
  align-items: center;
  justify-content: center;
}
.profile-avatar {
  width: 70px;
  height: 70px;
  border-radius: 9999px;
  background: #4a8fa8;
  color: #ffffff;
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 22px;
  font-weight: 700;
  display: flex;
  align-items: center;
  justify-content: center;
}
.profile-name {
  margin-top: 14px;
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 19px;
  font-weight: 700;
  color: #ffffff;
}
.profile-email {
  margin-top: 2px;
  font-size: 12.5px;
  color: rgba(255, 255, 255, 0.75);
}
.profile-role-badge {
  margin-top: 10px;
  padding: 5px 12px;
  border-radius: 9999px;
  background: rgba(255, 255, 255, 0.14);
  color: #ffffff;
  font-size: 11.5px;
  font-weight: 700;
}

/* Tab list — same icon-chip + label + chevron tile shape as the mobile
   settings list (_buildSettingsTile), grouped in one card with dividers. */
.settings-tile-card {
  background: #ffffff;
  border-radius: 1.5rem;
  border: 1px solid #e7e8ea;
  padding: 4px 14px;
  display: flex;
  flex-direction: column;
}
.settings-tile {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 13px 4px;
  background: transparent;
  border: none;
  cursor: pointer;
  text-align: left;
  width: 100%;
  border-radius: 12px;
  transition: background 0.15s ease;
}
.settings-tile--divider {
  border-top: 1px solid #e7e8ea;
}
.settings-tile:hover {
  background: rgba(74, 143, 168, 0.06);
}
.settings-tile-icon {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(22, 33, 90, 0.06);
  color: #16215a;
}
.settings-tile-icon--active {
  background: rgba(74, 143, 168, 0.14);
  color: #0e6b78;
}
.settings-tile-label {
  flex: 1;
  font-size: 14px;
  font-weight: 600;
  color: #16215a;
}
.settings-tile-label--active {
  color: #0e6b78;
}

.quick-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 50;
}
.quick-modal {
  width: 100%;
  max-width: 440px;
  margin: 16px;
  background: #ffffff;
}
</style>
