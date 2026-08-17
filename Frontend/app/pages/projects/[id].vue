<template>
  <div class="p-6 md:p-8 space-y-6">
    <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
    <div v-else-if="!project" class="text-sm" style="color:#93000a">Projet introuvable.</div>

    <template v-else>
      <div class="page-header">
        <div>
          <NuxtLink to="/projects" class="text-xs font-semibold" style="color:#16215a">← Tous les projets</NuxtLink>
          <h1 class="page-title mt-1">{{ project.name }}</h1>
          <p class="page-subtitle">{{ plainText(project.description) }}</p>
          <!-- Plan §1.5 — bailleur & zone géographique. -->
          <p v-if="project.funder_name || project.geographic_zone" class="text-xs mt-1 font-medium" style="color:#16215a">
            {{ [project.funder_name ? `Bailleur : ${project.funder_name}` : '', project.geographic_zone ? `Zone : ${project.geographic_zone}` : ''].filter(Boolean).join(' · ') }}
          </p>
          <div class="flex items-center gap-2 mt-2">
            <span v-if="project.archived_at" class="badge badge-neutral text-xs">Archivé</span>
            <span v-else class="badge text-xs" :class="projectStatusBadge(project.status)">{{ projectStatusLabel(project.status) }}</span>
            <span v-if="project.project_type" class="badge badge-brand text-xs">{{ project.project_type_label }}</span>
            <button v-if="isManager" class="text-xs font-semibold hover:underline" style="color:#16215a" @click="toggleTypeSelector">
              {{ project.project_type ? 'Changer le type' : 'Définir un type de projet' }}
            </button>
          </div>
        </div>
        <div class="flex items-center gap-3">
          <div v-if="canGenerateReport" class="relative" data-purpose="activity-report-menu">
            <button class="btn-secondary" type="button" :disabled="downloadingReport" @click="activityReportMenuOpen = !activityReportMenuOpen">
              {{ downloadingReport ? 'Génération...' : 'Rapport d\'activité' }}
            </button>
            <Transition name="report-menu">
              <div v-if="activityReportMenuOpen" class="card-sm report-format-panel" @click.stop>
                <button class="menu-item" type="button" @click="downloadProjectReport('activities', 'pdf')">PDF</button>
                <button class="menu-item" type="button" @click="downloadProjectReport('activities', 'excel')">Excel</button>
              </div>
            </Transition>
          </div>
          <div v-if="canGenerateReport" class="relative" data-purpose="full-report-menu">
            <button class="btn-secondary" type="button" :disabled="downloadingReport" @click="fullReportMenuOpen = !fullReportMenuOpen">
              {{ downloadingReport ? 'Génération...' : 'Rapport complet' }}
            </button>
            <Transition name="report-menu">
              <div v-if="fullReportMenuOpen" class="card-sm report-format-panel" @click.stop>
                <button class="menu-item" type="button" @click="downloadProjectReport('full', 'pdf')">PDF</button>
                <button class="menu-item" type="button" @click="downloadProjectReport('full', 'excel')">Excel</button>
              </div>
            </Transition>
          </div>
          <NuxtLink v-if="canEditProject && !project.archived_at" :to="`/projects?edit=${project.id}`" class="btn-secondary">Modifier</NuxtLink>
          <button v-if="canDeleteProject && !project.archived_at" class="btn-secondary" style="color:#ba1a1a" @click="removeProject">Supprimer</button>
          <button v-if="canRestoreProject && project.archived_at" class="btn-primary" @click="restoreProject">Restaurer</button>
          <AIAssistantButton context-type="project" :context-id="project.id" label="Analyser avec l'IA" />
        </div>
      </div>
      <p v-if="reportError" class="text-xs font-medium" style="color:#ba1a1a">{{ reportError }}</p>

      <!-- A8 — Score de santé du projet (présentation inversée de risk_score). -->
      <ProjectHealthScore :project-id="project.id" :risk-score="project.risk_score" />

      <!-- Plan §1.5 — bloc "Informations administratives" : budget, dates,
           statut, type. Les champs étaient déjà en base mais jamais affichés
           sur la fiche (seulement sur les cartes de la liste). -->
      <div class="card grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
        <div>
          <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">Budget total</p>
          <p class="font-mono-label text-sm font-bold tabular-nums" style="color:#16215a">{{ formatProjectBudget(project.budget_total) }}</p>
        </div>
        <div>
          <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">Début</p>
          <p class="text-sm font-semibold" style="color:#16215a">{{ formatProjectDate(project.start_date) }}</p>
        </div>
        <div>
          <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">Fin</p>
          <p class="text-sm font-semibold" style="color:#16215a">{{ formatProjectDate(project.end_date) }}</p>
        </div>
        <div>
          <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">Statut</p>
          <p class="text-sm font-semibold" style="color:#16215a">{{ projectStatusLabel(project.status) }}</p>
        </div>
        <div>
          <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">Type</p>
          <p class="text-sm font-semibold" style="color:#16215a">{{ project.project_type_label || '—' }}</p>
        </div>
      </div>

      <!-- Sélecteur de type de projet (Partie E.5) — même catalogue que l'écran
           de création, pour les projets legacy sans type ou pour en changer. -->
      <div v-if="typeSelectorOpen" class="card space-y-3">
        <p class="text-xs" style="color:#8a9099">Le type de projet détermine les champs disponibles et les suggestions IA (budget, risques).</p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <button
            v-for="t in projectTypes"
            :key="t.key"
            type="button"
            class="type-card text-left"
            :class="{ 'type-card--selected': project.project_type === t.key }"
            :disabled="settingType"
            @click="setProjectType(t.key)"
          >
            <span class="text-sm font-semibold text-on-surface block">{{ t.label }}</span>
            <span class="text-xs mt-1 block" style="color:#8a9099">{{ t.description }}</span>
          </button>
        </div>
      </div>

      <!-- Quick nav to the separate Finance/KPI/Risques pages, pre-filtered on this project -->
      <div class="flex flex-wrap gap-2">
        <NuxtLink :to="`/finance?project=${project.id}`" class="btn-secondary">Voir les finances</NuxtLink>
        <NuxtLink :to="`/kpis?project=${project.id}`" class="btn-secondary">Voir les KPI</NuxtLink>
        <NuxtLink :to="`/risks?project=${project.id}`" class="btn-secondary">Voir les risques</NuxtLink>
      </div>

      <!-- Sous-onglets de la page projet — remplace l'ancien empilement
           vertical (Équipe/Objectifs/Activités/Calendrier/Discussion tout à
           la suite) par une navigation claire, une section à la fois. -->
      <div class="flex items-center gap-2 flex-wrap">
        <button
          v-for="tab in projectTabs"
          :key="tab.key"
          type="button"
          class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
          :style="activeSection === tab.key
            ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(22, 33, 90,0.3)'
            : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
          @click="activeSection = tab.key"
        >
          {{ tab.label }}
        </button>
      </div>

      <!-- Équipe du projet (Partie B) -->
      <div v-if="activeSection === 'team'" class="card">
        <div class="flex items-center justify-between mb-4">
          <h2 class="font-display font-semibold text-sm text-on-surface">Équipe du projet</h2>
          <button v-if="isManager" class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openAddMember">
            + Ajouter un membre
          </button>
        </div>

        <div v-if="!(project.members || []).length" class="text-xs" style="color:#8a9099">Aucun membre dans l'équipe.</div>
        <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <div v-for="m in project.members" :key="m.id" class="flex items-center justify-between p-3 rounded-xl" style="background:#ffffff;border:1px solid #e7e8ea">
            <div class="flex items-center gap-3 min-w-0">
              <div class="w-9 h-9 rounded-full flex items-center justify-center flex-shrink-0" style="background:#e7e8ea">
                <img v-if="m.avatar_url" :src="m.avatar_url" class="w-full h-full rounded-full object-cover" alt="" />
                <LucideIcon v-else name="User" class="w-4 h-4" style="color:#8a9099" />
              </div>
              <div class="min-w-0">
                <p class="text-sm font-semibold truncate" style="color:#16215a">{{ m.name }}</p>
                <p class="text-xs" style="color:#8a9099">{{ roleLabel(m.role) }}</p>
              </div>
            </div>
            <button v-if="isManager" class="text-xs font-semibold hover:underline flex-shrink-0" style="color:#ba1a1a" @click="removeMember(m)">
              Retirer
            </button>
          </div>
        </div>

        <!-- Add member picker -->
        <div v-if="addMemberOpen" class="mt-4 p-4 rounded-xl space-y-3" style="background:#ffffff;border:1px solid #e7e8ea">
          <p v-if="!availableMembers.length" class="text-xs" style="color:#8a9099">Tous les membres de l'organisation font déjà partie de l'équipe.</p>
          <div v-else class="flex flex-wrap gap-2">
            <button
              v-for="u in availableMembers"
              :key="u.id"
              class="text-xs px-3 py-1.5 rounded-full"
              style="background:#fff;color:#8a9099;border:1px solid #e7e8ea"
              :disabled="addingMemberId === u.id"
              @click="addMember(u)"
            >
              + {{ u.name }} ({{ roleLabel(u.role) }})
            </button>
          </div>
          <button class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="addMemberOpen = false">Fermer</button>
        </div>
      </div>

      <!-- ═══ Objectifs (vue d'ensemble, sans les activités imbriquées) ═══ -->
      <div v-if="activeSection === 'objectives'" class="card">
        <div class="flex items-center justify-between mb-4 flex-wrap gap-2">
          <h2 class="font-display font-semibold text-sm text-on-surface">Objectifs</h2>
          <button class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openCreateGoal">+ Nouvel objectif</button>
        </div>

        <!-- Groupes d'objectifs -->
        <div class="flex items-center gap-2 flex-wrap mb-4">
          <button
            class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
            :style="activeGroup === null
              ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
            @click="activeGroup = null"
          >
            Tous
          </button>
          <button
            v-for="group in goalGroups"
            :key="group.id"
            class="font-mono-label text-label-sm px-4 py-2 rounded-full transition-all duration-200"
            :style="activeGroup === group.id
              ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600;box-shadow:0 2px 10px rgba(136,69,49,0.3)'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
            @click="activeGroup = group.id"
          >
            {{ group.name }} ({{ group.goals_count }})
          </button>
          <button class="font-mono-label text-label-sm px-3 py-2 rounded-full" style="color:#16215a;border:1px dashed #e7e8ea" @click="groupFormOpen = !groupFormOpen">
            + Groupe
          </button>
          <div v-if="groupFormOpen" class="flex items-center gap-2">
            <input v-model="newGroupName" class="input-field text-sm" style="padding-top:8px;padding-bottom:8px;width:180px" placeholder="Nom du groupe" @keyup.enter="createGroup" />
            <button class="btn-secondary" style="padding:6px 12px" @click="createGroup">Ajouter</button>
          </div>
        </div>

        <!-- Formulaire création/édition d'objectif -->
        <div v-if="goalFormOpen" data-goal-form-anchor class="card-sm space-y-3 mb-4">
          <h3 class="text-sm font-semibold text-on-surface">{{ editingGoalId ? "Modifier l'objectif" : 'Nouvel objectif' }}</h3>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Titre</label>
              <input v-model="goalForm.title" class="input-field" placeholder="ex: Réduire la malnutrition infantile de 20%" />
            </div>
            <div class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Description (optionnel)</label>
              <!-- Plan §3.6 — éditeur de texte enrichi (remplace le textarea). -->
              <RichTextEditor v-model="goalForm.description" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Groupe</label>
              <select v-model="goalForm.goal_group_id" class="input-field">
                <option :value="null">Aucun</option>
                <option v-for="g in goalGroups" :key="g.id" :value="g.id">{{ g.name }}</option>
              </select>
            </div>
            <div>
              <!-- Plan §3.2 — recherche du responsable (mono-sélection avec recherche). -->
              <UserMultiSelect
                label="Responsable"
                single
                :users="orgUsers"
                :model-value="goalForm.owner_id"
                placeholder="Rechercher un responsable..."
                @update:model-value="goalForm.owner_id = $event"
              />
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Échéance</label>
              <input v-model="goalForm.due_date" type="date" class="input-field" :min="editingGoalId ? undefined : todayInput" />
            </div>
            <div>
              <!-- Plan §E — chaîne de résultats à 3 niveaux. Seul "Résultat
                   Attendu" peut recevoir des activités. -->
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Niveau</label>
              <select v-model="goalForm.level" class="input-field">
                <option v-for="opt in goalLevelOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Objectif parent</label>
              <select v-model="goalForm.parent_goal_id" class="input-field">
                <option :value="null">Aucun</option>
                <option v-for="g in parentGoalOptions" :key="g.id" :value="g.id">{{ g.title }}</option>
              </select>
            </div>
          </div>
          <p v-if="goalFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ goalFormError }}</p>
          <div class="flex gap-2">
            <button class="btn-primary" :disabled="savingGoal" @click="saveGoal">
              {{ savingGoal ? 'Enregistrement...' : (editingGoalId ? 'Enregistrer' : 'Créer') }}
            </button>
            <button class="btn-secondary" @click="goalFormOpen = false">Annuler</button>
          </div>
        </div>

        <div v-if="loadingGoals" class="text-sm" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!goals.length" class="text-sm" style="color:#8a9099">Aucun objectif pour ce projet.</div>
        <template v-else>
          <!-- Timeline des objectifs (Partie C) -->
          <div class="mb-6 overflow-x-auto">
            <div class="flex items-start min-w-max pb-2">
              <template v-for="(goal, idx) in goals" :key="`tl-${goal.id}`">
                <button type="button" class="flex flex-col items-center gap-1.5 px-3 text-left flex-shrink-0" style="width:130px" @click="selectGoal(goal)">
                  <span class="w-4 h-4 rounded-full flex-shrink-0" :style="timelineDotStyle(goal)"></span>
                  <span class="text-[11px] font-semibold text-center truncate w-full" style="color:#16215a">{{ goal.title || goal.name }}</span>
                  <span class="text-[10px]" style="color:#8a9099">{{ goal.due_date ? formatDate(goal.due_date) : 'Sans échéance' }}</span>
                  <span class="text-[10px] font-semibold" style="color:#16215a">{{ Math.round(goal.progress_percent) }}%</span>
                </button>
                <div v-if="idx < goals.length - 1" class="h-px flex-1 flex-shrink-0" style="background:#e7e8ea;min-width:24px;margin-top:7px"></div>
              </template>
            </div>
            <button v-if="selectedGoalId" type="button" class="text-xs font-semibold hover:underline" style="color:#16215a" @click="selectedGoalId = null">
              Afficher tous les objectifs
            </button>
          </div>

          <div class="space-y-3">
          <div
            v-for="goal in displayedGoals"
            :id="`goal-${goal.id}`"
            :key="goal.id"
            class="rounded-xl p-4"
            :style="selectedGoalId === goal.id ? 'border:2px solid #16215a' : 'border:1px solid #e7e8ea'"
          >
            <div class="flex items-center justify-between flex-wrap gap-2">
              <div>
                <h3 class="text-sm font-bold text-on-surface">
                  {{ goal.title || goal.name }}
                  <span class="badge badge-neutral text-[9px] align-middle ml-1">{{ goalLevelLabel(goal.level) }}</span>
                </h3>
                <p class="text-xs" style="color:#8a9099">{{ goal.computed_status }} · {{ Math.round(goal.progress_percent) }}%</p>
              </div>
              <div class="flex items-center gap-3">
                <div class="progress-track w-32 h-1.5">
                  <div class="progress-fill h-1.5" :style="`width:${goal.progress_percent}%`"></div>
                </div>
                <button class="text-xs font-semibold" style="color:#16215a" @click="openLinkModal(goal)">
                  {{ goal.activities?.length || 0 }} activité(s) · Gérer
                </button>
                <button class="text-xs font-semibold" style="color:#4a8fa8" @click="openKpiLinkModal(goal)">
                  {{ goal.kpis?.length || 0 }} KPI · Gérer
                </button>
                <template v-if="isManager">
                  <button class="text-[10px] font-semibold hover:underline" style="color:#8a9099" @click="openEditGoal(goal)">Modifier</button>
                  <button class="text-[10px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeGoal(goal)">Supprimer</button>
                </template>
              </div>
            </div>
          </div>
          </div>
        </template>

        <!-- Modale liaison Goal ↔ Activités -->
        <div v-if="linkModalGoal" class="quick-modal-backdrop" @click="linkModalGoal = null">
          <div class="quick-modal card" @click.stop>
            <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Rattacher des activités — {{ linkModalGoal.title }}</h3>
            <p class="text-xs mb-3" style="color:#8a9099">
              Une activité appartient toujours à un seul objectif. Cocher une activité déjà rattachée à un autre objectif la <strong>déplace</strong> ici — décocher une activité déjà présente ici n'a pas d'effet (pour la retirer, rattachez-la à un autre objectif depuis cette même fenêtre, ouverte sur cet autre objectif).
            </p>
            <div class="space-y-2 mb-4" style="max-height:280px;overflow-y:auto">
              <label v-for="act in projectActivities" :key="act.id" class="flex items-center gap-2 text-sm">
                <input type="checkbox" :value="act.id" v-model="linkSelection" />
                <span>{{ act.name }}</span>
                <span v-if="act.goal_id && act.goal_id !== linkModalGoal.id" class="font-mono-label text-[10px]" style="color:#4a8fa8">
                  actuellement : {{ goals.find(g => g.id === act.goal_id)?.title || 'autre objectif' }}
                </span>
                <span class="badge ml-auto" :class="act.status === 'completed' ? 'badge-success' : 'badge-neutral'">{{ act.status }}</span>
              </label>
              <p v-if="!projectActivities.length" class="text-xs" style="color:#8a9099">Aucune activité dans ce projet.</p>
            </div>
            <div class="flex gap-2 justify-end">
              <button class="btn-secondary" @click="linkModalGoal = null">Annuler</button>
              <button class="btn-primary" :disabled="linking" @click="saveLinkedActivities">{{ linking ? 'Enregistrement...' : 'Enregistrer' }}</button>
            </div>
          </div>
        </div>

        <!-- Modale liaison Goal ↔ KPI -->
        <div v-if="kpiLinkModalGoal" class="quick-modal-backdrop" @click="kpiLinkModalGoal = null">
          <div class="quick-modal card" @click.stop>
            <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Lier des KPI — {{ kpiLinkModalGoal.title }}</h3>
            <p class="text-xs mb-3" style="color:#8a9099">
              Si des activités ET des KPI sont liés, la progression de l'objectif est la moyenne des deux.
            </p>
            <div class="space-y-2 mb-4" style="max-height:280px;overflow-y:auto">
              <label v-for="kpi in projectKpis" :key="kpi.id" class="flex items-center gap-2 text-sm">
                <input type="checkbox" :value="kpi.id" v-model="kpiLinkSelection" />
                <span>{{ kpi.name }}</span>
                <span class="font-mono-label text-[10px] ml-auto" style="color:#8a9099">{{ kpi.current_value }}/{{ kpi.target_value }} {{ kpi.unit }}</span>
              </label>
              <p v-if="!projectKpis.length" class="text-xs" style="color:#8a9099">Aucun KPI dans ce projet.</p>
            </div>
            <div class="flex gap-2 justify-end">
              <button class="btn-secondary" @click="kpiLinkModalGoal = null">Annuler</button>
              <button class="btn-primary" :disabled="linkingKpis" @click="saveLinkedKpis">{{ linkingKpis ? 'Enregistrement...' : 'Enregistrer' }}</button>
            </div>
          </div>
        </div>
      </div>

      <!-- Modale "Signaler un blocage" — utilisée depuis l'onglet Activités,
           placée hors du v-if de section pour rester disponible quel que
           soit l'onglet actif au moment du clic. -->
      <div v-if="blockingActivity" class="quick-modal-backdrop" @click="blockingActivity = null">
        <div class="quick-modal card" @click.stop>
          <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Signaler un blocage — {{ blockingActivity.name }}</h3>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Motif du blocage</label>
          <textarea v-model="blockReason" class="input-field" rows="3" placeholder="ex: en attente de pièces détachées..."></textarea>
          <p v-if="blockError" class="text-xs font-medium mt-2" style="color:#ba1a1a">{{ blockError }}</p>
          <div class="flex gap-2 justify-end mt-4">
            <button class="btn-secondary" @click="blockingActivity = null">Annuler</button>
            <button class="btn-primary" :disabled="submittingBlock" @click="submitBlock">{{ submittingBlock ? 'Envoi...' : 'Signaler' }}</button>
          </div>
        </div>
      </div>

      <!-- ═══ Activités (liste à plat, plus imbriquée sous chaque objectif) ═══ -->
      <div v-if="activeSection === 'activities'" class="card">
        <div class="flex items-center justify-between mb-4 flex-wrap gap-2">
          <h2 class="font-display font-semibold text-sm text-on-surface">Activités</h2>
          <div class="flex items-center gap-2 flex-wrap">
            <div class="flex rounded-lg overflow-hidden" style="border:1px solid #e7e8ea">
              <button
                type="button"
                class="px-3 py-1.5 text-xs font-semibold"
                :style="viewMode === 'liste' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
                @click="viewMode = 'liste'"
              >Cartes</button>
              <button
                type="button"
                class="px-3 py-1.5 text-xs font-semibold"
                :style="viewMode === 'tableau' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
                @click="viewMode = 'tableau'"
              >Liste</button>
              <button
                type="button"
                class="px-3 py-1.5 text-xs font-semibold"
                :style="viewMode === 'gantt' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
                @click="viewMode = 'gantt'"
              >Gantt</button>
            </div>
            <button class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openCreateActivity">+ Nouvelle activité</button>
          </div>
        </div>

        <!-- KPI Activités & Délais -->
        <div v-if="loadingActivityKpis" class="text-xs mb-4" style="color:#8a9099">Chargement des indicateurs...</div>
        <div v-else class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
          <div class="card-sm text-center">
            <p class="text-xl font-bold font-display" style="color:#16215a">{{ activityKpis.execution_rate ?? 0 }}%</p>
            <p class="text-[11px]" style="color:#8a9099">Taux d'exécution</p>
          </div>
          <div class="card-sm text-center">
            <p class="text-xl font-bold font-display" style="color:#16215a">{{ activityKpis.deadline_compliance_rate ?? 0 }}%</p>
            <p class="text-[11px]" style="color:#8a9099">Respect des échéances</p>
          </div>
          <div class="card-sm text-center">
            <p class="text-xl font-bold font-display" style="color:#4a8fa8">{{ activityKpis.avg_delay_days ?? 0 }}j</p>
            <p class="text-[11px]" style="color:#8a9099">Retard moyen</p>
          </div>
          <div class="card-sm text-center">
            <p class="text-xl font-bold font-display" style="color:#ba1a1a">{{ activityKpis.stale_over_14_days_count ?? 0 }}</p>
            <p class="text-[11px]" style="color:#8a9099">Sans MAJ depuis 14j</p>
          </div>
        </div>

        <!-- Filtre statut -->
        <div class="flex items-center gap-2 flex-wrap mb-4">
          <button
            v-for="opt in activityStatusFilters"
            :key="opt.key"
            class="font-mono-label text-label-sm px-3 py-1.5 rounded-full transition-all duration-200"
            :style="activityStatusFilter === opt.key
              ? 'background:linear-gradient(135deg,#16215a,#16215a);color:#ffffff;font-weight:600'
              : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
            @click="activityStatusFilter = opt.key"
          >
            {{ opt.label }}
          </button>
        </div>

        <!-- Formulaire création/édition d'activité -->
        <div v-if="activityFormOpen" class="card-sm space-y-3 mb-4">
          <h3 class="text-sm font-semibold text-on-surface">{{ editingActivityId ? "Modifier l'activité" : 'Nouvelle activité' }}</h3>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
              <input v-model="activityForm.name" class="input-field" placeholder="Nom de l'activité" />
            </div>
            <div v-if="editingActivityId" class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Description (optionnel)</label>
              <!-- Plan §3.6 — éditeur de texte enrichi (remplace le textarea). -->
              <RichTextEditor v-model="activityForm.description" />
            </div>
            <div v-if="!editingActivityId" class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Objectif — Résultat Attendu (obligatoire)</label>
              <!-- Plan §E — seuls les objectifs de niveau "Résultat Attendu"
                   peuvent recevoir une activité (contrainte API §E). La liste
                   affiche TOUS les objectifs du projet, tous sélectionnables :
                   choisir un objectif d'un autre niveau déclenche une
                   proposition de le promouvoir en "Résultat Attendu" plutôt
                   que de le laisser inatteignable derrière une option grisée. -->
              <select v-model="activityForm.goal_id" class="input-field" :disabled="!goals.length" @change="onActivityGoalPicked">
                <option value="" disabled>Choisir un objectif...</option>
                <option v-for="goal in goals" :key="goal.id" :value="goal.id">{{ goal.title }}{{ goal.level && goal.level !== 'result' ? ` (${goalLevelLabel(goal.level)})` : '' }}</option>
              </select>
              <p v-if="!goals.length" class="text-xs mt-1" style="color:#8a9099">
                Ce projet n'a pas encore d'objectif.
                <button type="button" class="font-semibold underline" style="color:#16215a" @click="createResultGoalFromActivity">Créer un objectif de résultat</button>
              </p>
              <p v-else class="text-xs mt-1" style="color:#8a9099">
                Seul un objectif "Résultat Attendu" peut être utilisé ici — en choisir un autre niveau vous proposera de le convertir.
              </p>
            </div>
            <div v-if="!editingActivityId">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Début</label>
              <input v-model="activityForm.start_date" type="date" class="input-field" :min="todayInput" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Échéance</label>
              <input v-model="activityForm.end_date" type="date" class="input-field" :min="editingActivityId ? undefined : (activityForm.start_date || todayInput)" />
            </div>
            <div v-if="editingActivityId">
              <!-- À la création, une activité démarre toujours 'pending' — ce
                   n'est pas au coordinateur de préjuger du statut avant même
                   que le travail commence. Seule la modification (par un
                   manager) permet de le changer manuellement ici ; l'ASSIGNÉ,
                   lui, fait évoluer le statut via son propre suivi (case à
                   cocher/blocage) dans "Mon travail". -->
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Statut</label>
              <select v-model="activityForm.status" class="input-field">
                <option value="pending">En attente</option>
                <option value="in_progress">En cours</option>
                <option value="blocked">Bloquée</option>
                <option value="awaiting_validation">En attente de validation</option>
                <option value="completed">Terminée</option>
                <option value="cancelled">Annulée</option>
              </select>
            </div>
            <div>
              <!-- Plan §F — budget prévu de l'activité, distinct des dépenses
                   réelles (rattachées via Finance). -->
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Budget prévu (optionnel)</label>
              <select v-model="activityForm.budget_line_id" class="input-field">
                <option value="">Aucun</option>
                <option v-for="b in budgetLines" :key="b.id" :value="b.id">{{ b.category }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Indicateur lié (optionnel)</label>
              <select v-model="activityForm.kpi_id" class="input-field">
                <option value="">Aucun</option>
                <option v-for="k in projectKpis" :key="k.id" :value="k.id">{{ k.name }}</option>
              </select>
            </div>
            <div v-if="!editingActivityId" class="md:col-span-2">
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Collaborateurs (optionnel)</label>
              <div class="flex flex-wrap gap-1.5">
                <label
                  v-for="m in project.members || []"
                  :key="m.id"
                  class="text-[10px] px-2 py-1 rounded-full cursor-pointer"
                  :style="activityForm.assignee_ids.includes(m.id)
                    ? 'background:rgba(136,69,49,0.12);color:#16215a;border:1px solid rgba(136,69,49,0.4);font-weight:600'
                    : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
                  @click="activityForm.assignee_ids = activityForm.assignee_ids.includes(m.id)
                    ? activityForm.assignee_ids.filter((id) => id !== m.id)
                    : [...activityForm.assignee_ids, m.id]"
                >
                  {{ m.name }}
                </label>
                <p v-if="!(project.members || []).length" class="text-[10px]" style="color:#8a9099">Aucun membre dans l'équipe.</p>
              </div>
            </div>
          </div>
          <p v-if="activityFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ activityFormError }}</p>
          <div class="flex gap-2">
            <button class="btn-primary" :disabled="savingActivity || (!editingActivityId && !resultLevelGoals.length)" @click="saveActivity">
              {{ savingActivity ? 'Enregistrement...' : (editingActivityId ? 'Enregistrer' : 'Créer') }}
            </button>
            <button class="btn-secondary" @click="activityFormOpen = false">Annuler</button>
          </div>
        </div>

        <div v-if="loadingGoals" class="text-sm" style="color:#8a9099">Chargement...</div>
        <div v-else-if="!filteredActivities.length" class="text-sm" style="color:#8a9099">Aucune activité pour ce projet.</div>
        <GanttChart v-else-if="viewMode === 'gantt'" :goals="goals" />

        <!-- Vue Liste (tableau) — complète les cartes détaillées pour
             parcourir beaucoup d'activités d'un coup d'œil ; l'édition fine
             (avancement, blocage, assignation) reste dans la vue Cartes. -->
        <div v-else-if="viewMode === 'tableau'" class="table-container">
          <table class="w-full text-left border-collapse">
            <thead>
              <tr>
                <th class="table-header px-6 py-4">Activité</th>
                <th class="table-header px-6 py-4">Objectif</th>
                <th class="table-header px-6 py-4">Statut</th>
                <th class="table-header px-6 py-4">Progression</th>
                <th class="table-header px-6 py-4">Échéance</th>
                <th class="table-header px-6 py-4">Assigné(e)s</th>
                <th class="table-header px-6 py-4"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="activity in filteredActivities" :key="activity.id" style="border-top:1px solid #f0f1f3">
                <td class="px-6 py-4 font-semibold text-sm" style="color:#16215a">{{ activity.name }}</td>
                <td class="px-6 py-4 text-xs" style="color:#4a8fa8">{{ activity.goal_title || '—' }}</td>
                <td class="px-6 py-4"><span class="badge text-xs" :class="statusBadge(activity.status)">{{ statusLabel(activity.status) }}</span></td>
                <td class="px-6 py-4">
                  <div class="flex items-center gap-2">
                    <div class="progress-track h-2" style="width:80px">
                      <div class="progress-fill h-2" :style="`width:${activity.progress}%`"></div>
                    </div>
                    <span class="font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ activity.progress }}%</span>
                  </div>
                </td>
                <td class="px-6 py-4 text-xs" style="color:#8a9099">{{ formatDate(activity.end_date) }}</td>
                <td class="px-6 py-4 text-xs" style="color:#8a9099">{{ assigneeNamesLabel(activity) }}</td>
                <td class="px-6 py-4">
                  <button v-if="isManager" class="text-[11px] font-semibold hover:underline" style="color:#8a9099" @click="openEditActivity(activity)">Modifier</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <div v-for="activity in filteredActivities" :key="activity.id" class="card-sm space-y-2">
            <div class="flex items-center justify-between">
              <p class="text-sm font-semibold text-on-surface truncate">{{ activity.name }}</p>
              <span class="badge text-xs" :class="statusBadge(activity.status)">{{ statusLabel(activity.status) }}</span>
            </div>
            <p v-if="activity.goal_title" class="text-[10px]" style="color:#4a8fa8">Objectif : {{ activity.goal_title }}</p>
            <p v-if="activity.budget_line?.category" class="text-[10px]" style="color:#8a9099">Ligne budgétaire : {{ activity.budget_line.category }}</p>
            <p class="text-xs" style="color:#8a9099">{{ formatDate(activity.start_date) }} → {{ formatDate(activity.end_date) }}</p>

            <AIAssistantButton v-if="isLate(activity)" context-type="activity" :context-id="activity.id" label="Rattraper ce retard" />

            <div class="flex items-center gap-2">
              <button
                type="button"
                class="flex-shrink-0"
                :disabled="!canEditProgress(activity) || activity.status === 'awaiting_validation'"
                :title="activity.status === 'awaiting_validation'
                  ? 'Soumission terrain en attente de validation S&E — voir Collecte terrain'
                  : (activity.status === 'completed' ? 'Marquer à faire' : 'Marquer réalisé')"
                @click="toggleCompletion(activity)"
              >
                <LucideIcon
                  :name="activity.status === 'completed' ? 'CheckCircle' : (activity.status === 'awaiting_validation' ? 'Clock' : 'Circle')"
                  class="w-4 h-4"
                  :style="activity.status === 'completed' ? 'color:#2e7d32' : (activity.status === 'awaiting_validation' ? 'color:#c98a2c' : 'color:#8a9099')"
                />
              </button>
              <div class="progress-track flex-1 h-1.5">
                <div class="progress-fill h-1.5" :style="`width:${activity.progress}%`"></div>
              </div>
              <input
                type="number" min="0" max="100"
                class="input-field w-16 text-xs"
                style="padding:4px 6px"
                :value="activity.progress"
                :disabled="!canEditProgress(activity)"
                @change="updateProgress(activity, $event.target.value)"
                @keydown.enter.prevent="$event.target.blur()"
              />
              <span class="text-xs" style="color:#8a9099">%</span>
            </div>

            <!-- L'assigné(e) fait évoluer le statut lui-même, au fil de son
                 travail — signaler/lever un blocage, pas seulement cocher
                 "terminé". Même autorisation que la case à cocher ci-dessus
                 (canEditProgress : managers OU la personne assignée). -->
            <div v-if="canEditProgress(activity) && !['completed', 'cancelled'].includes(activity.status)" class="flex items-center gap-2">
              <button
                v-if="activity.status !== 'blocked'"
                type="button"
                class="text-[10px] font-semibold hover:underline"
                style="color:#ba1a1a"
                @click="openBlockPrompt(activity)"
              >
                Signaler un blocage
              </button>
              <button
                v-else
                type="button"
                class="text-[10px] font-semibold hover:underline"
                style="color:#2e7d32"
                @click="unblockActivity(activity)"
              >
                Débloquer (reprendre le travail)
              </button>
            </div>

            <div v-if="isManager">
              <!-- ActivityController::update() (this select's endpoint) is
                   gated by the 'update' policy, manager-only — unlike
                   progress/toggle-completion below, which assignees can
                   also touch on their own task via 'updateProgress'. -->
              <label class="block text-[10px] font-semibold text-on-surface mb-1">Statut</label>
              <select
                class="input-field text-xs w-full"
                style="padding:4px 8px"
                :value="activity.status"
                @change="updateActivityStatus(activity, $event.target.value)"
              >
                <option value="pending">En attente</option>
                <option value="in_progress">En cours</option>
                <option value="blocked">Bloquée</option>
                <option value="awaiting_validation">En attente de validation</option>
                <option value="completed">Terminée</option>
                <option value="cancelled">Annulée</option>
              </select>
            </div>

            <div v-if="isManager">
              <label class="block text-[10px] font-semibold text-on-surface mb-1">Assigné(e)s</label>
              <div class="flex flex-wrap gap-1.5">
                <label
                  v-for="m in project.members || []"
                  :key="m.id"
                  class="text-[10px] px-2 py-1 rounded-full cursor-pointer"
                  :style="(activity.assignee_ids || []).includes(m.id)
                    ? 'background:rgba(136,69,49,0.12);color:#16215a;border:1px solid rgba(136,69,49,0.4);font-weight:600'
                    : 'background:#fff;color:#8a9099;border:1px solid #e7e8ea'"
                  @click="toggleAssignee(activity, m.id)"
                >
                  {{ m.name }}
                </label>
                <p v-if="!(project.members || []).length" class="text-[10px]" style="color:#8a9099">Aucun membre dans l'équipe.</p>
              </div>
            </div>
            <p v-else-if="activity.responsible" class="text-[10px]" style="color:#8a9099">Responsable : {{ activity.responsible.name }}</p>

            <!-- Relance manuelle des assigné(e)s en retard (Priorité 3) -->
            <div v-if="isManager && isActivityOverdue(activity) && overdueAssignees(activity).length">
              <label class="block text-[10px] font-semibold mb-1" style="color:#ba1a1a">En retard — Relancer</label>
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="person in overdueAssignees(activity)"
                  :key="person.id"
                  type="button"
                  class="text-[10px] px-2 py-1 rounded-full"
                  style="background:rgba(186,26,26,0.08);color:#ba1a1a;border:1px solid rgba(186,26,26,0.3)"
                  :disabled="reminding[`${activity.id}-${person.id}`]"
                  @click="remindAssignee(activity, person)"
                >
                  Relancer {{ person.name }}
                </button>
              </div>
            </div>

            <!-- Rapport de clôture automatique (Priorité 1) -->
            <div v-if="closureReport(activity)" class="p-2.5 rounded-lg space-y-2" style="background:rgba(74, 143, 168,0.06);border:1px solid rgba(74, 143, 168,0.2)">
              <div class="flex items-center gap-1.5">
                <span class="badge badge-success text-[9px]" style="padding:2px 8px">Rapport de clôture</span>
                <span class="text-[9px]" style="color:#8a9099">{{ formatDate(closureReport(activity).generated_at) }}</span>
              </div>
              <p class="text-[10px]" style="color:#8a9099;white-space:pre-wrap">{{ closureReport(activity).content }}</p>
              <textarea
                class="input-field text-[10px]"
                style="padding:6px"
                rows="2"
                placeholder="Observations complémentaires..."
                :value="closureReport(activity).manual_notes"
                :disabled="!canEditProgress(activity)"
                @change="saveManualNotes(closureReport(activity), $event.target.value)"
              ></textarea>
            </div>

            <!-- Preuves terrain (5.7/5.8) : rend visible le lien activity_id
                 déjà utilisé en interne par la détection anti-duplication de
                 photo, jusqu'ici invisible dans toute l'UI web. -->
            <div style="border-top:1px solid #e7e8ea" class="pt-1.5">
              <button
                type="button"
                class="text-[10px] font-semibold hover:underline flex items-center gap-1"
                style="color:#16215a"
                @click="toggleEvidence(activity)"
              >
                <LucideIcon :name="expandedEvidenceId === activity.id ? 'ChevronDown' : 'ChevronRight'" class="w-3 h-3" />
                Preuves terrain{{ activityEvidence[activity.id] ? ` (${activityEvidence[activity.id].length})` : '' }}
              </button>
              <div v-if="expandedEvidenceId === activity.id" class="mt-2 space-y-1.5">
                <p v-if="loadingEvidence && !activityEvidence[activity.id]" class="text-[10px]" style="color:#8a9099">Chargement...</p>
                <p v-else-if="!activityEvidence[activity.id]?.length" class="text-[10px]" style="color:#8a9099">Aucune soumission terrain rattachée à cette activité pour le moment.</p>
                <div
                  v-for="sub in activityEvidence[activity.id]"
                  :key="sub.id"
                  class="p-2 rounded-lg space-y-1.5"
                  style="background:#ffffff"
                >
                  <div class="flex items-center justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-[11px] font-semibold text-on-surface truncate">{{ sub.form?.name || 'Formulaire' }} · {{ sub.agent?.name || 'Agent' }}</p>
                      <p class="text-[10px]" style="color:#8a9099">{{ formatDate(sub.created_at) }}</p>
                    </div>
                    <span class="badge text-[9px] flex-shrink-0" :class="submissionStatusMeta[sub.status]?.badge || 'badge-neutral'">
                      {{ submissionStatusMeta[sub.status]?.label || sub.status }}
                    </span>
                  </div>
                  <!-- Photos soumises — visibles directement, sans clic supplémentaire. -->
                  <div v-if="sub.photo_urls?.length" class="flex flex-wrap gap-1.5">
                    <a v-for="(url, i) in sub.photo_urls" :key="i" :href="url" target="_blank" rel="noopener">
                      <img :src="url" class="w-12 h-12 object-cover rounded-md" style="border:1px solid #e7e8ea" alt="Photo soumise" />
                    </a>
                  </div>
                </div>
              </div>
            </div>

            <div v-if="isManager" class="flex items-center gap-3 pt-1" style="border-top:1px solid #e7e8ea">
              <button class="text-[10px] font-semibold hover:underline" style="color:#8a9099" @click="openEditActivity(activity)">Modifier</button>
              <button class="text-[10px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeActivity(activity)">Supprimer</button>
            </div>
          </div>
        </div>
      </div>

      <!-- Cadre logique / Cadre de résultats (§5.2) : composition des niveaux
           de la chaîne de résultats (hiérarchie §5.1) avec les KPI existants. -->
      <div v-if="activeSection === 'logframe'" class="card">
        <div class="flex items-center justify-between mb-4 flex-wrap gap-2">
          <h2 class="font-display font-semibold text-sm text-on-surface">Cadre logique</h2>
          <button v-if="isManager" class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openLogframeEntry()">
            + Ajouter une entrée
          </button>
        </div>

        <p v-if="logframeLoading" class="text-xs" style="color:#8a9099">Chargement...</p>
        <p v-else-if="!logframeEntries.length" class="text-xs" style="color:#8a9099">
          Aucune entrée. Composez la chaîne de résultats en reliant vos objectifs (hiérarchie Objectif Global → Spécifique) et vos indicateurs KPI existants.
        </p>
        <div v-else class="space-y-5">
          <div v-for="group in logframeGroups" :key="group.level" class="space-y-2">
            <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">
              {{ logframeLevelLabel(group.level) }}
            </p>
            <div v-for="entry in group.entries" :key="entry.id" class="p-3 rounded-xl" style="background:#ffffff;border:1px solid #e7e8ea">
              <div class="flex items-center justify-between gap-2 flex-wrap">
                <div class="min-w-0 flex-1">
                  <p class="text-sm font-semibold" style="color:#16215a">
                    {{ entry.goal ? entry.goal.title : entry.kpi ? entry.kpi.name : 'Entrée sans libellé' }}
                  </p>
                  <p class="text-xs mt-0.5" style="color:#8a9099">
                    <template v-if="entry.goal">Objectif relié</template>
                    <template v-if="entry.kpi">
                      <span v-if="entry.goal"> · </span>
                      Indicateur : {{ entry.kpi.name }} ({{ formatLogframeNumber(entry.kpi.current_value) }} / {{ formatLogframeNumber(entry.kpi.target_value) }} {{ entry.kpi.unit }})
                    </template>
                    <template v-if="!entry.goal && !entry.kpi">Aucun objectif ni indicateur relié</template>
                  </p>
                  <p v-if="entry.means_of_verification" class="text-xs mt-1" style="color:#4a8fa8">Moyen de vérification : {{ entry.means_of_verification }}</p>
                  <p v-if="entry.assumptions" class="text-xs mt-0.5" style="color:#8a9099">Hypothèses : {{ entry.assumptions }}</p>
                </div>
                <div v-if="isManager" class="flex items-center gap-3 flex-shrink-0">
                  <button class="text-xs font-semibold hover:underline" style="color:#16215a" @click="openLogframeEntry(entry)">Modifier</button>
                  <button class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="removeLogframeEntry(entry)">Supprimer</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- A5 — Tableau de bord prédictif : rassemble les AIRecommendation déjà
           calculées (retard prévisible, KPI hors trajectoire, réduction
           budgétaire suggérée, risque d'échec) dans un seul écran dédié,
           plutôt que dispersées dans le panneau "Insights IA" du dashboard.
           Aucun nouveau calcul — uniquement une présentation. -->
      <div v-if="activeSection === 'predictions'" class="card">
        <div class="flex items-center justify-between mb-4">
          <h2 class="font-display font-semibold text-sm text-on-surface">Tableau de bord prédictif</h2>
          <button class="text-xs font-semibold hover:underline" style="color:#16215a" :disabled="loadingPredictions" @click="loadPredictions">
            {{ loadingPredictions ? 'Actualisation...' : 'Actualiser' }}
          </button>
        </div>
        <p v-if="loadingPredictions" class="text-xs" style="color:#8a9099">Chargement...</p>
        <p v-else-if="!predictions.length" class="text-xs" style="color:#8a9099">
          Aucune prédiction active — recalculées chaque nuit à partir de l'avancement réel du projet.
        </p>
        <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <div v-for="p in predictions" :key="p.id" class="p-4 rounded-xl" style="border:1px solid #e7e8ea">
            <div class="flex items-center justify-between gap-2 mb-2">
              <span class="badge text-xs" :class="predictionBadge(p.parsed.priority)">{{ p.parsed.priority }}</span>
              <span class="text-[10px]" style="color:#8a9099">{{ Math.round((p.confidence || 0) * 100) }}% de confiance</span>
            </div>
            <p class="text-sm font-semibold" style="color:#16215a">{{ p.parsed.title }}</p>
            <p class="text-xs mt-1" style="color:#8a9099">{{ p.parsed.description }}</p>
            <div class="flex justify-end mt-3">
              <button
                v-if="predictionActionTab(p)"
                class="text-xs font-semibold hover:underline"
                style="color:#4a8fa8"
                @click="activeSection = predictionActionTab(p)"
              >{{ predictionActionLabel(p) }}</button>
            </div>
          </div>
        </div>
      </div>

      <div v-if="activeSection === 'calendar'" class="card">
        <h2 class="font-display font-semibold text-sm text-on-surface mb-4">Calendrier des activités</h2>
        <MonthCalendar :items="calendarItems" />
      </div>      <!-- Discussion du projet (portée depuis activities.vue) -->
      <!-- A1 — "Climat bénéficiaires" : répartition du sentiment des
           retours des 30 derniers jours, chargée à la demande au premier
           passage sur cet onglet. -->
      <div v-if="activeSection === 'discussion' && sentimentSummary" class="card">
        <h2 class="font-display font-semibold text-sm text-on-surface mb-3">Climat des échanges (30 derniers jours)</h2>
        <div v-if="sentimentSummary.total_analyzed === 0" class="text-xs" style="color:#8a9099">Pas encore assez de retours analysés.</div>
        <template v-else>
          <div class="flex flex-wrap gap-4 mb-3">
            <span class="text-xs"><span class="font-mono-label font-bold" style="color:#2e7d32">{{ sentimentSummary.counts.positive }}</span> positifs</span>
            <span class="text-xs"><span class="font-mono-label font-bold" style="color:#8a9099">{{ sentimentSummary.counts.neutral }}</span> neutres</span>
            <span class="text-xs"><span class="font-mono-label font-bold" style="color:#c9963a">{{ sentimentSummary.counts.negative }}</span> négatifs</span>
            <span class="text-xs"><span class="font-mono-label font-bold" style="color:#ba1a1a">{{ sentimentSummary.counts.tense }}</span> tendus</span>
          </div>
          <div v-if="sentimentSummary.needs_attention.length" class="space-y-1.5">
            <p class="text-[10px] font-semibold uppercase tracking-wide" style="color:#8a9099">À surveiller</p>
            <p v-for="item in sentimentSummary.needs_attention" :key="item.id" class="text-xs" style="color:#16215a">
              <span class="badge text-[10px]" :class="item.sentiment === 'tense' ? 'badge-error' : 'badge-warning'">{{ item.sentiment === 'tense' ? 'Tendu' : 'Négatif' }}</span>
              {{ item.excerpt }} <span style="color:#8a9099">— {{ item.author }}</span>
            </p>
          </div>
        </template>
      </div>

      <div v-if="activeSection === 'discussion'" id="comments" class="card">
        <h2 class="font-display font-semibold text-sm text-on-surface mb-4">Discussion</h2>
        <CommentsPanel :endpoint="`/v1/projects/${project.id}/comments`" />
      </div>

      <!-- Cadre logique — modal d'ajout/édition (§5.2) -->
      <div v-if="logframeModalOpen" class="quick-modal-backdrop" @click="logframeModalOpen = false">
        <div class="quick-modal card" @click.stop>
          <h3 class="font-display font-semibold text-sm mb-4" style="color:#16215a">
            {{ logframeEditing ? 'Modifier l\'entrée' : 'Ajouter une entrée au cadre logique' }}
          </h3>

          <div class="space-y-3">
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Niveau</label>
              <select v-model="logframeForm.level" class="input-field">
                <option v-for="lvl in logframeLevels" :key="lvl" :value="lvl">{{ logframeLevelLabel(lvl) }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Objectif relié (optionnel)</label>
              <select v-model="logframeForm.goal_id" class="input-field">
                <option value="">— Aucun objectif —</option>
                <option v-for="g in logframeGoalsByLevel" :key="g.id" :value="g.id">
                  {{ goalLevelPrefix(g) }}{{ g.title }}
                </option>
              </select>
            </div>
            <div>
              <div class="flex items-center justify-between mb-1.5">
                <label class="block text-xs font-semibold text-on-surface">Indicateur KPI relié (optionnel)</label>
                <button v-if="isManager" class="text-xs font-semibold" style="color:#4a8fa8" @click="openCreateKpiFromLogframe">+ Nouveau KPI</button>
              </div>
              <select v-model="logframeForm.kpi_id" class="input-field">
                <option value="">— Aucun indicateur —</option>
                <option v-for="k in projectKpis" :key="k.id" :value="k.id">{{ k.name }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Moyens de vérification</label>
              <textarea v-model="logframeForm.means_of_verification" class="input-field" rows="2" placeholder="Rapports, enquêtes, collecte terrain…"></textarea>
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Hypothèses</label>
              <textarea v-model="logframeForm.assumptions" class="input-field" rows="2" placeholder="Conditions préalables pour que la chaîne tienne…"></textarea>
            </div>

            <p v-if="logframeError" class="text-xs font-medium" style="color:#ba1a1a">{{ logframeError }}</p>
            <div class="flex gap-2 mt-2">
              <button class="btn-primary" :disabled="savingLogframe" @click="saveLogframeEntry">
                {{ savingLogframe ? 'Enregistrement...' : 'Enregistrer' }}
              </button>
              <button class="btn-secondary" @click="logframeModalOpen = false">Annuler</button>
            </div>
          </div>
        </div>
      </div>

      <!-- Mini-modal "Nouveau KPI", ouverte depuis le cadre logique (§5.2) —
           mêmes champs que la page /kpis, pour ne pas quitter la composition
           de la chaîne de résultats en cours. -->
      <div v-if="createKpiOpen" class="quick-modal-backdrop" @click="createKpiOpen = false">
        <div class="quick-modal card" @click.stop>
          <h3 class="font-display font-semibold text-sm mb-4" style="color:#16215a">Nouveau KPI</h3>

          <div class="space-y-3">
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
              <input v-model="createKpiForm.name" class="input-field" placeholder="ex: Points d'eau réhabilités" />
            </div>
            <div class="flex gap-3">
              <div class="flex-1">
                <label class="block text-xs font-semibold text-on-surface mb-1.5">Valeur cible</label>
                <input v-model.number="createKpiForm.target_value" type="number" min="0" class="input-field" />
              </div>
              <div class="flex-1">
                <label class="block text-xs font-semibold text-on-surface mb-1.5">Unité</label>
                <input v-model="createKpiForm.unit" class="input-field" placeholder="ex: points d'eau" />
              </div>
            </div>
            <div>
              <label class="block text-xs font-semibold text-on-surface mb-1.5">Fréquence de suivi</label>
              <select v-model="createKpiForm.frequency" class="input-field">
                <option value="daily">Quotidienne</option>
                <option value="weekly">Hebdomadaire</option>
                <option value="monthly">Mensuelle</option>
                <option value="quarterly">Trimestrielle</option>
                <option value="yearly">Annuelle</option>
              </select>
            </div>

            <p v-if="createKpiError" class="text-xs font-medium" style="color:#ba1a1a">{{ createKpiError }}</p>
            <div class="flex gap-2 mt-2">
              <button class="btn-primary" :disabled="savingKpi" @click="saveCreateKpiFromLogframe">
                {{ savingKpi ? 'Création...' : 'Créer et relier' }}
              </button>
              <button class="btn-secondary" @click="createKpiOpen = false">Annuler</button>
            </div>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'

definePageMeta({ layout: 'default' })

const route = useRoute()
const { currentUser, me } = useAuth()

// On ne programme pas une échéance dans le passé — le sélecteur grise les
// dates antérieures à aujourd'hui sur les formulaires de création (objectif,
// activité). Ne s'applique pas à la modification : une activité déjà en
// cours peut légitimement avoir une échéance passée à corriger.
const todayInput = new Date().toISOString().slice(0, 10)

// ── Téléchargement de rapports (Activité / Complet) ──────────────────────
// Matches ReportPolicy::CAN_GENERATE exactly (coordinator/se_manager/
// accountant/super_admin) — mêmes boutons que le rapport budgétaire déjà
// présent sur finance.vue, réutilisant le même composable.
const canGenerateReport = computed(() => ['coordinator', 'se_manager', 'accountant', 'super_admin'].includes(currentUser.value?.role))
const { generateAndDownload, downloading: downloadingReport, error: reportError } = useReportDownload()
const activityReportMenuOpen = ref(false)
const fullReportMenuOpen = ref(false)

const closeReportMenusOnOutsideClick = (e) => {
  if (activityReportMenuOpen.value && !e.target.closest('[data-purpose="activity-report-menu"]')) activityReportMenuOpen.value = false
  if (fullReportMenuOpen.value && !e.target.closest('[data-purpose="full-report-menu"]')) fullReportMenuOpen.value = false
}
onMounted(() => document.addEventListener('click', closeReportMenusOnOutsideClick))
onBeforeUnmount(() => document.removeEventListener('click', closeReportMenusOnOutsideClick))

const downloadProjectReport = async (type, format) => {
  activityReportMenuOpen.value = false
  fullReportMenuOpen.value = false
  const label = type === 'full' ? 'Rapport complet' : "Rapport d'activité"
  await generateAndDownload(route.params.id, {
    type,
    format,
    title: `${label} — ${project.value?.name || ''} — ${new Date().toLocaleDateString('fr-FR')}`,
  })
}

const project = ref(null)
const goals = ref([])
const loading = ref(true)
const loadingGoals = ref(true)

// Plan §E — une Activité ne peut se rattacher qu'à un objectif de niveau
// "Résultat Attendu" (result) : le sélecteur de création ne propose que
// ceux-là. goal.level est absent (undefined) sur les objectifs créés avant
// ce champ, tous fonctionnellement des 'result' (voir la migration
// backend) — donc traités comme tels ici aussi, par cohérence.
const resultLevelGoals = computed(() => goals.value.filter((g) => !g.level || g.level === 'result'))

// Local, per-activity assignee_ids cache (the goals endpoint doesn't return
// assignees — fetched lazily the first time the manager view needs them).
const assigneeIdsByActivity = ref({})

// ── Sous-onglets de la page projet ───────────────────────────────────────
  const projectTabs = [
    { key: 'team', label: 'Équipe' },
    { key: 'objectives', label: 'Objectifs' },
    { key: 'activities', label: 'Activités' },
    { key: 'logframe', label: 'Cadre logique' },
    { key: 'predictions', label: 'Prédictions' },
    { key: 'calendar', label: 'Calendrier' },
    { key: 'discussion', label: 'Discussion' },
  ]
const activeSection = ref('objectives')

// "Cadre logique" is one of 6 sous-onglets but was being fetched
// unconditionally on every project-detail page load regardless of whether
// the user ever opens that tab — loaded lazily on first visit instead.
const logframeLoaded = ref(false)
watch(activeSection, (section) => {
  if (section === 'logframe' && !logframeLoaded.value) {
    logframeLoaded.value = true
    loadLogframe()
  }
  if (section === 'predictions' && !predictionsLoaded.value) {
    predictionsLoaded.value = true
    loadPredictions()
  }
  if (section === 'discussion' && !sentimentLoaded.value) {
    sentimentLoaded.value = true
    loadSentimentSummary()
  }
})

// A1 — climat bénéficiaires, chargé à la demande au premier passage sur l'onglet Discussion.
const sentimentLoaded = ref(false)
const sentimentSummary = ref(null)
const loadSentimentSummary = async () => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/comments/sentiment-summary`)
    sentimentSummary.value = res.data || null
  } catch {
    sentimentSummary.value = null
  }
}

// A5 — Tableau de bord prédictif : ne garde que les 4 types de recommandation
// réellement prédictifs (App\Console\Commands\ScanProjectPredictions), pas
// les autres types d'AIRecommendation qui pourraient exister par ailleurs.
const PREDICTIVE_TYPES = ['general_insight', 'activity_delay', 'budget_warning', 'kpi_trend']
const predictionsLoaded = ref(false)
const loadingPredictions = ref(false)
const predictions = ref([])

const parsePredictionContent = (content) => {
  try {
    const parsed = typeof content === 'string' ? JSON.parse(content) : content
    return {
      title: parsed?.title || 'Prédiction',
      description: parsed?.description || '',
      priority: (parsed?.priority || 'MEDIUM').toUpperCase(),
    }
  } catch {
    return { title: 'Prédiction', description: String(content || ''), priority: 'MEDIUM' }
  }
}

const loadPredictions = async () => {
  loadingPredictions.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/ai/recommendations`)
    const rows = res.data?.data || res.data || []
    predictions.value = rows
      .filter(r => PREDICTIVE_TYPES.includes(r.type) && !r.read_at)
      .map(r => ({ ...r, parsed: parsePredictionContent(r.content) }))
  } catch {
    predictions.value = []
  } finally {
    loadingPredictions.value = false
  }
}

const predictionBadge = (priority) => ({
  CRITICAL: 'badge-error',
  HIGH: 'badge-warning',
  MEDIUM: 'badge-brand',
}[priority] || 'badge-neutral')

// Un clic "Revoir le planning/le budget" doit amener directement à l'onglet
// concerné plutôt que de laisser la prédiction comme simple constat.
const predictionActionTab = (p) => ({
  activity_delay: 'activities',
  budget_warning: 'objectives',
  kpi_trend: 'objectives',
}[p.type] || null)

const predictionActionLabel = (p) => ({
  activity_delay: 'Revoir le planning',
  budget_warning: 'Revoir le budget',
  kpi_trend: 'Revoir les indicateurs',
}[p.type] || 'Revoir')

// ── KPI Activités & Délais (onglet Activités) ────────────────────────────
// loadingActivityKpis starts true so the stat row shows "Chargement..."
// instead of a misleading "0%" flash while the request is still in flight —
// on a slow connection/server that flash could last long enough to look
// permanently stuck rather than merely loading.
const activityKpis = ref({})
const loadingActivityKpis = ref(true)
const loadActivityKpis = async () => {
  loadingActivityKpis.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/activities/kpis`)
    activityKpis.value = res.data || {}
  } catch {
    activityKpis.value = {}
  } finally {
    loadingActivityKpis.value = false
  }
}

// Toutes les activités du projet, à plat (dédupliquées — une activité peut
// être liée à plusieurs objectifs), avec le nom de l'objectif pour contexte.
// Recalculée depuis `goals` déjà chargé : aucun second appel réseau, donc
// aucun risque de divergence avec l'onglet Objectifs. Garde la MÊME
// référence d'objet (pas de spread/copie) : updateProgress/toggleCompletion/
// toggleAssignee mutent l'activité en place sans recharger les objectifs —
// une copie casserait cette réactivité.
const allActivities = computed(() => {
  const byId = new Map()
  for (const goal of goals.value) {
    for (const activity of goal.activities || []) {
      if (!byId.has(activity.id)) {
        activity.goal_title = goal.title || goal.name
        byId.set(activity.id, activity)
      }
    }
  }
  return Array.from(byId.values())
})

const activityStatusFilters = [
  { key: 'all', label: 'Toutes' },
  { key: 'pending', label: 'En attente' },
  { key: 'in_progress', label: 'En cours' },
  { key: 'blocked', label: 'Bloquée' },
  { key: 'awaiting_validation', label: 'En attente de validation' },
  { key: 'completed', label: 'Terminée' },
  { key: 'cancelled', label: 'Annulée' },
]
const activityStatusFilter = ref('all')
const filteredActivities = computed(() => activityStatusFilter.value === 'all'
  ? allActivities.value
  : allActivities.value.filter((a) => a.status === activityStatusFilter.value))

const isManager = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))

// Matches ProjectPolicy exactly (update: coordinator/se_manager/super_admin;
// delete: coordinator/super_admin — se_manager can edit but not delete).
const canEditProject = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))
const canDeleteProject = computed(() => ['coordinator', 'super_admin'].includes(currentUser.value?.role))
// Plan §2.1 — restauration réservée au super_admin (ProjectPolicy::restore).
const canRestoreProject = computed(() => currentUser.value?.role === 'super_admin')

// ── Équipe du projet (Partie B) ──────────────────────────────────────────
const orgUsers = ref([])
const addMemberOpen = ref(false)
const addingMemberId = ref(null)

const roleLabels = {
  super_admin: 'Super administrateur',
  coordinator: 'Coordinateur',
  se_manager: 'Chargé S&E',
  field_agent: 'Agent terrain',
  accountant: 'Comptable',
  partner: 'Bailleur/Partenaire',
}
const roleLabel = (r) => roleLabels[r] || r

// ── Type de projet (Partie E.5) ──────────────────────────────────────────
const projectTypes = ref([])
const typeSelectorOpen = ref(false)
const settingType = ref(false)

const projectTypesLoaded = ref(false)
const loadProjectTypes = async () => {
  try {
    const res = await apiFetch('/v1/project-types')
    projectTypes.value = res.data || []
    projectTypesLoaded.value = true
  } catch {
    projectTypes.value = []
  }
}

// The type selector is opt-in (a manager clicks "Changer le type") — most
// project-detail visits never open it, so its catalogue is fetched lazily
// on first open rather than unconditionally on every page load.
const toggleTypeSelector = () => {
  typeSelectorOpen.value = !typeSelectorOpen.value
  if (typeSelectorOpen.value && !projectTypesLoaded.value) {
    loadProjectTypes()
  }
}

const setProjectType = async (key) => {
  settingType.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}`, { method: 'PUT', body: { project_type: key } })
    // Merge only — ProjectController::update()'s response doesn't eager-load
    // `members`, and replacing project.value wholesale would blank that
    // section out until the next full reload.
    project.value = { ...project.value, project_type: res.data.project_type, project_type_label: res.data.project_type_label }
    typeSelectorOpen.value = false
  } catch (error) {
    alert(error?.data?.message || 'Impossible de définir le type de projet.')
  } finally {
    settingType.value = false
  }
}

const projectStatusMap = {
  planning: { label: 'Planifié', badge: 'badge-planned' },
  active: { label: 'En cours', badge: 'badge-brand' },
  on_hold: { label: 'En pause', badge: 'badge-warning' },
  completed: { label: 'Terminé', badge: 'badge-success' },
  cancelled: { label: 'Annulé', badge: 'badge-error' },
}
const projectStatusLabel = (s) => projectStatusMap[s]?.label || s
const projectStatusBadge = (s) => projectStatusMap[s]?.badge || 'badge-neutral'

const availableMembers = computed(() => {
  const memberIds = new Set((project.value?.members || []).map((m) => m.id))
  return orgUsers.value.filter((u) => !memberIds.has(u.id))
})

const loadOrgUsers = async () => {
  try {
    const res = await apiFetch('/v1/users?per_page=100')
    orgUsers.value = res.data || []
  } catch {
    // Some roles can't list users — the picker is simply empty for them.
    orgUsers.value = []
  }
}

const openAddMember = () => {
  addMemberOpen.value = !addMemberOpen.value
}

const addMember = async (user) => {
  addingMemberId.value = user.id
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/team`, { method: 'POST', body: { user_id: user.id } })
    project.value = res.data
  } catch {
    // Left in the "available" list — the user can retry.
  } finally {
    addingMemberId.value = null
  }
}

const removeMember = async (member) => {
  const confirmed = await useConfirm().confirm({
    title: `Retirer ${member.name} de l'équipe du projet ?`,
    description: 'Ses activités assignées redeviendront non assignées.',
    confirmLabel: 'Retirer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/team/${member.id}`, { method: 'DELETE' })
    project.value = res.data
    await loadGoals()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de retirer ce membre.')
  }
}

