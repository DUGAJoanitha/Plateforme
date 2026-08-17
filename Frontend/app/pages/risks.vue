<template>
  <div class="p-6 md:p-8 space-y-8 antialiased">
    <!-- §5.4 — onglet Hypothèses à côté de l'onglet Risques existant (l'UI
         Risques ci-dessous reste intégralement inchangée) -->
    <div class="flex rounded-lg overflow-hidden w-fit" style="border:1px solid #e7e8ea">
      <button
        class="px-4 py-2 text-sm font-semibold"
        :style="tab === 'risks' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
        @click="tab = 'risks'"
      >Risques</button>
      <button
        class="px-4 py-2 text-sm font-semibold"
        :style="tab === 'assumptions' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
        @click="tab = 'assumptions'"
      >Hypothèses</button>
    </div>

    <template v-if="tab === 'risks'">
    <div class="page-header">
      <div>
        <h1 class="page-title" style="text-wrap: balance;">Gestion des Risques</h1>
        <p class="page-subtitle" style="text-wrap: pretty;">Identifiez et suivez les risques associés à vos projets.</p>
      </div>
      <button class="btn-primary" :disabled="!selectedProjectId" @click="openCreate">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Déclarer un Risque
      </button>
    </div>

    <!-- Project selector -->
    <div class="flex items-center justify-between gap-3">
      <div class="flex items-center gap-3">
        <label class="text-xs font-semibold text-on-surface">Projet</label>
        <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="loadRisks">
          <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>
      <div class="flex rounded-lg overflow-hidden" style="border:1px solid #e7e8ea">
        <button
          class="px-3 py-1.5 text-xs font-semibold"
          :style="viewMode === 'list' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
          @click="viewMode = 'list'"
        >Liste</button>
        <button
          class="px-3 py-1.5 text-xs font-semibold"
          :style="viewMode === 'matrix' ? 'background:#16215a;color:#fff' : 'background:transparent;color:#16215a'"
          @click="viewMode = 'matrix'"
        >Matrice</button>
      </div>
    </div>

    <!-- Module 3 — moteur de recommandation : dès qu'un risque passe orange
         (HIGH) ou rouge (CRITICAL), la plateforme interroge l'historique des
         risques déjà résolus de l'organisation et propose ici la mesure qui
         avait fonctionné. Aucune carte n'apparaît s'il n'existe pas de
         résolution passée comparable — jamais de recommandation inventée. -->
    <div v-if="mitigationRecommendations.length" class="space-y-3">
      <div
        v-for="rec in mitigationRecommendations"
        :key="rec.id"
        class="card"
        style="border-left:4px solid #4a8fa8"
      >
        <div class="flex items-start justify-between gap-3 flex-wrap">
          <div class="flex-1 min-w-[240px]">
            <div class="flex items-center gap-2 flex-wrap">
              <span class="font-mono-label text-[10px] px-1.5 py-0.5 rounded" style="background:rgba(74,143,168,0.15);color:#4a8fa8">Recommandation IA</span>
              <span :class="['badge tabular-nums', levelBadge(rec.risk_level)]">{{ rec.risk_level }}</span>
            </div>
            <p class="text-sm font-semibold mt-2" style="color:#16215a;text-wrap:pretty">{{ rec.description }}</p>
            <p v-if="rec.source_project_name" class="text-xs mt-1" style="color:#8a9099">
              Source : « {{ rec.source_risk_title }} » ({{ rec.source_project_name }}) · confiance {{ Math.round((rec.confidence || 0) * 100) }} %
            </p>
          </div>
          <div class="flex gap-2 flex-shrink-0">
            <button
              v-if="isManager"
              class="btn-primary"
              :disabled="decidingRecommendationId === rec.id"
              @click="applyRecommendation(rec)"
            >
              {{ decidingRecommendationId === rec.id ? 'Application...' : 'Appliquer' }}
            </button>
            <button
              v-if="isManager"
              class="btn-secondary"
              :disabled="decidingRecommendationId === rec.id"
              @click="dismissRecommendation(rec)"
            >Ignorer</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Chart widgets — scoped to the selected project only -->
    <div v-if="selectedProjectId" class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <BarChartWidget
        title="Risques par niveau"
        :labels="['Faible', 'Moyen', 'Élevé', 'Critique']"
        :datasets="[{ label: 'Risques', data: riskLevelCounts, color: ['#2e7d32', '#c9963a', '#e08a3c', '#ba1a1a'] }]"
      />
      <div v-if="selectedProject" class="relative">
        <GaugeWidget
          title="Score de risque global du projet"
          subtitle="Recalculé automatiquement chaque nuit à partir des données réelles du projet."
          :value="selectedProject.risk_score || 0"
          :max="100"
          :thresholds="[{ upTo: 25, color: '#2e7d32' }, { upTo: 50, color: '#c9963a' }, { upTo: 75, color: '#e08a3c' }, { upTo: Infinity, color: '#ba1a1a' }]"
        />
      </div>
    </div>

    <!-- B2 — courbe de tendance du score de risque global (RiskScoreHistory,
         un point par recalcul nocturne). -->
    <LineChartWidget
      v-if="selectedProjectId && scoreHistory.length"
      title="Évolution du score de risque global"
      subtitle="Si la courbe descend, les mesures de mitigation fonctionnent. Si elle monte, le projet dérape."
      :labels="scoreHistoryLabels"
      :data="scoreHistoryData"
      color="#ba1a1a"
    />

    <div v-if="viewMode === 'matrix'" class="card">
      <h2 class="font-display font-semibold text-sm text-on-surface mb-4">Matrice des risques</h2>
      <div v-if="loading" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!risks.length" class="text-sm" style="color:#8a9099">Aucun risque enregistré pour ce projet.</div>
      <RiskMatrix v-else :risks="risks" />
    </div>

    <!-- AI risk suggestions — distinct from declared risks below, scoped to
         the currently selected project only -->
    <div v-if="selectedProjectId" class="card space-y-4">
      <div class="flex items-center justify-between">
        <h2 class="font-display font-semibold text-sm text-on-surface">Suggestions IA</h2>
        <button class="btn-secondary" :disabled="regeneratingSuggestions" @click="regenerateSuggestions">
          {{ regeneratingSuggestions ? 'Génération...' : 'Régénérer' }}
        </button>
      </div>
      <p v-if="typeRequiredMessage" class="text-xs font-medium" style="color:#ba1a1a">{{ typeRequiredMessage }}</p>
      <div v-if="loadingSuggestions" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!suggestions.length" class="text-sm" style="color:#8a9099">Aucune suggestion en attente.</div>
      <div v-else class="space-y-2">
        <div v-for="s in suggestions" :key="s.id" class="flex items-center justify-between p-3 rounded-xl" style="border:1px solid #e7e8ea">
          <div>
            <p class="text-sm font-semibold" style="color:#16215a">{{ s.title }}</p>
            <p class="text-xs mt-0.5" style="color:#16215a">{{ s.category }} · Probabilité {{ s.probability }}/5 · Impact {{ s.impact }}/5</p>
            <p class="text-xs mt-1" style="color:#8a9099">{{ s.justification }}</p>
          </div>
          <div class="flex gap-2 flex-shrink-0">
            <button class="text-xs font-semibold hover:underline" style="color:#4a8fa8" @click="acceptSuggestion(s)">Accepter</button>
            <button class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="rejectSuggestion(s)">Rejeter</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Create/Edit form -->
    <div v-if="formOpen" class="card space-y-4">
      <h2 class="font-display font-semibold text-sm text-on-surface">{{ editingId ? 'Modifier le risque' : 'Déclarer un risque' }}</h2>
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Titre</label>
        <input v-model="form.title" class="input-field" placeholder="Résumé court du risque" />
      </div>
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Description</label>
        <textarea v-model="form.description" class="input-field" rows="2" placeholder="Décrivez le risque"></textarea>
      </div>
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Catégorie</label>
        <select v-model="form.category" class="input-field">
          <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
        </select>
      </div>
      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Probabilité (1-5)</label>
          <input v-model.number="form.probability" type="number" min="1" max="5" class="input-field" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Impact (1-5)</label>
          <input v-model.number="form.impact" type="number" min="1" max="5" class="input-field" />
        </div>
      </div>
      <div v-if="editingId">
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Mitigation (optionnel)</label>
        <textarea v-model="form.mitigation" class="input-field" rows="2" placeholder="Plan de mitigation"></textarea>
      </div>
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Propriétaire du risque (optionnel)</label>
        <select v-model="form.owner_id" class="input-field">
          <option :value="null">Non assigné</option>
          <option v-for="u in orgUsers" :key="u.id" :value="u.id">{{ u.name }}</option>
        </select>
      </div>
      <p v-if="formError" class="text-xs font-medium" style="color:#ba1a1a">{{ formError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="saving" @click="saveRisk">
          {{ saving ? 'Enregistrement...' : (editingId ? 'Enregistrer' : 'Déclarer') }}
        </button>
        <button class="btn-secondary" @click="formOpen = false">Annuler</button>
      </div>
    </div>

    <!-- Risks Table / List -->
    <div v-if="viewMode === 'list'" class="table-container">
      <div class="px-6 py-5 flex items-center justify-between" style="border-bottom:1px solid #e7e8ea">
        <h2 class="font-bold text-on-surface" style="text-wrap: balance;">Registre des Risques</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead>
            <tr>
              <th class="table-header">Risque</th>
              <th class="table-header">Probabilité</th>
              <th class="table-header">Impact</th>
              <th class="table-header">Criticité</th>
              <th class="table-header">Statut</th>
              <th class="table-header"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td class="px-6 py-4 text-sm" colspan="6" style="color:#8a9099">Chargement...</td>
            </tr>
            <tr v-else-if="!risks.length">
              <td class="px-6 py-4 text-sm" colspan="6" style="color:#8a9099">Aucun risque enregistré pour ce projet.</td>
            </tr>
            <tr v-for="(risk, index) in risks" v-else :id="`risk-${risk.id}`" :key="risk.id"
                class="table-row"
                :style="{ animationDelay: `${index * 50}ms`, background: highlightRiskId === risk.id ? 'rgba(136,69,49,0.08)' : undefined }">
              <td class="px-6 py-4">
                <div class="flex items-center gap-2">
                  <p class="text-sm font-bold text-on-surface" style="text-wrap: balance;">{{ risk.title || risk.description }}</p>
                  <span v-if="risk.is_auto_detected" class="font-mono-label text-[10px] px-1.5 py-0.5 rounded" style="background:rgba(74, 143, 168,0.15);color:#4a8fa8" title="Détecté automatiquement par la plateforme à partir des données réelles du projet">Détecté auto</span>
                </div>
                <p v-if="risk.category" class="text-xs mt-0.5" style="color:#16215a">{{ risk.category }}</p>
                <p v-if="risk.title" class="text-xs mt-1" style="color:#8a9099;text-wrap: pretty;">{{ risk.description }}</p>
                <p v-if="risk.mitigation" class="text-xs mt-1" style="color:#8a9099;text-wrap: pretty;">Mitigation : {{ risk.mitigation }}</p>
                <!-- B1 — propriétaire + journal d'actions : la donnée existait déjà côté API, seul l'écran manquait. -->
                <p class="text-xs mt-1" style="color:#4a8fa8">{{ risk.owner?.name ? `Propriétaire : ${risk.owner.name}` : 'Aucun propriétaire assigné' }}</p>
                <button class="text-[11px] font-semibold hover:underline mt-1" style="color:#8a9099" @click="toggleRiskHistory(risk)">
                  {{ expandedRiskId === risk.id ? 'Masquer' : 'Voir' }} le journal d'actions
                </button>
                <div v-if="expandedRiskId === risk.id" class="mt-2 pl-3 space-y-1" style="border-left:2px solid #e7e8ea">
                  <p v-if="loadingHistoryFor === risk.id" class="text-xs" style="color:#8a9099">Chargement...</p>
                  <p v-else-if="!(riskHistoryCache[risk.id] || []).length" class="text-xs" style="color:#8a9099">Aucun changement de statut enregistré.</p>
                  <p v-for="h in riskHistoryCache[risk.id] || []" :key="h.id" class="text-xs" style="color:#8a9099">
                    {{ formatDate(h.changed_at) }} — {{ h.changed_by || 'Système' }} : {{ statusLabel(h.previous_status) }} → {{ statusLabel(h.new_status) }}
                    <span v-if="h.note"> ({{ h.note }})</span>
                  </p>
                </div>
              </td>
              <td class="px-6 py-4 text-sm tabular-nums text-on-surface">{{ risk.probability }}/5</td>
              <td class="px-6 py-4 text-sm tabular-nums text-on-surface">{{ risk.impact }}/5</td>
              <td class="px-6 py-4">
                <!-- B3 — KRI : feu tricolore par risque, en plus du badge texte existant. -->
                <div class="flex items-center gap-2">
                  <span class="w-2.5 h-2.5 rounded-full flex-shrink-0" :style="`background:${kriColor(risk.risk_level)}`" :title="`Indicateur d'alerte précoce : ${risk.risk_level}`"></span>
                  <span :class="['badge tabular-nums', levelBadge(risk.risk_level)]">{{ risk.risk_level }}</span>
                </div>
              </td>
              <td class="px-6 py-4">
                <select
                  v-if="isManager"
                  :value="risk.status" class="text-xs rounded-md px-2 py-1" style="background:#ffffff;border:1px solid #e7e8ea"
                  @change="updateStatus(risk, $event.target.value)">
                  <option value="identified">Identifié</option>
                  <option value="monitoring">Sous surveillance</option>
                  <option value="mitigated">Atténué</option>
                  <option value="occurred">Survenu</option>
                  <option value="closed">Clôturé</option>
                </select>
                <span v-else class="badge badge-neutral">{{ statusLabel(risk.status) }}</span>
              </td>
              <td class="px-6 py-4 text-right">
                <div class="flex items-center justify-end gap-2">
                  <AIAssistantButton context-type="risk" :context-id="risk.id" label="Recommandation IA" />
                  <button v-if="isManager" class="text-xs font-semibold hover:underline" style="color:#8a9099" @click="openEdit(risk)">
                    Modifier
                  </button>
                  <button
                    v-if="isManager"
                    class="hover:text-on-surface transition-colors active:scale-[0.96] min-w-[40px] min-h-[40px] flex items-center justify-center" style="color:#ba1a1a" @click="removeRisk(risk)">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    </template>

    <!-- §5.4 — onglet Hypothèses (concept distinct des risques, pattern
         Assumption/AssumptionHistory côté backend) -->
    <template v-else>
      <div class="page-header">
        <div>
          <h1 class="page-title" style="text-wrap: balance;">Hypothèses</h1>
          <p class="page-subtitle" style="text-wrap: pretty;">Enregistrez et suivez les hypothèses de vos projets et leurs plans de contingence.</p>
        </div>
        <button class="btn-primary" :disabled="!selectedProjectId" @click="openAssumptionCreate">
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
          Ajouter une Hypothèse
        </button>
      </div>

      <!-- Project selector (shared with the Risks tab) -->
      <div class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <label class="text-xs font-semibold text-on-surface">Projet</label>
          <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="loadAssumptions">
            <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
          </select>
        </div>
      </div>

      <!-- Assumption charts -->
      <div v-if="selectedProjectId" class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <BarChartWidget
          title="Hypothèses par statut"
          :labels="['Valide', 'À risque', 'Invalidée']"
          :datasets="[{ label: 'Hypothèses', data: assumptionStatusCounts, color: ['#2e7d32', '#c9963a', '#ba1a1a'] }]"
        />
        <div class="card">
          <h2 class="font-display font-semibold text-sm text-on-surface mb-2">Répartition</h2>
          <p class="text-sm" style="color:#8a9099">Les hypothèses invalides sont suivies dans l'historique ci-dessous.</p>
        </div>
      </div>

      <!-- Assumption form -->
      <div v-if="assumptionFormOpen" class="card space-y-4">
        <h2 class="font-display font-semibold text-sm text-on-surface">{{ assumptionEditingId ? 'Modifier l\'hypothèse' : 'Ajouter une hypothèse' }}</h2>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Description</label>
          <textarea v-model="assumptionForm.description" class="input-field" rows="2" placeholder="Décrivez l'hypothèse"></textarea>
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Objectif associé (optionnel)</label>
          <select v-model="assumptionForm.goal_id" class="input-field">
            <option :value="null">Aucun</option>
            <option v-for="g in goals" :key="g.id" :value="g.id">{{ g.title }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Plan de contingence (optionnel)</label>
          <textarea v-model="assumptionForm.contingency_plan" class="input-field" rows="2" placeholder="Que ferez-vous si cette hypothèse se vérifie autrement ?"></textarea>
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Statut</label>
          <select v-model="assumptionForm.status" class="input-field">
            <option value="valid">Valide</option>
            <option value="at_risk">À risque</option>
            <option value="invalidated">Invalidée</option>
          </select>
        </div>
        <p v-if="assumptionFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ assumptionFormError }}</p>
        <div class="flex gap-2">
          <button class="btn-primary" :disabled="savingAssumption" @click="saveAssumption">
            {{ savingAssumption ? 'Enregistrement...' : (assumptionEditingId ? 'Enregistrer' : 'Ajouter') }}
          </button>
          <button class="btn-secondary" @click="assumptionFormOpen = false">Annuler</button>
        </div>
      </div>

      <!-- Assumptions table -->
      <div class="table-container">
        <div class="px-6 py-5 flex items-center justify-between" style="border-bottom:1px solid #e7e8ea">
          <h2 class="font-bold text-on-surface" style="text-wrap: balance;">Registre des Hypothèses</h2>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse">
            <thead>
              <tr>
                <th class="table-header">Hypothèse</th>
                <th class="table-header">Objectif</th>
                <th class="table-header">Statut</th>
                <th class="table-header">Historique</th>
                <th class="table-header"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loadingAssumptions">
                <td class="px-6 py-4 text-sm" colspan="5" style="color:#8a9099">Chargement...</td>
              </tr>
              <tr v-else-if="!assumptions.length">
                <td class="px-6 py-4 text-sm" colspan="5" style="color:#8a9099">Aucune hypothèse enregistrée pour ce projet.</td>
              </tr>
              <tr v-for="a in assumptions" v-else :key="a.id" class="table-row">
                <td class="px-6 py-4">
                  <p class="text-sm font-bold text-on-surface" style="text-wrap: balance;">{{ a.description }}</p>
                  <p v-if="a.contingency_plan" class="text-xs mt-1" style="color:#8a9099;text-wrap: pretty;">Contingence : {{ a.contingency_plan }}</p>
                </td>
                <td class="px-6 py-4 text-sm text-on-surface">{{ a.goal || '—' }}</td>
                <td class="px-6 py-4">
                  <select
                    v-if="isManager"
                    :value="a.status" class="text-xs rounded-md px-2 py-1" style="background:#ffffff;border:1px solid #e7e8ea"
                    @change="updateAssumptionStatus(a, $event.target.value)">
                    <option value="valid">Valide</option>
                    <option value="at_risk">À risque</option>
                    <option value="invalidated">Invalidée</option>
                  </select>
                  <span v-else :class="['badge', assumptionStatusBadge(a.status)]">{{ assumptionStatusLabel(a.status) }}</span>
                </td>
                <td class="px-6 py-4">
                  <div v-if="a.history && a.history.length" class="space-y-1">
                    <p v-for="(h, i) in a.history" :key="i" class="text-xs" style="color:#8a9099">
                      {{ assumptionStatusLabel(h.previous_status) }} → {{ assumptionStatusLabel(h.new_status) }}
                      <span v-if="h.note"> — {{ h.note }}</span>
                    </p>
                  </div>
                  <span v-else class="text-xs" style="color:#c7cbd1">Aucun changement</span>
                </td>
                <td class="px-6 py-4 text-right">
                  <div class="flex items-center justify-end gap-2">
                    <button v-if="isManager" class="text-xs font-semibold hover:underline" style="color:#8a9099" @click="openAssumptionEdit(a)">
                      Modifier
                    </button>
                    <button
                      v-if="isManager"
                      class="hover:text-on-surface transition-colors active:scale-[0.96] min-w-[40px] min-h-[40px] flex items-center justify-center" style="color:#ba1a1a" @click="removeAssumption(a)">
                      <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                      </svg>
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, nextTick } from 'vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import GaugeWidget from '~/components/widgets/GaugeWidget.vue'
import LineChartWidget from '~/components/widgets/LineChartWidget.vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()

// Deep-link from a "risk_alert" notification (NotificationService) —
// highlights and scrolls to the specific risk once the list has loaded.
const highlightRiskId = ref(null)

const projects = ref([])
const selectedProjectId = ref(null)
const risks = ref([])
const loading = ref(true)
const viewMode = ref('list')
const formOpen = ref(false)
const editingId = ref(null)
const saving = ref(false)
const formError = ref('')
const categories = ['Logistique', 'Financier', 'Sécurité', 'Ressources humaines', 'Technique']
const form = reactive({ title: '', description: '', category: categories[0], probability: 3, impact: 3, mitigation: '', owner_id: null })
// B1 — propriétaire du risque : liste des membres du projet, même source que
// l'assignation d'activité.
const orgUsers = ref([])
// B1 — journal d'actions par risque, chargé à la demande (pas au montage :
// évite un aller-retour par risque tant que personne ne l'a ouvert).
const expandedRiskId = ref(null)
const riskHistoryCache = reactive({})
const loadingHistoryFor = ref(null)
// B2 — courbe de tendance du score de risque global.
const scoreHistory = ref([])
const suggestions = ref([])
const loadingSuggestions = ref(false)
// Module 3 — cartes de recommandation issues de l'historique des risques
// résolus (distinctes des "Suggestions IA" ci-dessous, qui proposent de
// DÉCLARER un nouveau risque : ici le risque existe déjà, c'est la mesure à
// lui appliquer qui est proposée).
const mitigationRecommendations = ref([])
const decidingRecommendationId = ref(null)
const regeneratingSuggestions = ref(false)
const typeRequiredMessage = ref('')

// §5.4 — Hypothèses
const tab = ref('risks')
const assumptions = ref([])
const loadingAssumptions = ref(false)
const assumptionFormOpen = ref(false)
const assumptionEditingId = ref(null)
const savingAssumption = ref(false)
const assumptionFormError = ref('')
const goals = ref([])
const assumptionForm = reactive({ description: '', goal_id: null, status: 'valid', contingency_plan: '' })

// Matches RiskPolicy exactly: update/delete are both coordinator/se_manager/
// super_admin only — no partial access for any other role on this module.
const isManager = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))