const statusMap = {
  pending: { label: 'À faire', badge: 'badge-neutral' },
  in_progress: { label: 'En cours', badge: 'badge-brand' },
  blocked: { label: 'Bloquée', badge: 'badge-error' },
  // Plan §G — soumission terrain en attente de validation S&E ; la clôture
  // (toggle/complete) est refusée par l'API tant que ce statut est actif,
  // voir field/review.vue pour l'écran de validation.
  awaiting_validation: { label: 'En attente de validation', badge: 'badge-warning' },
  completed: { label: 'Terminée', badge: 'badge-success' },
  cancelled: { label: 'Annulée', badge: 'badge-warning' },
}
const statusLabel = (s) => statusMap[s]?.label || s
const statusBadge = (s) => statusMap[s]?.badge || 'badge-neutral'
const formatDate = (v) => v ? new Date(v).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' }) : '—'

// Plan §3.6 — la description peut contenir du HTML (éditeur enrichi) ;
// l'affichage en lecture le réduit à du texte pur (jamais de v-html brut).
const plainText = (value) => {
  if (!value) return ''
  if (typeof document === 'undefined') return value.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()
  const el = document.createElement('div')
  el.innerHTML = value
  return el.textContent || ''
}

// Plan §1.5 — formats du bloc "Informations administratives" (budget + dates).
const formatProjectBudget = (value) => value ? `${(value / 1000000).toFixed(1)}M FCFA` : '—'
const formatProjectDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'