// Partie E.5: legacy projects (created before project_type existed) can't
// get AI suggestions until a type is set — see the selector on the project page.
const selectedProject = computed(() => projects.value.find((p) => p.id === selectedProjectId.value))

const riskLevelCounts = computed(() => {
  const byLevel = { LOW: 0, MEDIUM: 0, HIGH: 0, CRITICAL: 0 }
  for (const r of risks.value) {
    if (byLevel[r.risk_level] !== undefined) byLevel[r.risk_level]++
  }
  return [byLevel.LOW, byLevel.MEDIUM, byLevel.HIGH, byLevel.CRITICAL]
})

const statusLabels = {
  identified: 'Identifié',
  monitoring: 'Sous surveillance',
  mitigated: 'Atténué',
  occurred: 'Survenu',
  closed: 'Clôturé',
}
const statusLabel = (status) => statusLabels[status] || status
const formatDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'

const levelBadge = (level) => ({
  CRITICAL: 'badge-error',
  HIGH: 'badge-warning',
  MEDIUM: 'badge-brand',
  LOW: 'badge-success',
}[level] || 'badge-neutral')

// B3 — KRI : vert/orange/rouge, dérivé du risk_level déjà calculé (aucun
// nouveau champ) — HIGH et CRITICAL partagent le rouge, seul le badge texte
// à côté distingue encore les deux.
const kriColor = (level) => ({
  CRITICAL: '#ba1a1a',
  HIGH: '#ba1a1a',
  MEDIUM: '#c9963a',
  LOW: '#2e7d32',
}[level] || '#8a9099')