const canEditProgress = (activity) => {
  if (isManager.value) return true
  if (activity.responsible?.id === currentUser.value?.id) return true
  return (assigneeIdsByActivity.value[activity.id] || []).includes(currentUser.value?.id)
}

const isLate = (act) => act.is_blocked || act.status === 'blocked' || (!['completed', 'awaiting_validation'].includes(act.status) && act.end_date && new Date(act.end_date) < new Date())

// ── Groupes d'objectifs (portés depuis goals.vue) ────────────────────────
const goalGroups = ref([])
const activeGroup = ref(null)
const groupFormOpen = ref(false)
const newGroupName = ref('')

const loadGoalGroups = async () => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/goal-groups`)
    goalGroups.value = res.data || []
  } catch {
    goalGroups.value = []
  }
}

const createGroup = async () => {
  if (!newGroupName.value.trim()) return
  await apiFetch(`/v1/projects/${route.params.id}/goal-groups`, { method: 'POST', body: { name: newGroupName.value } })
  newGroupName.value = ''
  groupFormOpen.value = false
  await loadGoalGroups()
}

// ── Création/édition d'objectif (portée depuis goals.vue) ────────────────
const goalFormOpen = ref(false)
const editingGoalId = ref(null)
const savingGoal = ref(false)
const goalFormError = ref('')
// Plan §E — chaîne de résultats à 3 niveaux : le défaut 'result' préserve
// le comportement historique (un objectif créé sans précision porte des
// activités, comme avant l'existence de ce champ).
const goalForm = reactive({ title: '', description: '', goal_group_id: null, owner_id: null, due_date: '', level: 'result', parent_goal_id: null })

const goalLevelOptions = [
  { value: 'global', label: 'Objectif Général (Impact)' },
  { value: 'specific', label: 'Objectif Spécifique (Outcome)' },
  { value: 'result', label: 'Résultat Attendu (porte des activités)' },
]
const goalLevelShortLabels = { global: 'Impact', specific: 'Outcome', result: 'Résultat attendu' }
const goalLevelLabel = (level) => goalLevelShortLabels[level] || goalLevelShortLabels.result

const openCreateGoal = () => {
  editingGoalId.value = null
  goalForm.title = ''
  goalForm.description = ''
  goalForm.goal_group_id = null
  goalForm.owner_id = null
  goalForm.due_date = ''
  goalForm.level = 'result'
  goalForm.parent_goal_id = null
  goalFormError.value = ''
  goalFormOpen.value = true
}

// Sortie de secours depuis le formulaire d'activité bloqué (menu "Objectif"
// désactivé faute de "Résultat Attendu") : Objectifs et Activités sont deux
// sections distinctes de la page, pas visibles en même temps — sans ce
// raccourci l'utilisateur reste coincé devant un menu désactivé sans savoir
// où aller pour le débloquer.
const createResultGoalFromActivity = () => {
  activityFormOpen.value = false
  activeSection.value = 'objectives'
  openCreateGoal()
  nextTick(() => {
    document.querySelector('[data-goal-form-anchor]')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  })
}

const openEditGoal = (goal) => {
  editingGoalId.value = goal.id
  goalForm.title = goal.title || goal.name || ''
  goalForm.description = goal.description || ''
  goalForm.goal_group_id = goal.goal_group_id
  goalForm.owner_id = goal.owner_id
  goalForm.due_date = toDateInput(goal.due_date)
  goalForm.level = goal.level || 'result'
  goalForm.parent_goal_id = goal.parent_goal_id || null
  goalFormError.value = ''
  goalFormOpen.value = true
}

// Un objectif ne peut pas être son propre parent (déjà refusé par l'API,
// filtré ici pour ne pas même le proposer).
const parentGoalOptions = computed(() => goals.value.filter((g) => g.id !== editingGoalId.value))

const saveGoal = async () => {
  savingGoal.value = true
  goalFormError.value = ''
  try {
    if (editingGoalId.value) {
      await apiFetch(`/v1/projects/${route.params.id}/goals/${editingGoalId.value}`, { method: 'PUT', body: { ...goalForm } })
    } else {
      await apiFetch(`/v1/projects/${route.params.id}/goals`, { method: 'POST', body: { ...goalForm } })
    }
    goalFormOpen.value = false
    await loadGoals()
  } catch (error) {
    goalFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingGoal.value = false
  }
}

const removeGoal = async (goal) => {
  const label = goal.title || goal.name
  const confirmed = await useConfirm().confirm({
    title: `Supprimer l'objectif "${label}" ?`,
    description: 'Cette action est irréversible.',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${route.params.id}/goals/${goal.id}`, { method: 'DELETE' })
    await loadGoals()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer cet objectif.')
  }
}

// ── Liaison Goal ↔ Activités / KPI (portée depuis goals.vue) ─────────────
const projectActivities = ref([])
const projectKpis = ref([])

const loadKpis = async () => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/kpis`)
    projectKpis.value = res.data || []
  } catch {
    projectKpis.value = []
  }
}