// §5.4 — Hypothèses
const assumptionStatusCounts = computed(() => {
  const byStatus = { valid: 0, at_risk: 0, invalidated: 0 }
  for (const a of assumptions.value) {
    if (byStatus[a.status] !== undefined) byStatus[a.status]++
  }
  return [byStatus.valid, byStatus.at_risk, byStatus.invalidated]
})

const assumptionStatusLabels = { valid: 'Valide', at_risk: 'À risque', invalidated: 'Invalidée' }
const assumptionStatusLabel = (status) => assumptionStatusLabels[status] || status
const assumptionStatusBadge = (status) => ({
  valid: 'badge-success',
  at_risk: 'badge-warning',
  invalidated: 'badge-error',
}[status] || 'badge-neutral')

const loadAssumptions = async () => {
  if (!selectedProjectId.value) {
    assumptions.value = []
    return
  }
  loadingAssumptions.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/assumptions`)
    assumptions.value = res.data || []
  } catch {
    assumptions.value = []
  } finally {
    loadingAssumptions.value = false
  }
}

const loadGoals = async () => {
  if (!selectedProjectId.value) {
    goals.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/goals`)
    goals.value = res.data || []
  } catch {
    goals.value = []
  }
}

// B1 — pour le sélecteur de propriétaire de risque.
const loadOrgUsers = async () => {
  try {
    const res = await apiFetch('/v1/users')
    orgUsers.value = res.data || []
  } catch {
    orgUsers.value = []
  }
}