// Plan §F — budget prévu de l'activité (sélecteur sur le formulaire de
// création). Best-effort : un field_agent (pas d'accès à budgets()) verra
// simplement le sélecteur vide plutôt qu'une erreur bloquante.
const budgetLines = ref([])
const loadBudgetLines = async () => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/finance/budgets`)
    budgetLines.value = res.data || []
  } catch {
    budgetLines.value = []
  }
}

const linkModalGoal = ref(null)
const linkSelection = ref([])
const linking = ref(false)

const openLinkModal = (goal) => {
  linkModalGoal.value = goal
  linkSelection.value = (goal.activities || []).map((a) => a.id)
}

const saveLinkedActivities = async () => {
  linking.value = true
  try {
    await apiFetch(`/v1/projects/${route.params.id}/goals/${linkModalGoal.value.id}/activities`, {
      method: 'PUT',
      body: { activity_ids: linkSelection.value },
    })
    linkModalGoal.value = null
    await loadGoals()
  } finally {
    linking.value = false
  }
}

const kpiLinkModalGoal = ref(null)
const kpiLinkSelection = ref([])
const linkingKpis = ref(false)

const openKpiLinkModal = (goal) => {
  kpiLinkModalGoal.value = goal
  kpiLinkSelection.value = (goal.kpis || []).map((k) => k.id)
}

const saveLinkedKpis = async () => {
  linkingKpis.value = true
  try {
    await apiFetch(`/v1/projects/${route.params.id}/goals/${kpiLinkModalGoal.value.id}/kpis`, {
      method: 'PUT',
      body: { kpi_ids: kpiLinkSelection.value },
    })
    kpiLinkModalGoal.value = null
    await loadGoals()
  } finally {
    linkingKpis.value = false
  }
}

// ── Mini-création KPI depuis le cadre logique — même endpoint que /kpis,
// mais relie directement le nouvel indicateur à l'entrée en cours d'édition
// plutôt que de faire quitter la composition de la chaîne de résultats.
const createKpiOpen = ref(false)
const savingKpi = ref(false)
const createKpiError = ref('')
const createKpiForm = reactive({ name: '', target_value: null, unit: '', frequency: 'monthly' })

const openCreateKpiFromLogframe = () => {
  createKpiForm.name = ''
  createKpiForm.target_value = null
  createKpiForm.unit = ''
  createKpiForm.frequency = 'monthly'
  createKpiError.value = ''
  createKpiOpen.value = true
}

const saveCreateKpiFromLogframe = async () => {
  savingKpi.value = true
  createKpiError.value = ''
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/kpis`, {
      method: 'POST',
      body: {
        type: 'project',
        name: createKpiForm.name,
        target_value: createKpiForm.target_value,
        unit: createKpiForm.unit,
        frequency: createKpiForm.frequency,
      },
    })
    await loadKpis()
    logframeForm.kpi_id = res.data?.id ? String(res.data.id) : ''
    createKpiOpen.value = false
  } catch (error) {
    createKpiError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingKpi.value = false
  }
}

// ── Création/édition/suppression d'activité (portées depuis activities.vue) ─
const activityFormOpen = ref(false)
const editingActivityId = ref(null)
const savingActivity = ref(false)
const activityFormError = ref('')
// Plan §F — budget prévu, KPI lié et collaborateurs, capturés dès la
// création plutôt que via un aller-retour séparé après coup.
const activityForm = reactive({ name: '', description: '', goal_id: '', start_date: '', end_date: '', status: 'pending', budget_line_id: '', kpi_id: '', assignee_ids: [] })

const loadActivities = async () => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/activities`)
    projectActivities.value = res.data || []

    // GoalController::WITH now eager-loads activities.assignees directly, so
    // loadGoals() is self-sufficient — this is now just a secondary sync,
    // keeping the flat list's own assignee cache consistent for the parts
    // of this page (isAssignedToMe, toggleAssignee) that read it directly.
    for (const activity of projectActivities.value) {
      assigneeIdsByActivity.value[activity.id] = (activity.assignees || []).map((a) => a.id)
    }
    for (const goal of goals.value) {
      for (const activity of goal.activities || []) {
        activity.assignee_ids = assigneeIdsByActivity.value[activity.id] || activity.assignee_ids || []
      }
    }
  } catch {
    projectActivities.value = []
  }
}

const toDateInput = (value) => value ? new Date(value).toISOString().slice(0, 10) : ''

const openCreateActivity = () => {
  editingActivityId.value = null
  activityForm.name = ''
  activityForm.description = ''
  // Plan §E — seul un objectif "Résultat Attendu" peut recevoir une activité.
  activityForm.goal_id = resultLevelGoals.value[0]?.id || ''
  activityForm.start_date = ''
  activityForm.end_date = ''
  activityForm.status = 'pending'
  activityForm.budget_line_id = ''
  activityForm.kpi_id = ''
  activityForm.assignee_ids = []
  // Cahier des charges hierarchy : une activité appartient toujours à un
  // objectif — sans objectif existant, la création est bloquée côté backend.
  activityFormError.value = resultLevelGoals.value.length
    ? ''
    : "Créez d'abord un objectif de niveau \"Résultat Attendu\" dans l'onglet Objectifs — une activité doit obligatoirement en dépendre."
  activityFormOpen.value = true
}

// Choisir un objectif d'un niveau incompatible propose une conversion
// immédiate plutôt qu'un blocage silencieux — évite le détour par l'onglet
// Objectifs pour ce qui n'est qu'un changement d'un seul champ.
const onActivityGoalPicked = async () => {
  const goal = goals.value.find((g) => g.id === activityForm.goal_id)
  if (!goal || !goal.level || goal.level === 'result') return

  const confirmed = await useConfirm().confirm({
    title: `Convertir "${goal.title}" en objectif de résultat ?`,
    description: `Cet objectif est actuellement de niveau "${goalLevelLabel(goal.level)}". Seul le niveau "Résultat Attendu" peut porter des activités — le convertir pour l'utiliser ici ?`,
    confirmLabel: 'Convertir et utiliser',
    color: 'neutral',
  })
  if (!confirmed) {
    activityForm.goal_id = ''
    return
  }
  try {
    await apiFetch(`/v1/projects/${route.params.id}/goals/${goal.id}`, { method: 'PUT', body: { level: 'result' } })
    await loadGoals()
    activityForm.goal_id = goal.id
    activityFormError.value = ''
  } catch (error) {
    alert(error?.data?.message || 'Impossible de convertir cet objectif.')
    activityForm.goal_id = ''
  }
}