// B2 — courbe de tendance : RiskScoreHistory est déjà alimentée chaque nuit
// côté backend, cet appel ne fait que la lire.
const loadScoreHistory = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    scoreHistory.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/risks/score-history`)
    if (selectedProjectId.value !== projectId) return
    scoreHistory.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) scoreHistory.value = []
  }
}

const scoreHistoryLabels = computed(() => scoreHistory.value.map(h => new Date(h.created_at).toLocaleDateString('fr-FR', { day: '2-digit', month: 'short' })))
const scoreHistoryData = computed(() => scoreHistory.value.map(h => h.risk_score))

// B1 — journal d'actions : chargé au premier dépli de la ligne, mis en cache
// ensuite (un risque clôturé n'a plus de raison de changer entre deux clics).
const toggleRiskHistory = async (risk) => {
  if (expandedRiskId.value === risk.id) {
    expandedRiskId.value = null
    return
  }
  expandedRiskId.value = risk.id
  if (riskHistoryCache[risk.id]) return
  loadingHistoryFor.value = risk.id
  try {
    const res = await apiFetch(`/v1/risks/${risk.id}`)
    riskHistoryCache[risk.id] = res.data?.history || []
  } catch {
    riskHistoryCache[risk.id] = []
  } finally {
    loadingHistoryFor.value = null
  }
}

const openAssumptionCreate = () => {
  assumptionEditingId.value = null
  assumptionForm.description = ''
  assumptionForm.goal_id = null
  assumptionForm.status = 'valid'
  assumptionForm.contingency_plan = ''
  assumptionFormError.value = ''
  assumptionFormOpen.value = true
}

const openAssumptionEdit = (a) => {
  assumptionEditingId.value = a.id
  assumptionForm.description = a.description || ''
  assumptionForm.goal_id = a.goal_id ?? null
  assumptionForm.status = a.status || 'valid'
  assumptionForm.contingency_plan = a.contingency_plan || ''
  assumptionFormError.value = ''
  assumptionFormOpen.value = true
}

const saveAssumption = async () => {
  savingAssumption.value = true
  assumptionFormError.value = ''
  try {
    if (assumptionEditingId.value) {
      await apiFetch(`/v1/assumptions/${assumptionEditingId.value}`, { method: 'PUT', body: { ...assumptionForm } })
    } else {
      await apiFetch(`/v1/projects/${selectedProjectId.value}/assumptions`, { method: 'POST', body: { ...assumptionForm } })
    }
    assumptionFormOpen.value = false
    await loadAssumptions()
  } catch (error) {
    assumptionFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingAssumption.value = false
  }
}

const updateAssumptionStatus = async (a, status) => {
  await apiFetch(`/v1/assumptions/${a.id}`, { method: 'PUT', body: { status } })
  await loadAssumptions()
}

const removeAssumption = async (a) => {
  const confirmed = await useConfirm().confirm({
    title: 'Supprimer cette hypothèse ?',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  await apiFetch(`/v1/assumptions/${a.id}`, { method: 'DELETE' })
  await loadAssumptions()
}

const loadRisks = async () => {
  typeRequiredMessage.value = ''
  const projectId = selectedProjectId.value
  if (!projectId) {
    risks.value = []
    return
  }
  loading.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/risks`)
    // The user may have switched projects while this request was in flight
    // (the dev server alone can take several seconds) — a stale response
    // landing after the switch must not overwrite the newly selected
    // project's data with the old one's.
    if (selectedProjectId.value !== projectId) return
    risks.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) risks.value = []
  } finally {
    if (selectedProjectId.value === projectId) loading.value = false
  }
  if (selectedProjectId.value === projectId) await loadSuggestions()
  if (selectedProjectId.value === projectId) await loadScoreHistory()
  if (selectedProjectId.value === projectId) await loadMitigationRecommendations()
}

// Module 3 — même garde anti-réponse-obsolète que loadRisks/loadSuggestions.
const loadMitigationRecommendations = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    mitigationRecommendations.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/risks/mitigation-recommendations`)
    if (selectedProjectId.value !== projectId) return
    mitigationRecommendations.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) mitigationRecommendations.value = []
  }
}

const applyRecommendation = async (rec) => {
  decidingRecommendationId.value = rec.id
  try {
    await apiFetch(`/v1/risks/${rec.risk_id}/apply-recommendation`, { method: 'POST' })
    mitigationRecommendations.value = mitigationRecommendations.value.filter(r => r.id !== rec.id)
    // La mitigation du risque vient de changer : la ligne du registre doit
    // refléter la mesure appliquée immédiatement.
    await loadRisks()
  } catch {
    // Carte laissée en place — le coordinateur peut réessayer.
  } finally {
    decidingRecommendationId.value = null
  }
}

const dismissRecommendation = async (rec) => {
  decidingRecommendationId.value = rec.id
  try {
    await apiFetch(`/v1/risks/${rec.risk_id}/dismiss-recommendation`, { method: 'POST' })
    mitigationRecommendations.value = mitigationRecommendations.value.filter(r => r.id !== rec.id)
  } catch {
    // Carte laissée en place — le coordinateur peut réessayer.
  } finally {
    decidingRecommendationId.value = null
  }
}

const loadSuggestions = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    suggestions.value = []
    return
  }
  loadingSuggestions.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/risks/suggestions`)
    if (selectedProjectId.value !== projectId) return
    suggestions.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) suggestions.value = []
  } finally {
    if (selectedProjectId.value === projectId) loadingSuggestions.value = false
  }
}