const openEditActivity = (activity) => {
  editingActivityId.value = activity.id
  activityForm.name = activity.name
  activityForm.description = activity.description || ''
  activityForm.end_date = toDateInput(activity.end_date)
  activityForm.status = activity.status
  activityForm.budget_line_id = activity.budget_line_id || ''
  activityForm.kpi_id = activity.kpi_id || ''
  activityFormError.value = ''
  activityFormOpen.value = true
}

const saveActivity = async () => {
  savingActivity.value = true
  activityFormError.value = ''
  try {
    if (editingActivityId.value) {
      const { name, description, end_date, status, budget_line_id, kpi_id } = activityForm
      await apiFetch(`/v1/projects/${route.params.id}/activities/${editingActivityId.value}`, {
        method: 'PUT',
        body: { name, description, end_date, status, budget_line_id: budget_line_id || null, kpi_id: kpi_id || null },
      })
    } else {
      await apiFetch(`/v1/projects/${route.params.id}/activities`, {
        method: 'POST',
        body: { ...activityForm, budget_line_id: activityForm.budget_line_id || null, kpi_id: activityForm.kpi_id || null },
      })
    }
    activityFormOpen.value = false
    await Promise.all([loadGoals(), loadActivities()])
  } catch (error) {
    activityFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingActivity.value = false
  }
}