const regenerateSuggestions = async () => {
  if (!selectedProject.value?.project_type) {
    typeRequiredMessage.value = "Ce projet n'a pas de type défini. Choisissez un type de projet pour activer les suggestions IA."
    return
  }

  typeRequiredMessage.value = ''
  regeneratingSuggestions.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/risks/generate-suggestions`, { method: 'POST' })
    suggestions.value = res.data || []
  } finally {
    regeneratingSuggestions.value = false
  }
}

const acceptSuggestion = async (s) => {
  try {
    await apiFetch(`/v1/risk-suggestions/${s.id}/accept`, { method: 'POST' })
    suggestions.value = suggestions.value.filter(x => x.id !== s.id)
    await loadRisks()
  } catch {
    // Left in the list — the user can retry.
  }
}

const rejectSuggestion = async (s) => {
  try {
    await apiFetch(`/v1/risk-suggestions/${s.id}/reject`, { method: 'POST' })
    suggestions.value = suggestions.value.filter(x => x.id !== s.id)
  } catch {
    // Left in the list — the user can retry.
  }
}

const loadProjects = async () => {
  try {
    const res = await apiFetch('/v1/projects')
    projects.value = res.data || []
    if (projects.value.length) {
      // Deep-link from the project detail page ("Voir les risques"), pre-filtered on it.
      const route = useRoute()
      const fromQuery = Number(route.query.project)
      selectedProjectId.value = projects.value.some(p => p.id === fromQuery) ? fromQuery : projects.value[0].id
      await Promise.all([loadRisks(), loadAssumptions(), loadGoals(), loadOrgUsers()])

      // Deep-link ?tab=assumptions (e.g. from the project page)
      if (route.query.tab === 'assumptions') tab.value = 'assumptions'

      const highlightId = Number(route.query.risk)
      if (highlightId && risks.value.some(r => r.id === highlightId)) {
        viewMode.value = 'list' // the matrix view has no individually addressable row to scroll to
        highlightRiskId.value = highlightId
        await nextTick()
        document.getElementById(`risk-${highlightId}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      }
    } else {
      loading.value = false
    }
  } catch {
    projects.value = []
    loading.value = false
  }
}