const removeActivity = async (activity) => {
  const confirmed = await useConfirm().confirm({
    title: `Supprimer l'activité "${activity.name}" ?`,
    description: 'Cette action est irréversible.',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}`, { method: 'DELETE' })
    await Promise.all([loadGoals(), loadActivities()])
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer cette activité.')
  }
}

// Direct status change on the activity card — same PUT endpoint as the full
// edit form, but a single field so it applies immediately without opening
// the modal (Laravel only validates/updates fields actually present in the body).
const updateActivityStatus = async (activity, status) => {
  const previous = activity.status
  activity.status = status
  try {
    await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}`, {
      method: 'PUT',
      body: { status },
    })
    await Promise.all([loadGoals(), loadActivities()])
  } catch (error) {
    activity.status = previous
    alert(error?.data?.message || 'Impossible de changer le statut.')
  }
}

// ── Vue Liste / Gantt (Priorité 2) ───────────────────────────────────────
const viewMode = ref('liste')

// ── Timeline des objectifs (Partie C) ────────────────────────────────────
const selectedGoalId = ref(null)
const displayedGoals = computed(() => {
  let list = goals.value
  if (activeGroup.value !== null) list = list.filter((g) => g.goal_group_id === activeGroup.value)
  if (selectedGoalId.value) list = list.filter((g) => g.id === selectedGoalId.value)
  return list
})
const timelineDotStyle = (goal) => {
  const pct = goal.progress_percent || 0
  if (pct >= 100) return 'background:#2e7d32'
  if (pct > 0) return 'background:#16215a'
  return 'background:#e7e8ea'
}
const selectGoal = async (goal) => {
  selectedGoalId.value = selectedGoalId.value === goal.id ? null : goal.id
  await nextTick()
  document.getElementById(`goal-${goal.id}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}

// All activities across every goal, deduplicated (an activity can link to
// more than one goal), for the aggregated project calendar.
const calendarItems = computed(() => {
  const byId = new Map()
  for (const goal of goals.value) {
    for (const activity of goal.activities || []) {
      byId.set(activity.id, activity)
    }
  }
  return Array.from(byId.values())
})

const router = useRouter()

const removeProject = async () => {
  const confirmed = await useConfirm().confirm({
    title: `Supprimer le projet "${project.value.name}" ?`,
    description: "S'il contient des activités ou dépenses, il sera archivé (restaurable). Sinon, suppression définitive.",
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}`, { method: 'DELETE' })
    // Plan §2.1 — réponse différenciée archivage vs suppression définitive.
    alert(res?.deleted_permanently ? 'Projet supprimé définitivement.' : 'Projet archivé.')
    router.push('/projects')
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer ce projet.')
  }
}

const restoreProject = async () => {
  const confirmed = await useConfirm().confirm({
    title: `Restaurer le projet "${project.value.name}" ?`,
    confirmLabel: 'Restaurer',
  })
  if (!confirmed) return
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/restore`, { method: 'POST' })
    project.value = res.data
    alert('Projet restauré.')
  } catch (error) {
    alert(error?.data?.message || 'Impossible de restaurer ce projet.')
  }
}

const loadProject = async () => {
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}`)
    project.value = res.data
  } catch {
    project.value = null
  } finally {
    loading.value = false
  }
}

const loadGoals = async () => {
  loadingGoals.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/goals`)
    goals.value = res.data || []
    // The goals endpoint now eager-loads activities.assignees directly
    // (GoalController::WITH) — this is the primary source, no longer
    // dependent on loadActivities() having already run/won the race.
    for (const goal of goals.value) {
      for (const activity of goal.activities || []) {
        activity.assignee_ids = (activity.assignees || []).map((a) => a.id)
        assigneeIdsByActivity.value[activity.id] = activity.assignee_ids
      }
    }
  } catch {
    goals.value = []
  } finally {
    loadingGoals.value = false
  }
}

const updateProgress = async (activity, value) => {
  const progress = Math.max(0, Math.min(100, Number(value)))
  try {
    await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}/progress`, {
      method: 'PUT',
      body: { progress },
    })
    activity.progress = progress
  } catch {
    // Reverts visually on next reload — the input already reflects the
    // rejected value until then, acceptable for this lightweight inline editor.
  }
}

const toggleCompletion = async (activity) => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}/toggle-completion`, {
      method: 'PUT',
    })
    activity.status = res.data.status
    activity.progress = res.data.progress
    // Picks up the auto-generated/regenerated closure report (Priorité 1)
    // without a full goals reload.
    activity.reports = res.data.reports || []
  } catch (error) {
    alert(error?.data?.message || "Impossible de mettre à jour le statut de l'activité.")
  }
}

// ── Signaler / lever un blocage ───────────────────────────────────────────
// L'assigné(e) fait évoluer le statut lui-même au fil de son travail — le
// blocage n'est plus une décision réservée au manager (voir ActivityController
// ::block()/unblock(), autorisation 'updateProgress' comme la case à cocher
// et le % d'avancement ci-dessus).
const blockingActivity = ref(null)
const blockReason = ref('')
const blockError = ref('')
const submittingBlock = ref(false)

const openBlockPrompt = (activity) => {
  blockingActivity.value = activity
  blockReason.value = ''
  blockError.value = ''
}

const submitBlock = async () => {
  if (!blockReason.value.trim()) {
    blockError.value = 'Merci de préciser le motif du blocage.'
    return
  }
  submittingBlock.value = true
  blockError.value = ''
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/activities/${blockingActivity.value.id}/block`, {
      method: 'POST',
      body: { reason: blockReason.value },
    })
    blockingActivity.value.status = res.data.status
    blockingActivity.value = null
  } catch (error) {
    blockError.value = error?.data?.message || 'Impossible de signaler ce blocage.'
  } finally {
    submittingBlock.value = false
  }
}

const unblockActivity = async (activity) => {
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}/unblock`, { method: 'POST' })
    activity.status = res.data.status
  } catch (error) {
    alert(error?.data?.message || 'Impossible de lever ce blocage.')
  }
}

// ── Relance manuelle des assigné(e)s en retard (Priorité 3) ──────────────
const isActivityOverdue = (activity) =>
  !['completed', 'cancelled', 'awaiting_validation'].includes(activity.status) && !!activity.end_date && new Date(activity.end_date) < new Date()

const overdueAssignees = (activity) => {
  const ids = new Set(activity.assignee_ids || [])
  if (activity.responsible?.id) ids.add(activity.responsible.id)
  return (project.value?.members || []).filter((m) => ids.has(m.id))
}

// Vue Liste (tableau) des activités — noms plutôt qu'un simple compteur,
// même résolution assignee_ids -> project.members qu'overdueAssignees
// ci-dessus (mais sans se limiter au sous-ensemble "en retard").
const assigneeNamesLabel = (activity) => {
  const ids = new Set(activity.assignee_ids || [])
  if (activity.responsible?.id) ids.add(activity.responsible.id)
  const names = (project.value?.members || []).filter((m) => ids.has(m.id)).map((m) => m.name)
  return names.length ? names.join(', ') : '—'
}

const reminding = ref({})
const remindAssignee = async (activity, person) => {
  const key = `${activity.id}-${person.id}`
  reminding.value[key] = true
  try {
    await apiFetch(`/v1/activities/${activity.id}/remind/${person.id}`, { method: 'POST' })
    useToast().push('Relance envoyée', `${person.name} a été notifié(e) pour "${activity.name}".`)
  } catch (error) {
    alert(error?.data?.message || "Impossible d'envoyer la relance.")
  } finally {
    reminding.value[key] = false
  }
}

// ── Preuves terrain liées à l'activité (5.7/5.8) ─────────────────────────
// The activity_id link on a field submission already drives the duplicate-
// photo anti-fraud check server-side; this just exposes it in the UI, which
// no screen did before. Lazy-loaded per activity and cached once fetched.
const expandedEvidenceId = ref(null)
const activityEvidence = reactive({})
const loadingEvidence = ref(false)

const submissionStatusMeta = {
  pending: { label: 'En attente', badge: 'badge-neutral' },
  synced: { label: 'Synchronisée', badge: 'badge-brand' },
  validated: { label: 'Validée', badge: 'badge-success' },
  rejected: { label: 'Rejetée', badge: 'badge-error' },
  flagged_fraud: { label: 'Suspicion de fraude', badge: 'badge-warning' },
}

const toggleEvidence = async (activity) => {
  if (expandedEvidenceId.value === activity.id) {
    expandedEvidenceId.value = null
    return
  }
  expandedEvidenceId.value = activity.id
  if (activityEvidence[activity.id]) return

  loadingEvidence.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}/evidences`)
    activityEvidence[activity.id] = res.data || []
  } catch {
    activityEvidence[activity.id] = []
  } finally {
    loadingEvidence.value = false
  }
}

// ── Rapport de clôture automatique (Priorité 1) ──────────────────────────
const closureReport = (activity) => (activity.reports || []).find((r) => r.type === 'closure') || null

const saveManualNotes = async (report, value) => {
  try {
    await apiFetch(`/v1/activity-reports/${report.id}/notes`, {
      method: 'PUT',
      body: { manual_notes: value },
    })
    report.manual_notes = value
  } catch (error) {
    alert(error?.data?.message || "Impossible d'enregistrer les observations.")
  }
}

const toggleAssignee = async (activity, userId) => {
  const current = new Set(assigneeIdsByActivity.value[activity.id] || activity.assignee_ids || [])
  if (current.has(userId)) current.delete(userId)
  else current.add(userId)

  const userIds = Array.from(current)
  try {
    await apiFetch(`/v1/projects/${route.params.id}/activities/${activity.id}/assignees`, {
      method: 'PUT',
      body: { user_ids: userIds },
    })
    assigneeIdsByActivity.value[activity.id] = userIds
    activity.assignee_ids = userIds
  } catch {
    // Leave state unchanged on failure — the checkbox reflects the last confirmed state.
  }
}

// ── Cadre logique (§5.2) ────────────────────────────────────────────────
const logframeEntries = ref([])
const logframeLoading = ref(false)
const logframeModalOpen = ref(false)
const logframeEditing = ref(null)
const savingLogframe = ref(false)
const logframeError = ref('')
const logframeLevels = ['global', 'specific', 'result']
const logframeForm = reactive({ level: 'specific', goal_id: '', kpi_id: '', means_of_verification: '', assumptions: '' })

const logframeLevelLabel = (level) => ({
  global: 'Objectif global',
  specific: 'Objectifs spécifiques',
  result: 'Résultats attendus',
}[level] || level)

const logframeGoalsByLevel = computed(() => {
  const levelMap = { global: 'global', specific: 'specific', result: 'specific' }
  return (goals.value || []).filter((g) => g.level === levelMap[logframeForm.level])
})

const goalLevelPrefix = (g) => {
  if (g.level === 'global') return '🌍 '
  if (g.level === 'specific') return '• '
  return '— '
}

const logframeGroups = computed(() =>
  logframeLevels.map((level) => ({
    level,
    entries: logframeEntries.value.filter((e) => e.level === level),
  })).filter((g) => g.entries.length)
)

const formatLogframeNumber = (v) => Number(v ?? 0).toLocaleString('fr-FR', { maximumFractionDigits: 2 })

const loadLogframe = async () => {
  logframeLoading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${route.params.id}/logframe`)
    logframeEntries.value = res.data || []
  } catch {
    logframeEntries.value = []
  } finally {
    logframeLoading.value = false
  }
}

const openLogframeEntry = (entry = null) => {
  logframeEditing.value = entry
  logframeForm.level = entry?.level || 'specific'
  logframeForm.goal_id = entry?.goal_id ? String(entry.goal_id) : ''
  logframeForm.kpi_id = entry?.kpi_id ? String(entry.kpi_id) : ''
  logframeForm.means_of_verification = entry?.means_of_verification || ''
  logframeForm.assumptions = entry?.assumptions || ''
  logframeError.value = ''
  logframeModalOpen.value = true
}

const saveLogframeEntry = async () => {
  savingLogframe.value = true
  logframeError.value = ''
  try {
    const payload = {
      level: logframeForm.level,
      goal_id: logframeForm.goal_id || null,
      kpi_id: logframeForm.kpi_id || null,
      means_of_verification: logframeForm.means_of_verification || undefined,
      assumptions: logframeForm.assumptions || undefined,
    }
    if (logframeEditing.value) {
      await apiFetch(`/v1/projects/${route.params.id}/logframe/${logframeEditing.value.id}`, { method: 'PUT', body: payload })
    } else {
      await apiFetch(`/v1/projects/${route.params.id}/logframe`, { method: 'POST', body: payload })
    }
    logframeModalOpen.value = false
    await loadLogframe()
  } catch (error) {
    logframeError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingLogframe.value = false
  }
}

const removeLogframeEntry = async (entry) => {
  const confirmed = await useConfirm().confirm({
    title: 'Supprimer cette entrée du cadre logique ?',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  await apiFetch(`/v1/projects/${route.params.id}/logframe/${entry.id}`, { method: 'DELETE' })
  await loadLogframe()
}

onMounted(async () => {
  if (!currentUser.value) await me().catch(() => {})
  // loadProjectTypes()/loadLogframe() are deferred to first-open of the
  // type selector / "Cadre logique" tab respectively (see toggleTypeSelector
  // and the activeSection watcher above) — most visits never touch either.
  await Promise.all([loadProject(), loadGoals(), loadOrgUsers(), loadActivities(), loadGoalGroups(), loadKpis(), loadActivityKpis(), loadBudgetLines()])

  if (activeSection.value === 'logframe' && !logframeLoaded.value) {
    logframeLoaded.value = true
    loadLogframe()
  }

  // Deep-link from a comment/mention notification (CommentController) — the
  // Discussion card only exists once `project` has loaded AND the
  // "Discussion" sous-onglet is active (it's now behind a v-if like every
  // other section), so the router's default hash scroll can't be relied on
  // here; switch tab then scroll manually once ready instead.
  if (route.hash === '#comments') {
    activeSection.value = 'discussion'
    await nextTick()
    document.getElementById('comments')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }
})
</script>

<style scoped>
.report-format-panel {
  position: absolute;
  top: calc(100% + 8px);
  left: 0;
  width: 160px;
  z-index: 40;
  padding: 8px;
}
.menu-item {
  display: block;
  width: 100%;
  padding: 8px 10px;
  border-radius: 10px;
  font-size: 13px;
  font-weight: 500;
  color: #16215a;
  background: transparent;
  border: none;
  text-align: left;
  cursor: pointer;
  transition: background 0.15s ease;
}
.menu-item:hover { background: rgba(74, 143, 168, 0.08); }

.report-menu-enter-active, .report-menu-leave-active {
  transition: opacity 0.18s ease, transform 0.18s cubic-bezier(0.34,1.56,0.64,1);
}
.report-menu-enter-from, .report-menu-leave-to {
  opacity: 0;
  transform: translateY(-8px) scale(0.96);
}

.type-card {
  padding: 16px;
  border-radius: 1rem;
  border: 1px solid #e7e8ea;
  background: #fff;
  transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
  cursor: pointer;
}
.type-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(136, 69, 49, 0.1);
}
.type-card--selected {
  border-color: #16215a;
  background: rgba(136, 69, 49, 0.06);
  box-shadow: 0 6px 16px rgba(136, 69, 49, 0.14);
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