const openCreate = () => {
  editingId.value = null
  form.title = ''
  form.description = ''
  form.category = categories[0]
  form.probability = 3
  form.impact = 3
  form.mitigation = ''
  form.owner_id = null
  formError.value = ''
  formOpen.value = true
}

const openEdit = (risk) => {
  editingId.value = risk.id
  form.title = risk.title || ''
  form.description = risk.description || ''
  form.category = risk.category || categories[0]
  form.probability = risk.probability
  form.impact = risk.impact
  form.mitigation = risk.mitigation || ''
  form.owner_id = risk.owner_id || null
  formError.value = ''
  formOpen.value = true
}

const saveRisk = async () => {
  saving.value = true
  formError.value = ''
  try {
    if (editingId.value) {
      await apiFetch(`/v1/risks/${editingId.value}`, { method: 'PUT', body: { ...form } })
    } else {
      await apiFetch(`/v1/projects/${selectedProjectId.value}/risks`, { method: 'POST', body: { ...form } })
    }
    formOpen.value = false
    await loadRisks()
  } catch (error) {
    formError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    saving.value = false
  }
}

const updateStatus = async (risk, status) => {
  const body = { status }

  // A7/B5 — capturer ce qui a réellement résolu le risque alimente les
  // recommandations sur un futur risque similaire (voir AIService::
  // findSimilarResolvedRisks()). Encouragé ici (pas de blocage API si
  // annulé) plutôt qu'imposé, pour ne jamais empêcher une clôture.
  if (['mitigated', 'closed'].includes(status)) {
    const note = await usePrompt().prompt({
      title: 'Comment ce risque a-t-il été résolu ?',
      description: 'Cette note aidera à suggérer une solution éprouvée pour un risque similaire à l\'avenir.',
      placeholder: 'Ex : changement de fournisseur, réallocation budgétaire...',
      confirmLabel: 'Enregistrer',
    })
    if (note) body.resolution_note = note
  }

  await apiFetch(`/v1/risks/${risk.id}`, { method: 'PUT', body })
  await loadRisks()
}

const removeRisk = async (risk) => {
  const confirmed = await useConfirm().confirm({
    title: 'Supprimer ce risque ?',
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  await apiFetch(`/v1/risks/${risk.id}`, { method: 'DELETE' })
  await loadRisks()
}

onMounted(loadProjects)
</script>

<style scoped>
@keyframes fadeInRow {
  from { opacity: 0; transform: translateY(4px); }
  to { opacity: 1; transform: translateY(0); }
}

tbody tr {
  animation: fadeInRow 0.4s cubic-bezier(0.2, 0, 0, 1) both;
}
</style>
