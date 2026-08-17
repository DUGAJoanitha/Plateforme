<template>
  <div class="max-w-7xl mx-auto p-6 md:p-8 space-y-6">
    <!-- Header Section -->
    <div class="page-header flex-col md:flex-row items-start md:items-end gap-4 mb-2">
      <div>
        <h1 class="page-title">Gestion budgétaire</h1>
        <p class="page-subtitle mt-1">Aperçu en temps réel de l'allocation des ressources du projet</p>
      </div>
      <div v-if="summary.alert_count" class="flex gap-2">
        <div class="badge badge-error px-4 py-2 flex items-center gap-2">
          <LucideIcon name="AlertTriangle" class="w-4 h-4 flex-shrink-0" />
          {{ summary.alert_count }} Alerte(s) Budgétaire(s)
        </div>
      </div>
    </div>

    <!-- Project selector -->
    <div class="flex items-center gap-3 flex-wrap">
      <label class="text-xs font-semibold text-on-surface">Projet</label>
      <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="onProjectChange">
        <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
      </select>

      <!-- Rapport budgétaire (type 'financial' du module Reports existant) —
           visible seulement pour les rôles ReportPolicy::generate() autorise. -->
      <div v-if="canGenerateReport && selectedProjectId" class="relative" data-purpose="budget-report-menu">
        <button class="btn-secondary" type="button" :disabled="generatingReport" @click="reportMenuOpen = !reportMenuOpen">
          {{ generatingReport ? 'Génération...' : 'Télécharger le rapport budgétaire' }}
        </button>
        <Transition name="report-menu">
          <div v-if="reportMenuOpen" class="card-sm report-format-panel" @click.stop>
            <button class="menu-item" type="button" @click="downloadBudgetReport('pdf')">PDF</button>
            <button class="menu-item" type="button" @click="downloadBudgetReport('excel')">Excel</button>
          </div>
        </Transition>
      </div>

      <!-- Le bailleur ne déclenche jamais de génération (ReportPolicy::generate
           l'exclut délibérément), mais peut télécharger les rapports déjà
           générés par le comptable/coordinateur — ReportPolicy::viewAny/
           download l'autorisent déjà, seule cette page ne l'exposait pas. -->
      <div v-if="isPartner && selectedProjectId" class="relative" data-purpose="budget-report-menu">
        <button class="btn-secondary" type="button" @click="reportMenuOpen = !reportMenuOpen">
          Rapports budgétaires ({{ financialReports.length }})
        </button>
        <Transition name="report-menu">
          <div v-if="reportMenuOpen" class="card-sm report-format-panel" style="width:280px" @click.stop>
            <p v-if="!financialReports.length" class="text-xs px-2 py-1" style="color:#8a9099">Aucun rapport généré pour ce projet.</p>
            <button
              v-for="r in financialReports" :key="r.id"
              class="menu-item text-left"
              type="button"
              :disabled="downloadingReportId === r.id"
              @click="downloadExistingReport(r)"
            >
              {{ formatDate(r.created_at) }} — {{ r.parameters?.format === 'excel' ? 'Excel' : 'PDF' }}
            </button>
          </div>
        </Transition>
      </div>
    </div>
    <p v-if="reportError" class="text-xs font-medium" style="color:#ba1a1a">{{ reportError }}</p>

    <!-- Bento Grid Stats -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-6">
      <div class="card flex flex-col justify-between h-32">
        <div class="flex items-start justify-between">
          <span class="font-mono-label text-xs" style="color:#8a9099">ALLOUÉ (LIGNES)</span>
          <span class="stat-icon-chip" style="background:rgba(22,33,90,0.08);color:#16215a"><LucideIcon name="Landmark" class="w-4 h-4" /></span>
        </div>
        <div>
          <div class="font-display text-3xl font-bold" style="color:#16215a">{{ formatMoney(summary.total_budget) }}</div>
          <!-- Le budget défini à la création du projet (l'enveloppe globale)
               est un nombre distinct de la somme des lignes budgétaires
               ci-dessus tant que celles-ci n'ont pas été créées — sans ce
               rappel, l'enveloppe saisie à la création semblait avoir
               disparu dès qu'on arrivait sur cette page. -->
          <p v-if="summary.project_budget_envelope > 0" class="text-xs mt-1 flex items-center gap-1" :style="summary.total_budget < summary.project_budget_envelope ? 'color:#c98a2c' : 'color:#2e7d32'">
            <LucideIcon :name="summary.total_budget < summary.project_budget_envelope ? 'AlertTriangle' : 'CheckCircle2'" class="w-3.5 h-3.5" />
            sur {{ formatMoney(summary.project_budget_envelope) }} prévus au projet
          </p>
          <p v-else-if="selectedProjectId" class="text-xs mt-1 flex items-center gap-1" style="color:#8a9099">
            Aucune enveloppe globale définie pour ce projet
          </p>
        </div>
      </div>
      <div class="card flex flex-col justify-between h-32">
        <div class="flex items-start justify-between">
          <span class="font-mono-label text-xs" style="color:#8a9099">DÉPENSÉ</span>
          <span class="stat-icon-chip" style="background:rgba(74,143,168,0.12);color:#4a8fa8"><LucideIcon name="ShoppingCart" class="w-4 h-4" /></span>
        </div>
        <div>
          <div class="font-display text-3xl font-bold" style="color:#16215a">{{ formatMoney(summary.total_spent) }}</div>
          <p class="text-xs mt-1 flex items-center gap-1" :style="summary.overrun_percentage > 0 ? 'color:#ba1a1a' : 'color:#4a8fa8'">
            <LucideIcon :name="summary.overrun_percentage > 0 ? 'AlertTriangle' : 'CheckCircle2'" class="w-3.5 h-3.5" />
            {{ summary.overrun_percentage > 0 ? `Dépasse le plan de ${summary.overrun_percentage}%` : 'Conforme au plan' }}
          </p>
        </div>
      </div>
      <div class="card flex flex-col justify-between h-32">
        <div class="flex items-start justify-between">
          <span class="font-mono-label text-xs" style="color:#8a9099">RESTANT</span>
          <span class="stat-icon-chip" style="background:rgba(46,125,50,0.1);color:#2e7d32"><LucideIcon name="PiggyBank" class="w-4 h-4" /></span>
        </div>
        <div>
          <div class="font-display text-3xl font-bold" style="color:#16215a">{{ formatMoney(summary.remaining) }}</div>
          <div class="flex items-center gap-2 mt-2">
            <div class="progress-track flex-1 h-1.5">
              <div class="progress-fill h-1.5" :style="`width:${Math.min(summary.consumption_percentage || 0, 100)}%`"></div>
            </div>
            <span class="font-mono-label text-xs tabular-nums" style="color:#8a9099">{{ Math.round(summary.consumption_percentage || 0) }}%</span>
          </div>
        </div>
      </div>
      <!-- Plan §B.4 — "Fonds engagés" (soumis, pas encore décaissés), distinct
           de DÉPENSÉ (validé) et de RESTANT (allocated - spent uniquement). -->
      <div class="card flex flex-col justify-between h-32">
        <div class="flex items-start justify-between">
          <span class="font-mono-label text-xs" style="color:#8a9099">ENGAGÉ</span>
          <span class="stat-icon-chip" style="background:rgba(201,138,44,0.12);color:#c98a2c"><LucideIcon name="Clock" class="w-4 h-4" /></span>
        </div>
        <div>
          <div class="font-display text-3xl font-bold" style="color:#16215a">{{ formatMoney(summary.total_committed) }}</div>
          <p class="text-xs mt-1" style="color:#8a9099">
            Disponible réel : {{ formatMoney(summary.remaining_after_commitments) }}
          </p>
        </div>
      </div>
    </div>

    <!-- Plan §B.5 — indicateurs S&E hybrides (finance × avancement physique). -->
    <div v-if="selectedProjectId && indicators" class="card">
      <h2 class="font-display font-semibold text-sm text-on-surface mb-4">Indicateurs S&E</h2>
      <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div>
          <p class="font-mono-label text-[10px]" style="color:#8a9099">TEF (EXÉCUTION FINANCIÈRE)</p>
          <p class="font-display text-xl font-bold" style="color:#16215a">{{ indicators.tef_percent }}%</p>
        </div>
        <div>
          <p class="font-mono-label text-[10px]" style="color:#8a9099">TEB (ENGAGEMENT BUDGÉTAIRE)</p>
          <p class="font-display text-xl font-bold" style="color:#16215a">{{ indicators.teb_percent }}%</p>
        </div>
        <div>
          <p class="font-mono-label text-[10px]" style="color:#8a9099">TEP (EXÉCUTION PHYSIQUE)</p>
          <p class="font-display text-xl font-bold" style="color:#16215a">{{ indicators.tep_percent }}%</p>
          <p class="text-[10px]" style="color:#8a9099">{{ indicators.completed_activities }}/{{ indicators.total_activities }} activités</p>
        </div>
        <div>
          <p class="font-mono-label text-[10px]" style="color:#8a9099">IPC (PERFORMANCE COÛTS)</p>
          <p class="font-display text-xl font-bold" :style="ipcColor(indicators.ipc_status)">
            {{ indicators.ipc ?? '—' }}
            <span class="badge text-[9px] ml-1" :class="ipcBadge(indicators.ipc_status)">{{ ipcStatusLabel(indicators.ipc_status) }}</span>
          </p>
        </div>
        <div class="col-span-2 md:col-span-4 flex items-center gap-4 text-xs" style="color:#8a9099">
          <span>Burn rate mensuel : <strong style="color:#16215a">{{ formatMoney(indicators.burn_rate_monthly) }}</strong> / mois ({{ indicators.months_elapsed }} mois écoulés)</span>
          <span v-if="indicators.months_remaining_before_exhaustion !== null">
            · Épuisement du budget dans <strong style="color:#16215a">{{ indicators.months_remaining_before_exhaustion }}</strong> mois au rythme actuel
          </span>
        </div>
      </div>
    </div>

    <!-- Allocation Budget (donut) + Détails par Catégorie — même paire que le
         gabarit fourni : la part de chaque catégorie dans le budget total,
         et son détail alloué/dépensé/statut, avant les graphiques d'analyse
         plus poussés (jauge/barres/combo) plus bas sur la page. -->
    <div v-if="selectedProjectId && categoryBreakdown.length" class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <h2 class="font-display font-semibold text-sm text-on-surface mb-4">Allocation Budget</h2>
        <div class="allocation-donut-wrap">
          <Doughnut :data="allocationChartData" :options="allocationChartOptions" />
          <div class="allocation-donut-center">
            <span class="text-xs" style="color:#8a9099">Total</span>
            <span class="font-display text-2xl font-bold" style="color:#16215a">100%</span>
          </div>
        </div>
        <div class="allocation-legend">
          <span v-for="(c, i) in categoryBreakdown" :key="c.category" class="allocation-legend-item">
            <i :style="`background:${allocationColor(i)}`"></i>{{ c.category }} ({{ categoryShare(c) }}%)
          </span>
        </div>
      </div>

      <div class="card">
        <div class="flex items-center justify-between mb-4">
          <h2 class="font-display font-semibold text-sm text-on-surface">Détails par Catégorie</h2>
        </div>
        <div>
          <div class="category-detail-header">
            <span>CATÉGORIE</span>
            <span>ALLOUÉ</span>
            <span>DÉPENSÉ</span>
            <span>STATUT</span>
          </div>
          <div v-for="(c, i) in categoryBreakdown" :key="c.category" class="category-detail-row">
            <div class="flex items-center gap-3 min-w-0">
              <span class="category-icon" :style="`background:${allocationColor(i)}1f;color:${allocationColor(i)}`">
                <LucideIcon name="Folder" class="w-4 h-4" />
              </span>
              <span class="text-sm font-semibold truncate" style="color:#16215a">{{ c.category }}</span>
            </div>
            <span class="text-sm" style="color:#8a9099">{{ formatMoney(c.allocated) }}</span>
            <span class="text-sm font-semibold" style="color:#16215a">{{ formatMoney(c.spent) }}</span>
            <span class="category-status" :style="categoryStatus(c.percentage).style">
              <i :style="`background:${categoryStatus(c.percentage).dot}`"></i>{{ categoryStatus(c.percentage).label }}
            </span>
          </div>
        </div>
      </div>
    </div>

    <!-- KPI Budgétaires (catégorie 2) : écart budgétaire + délai de validation -->
    <div v-if="selectedProjectId" class="grid grid-cols-1 md:grid-cols-2 gap-6">
      <div class="card flex flex-col justify-between h-28" :style="summary.overrun_percentage > 0 ? 'border:1px solid rgba(186,26,26,0.3)' : ''">
        <span class="font-mono-label text-xs" style="color:#8a9099">Écart budgétaire</span>
        <div class="font-display text-2xl font-bold" :style="summary.overrun_percentage > 0 ? 'color:#ba1a1a' : 'color:#16215a'">
          {{ summary.overrun_percentage > 0 ? `+${summary.overrun_percentage}%` : 'Dans le budget' }}
        </div>
        <p v-if="summary.overrun_percentage > 0" class="text-xs" style="color:#8a9099">
          Le projet dépasse son budget alloué de {{ summary.overrun_percentage }}%
        </p>
      </div>
      <div class="card flex flex-col justify-between h-28">
        <span class="font-mono-label text-xs" style="color:#8a9099">Délai moyen de validation des dépenses</span>
        <div class="font-display text-2xl font-bold" style="color:#16215a">
          {{ summary.avg_validation_delay_hours != null ? `${summary.avg_validation_delay_hours} h` : '—' }}
        </div>
        <p v-if="summary.avg_validation_delay_hours_above_threshold != null" class="text-xs" style="color:#8a9099">
          {{ summary.avg_validation_delay_hours_above_threshold }} h pour les dépenses ≥ {{ formatMoney(summary.validation_threshold) }}
        </p>
      </div>
    </div>

    <!-- Chart widgets — scoped to the selected project only -->
    <div v-if="selectedProjectId" class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <GaugeWidget
        title="Taux de consommation du budget"
        :value="summary.consumption_percentage || 0"
        :thresholds="[{ upTo: 70, color: '#2e7d32' }, { upTo: 90, color: '#c9963a' }, { upTo: Infinity, color: '#ba1a1a' }]"
      />
      <BarChartWidget
        title="Alloué vs consommé par catégorie"
        :labels="categoryLabels"
        :datasets="[
          { label: 'Alloué', data: categoryAllocated, color: '#16215a' },
          { label: 'Consommé', data: categorySpent, color: '#c9963a' },
        ]"
      />
      <ComboChartWidget
        title="Dépenses mensuelles vs consommation cumulée"
        subtitle="12 derniers mois"
        :labels="monthlySeriesLabels"
        bar-label="Dépenses"
        :bar-data="monthlySpentData"
        bar-color="#16215a"
        line-label="Consommation cumulée"
        :line-data="cumulativeConsumptionData"
        line-color="#4a8fa8"
        line-unit="%"
      />
    </div>

    <!-- AI budget suggestions — distinct from validated budget lines below,
         scoped to the currently selected project only. Not for the bailleur:
         these are speculative proposals, not "le budget et les dépenses
         faites" — and accepting one calls BudgetLine::create() regardless. -->
    <div v-if="selectedProjectId && !isPartner" class="card space-y-4">
      <div class="flex items-center justify-between">
        <h2 class="font-display font-semibold text-sm text-on-surface">Suggestions IA</h2>
        <button class="btn-secondary" :disabled="regenerating" @click="regenerateSuggestions">
          {{ regenerating ? 'Génération...' : 'Régénérer l\'estimation IA' }}
        </button>
      </div>
      <p v-if="typeRequiredMessage" class="text-xs font-medium" style="color:#ba1a1a">{{ typeRequiredMessage }}</p>
      <div v-if="loadingSuggestions" class="text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!suggestions.length" class="text-sm" style="color:#8a9099">Aucune suggestion en attente.</div>
      <div v-else class="space-y-2">
        <div v-for="s in suggestions" :key="s.id" class="flex items-center justify-between p-3 rounded-xl" style="border:1px solid #e7e8ea">
          <div>
            <p class="text-sm font-semibold" style="color:#16215a">{{ s.category }} — {{ formatMoney(s.suggested_amount) }}</p>
            <p class="text-xs mt-0.5" style="color:#8a9099">{{ s.justification }}</p>
          </div>
          <div class="flex gap-2 flex-shrink-0">
            <button class="text-xs font-semibold hover:underline" style="color:#4a8fa8" @click="acceptSuggestion(s)">Accepter</button>
            <button class="text-xs font-semibold hover:underline" style="color:#ba1a1a" @click="rejectSuggestion(s)">Rejeter</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Prévision budgétaire (IA) — "prévision budgétaire vs réel" : le backend
         (AIService::forecastBudget) existait déjà mais n'avait aucune UI.
         Hors périmètre bailleur — c'est une projection, pas une donnée réelle. -->
    <div v-if="selectedProjectId && !isPartner" class="card space-y-4">
      <div class="flex items-center justify-between">
        <h2 class="font-display font-semibold text-sm text-on-surface">Prévision budgétaire</h2>
        <button class="btn-secondary" :disabled="loadingForecast" @click="generateForecast">
          {{ loadingForecast ? 'Calcul...' : 'Générer une prévision (3 mois)' }}
        </button>
      </div>
      <p v-if="forecastError" class="text-xs font-medium" style="color:#ba1a1a">{{ forecastError }}</p>
      <div v-if="forecast" class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div>
          <p class="font-mono-label text-xs" style="color:#8a9099">Dépensé actuel</p>
          <p class="font-display font-bold text-sm mt-1" style="color:#16215a">{{ formatMoney(forecast.current_spent) }}</p>
        </div>
        <div>
          <p class="font-mono-label text-xs" style="color:#8a9099">Projeté à {{ forecast.horizon_months }} mois</p>
          <p class="font-display font-bold text-sm mt-1" :style="forecast.will_over_budget ? 'color:#ba1a1a' : 'color:#16215a'">{{ formatMoney(forecast.projected_spend) }}</p>
        </div>
        <div>
          <p class="font-mono-label text-xs" style="color:#8a9099">Rythme mensuel</p>
          <p class="font-display font-bold text-sm mt-1" style="color:#16215a">{{ formatMoney(forecast.burn_rate_monthly) }}/mois</p>
        </div>
        <div>
          <p class="font-mono-label text-xs" style="color:#8a9099">Budget épuisé dans</p>
          <p class="font-display font-bold text-sm mt-1" style="color:#16215a">{{ forecast.months_until_depleted != null ? `${forecast.months_until_depleted} mois` : '—' }}</p>
        </div>
      </div>
      <p v-if="forecast?.will_over_budget" class="text-xs font-medium" style="color:#ba1a1a">
        Au rythme actuel, ce projet dépassera son budget alloué avant la fin de l'horizon projeté.
      </p>
    </div>

    <!-- Create budget line — matches BudgetLinePolicy::create exactly (le
         bailleur n'y figure pas : accès lecture seule). -->
    <div v-if="!isPartner" class="flex justify-end">
      <button class="btn-primary" :disabled="!selectedProjectId" @click="openCreate">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Nouvelle ligne budgétaire
      </button>
    </div>

    <div v-if="!isPartner && formOpen" class="card space-y-4">
      <h2 class="font-display font-semibold text-sm text-on-surface">Nouvelle ligne budgétaire</h2>
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Catégorie</label>
          <input v-model="form.category" class="input-field" placeholder="ex: Logistique, Matériel..." />
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Montant alloué (FCFA)</label>
          <input v-model.number="form.allocated" type="number" step="25" class="input-field" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Code comptable (optionnel)</label>
          <!-- Plan comptable imposé par le bailleur, si un bailleur avec un
               catalogue est rattaché au projet — sinon simple champ libre. -->
          <select v-if="availableAccountCodes.length" v-model="form.account_code" class="input-field">
            <option value="">— Sélectionner ou saisir librement —</option>
            <option v-for="code in availableAccountCodes" :key="code.id" :value="code.code">{{ code.code }} — {{ code.label }}</option>
          </select>
          <input v-model="form.account_code" class="input-field mt-1.5" placeholder="ex: 601000" maxlength="20" />
        </div>
      </div>

      <!-- Hiérarchie Objectif -> Activité -> Ligne budgétaire : rattacher
           directement les activités qui utiliseront cette ligne. Optionnel —
           une activité peut toujours choisir sa ligne de son côté aussi. -->
      <div v-if="budgetLineGoals.length">
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Activités concernées (optionnel)</label>
        <div class="space-y-2 max-h-48 overflow-y-auto p-3 rounded-xl" style="border:1px solid #e7e8ea">
          <div v-for="goal in budgetLineGoals" :key="goal.id">
            <p class="text-[10px] font-semibold uppercase tracking-wide mb-1" style="color:#8a9099">{{ goal.title }}</p>
            <label v-for="activity in goal.activities" :key="activity.id" class="flex items-center gap-2 text-xs py-0.5 cursor-pointer" style="color:#16215a">
              <input type="checkbox" :value="activity.id" v-model="form.activity_ids" />
              {{ activity.name }}
            </label>
          </div>
        </div>
      </div>

      <!-- A3 — détecteur d'incohérence finance <-> terrain : fourchette de
           coût unitaire plausible + KPI d'unités livrées. Optionnel — sans
           ça, aucun rapprochement n'est possible pour cette ligne. -->
      <div>
        <label class="block text-xs font-semibold text-on-surface mb-1.5">Détecteur d'incohérence (optionnel)</label>
        <p class="text-[11px] mb-2" style="color:#8a9099">Si renseigné, une alerte se déclenche automatiquement si le coût réel par unité livrée sort de cette fourchette.</p>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
          <select v-model="form.unit_kpi_id" class="input-field">
            <option :value="null">Indicateur d'unités livrées...</option>
            <option v-for="k in budgetLineKpis" :key="k.id" :value="k.id">{{ k.name }}</option>
          </select>
          <input v-model.number="form.expected_unit_cost_min" type="number" min="0" class="input-field" placeholder="Coût min / unité" />
          <input v-model.number="form.expected_unit_cost_max" type="number" min="0" class="input-field" placeholder="Coût max / unité" />
        </div>
      </div>

      <p v-if="formError" class="text-xs font-medium" style="color:#ba1a1a">{{ formError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="saving" @click="createBudget">{{ saving ? 'Création...' : 'Créer' }}</button>
        <button class="btn-secondary" @click="formOpen = false">Annuler</button>
      </div>
    </div>

    <!-- Budget lines — pas pour le Bailleur : le CDC le limite aux figures
         agrégées ci-dessus (cartes + graphiques), jamais le détail par ligne. -->
    <div v-if="!isPartner" class="table-container">
      <div class="p-6" style="border-bottom:1px solid #e7e8ea">
        <h3 class="font-display text-base font-bold" style="color:#16215a">Lignes budgétaires</h3>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead>
            <tr>
              <th class="table-header px-6 py-4">Catégorie</th>
              <th class="table-header px-6 py-4">Alloué</th>
              <th class="table-header px-6 py-4">Dépensé</th>
              <th class="table-header px-6 py-4">Solde</th>
              <th class="table-header px-6 py-4">Consommation</th>
              <th class="table-header px-6 py-4">Blocage</th>
              <th class="table-header px-6 py-4"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td class="px-6 py-4 text-sm" colspan="7" style="color:#8a9099">Chargement...</td>
            </tr>
            <tr v-else-if="!budgets.length">
              <td class="px-6 py-4 text-sm" colspan="7" style="color:#8a9099">Aucune ligne budgétaire pour ce projet.</td>
            </tr>
            <tr
              v-for="budget in budgets"
              v-else
              :id="`budget-line-${budget.id}`"
              :key="budget.id"
              class="table-row"
              :style="highlightBudgetLineId === budget.id ? 'background:rgba(136,69,49,0.08)' : ''"
            >
              <td class="px-6 py-4 font-semibold text-sm" style="color:#16215a">
                {{ budget.category }}
                <span v-if="budget.account_code" class="font-mono-label text-[10px] block" style="color:#8a9099;font-weight:400">{{ budget.account_code }}</span>
              </td>
              <td class="px-6 py-4 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(budget.allocated) }}</td>
              <td class="px-6 py-4 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(budget.spent) }}</td>
              <td class="px-6 py-4 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(budget.balance) }}</td>
              <td class="px-6 py-4">
                <div class="flex flex-col gap-1">
                  <span class="badge" :class="budget.should_alert ? 'badge-error' : 'badge-brand'">{{ Math.round(budget.consumption_percentage) }}%</span>
                  <span v-if="budget.overrun_percentage > 0" class="font-mono-label text-[10px]" style="color:#ba1a1a">Dépassement budgétaire détecté (+{{ budget.overrun_percentage }}%)</span>
                </div>
              </td>
              <!-- Plan §6.3 — bascule du blocage budgétaire (enforce_hard_cap) -->
              <td class="px-6 py-4">
                <label v-if="canManageBudgetLines" class="flex items-center gap-2 cursor-pointer">
                  <input type="checkbox" style="accent-color:#16215a" :checked="budget.enforce_hard_cap" :disabled="togglingCapId === budget.id" @change="toggleHardCap(budget, $event.target.checked)" />
                  <span class="text-xs" :style="budget.enforce_hard_cap ? 'color:#16215a;font-weight:600' : 'color:#8a9099'">
                    {{ budget.enforce_hard_cap ? 'Bloqué' : 'Libre' }}
                  </span>
                </label>
                <span v-else class="badge text-xs" :class="budget.enforce_hard_cap ? 'badge-error' : 'badge-neutral'">
                  {{ budget.enforce_hard_cap ? 'Bloqué' : 'Libre' }}
                </span>
              </td>
              <td class="px-6 py-4 text-right">
                <div class="flex items-center justify-end gap-3">
                  <!-- Plan §F — burn-rate mensuel de CETTE ligne (pas juste
                       le rythme global du projet), pour repérer une ligne
                       qui dérape même quand le projet dans son ensemble
                       semble sain. -->
                  <button class="text-xs font-semibold hover:underline" style="color:#16215a" @click="toggleBudgetLineDetail(budget)">
                    {{ expandedBudgetLineId === budget.id ? 'Masquer' : 'Détail mensuel' }}
                  </button>
                  <button v-if="canManageBudgetLines" class="text-xs font-semibold hover:underline" style="color:#16215a" @click="openReallocation(budget)">
                    Réallouer
                  </button>
                  <AIAssistantButton v-if="!isPartner" context-type="budget" :context-id="budget.id" label="Analyser cet écart" />
                </div>
              </td>
            </tr>
            <tr v-if="expandedBudgetLineId === budget.id" :key="`${budget.id}-detail`">
              <td colspan="7" class="px-6 py-4" style="background:#fafbfc;border-top:1px solid #e7e8ea">
                <div v-if="loadingBurnRate" class="text-xs" style="color:#8a9099">Chargement...</div>
                <template v-else-if="budgetLineBurnRate">
                  <div class="flex items-center gap-6 mb-3 flex-wrap">
                    <p class="text-xs" style="color:#8a9099">
                      Rythme moyen : <span class="font-semibold" style="color:#16215a">{{ formatMoney(budgetLineBurnRate.average_monthly_burn) }}/mois</span>
                    </p>
                    <p v-if="budgetLineBurnRate.projected_depletion_month" class="text-xs" style="color:#ba1a1a">
                      Épuisement projeté : <span class="font-semibold">{{ budgetLineBurnRate.projected_depletion_month }}</span>
                      ({{ budgetLineBurnRate.projected_months_remaining }} mois restants au rythme actuel)
                    </p>
                    <p v-else class="text-xs" style="color:#8a9099">Pas de dépense validée récente — aucune projection possible.</p>
                  </div>
                  <LineChartWidget
                    :title="`Dépenses mensuelles — ${budget.category}`"
                    unit=""
                    :labels="budgetLineBurnRate.monthly.map((m) => m.month)"
                    :data="budgetLineBurnRate.monthly.map((m) => m.amount)"
                  />
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Soumettre une dépense (coordinateur/responsable S&E — pas le comptable, qui valide/rejette ci-dessous) -->
    <div v-if="!isPartner" class="flex items-center justify-between">
      <h3 class="font-display text-base font-bold" style="color:#16215a">Dépenses</h3>
      <button v-if="canSubmitExpense" class="btn-primary" :disabled="!selectedProjectId || !budgets.length" @click="openExpenseForm">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Soumettre une dépense
      </button>
    </div>

    <div v-if="canSubmitExpense && expenseFormOpen" class="card space-y-4">
      <h2 class="font-display font-semibold text-sm text-on-surface">Nouvelle dépense</h2>
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Ligne budgétaire</label>
          <select v-model="expenseForm.budget_line_id" class="input-field">
            <option v-for="b in budgets" :key="b.id" :value="b.id">{{ b.category }} ({{ formatMoney(b.balance) }} disponible)</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Montant (FCFA)</label>
          <input v-model.number="expenseForm.amount" type="number" step="25" class="input-field" />
        </div>
        <!-- Plan §6.1 — activité optionnelle liée à la dépense. -->
        <div>
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Activité liée (optionnel)</label>
          <select v-model="expenseForm.activity_id" class="input-field">
            <option :value="null">Aucune activité</option>
            <option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option>
          </select>
        </div>
        <div>
          <!-- Plan §B.7 — devise de paiement, omise = devise du projet. -->
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Devise (optionnel)</label>
          <select v-model="expenseForm.currency" class="input-field">
            <option value="">Devise du projet ({{ selectedProject?.reference_currency || 'XOF' }})</option>
            <option v-for="c in currencyOptions" :key="c" :value="c">{{ c }}</option>
          </select>
        </div>
        <div>
          <!-- Plan §B.8 — journal (caisse/banque) de paiement. -->
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Journal de trésorerie (optionnel)</label>
          <select v-model="expenseForm.journal_id" class="input-field">
            <option :value="null">Aucun</option>
            <option v-for="j in journals" :key="j.id" :value="j.id">{{ j.name }} ({{ j.currency }})</option>
          </select>
        </div>
        <div class="md:col-span-2">
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Description</label>
          <textarea v-model="expenseForm.description" class="input-field" rows="2" placeholder="Motif de la dépense..."></textarea>
        </div>
        <!-- Plan §6.2 — pièces jointes multiples (en complément du justificatif). -->
        <div class="md:col-span-2">
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Justificatif principal (PDF, image, Excel)</label>
          <input type="file" accept=".pdf,.jpg,.jpeg,.png,.xlsx" class="input-field" @change="onProofFileChange" />
          <!-- B/C — OCR : lit la photo, pré-remplit montant/ligne, jamais soumis automatiquement. -->
          <button
            v-if="expenseProofFile && isImageFile(expenseProofFile)"
            type="button"
            class="btn-secondary mt-2"
            style="padding:6px 14px;font-size:12px"
            :disabled="scanningInvoice"
            @click="scanInvoice"
          >
            {{ scanningInvoice ? 'Lecture...' : '📷 Scanner la facture' }}
          </button>
          <p v-if="invoiceScanNote" class="text-xs mt-1.5" style="color:#2e7d32">{{ invoiceScanNote }}</p>
          <p v-if="invoiceScanError" class="text-xs mt-1.5" style="color:#ba1a1a">{{ invoiceScanError }}</p>
        </div>
        <div class="md:col-span-2">
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Pièces jointes supplémentaires (optionnel)</label>
          <input type="file" accept=".pdf,.jpg,.jpeg,.png,.xlsx" multiple class="input-field" @change="onProofFilesChange" />
          <p v-if="expenseProofFiles.length" class="text-[11px] mt-1 font-medium" style="color:#16215a">
            {{ expenseProofFiles.length }} fichier(s) sélectionné(s) : {{ expenseProofFiles.map(f => f.name).join(', ') }}
          </p>
        </div>
      </div>
      <p v-if="expenseFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ expenseFormError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="submittingExpense" @click="submitExpense">{{ submittingExpense ? 'Envoi...' : 'Soumettre' }}</button>
        <button class="btn-secondary" @click="expenseFormOpen = false">Annuler</button>
      </div>
    </div>

    <!-- Liste des Dépenses Récentes — table unifiée (en attente / approuvées /
         payées / rejetées via le même filtre). Approuver l'opportunité est
         réservé au coordinateur (ExpensePolicy::approve, depuis 'pending'
         uniquement) ; valider/payer est réservé au comptable
         (ExpensePolicy::validate, depuis 'coordinator_approved' uniquement).
         Le bailleur voit la même liste, mais uniquement les dépenses payées
         (le backend force ce filtre — voir FinanceController::expenses()). -->
    <div class="table-container">
      <div class="p-6 flex items-center justify-between flex-wrap gap-3" style="border-bottom:1px solid #e7e8ea">
        <h3 class="font-display text-base font-bold" style="color:#16215a">Liste des Dépenses Récentes</h3>
        <select v-if="!isPartner" v-model="historyStatus" class="input-field w-auto" style="padding-top:6px;padding-bottom:6px" @change="loadHistory">
          <option value="pending">En attente</option>
          <option value="coordinator_approved">Approuvées — à payer</option>
          <option value="validated">Payées</option>
          <option value="rejected">Rejetées</option>
        </select>
        <span v-else class="badge badge-success text-xs">Dépenses payées</span>
      </div>
      <div v-if="loadingHistory" class="p-6 text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!historyExpenses.length" class="p-6 text-sm" style="color:#8a9099">
        Aucune dépense {{ isPartner ? 'payée pour le moment' : { pending: 'en attente', coordinator_approved: 'approuvée en attente de paiement', validated: 'payée', rejected: 'rejetée' }[historyStatus] }}.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead>
            <tr>
              <th class="table-header px-6 py-3">Date</th>
              <th class="table-header px-6 py-3">Description</th>
              <th class="table-header px-6 py-3">Montant</th>
              <th class="table-header px-6 py-3 text-center">Preuve</th>
              <th class="table-header px-6 py-3">Statut</th>
              <th class="table-header px-6 py-3">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="e in historyExpenses" :key="e.id" class="table-row">
              <td class="px-6 py-3 text-xs" style="color:#8a9099">{{ formatDate(e.created_at) }}</td>
              <td class="px-6 py-3">
                <p class="text-sm font-semibold" :style="e.description ? 'color:#16215a' : 'color:#c7cbd1;font-style:italic'">{{ e.description || 'Détails réservés au comptable' }}</p>
                <p class="font-mono-label text-xs mt-0.5" style="color:#8a9099">
                  {{ e.budget_line?.category }}{{ e.activity?.name ? ` · ${e.activity.name}` : '' }}
                </p>
                <!-- Bailleur (Plan) : "vérifier visuellement les factures d'achat
                     validées" — liens réels vers les pièces jointes, pas
                     seulement leur nombre. Aussi utile au comptable. -->
                <div v-if="e.attachments?.length" class="flex flex-wrap gap-2 mt-1.5">
                  <a
                    v-for="att in e.attachments" :key="att.id"
                    :href="att.url" target="_blank" rel="noopener"
                    class="font-mono-label text-[10px] px-2 py-0.5 rounded-md"
                    style="color:#16215a;background:#eef1f7;text-decoration:none"
                  >📎 {{ att.original_name || att.type || 'Pièce jointe' }}</a>
                </div>
                <p v-else-if="(e.attachments?.length || 0) === 0 && e.has_proof === false && !isPartner" class="text-[10px] mt-1" style="color:#c7cbd1">Aucune pièce jointe</p>
              </td>
              <td class="px-6 py-3 font-mono-label text-sm tabular-nums" style="color:#16215a">
                {{ formatMoney(e.amount) }}
                <span v-if="e.currency" class="badge badge-neutral text-[9px] ml-1">{{ e.currency }}</span>
              </td>
              <td class="px-6 py-3 text-center">
                <LucideIcon :name="e.has_proof ? 'FileCheck2' : 'FileX2'" class="w-4 h-4 mx-auto" :style="e.has_proof ? 'color:#4a8fa8' : 'color:#c7cbd1'" />
              </td>
              <td class="px-6 py-3">
                <div class="flex flex-col gap-1 items-start">
                  <span class="badge text-xs" :class="expenseStatusBadge(e.status)">{{ expenseStatusLabel(e.status) }}</span>
                  <span v-if="e.requires_coordinator_notification" class="badge badge-warning text-xs">Comptable notifié</span>
                  <span v-if="exceedsAllocation(e)" class="badge badge-error text-xs" title="Cette dépense dépasse le solde disponible de la ligne budgétaire">Dépassement détecté</span>
                  <!-- Plan §D — jamais bloquant : juste un signal visible au
                       comptable avant sa décision de paiement. -->
                  <span
                    v-if="e.eligibility_warnings?.length"
                    class="badge badge-warning text-xs"
                    :title="e.eligibility_warnings.join(' — ')"
                  >⚠ Éligibilité bailleur</span>
                  <!-- Plan §E — même reçu réutilisé sur une autre dépense du projet. -->
                  <span
                    v-if="e.duplicate_attachment_warning"
                    class="badge badge-error text-xs"
                    :title="e.duplicate_attachment_warning"
                  >⚠ Justificatif dupliqué</span>
                </div>
              </td>
              <td class="px-6 py-3">
                <!-- Étape 1 — le coordinateur approuve l'opportunité (ExpensePolicy::approve). -->
                <div v-if="isCoordinatorApprover && e.status === 'pending'" class="flex items-center gap-2 flex-shrink-0">
                  <button class="btn-primary" style="padding:6px 14px;font-size:12px" :disabled="actingOnExpense === e.id" @click="approveExpense(e)">Approuver l'opportunité</button>
                  <button class="btn-secondary" style="padding:6px 14px;font-size:12px;color:#ba1a1a;border-color:#ba1a1a" :disabled="actingOnExpense === e.id" @click="openRejectPrompt(e)">Rejeter</button>
                </div>
                <!-- Étape 2 — le comptable valide la conformité et paie (ExpensePolicy::validate).
                     Plan §B.7 — une dépense en devise étrangère sans taux confirmé exige un taux avant paiement. -->
                <div v-else-if="isAccountant && e.status === 'coordinator_approved' && e.currency && !e.exchange_rate" class="flex flex-col gap-1.5">
                  <label class="text-[10px] font-semibold" style="color:#8a9099">Taux de change ({{ e.currency }} → {{ selectedProject?.reference_currency || 'XOF' }})</label>
                  <div class="flex items-center gap-2">
                    <input v-model.number="exchangeRateInputs[e.id]" type="number" step="0.000001" min="0" class="input-field w-24" style="padding:4px 6px" placeholder="ex: 655.96" />
                    <button class="btn-primary" style="padding:6px 14px;font-size:12px" :disabled="actingOnExpense === e.id || !exchangeRateInputs[e.id]" @click="validateExpense(e, exchangeRateInputs[e.id])">Payer avec ce taux</button>
                    <button class="btn-secondary" style="padding:6px 14px;font-size:12px;color:#ba1a1a;border-color:#ba1a1a" :disabled="actingOnExpense === e.id" @click="openRejectPrompt(e)">Rejeter</button>
                  </div>
                </div>
                <div v-else-if="isAccountant && e.status === 'coordinator_approved'" class="flex items-center gap-2 flex-shrink-0">
                  <button class="btn-primary" style="padding:6px 14px;font-size:12px" :disabled="actingOnExpense === e.id" @click="validateExpense(e)">Payer</button>
                  <button class="btn-secondary" style="padding:6px 14px;font-size:12px;color:#ba1a1a;border-color:#ba1a1a" :disabled="actingOnExpense === e.id" @click="openRejectPrompt(e)">Rejeter</button>
                </div>
                <span v-else-if="e.status === 'coordinator_approved'" class="text-xs italic" style="color:#8a9099">Approuvé par {{ e.coordinator_approver?.name || '—' }}, en attente du comptable</span>
                <span v-else-if="e.status === 'validated'" class="text-xs italic" style="color:#8a9099">Payé par {{ e.validator?.name || '—' }}</span>
                <span v-else-if="e.status === 'rejected'" class="text-xs italic" style="color:#8a9099">Rejeté par {{ e.validator?.name || e.coordinator_approver?.name || '—' }}</span>
                <span v-else class="text-xs" style="color:#c7cbd1">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Plan §6.3 — circuit de réallocation budgétaire (gestionnaires :
         coordonnateur / responsable S&E / super admin). -->
    <div v-if="!isPartner && canManageBudgetLines && selectedProjectId" class="table-container">
      <div class="p-6 flex items-center justify-between flex-wrap gap-3" style="border-bottom:1px solid #e7e8ea">
        <h3 class="font-display text-base font-bold" style="color:#16215a">Réallocations budgétaires</h3>
        <button class="btn-secondary" style="padding:6px 14px;font-size:12px" :disabled="!budgets.length" @click="openReallocation(null)">
          + Demander une réallocation
        </button>
      </div>
      <div v-if="loadingReallocations" class="p-6 text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!reallocations.length" class="p-6 text-sm" style="color:#8a9099">
        Aucune demande de réallocation.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead>
            <tr>
              <th class="table-header px-6 py-3">De → Vers</th>
              <th class="table-header px-6 py-3">Montant</th>
              <th class="table-header px-6 py-3">Motif</th>
              <th class="table-header px-6 py-3">Demandé par</th>
              <th class="table-header px-6 py-3">Statut</th>
              <th class="table-header px-6 py-3">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in reallocations" :key="r.id" class="table-row">
              <td class="px-6 py-3 text-sm" style="color:#16215a">
                {{ r.from_budget_line?.category }} → {{ r.to_budget_line?.category }}
              </td>
              <td class="px-6 py-3 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(r.amount) }}</td>
              <td class="px-6 py-3 text-xs" style="color:#8a9099">{{ r.reason || '—' }}</td>
              <td class="px-6 py-3 text-xs" style="color:#8a9099">{{ r.requester?.name || '—' }}</td>
              <td class="px-6 py-3">
                <span class="badge text-xs" :class="reallocationStatusBadge(r.status)">{{ reallocationStatusLabel(r.status) }}</span>
              </td>
              <td class="px-6 py-3">
                <div v-if="r.status === 'pending'" class="flex items-center gap-2 flex-shrink-0">
                  <button class="btn-primary" style="padding:6px 14px;font-size:12px" :disabled="actingOnReallocation === r.id" @click="decideReallocation(r, 'approve')">Approuver</button>
                  <button class="btn-secondary" style="padding:6px 14px;font-size:12px;color:#ba1a1a;border-color:#ba1a1a" :disabled="actingOnReallocation === r.id" @click="decideReallocation(r, 'reject')">Rejeter</button>
                </div>
                <span v-else-if="r.approver" class="text-xs italic" style="color:#8a9099">Par {{ r.approver.name }}</span>
                <span v-else class="text-xs" style="color:#c7cbd1">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Plan §B.6 — bailleurs multiples & tranches de financement. Lecture
         ouverte au Bailleur (scopée à son projet via authorizeProject) ;
         gestion réservée aux gestionnaires (ProjectFunderPolicy). -->
    <div v-if="selectedProjectId" class="table-container">
      <div class="p-6 flex items-center justify-between flex-wrap gap-3" style="border-bottom:1px solid #e7e8ea">
        <h3 class="font-display text-base font-bold" style="color:#16215a">Bailleurs & Plan de financement</h3>
        <button v-if="canManageBudgetLines" class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openFunderForm">
          + Ajouter un bailleur
        </button>
      </div>

      <div v-if="canManageBudgetLines && funderFormOpen" class="p-6 space-y-3" style="border-bottom:1px solid #e7e8ea">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom du bailleur</label>
            <input v-model="funderForm.funder_name" class="input-field" placeholder="ex: Union Européenne" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Pays (optionnel)</label>
            <input v-model="funderForm.funder_country" class="input-field" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Montant de la contribution (optionnel)</label>
            <input v-model.number="funderForm.contribution_amount" type="number" class="input-field" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">% de la contribution (optionnel)</label>
            <input v-model.number="funderForm.contribution_percent" type="number" min="0" max="100" class="input-field" />
          </div>
        </div>
        <p v-if="funderFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ funderFormError }}</p>
        <div class="flex gap-2">
          <button class="btn-primary" :disabled="savingFunder" @click="addFunder">{{ savingFunder ? 'Enregistrement...' : 'Ajouter' }}</button>
          <button class="btn-secondary" @click="funderFormOpen = false">Annuler</button>
        </div>
      </div>

      <div v-if="!funders.length" class="p-6 text-sm" style="color:#8a9099">Aucun bailleur enregistré pour ce projet.</div>
      <div v-else class="divide-y" style="border-color:#e7e8ea">
        <div v-for="pf in funders" :key="pf.id" class="p-6">
          <div class="flex items-center justify-between flex-wrap gap-3">
            <div>
              <p class="text-sm font-semibold" style="color:#16215a">{{ pf.funder?.name }}</p>
              <p class="text-xs" style="color:#8a9099">
                {{ pf.funder?.country || '—' }}
                <span v-if="pf.contribution_amount"> · {{ formatMoney(pf.contribution_amount) }}</span>
                <span v-if="pf.contribution_percent"> · {{ pf.contribution_percent }}%</span>
                <span> · {{ formatMoney(pf.total_received) }} reçu(s) sur {{ (pf.tranches || []).length }} tranche(s)</span>
              </p>
            </div>
            <div class="flex items-center gap-3">
              <button class="text-xs font-semibold hover:underline" style="color:#16215a" @click="toggleFunderExpanded(pf)">
                {{ expandedFunderId === pf.id ? 'Masquer les tranches' : 'Voir les tranches' }}
              </button>
              <button v-if="canManageBudgetLines" class="text-[10px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeFunder(pf)">Retirer</button>
            </div>
          </div>

          <div v-if="expandedFunderId === pf.id" class="mt-4 pl-4" style="border-left:2px solid #e7e8ea">
            <div v-if="canManageBudgetLines" class="mb-3">
              <button v-if="trancheFormOpen !== pf.id" class="text-xs font-semibold hover:underline" style="color:#16215a" @click="openTrancheForm(pf)">+ Ajouter une tranche</button>
              <div v-else class="space-y-2">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                  <input v-model="trancheForm.label" class="input-field" placeholder="ex: Tranche 1" />
                  <input v-model.number="trancheForm.expected_amount" type="number" class="input-field" placeholder="Montant attendu" />
                  <input v-model="trancheForm.expected_date" type="date" class="input-field" />
                </div>
                <input v-model="trancheForm.condition_note" class="input-field" placeholder="Condition (optionnel, ex: après rapport intermédiaire)" />
                <p v-if="trancheFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ trancheFormError }}</p>
                <div class="flex gap-2">
                  <button class="btn-primary" style="padding:6px 14px;font-size:12px" :disabled="savingTranche" @click="addTranche(pf)">Enregistrer</button>
                  <button class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="trancheFormOpen = null">Annuler</button>
                </div>
              </div>
            </div>

            <p v-if="!(pf.tranches || []).length" class="text-xs" style="color:#8a9099">Aucune tranche enregistrée.</p>
            <div v-for="t in pf.tranches || []" :key="t.id" class="flex items-center justify-between flex-wrap gap-2 py-2" style="border-top:1px solid #f3f4f6">
              <div>
                <p class="text-xs font-semibold" style="color:#16215a">{{ t.label }} — {{ formatMoney(t.expected_amount) }}</p>
                <p class="text-[10px]" style="color:#8a9099">{{ t.condition_note || (t.expected_date ? `Attendue le ${formatDate(t.expected_date)}` : '') }}</p>
              </div>
              <div class="flex items-center gap-2">
                <span class="badge text-xs" :class="trancheStatusBadge(t.status)">{{ trancheStatusLabel(t.status) }}</span>
                <template v-if="t.status !== 'received' && (isAccountant || canManageBudgetLines)">
                  <input
                    :value="receiptAmount(t)"
                    type="number"
                    class="input-field w-24"
                    style="padding:4px 6px"
                    :placeholder="t.expected_amount"
                    @input="setReceiptAmount(t, $event.target.value)"
                  />
                  <button class="btn-secondary" style="padding:4px 10px;font-size:11px" @click="recordTrancheReceipt(pf, t)">Marquer reçue</button>
                </template>
              </div>
            </div>

            <!-- Plan comptable imposé par ce bailleur — le comptable (et les
                 gestionnaires) alimentent ce catalogue, utilisé ensuite comme
                 suggestion à la création d'une ligne budgétaire ci-dessus. -->
            <div class="mt-4 pt-3" style="border-top:1px solid #f3f4f6">
              <p class="text-[10px] font-semibold uppercase tracking-wide mb-2" style="color:#8a9099">Plan comptable</p>
              <p v-if="!(pf.funder?.account_codes || []).length" class="text-xs" style="color:#8a9099">Aucun code comptable défini pour ce bailleur.</p>
              <div v-for="code in pf.funder?.account_codes || []" :key="code.id" class="flex items-center justify-between py-1">
                <span class="text-xs" style="color:#16215a">{{ code.code }} — {{ code.label }}</span>
                <button v-if="isAccountant || canManageBudgetLines" class="text-[10px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeAccountCode(pf, code)">Supprimer</button>
              </div>

              <div v-if="isAccountant || canManageBudgetLines" class="mt-2">
                <button v-if="accountCodeFormOpen !== pf.id" class="text-xs font-semibold hover:underline" style="color:#16215a" @click="openAccountCodeForm(pf)">+ Ajouter un code comptable</button>
                <div v-else class="space-y-2">
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <input v-model="accountCodeForm.code" class="input-field" style="padding:4px 6px" placeholder="Code, ex: 601000" maxlength="20" />
                    <input v-model="accountCodeForm.label" class="input-field" style="padding:4px 6px" placeholder="Libellé, ex: Achats de fournitures" />
                  </div>
                  <p v-if="accountCodeFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ accountCodeFormError }}</p>
                  <div class="flex gap-2">
                    <button class="btn-primary" style="padding:4px 10px;font-size:11px" :disabled="savingAccountCode" @click="addAccountCode(pf)">Enregistrer</button>
                    <button class="btn-secondary" style="padding:4px 10px;font-size:11px" @click="accountCodeFormOpen = null">Annuler</button>
                  </div>
                </div>
              </div>
            </div>

            <!-- Plan §D — règles d'éligibilité de ce bailleur : jamais
                 bloquantes, juste une alerte visible au comptable à la
                 validation d'une dépense (voir FunderEligibilityService). -->
            <div class="mt-4 pt-3" style="border-top:1px solid #f3f4f6">
              <p class="text-[10px] font-semibold uppercase tracking-wide mb-2" style="color:#8a9099">Règles d'éligibilité</p>
              <p v-if="!(pf.funder?.eligibility_rules || []).length" class="text-xs" style="color:#8a9099">Aucune règle définie pour ce bailleur.</p>
              <div v-for="rule in pf.funder?.eligibility_rules || []" :key="rule.id" class="flex items-start justify-between gap-2 py-1">
                <div>
                  <p class="text-xs font-semibold" style="color:#16215a">{{ eligibilityRuleSummary(rule) }}</p>
                  <p class="text-[11px]" style="color:#8a9099">{{ rule.message }}</p>
                </div>
                <button v-if="isAccountant || canManageBudgetLines" class="text-[10px] font-semibold hover:underline flex-shrink-0" style="color:#ba1a1a" @click="removeEligibilityRule(pf, rule)">Supprimer</button>
              </div>

              <div v-if="isAccountant || canManageBudgetLines" class="mt-2">
                <button v-if="eligibilityRuleFormOpen !== pf.id" class="text-xs font-semibold hover:underline" style="color:#16215a" @click="openEligibilityRuleForm(pf)">+ Ajouter une règle</button>
                <div v-else class="space-y-2">
                  <select v-model="eligibilityRuleForm.rule_type" class="input-field" style="padding:4px 6px">
                    <option value="forbidden_keyword">Mot-clé interdit (ex: alcool)</option>
                    <option value="amount_cap">Plafond de montant</option>
                  </select>
                  <input
                    v-if="eligibilityRuleForm.rule_type === 'forbidden_keyword'"
                    v-model="eligibilityRuleForm.keywords"
                    class="input-field"
                    style="padding:4px 6px"
                    placeholder="Mots interdits séparés par des virgules, ex: alcool, boisson alcoolisée"
                  />
                  <input
                    v-else
                    v-model.number="eligibilityRuleForm.max_amount"
                    type="number"
                    class="input-field"
                    style="padding:4px 6px"
                    placeholder="Montant plafond, ex: 500000"
                  />
                  <input v-model="eligibilityRuleForm.message" class="input-field" style="padding:4px 6px" placeholder="Message affiché au comptable, ex: Devis comparatifs requis." />
                  <p v-if="eligibilityRuleFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ eligibilityRuleFormError }}</p>
                  <div class="flex gap-2">
                    <button class="btn-primary" style="padding:4px 10px;font-size:11px" :disabled="savingEligibilityRule" @click="addEligibilityRule(pf)">Enregistrer</button>
                    <button class="btn-secondary" style="padding:4px 10px;font-size:11px" @click="eligibilityRuleFormOpen = null">Annuler</button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Plan §B.8 — journaux de trésorerie (caisse/banque). -->
    <div v-if="selectedProjectId && (canManageBudgetLines || isAccountant)" class="table-container">
      <div class="p-6 flex items-center justify-between flex-wrap gap-3" style="border-bottom:1px solid #e7e8ea">
        <h3 class="font-display text-base font-bold" style="color:#16215a">Journaux de trésorerie</h3>
        <button v-if="canManageBudgetLines" class="btn-secondary" style="padding:6px 14px;font-size:12px" @click="openJournalForm">
          + Nouveau journal
        </button>
      </div>

      <div v-if="canManageBudgetLines && journalFormOpen" class="p-6 space-y-3" style="border-bottom:1px solid #e7e8ea">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Nom</label>
            <input v-model="journalForm.name" class="input-field" placeholder="ex: Caisse Lomé" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Type</label>
            <select v-model="journalForm.type" class="input-field">
              <option value="caisse">Caisse</option>
              <option value="banque">Banque</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Devise</label>
            <select v-model="journalForm.currency" class="input-field">
              <option value="">Devise du projet ({{ selectedProject?.reference_currency || 'XOF' }})</option>
              <option v-for="c in currencyOptions" :key="c" :value="c">{{ c }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Solde initial</label>
            <input v-model.number="journalForm.initial_balance" type="number" class="input-field" />
          </div>
        </div>
        <p v-if="journalFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ journalFormError }}</p>
        <div class="flex gap-2">
          <button class="btn-primary" :disabled="savingJournal" @click="addJournal">{{ savingJournal ? 'Création...' : 'Créer' }}</button>
          <button class="btn-secondary" @click="journalFormOpen = false">Annuler</button>
        </div>
      </div>

      <div v-if="!journals.length" class="p-6 text-sm" style="color:#8a9099">Aucun journal de trésorerie pour ce projet.</div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead>
            <tr>
              <th class="table-header px-6 py-3">Nom</th>
              <th class="table-header px-6 py-3">Type</th>
              <th class="table-header px-6 py-3">Devise</th>
              <th class="table-header px-6 py-3">Solde actuel</th>
              <th class="table-header px-6 py-3"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="j in journals" :key="j.id" class="table-row">
              <td class="px-6 py-3 text-sm font-semibold" style="color:#16215a">{{ j.name }}</td>
              <td class="px-6 py-3 text-xs" style="color:#8a9099">{{ j.type === 'caisse' ? 'Caisse' : 'Banque' }}</td>
              <td class="px-6 py-3 text-xs" style="color:#8a9099">{{ j.currency }}</td>
              <td class="px-6 py-3 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ j.current_balance?.toLocaleString('fr-FR') }} {{ j.currency }}</td>
              <td class="px-6 py-3 text-right">
                <button v-if="canManageBudgetLines" class="text-[10px] font-semibold hover:underline" style="color:#ba1a1a" @click="removeJournal(j)">Supprimer</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Reject reason modal -->
    <div v-if="rejectTarget" class="quick-modal-backdrop" @click="rejectTarget = null">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Rejeter la dépense</h3>
        <p class="text-xs mb-3" style="color:#8a9099">{{ rejectTarget.description }} — {{ formatMoney(rejectTarget.amount) }}</p>
        <textarea v-model="rejectReason" class="input-field" rows="3" placeholder="Motif du rejet (obligatoire)..."></textarea>
        <p v-if="rejectError" class="text-xs font-medium mt-2" style="color:#ba1a1a">{{ rejectError }}</p>
        <div class="flex gap-2 justify-end mt-4">
          <button class="btn-secondary" @click="rejectTarget = null">Annuler</button>
          <button class="btn-primary" style="background:#ba1a1a" :disabled="actingOnExpense === rejectTarget.id" @click="confirmReject">Confirmer le rejet</button>
        </div>
      </div>
    </div>

    <!-- Plan §6.3 — modal de demande de réallocation budgétaire -->
    <div v-if="reallocationModalOpen" class="quick-modal-backdrop" @click="reallocationModalOpen = false">
      <div class="quick-modal card" @click.stop>
        <h3 class="font-display font-semibold text-sm mb-3" style="color:#16215a">Demande de réallocation</h3>
        <div class="space-y-3">
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Ligne source</label>
            <select v-model="reallocationFromId" class="input-field" @change="onReallocationSourceChange">
              <option v-for="b in budgets" :key="b.id" :value="b.id">{{ b.category }} ({{ formatMoney(b.balance) }} disponible)</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Ligne destination</label>
            <select v-model="reallocationToId" class="input-field">
              <option v-for="b in reallocationTargets" :key="b.id" :value="b.id">{{ b.category }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Montant (FCFA)</label>
            <input v-model.number="reallocationAmount" type="number" step="25" class="input-field" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-on-surface mb-1.5">Motif (optionnel)</label>
            <textarea v-model="reallocationReason" class="input-field" rows="2" placeholder="Ex. Surcharge logistique..."></textarea>
          </div>
        </div>
        <p v-if="reallocationError" class="text-xs font-medium mt-2" style="color:#ba1a1a">{{ reallocationError }}</p>
        <div class="flex gap-2 justify-end mt-4">
          <button class="btn-secondary" @click="reallocationModalOpen = false">Annuler</button>
          <button class="btn-primary" :disabled="reallocationSaving" @click="submitReallocation">
            {{ reallocationSaving ? 'Envoi...' : 'Soumettre la demande' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { Doughnut } from 'vue-chartjs'
import GaugeWidget from '~/components/widgets/GaugeWidget.vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import LineChartWidget from '~/components/widgets/LineChartWidget.vue'
import ComboChartWidget from '~/components/widgets/ComboChartWidget.vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()
const isAccountant = computed(() => currentUser.value?.role === 'accountant')
// Step 1 of 2 (ExpensePolicy::approve) — deliberately coordinator only, not
// grouped with se_manager like most other management actions on this page.
const isCoordinatorApprover = computed(() => currentUser.value?.role === 'coordinator')
// Matches BudgetLinePolicy/ExpensePolicy::viewAny — the bailleur reads the
// real budget/expense ledger but never creates/submits/validates/generates
// anything on this page ("il peut visualiser le budget et les dépenses
// faites, pas plus").
const isPartner = computed(() => currentUser.value?.role === 'partner')

// Matches ExpensePolicy::create exactly: le comptable valide/rejette, il ne
// soumet jamais lui-même une dépense. field_agent soumet aussi (dépenses de
// terrain — transport, petits achats), essentiellement via mobile mais
// disponible ici aussi pour la cohérence.
const canSubmitExpense = computed(() => ['coordinator', 'se_manager', 'super_admin', 'field_agent'].includes(currentUser.value?.role))

// Plan §6.3 — les gestionnaires (BudgetLinePolicy::create /
// BudgetReallocationRequestPolicy) peuvent basculer le hard cap et gérer les
// réallocations. Le comptable valide les dépenses ; le bailleur lit.
const canManageBudgetLines = computed(() => ['coordinator', 'se_manager', 'super_admin'].includes(currentUser.value?.role))

// Matches ReportPolicy::CAN_GENERATE exactly (coordinator/se_manager/
// accountant/super_admin) — the budget-report button must only appear for
// roles the backend actually lets generate a report.
const canGenerateReport = computed(() => ['coordinator', 'se_manager', 'accountant', 'super_admin'].includes(currentUser.value?.role))

const reportMenuOpen = ref(false)
const { generateAndDownload, downloadReport, downloading: generatingReport, error: reportError } = useReportDownload()

const closeReportMenuOnOutsideClick = (e) => {
  if (reportMenuOpen.value && !e.target.closest('[data-purpose="budget-report-menu"]')) reportMenuOpen.value = false
}
onMounted(() => document.addEventListener('click', closeReportMenuOnOutsideClick))
onBeforeUnmount(() => document.removeEventListener('click', closeReportMenuOnOutsideClick))

const downloadBudgetReport = async (format) => {
  reportMenuOpen.value = false
  await generateAndDownload(selectedProjectId.value, {
    type: 'financial',
    format,
    title: `Rapport budgétaire — ${selectedProject.value?.name || ''} — ${new Date().toLocaleDateString('fr-FR')}`,
  })
}

// Bailleur : lecture seule des rapports déjà générés (ReportPolicy::viewAny/
// download le permettent déjà — jamais 'generate'). Chargé seulement pour ce
// rôle, pas à chaque visite pour tout le monde.
const financialReports = ref([])
const downloadingReportId = ref(null)
const loadFinancialReports = async () => {
  const projectId = selectedProjectId.value
  if (!projectId || !isPartner.value) {
    financialReports.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/reports`)
    if (selectedProjectId.value !== projectId) return
    const rows = res.data?.data || res.data || []
    financialReports.value = rows.filter(r => r.type === 'financial' && r.status === 'generated')
  } catch {
    if (selectedProjectId.value === projectId) financialReports.value = []
  }
}

const downloadExistingReport = async (report) => {
  downloadingReportId.value = report.id
  try {
    await downloadReport(report)
  } finally {
    downloadingReportId.value = null
  }
}

// Deep-link from a "budget_alert" notification (NotificationService) —
// highlights and scrolls to the specific budget line once it has loaded.
const highlightBudgetLineId = ref(null)

const projects = ref([])
const selectedProjectId = ref(null)
const budgets = ref([])
const activities = ref([])
const summary = ref({})
const loading = ref(true)
const formOpen = ref(false)
const saving = ref(false)
const formError = ref('')
// Plan §B.9 — code comptable libre, optionnel. activity_ids : hiérarchie
// Objectif -> Activité -> Ligne budgétaire, optionnelle elle aussi.
const form = reactive({
  category: '', allocated: 0, account_code: '', activity_ids: [],
  // A3 — détecteur d'incohérence finance <-> terrain, optionnel.
  unit_kpi_id: null, expected_unit_cost_min: null, expected_unit_cost_max: null,
})
const suggestions = ref([])
const loadingSuggestions = ref(false)
const regenerating = ref(false)
const typeRequiredMessage = ref('')

// ── Prévision budgétaire (IA) ────────────────────────────────────────────
const forecast = ref(null)
const loadingForecast = ref(false)
const forecastError = ref('')

const generateForecast = async () => {
  if (!selectedProjectId.value) return
  loadingForecast.value = true
  forecastError.value = ''
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/ai/budget-forecast`, {
      method: 'POST',
      body: { horizon_months: 3 },
    })
    forecast.value = res.data || null
  } catch (error) {
    forecastError.value = error?.data?.message || 'Impossible de générer la prévision.'
  } finally {
    loadingForecast.value = false
  }
}

// Partie E.5: legacy projects (created before project_type existed) can't
// get AI suggestions until a type is set — see the selector on the project page.
const selectedProject = computed(() => projects.value.find((p) => p.id === selectedProjectId.value))

const formatMoney = (value) => value ? `${Number(value).toLocaleString('fr-FR')} FCFA` : '0 FCFA'

// Plan §B.5 — IPC ≥1 vert (bonne gestion), 0.8-1 orange (vigilance), <0.8 rouge (alerte critique).
const ipcStatusLabels = { green: 'Bonne gestion', orange: 'Vigilance', red: 'Alerte critique', unknown: 'N/A' }
const ipcStatusColors = { green: 'color:#2e7d32', orange: 'color:#c98a2c', red: 'color:#ba1a1a', unknown: 'color:#8a9099' }
const ipcStatusBadges = { green: 'badge-success', orange: 'badge-warning', red: 'badge-error', unknown: 'badge-neutral' }
const ipcStatusLabel = (status) => ipcStatusLabels[status] || ipcStatusLabels.unknown
const ipcColor = (status) => ipcStatusColors[status] || ipcStatusColors.unknown
const ipcBadge = (status) => ipcStatusBadges[status] || ipcStatusBadges.unknown
const formatDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'

const expenseStatusMap = {
  pending: { label: 'En attente d’approbation', badge: 'badge-warning' },
  coordinator_approved: { label: 'Approuvé — en attente de paiement', badge: 'badge-brand' },
  validated: { label: 'Payé', badge: 'badge-success' },
  rejected: { label: 'Rejeté', badge: 'badge-error' },
}
const expenseStatusLabel = (status) => expenseStatusMap[status]?.label || status
const expenseStatusBadge = (status) => expenseStatusMap[status]?.badge || 'badge-neutral'

// ── Allocation Budget (donut) + Détails par Catégorie ───────────────────────
const ALLOCATION_COLORS = ['#16215a', '#4a8fa8', '#c9963a', '#2e7d32', '#8a9099']
const allocationColor = (i) => ALLOCATION_COLORS[i % ALLOCATION_COLORS.length]

const totalAllocated = computed(() => categoryBreakdown.value.reduce((sum, c) => sum + Number(c.allocated || 0), 0))
const categoryShare = (c) => totalAllocated.value > 0 ? Math.round((Number(c.allocated) / totalAllocated.value) * 100) : 0

const categoryStatus = (percentage) => {
  if (percentage >= 90) return { label: 'Critique', dot: '#ba1a1a', style: 'color:#93000a' }
  if (percentage >= 70) return { label: 'Attention', dot: '#c9963a', style: 'color:#8a6415' }
  return { label: 'Optimal', dot: '#2e7d32', style: 'color:#2e7d32' }
}

const allocationChartData = computed(() => ({
  labels: categoryBreakdown.value.map((c) => c.category),
  datasets: [{
    data: categoryBreakdown.value.map((c) => Number(c.allocated)),
    backgroundColor: categoryBreakdown.value.map((_, i) => allocationColor(i)),
    borderWidth: 0,
  }],
}))
const allocationChartOptions = {
  cutout: '72%',
  plugins: { legend: { display: false }, tooltip: { enabled: true } },
  maintainAspectRatio: false,
  animation: { duration: 500 },
}

// Live comparison against the line's CURRENT balance (not a snapshot from
// submission time) — submitExpense() no longer blocks a submission that
// would exceed it, it only flags it (see FinanceController::submitExpense()).
const exceedsAllocation = (expense) => {
  const line = expense.budget_line
  if (!line) return false
  return Number(expense.amount) > (Number(line.allocated) - Number(line.spent))
}

// ── Widgets graphiques (Jauge/Barres/Combo) ─────────────────────────────────
const monthlySeries = ref([])
const formatMonth = (ym) => new Date(`${ym}-01`).toLocaleDateString('fr-FR', { month: 'short', year: '2-digit' })

// FinanceController::summary() builds by_category via groupBy('category'),
// which serializes as a JSON object keyed by category name, not an array —
// Object.values() normalizes it before mapping.
const categoryBreakdown = computed(() => Object.values(summary.value.by_category || {}))
const categoryLabels = computed(() => categoryBreakdown.value.map((c) => c.category))
const categoryAllocated = computed(() => categoryBreakdown.value.map((c) => Number(c.allocated)))
const categorySpent = computed(() => categoryBreakdown.value.map((c) => Number(c.spent)))

const monthlySeriesLabels = computed(() => monthlySeries.value.map((t) => formatMonth(t.month)))
const monthlySpentData = computed(() => monthlySeries.value.map((t) => t.monthly_spent))
const cumulativeConsumptionData = computed(() => monthlySeries.value.map((t) => t.cumulative_consumption_percentage))

const loadMonthlySeries = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    monthlySeries.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/finance/monthly-series`)
    if (selectedProjectId.value !== projectId) return
    monthlySeries.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) monthlySeries.value = []
  }
}

const load = async () => {
  typeRequiredMessage.value = ''
  forecast.value = null
  forecastError.value = ''
  const projectId = selectedProjectId.value
  if (!projectId) {
    budgets.value = []
    return
  }
  loading.value = true
  // allSettled, not all: a partner legitimately 403s on /finance/budgets
  // (BudgetLinePolicy::viewAny excludes them — CDC: vue agrégée uniquement
  // via /finance/summary). With Promise.all, that single rejection used to
  // discard summaryRes too, even though it resolved fine — leaving every
  // stat card at 0 for the one role /finance/summary exists to serve.
  const [budgetsResult, summaryResult] = await Promise.allSettled([
    isPartner.value ? Promise.resolve({ data: [] }) : apiFetch(`/v1/projects/${projectId}/finance/budgets`),
    apiFetch(`/v1/projects/${projectId}/finance/summary`),
  ])
  // The user may have switched projects while these requests were in
  // flight — this page fires a dozen+ project-scoped requests on load, and
  // the dev server alone can take many seconds to clear them. A stale
  // response landing after the switch must not overwrite the newly
  // selected project's data (it silently corrupted expense submission:
  // openExpenseForm() defaults budget_line_id to budgets.value[0], so a
  // stale budgets list pointed a new expense at the WRONG project's line).
  if (selectedProjectId.value !== projectId) return
  budgets.value = budgetsResult.status === 'fulfilled' ? (budgetsResult.value.data || []) : []
  if (summaryResult.status === 'fulfilled') {
    summary.value = summaryResult.value.summary || {}
    summary.value.alert_count = summaryResult.value.alert_count
    summary.value.by_category = summaryResult.value.by_category || []
  } else {
    summary.value = {}
  }
  loading.value = false
  await Promise.all([loadSuggestions(), loadMonthlySeries(), loadActivities(), loadReallocations(), loadJournals(), loadIndicators(), loadFunders(), loadFinancialReports()])
}

// Switching projects via the selector only ever called load() — budgets/
// summary refreshed correctly, but historyExpenses (Liste des Dépenses
// Récentes) silently kept showing the PREVIOUS project's list until a full
// page reload, since loadHistory() was never in that chain. Pre-existing
// gap, surfaced while testing the new 2-step approval queue (which lives in
// that same list) — fixed here rather than left for a future report.
const onProjectChange = () => Promise.all([load(), loadHistory()])

// Plan §B.5 — TEF/TEB/burn rate/IPC.
const indicators = ref(null)
const loadIndicators = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    indicators.value = null
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/finance/indicators`)
    if (selectedProjectId.value !== projectId) return
    indicators.value = res.data || null
  } catch {
    if (selectedProjectId.value === projectId) indicators.value = null
  }
}

// Plan comptable imposé par le bailleur : catalogue de codes suggérés,
// dédupliqué à travers tous les bailleurs du projet (rare d'en avoir
// plusieurs avec des catalogues qui se chevauchent, mais safe).
const availableAccountCodes = computed(() => {
  const seen = new Set()
  const codes = []
  for (const pf of funders.value) {
    for (const code of pf.funder?.account_codes || []) {
      if (seen.has(code.id)) continue
      seen.add(code.id)
      codes.push(code)
    }
  }
  return codes
})

// Plan §B.6 — plan de financement (bailleurs + tranches).
const funders = ref([])
const loadFunders = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    funders.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/funders`)
    if (selectedProjectId.value !== projectId) return
    funders.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) funders.value = []
  }
}

// Plan §B.8 — journaux de trésorerie (caisse/banque) du projet.
const journals = ref([])
const loadJournals = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    journals.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/treasury-journals`)
    if (selectedProjectId.value !== projectId) return
    journals.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) journals.value = []
  }
}

// Plan §6.1 — activités du projet pour le picker optionnel de la dépense.
const loadActivities = async () => {
  const projectId = selectedProjectId.value
  if (!projectId) {
    activities.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/activities`)
    if (selectedProjectId.value !== projectId) return
    activities.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) activities.value = []
  }
}

// Plan §6.3 — liste des demandes de réallocation (gestionnaires uniquement).
const loadReallocations = async () => {
  const projectId = selectedProjectId.value
  if (!projectId || isPartner.value || !canManageBudgetLines.value) {
    reallocations.value = []
    return
  }
  loadingReallocations.value = true
  try {
    const res = await apiFetch(`/v1/projects/${projectId}/finance/reallocations`)
    if (selectedProjectId.value !== projectId) return
    reallocations.value = res.data || []
  } catch {
    if (selectedProjectId.value === projectId) reallocations.value = []
  } finally {
    if (selectedProjectId.value === projectId) loadingReallocations.value = false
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
    const res = await apiFetch(`/v1/projects/${projectId}/finance/suggestions`)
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
  regenerating.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/generate-suggestions`, { method: 'POST' })
    suggestions.value = res.data || []
  } finally {
    regenerating.value = false
  }
}

const acceptSuggestion = async (s) => {
  try {
    await apiFetch(`/v1/budget-suggestions/${s.id}/accept`, { method: 'POST' })
    suggestions.value = suggestions.value.filter(x => x.id !== s.id)
    await load()
  } catch {
    // Left in the list — the user can retry.
  }
}

const rejectSuggestion = async (s) => {
  try {
    await apiFetch(`/v1/budget-suggestions/${s.id}/reject`, { method: 'POST' })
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
      // Deep-link from the project detail page ("Voir les finances"), pre-filtered on it.
      const route = useRoute()
      const fromQuery = Number(route.query.project)
      selectedProjectId.value = projects.value.some(p => p.id === fromQuery) ? fromQuery : projects.value[0].id
      await Promise.all([load(), loadHistory()])

      const highlightId = Number(route.query.budget_line)
      if (highlightId && budgets.value.some(b => b.id === highlightId)) {
        highlightBudgetLineId.value = highlightId
        await nextTick()
        document.getElementById(`budget-line-${highlightId}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      }
    } else {
      loading.value = false
    }
  } catch {
    loading.value = false
  }
}

// Hiérarchie Objectif -> Activité, chargée à la demande (uniquement à
// l'ouverture du formulaire de création) plutôt qu'au montage de la page —
// c'est un champ optionnel du formulaire, pas une donnée dont la page a
// besoin par défaut.
const budgetLineGoals = ref([])
const loadingBudgetLineGoals = ref(false)
const loadBudgetLineGoals = async () => {
  if (!selectedProjectId.value) return
  loadingBudgetLineGoals.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/goals`)
    budgetLineGoals.value = (res.data || []).filter(g => (g.activities || []).length)
  } catch {
    budgetLineGoals.value = []
  } finally {
    loadingBudgetLineGoals.value = false
  }
}

// A3 — pour le sélecteur d'indicateur d'unités livrées, chargé à la demande
// comme budgetLineGoals ci-dessus.
const budgetLineKpis = ref([])
const loadBudgetLineKpis = async () => {
  if (!selectedProjectId.value) return
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/kpis`)
    budgetLineKpis.value = res.data || []
  } catch {
    budgetLineKpis.value = []
  }
}

const openCreate = () => {
  form.category = ''
  form.allocated = 0
  form.account_code = ''
  form.activity_ids = []
  form.unit_kpi_id = null
  form.expected_unit_cost_min = null
  form.expected_unit_cost_max = null
  formError.value = ''
  formOpen.value = true
  loadBudgetLineGoals()
  loadBudgetLineKpis()
}

const createBudget = async () => {
  saving.value = true
  formError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/budgets`, { method: 'POST', body: { ...form } })
    formOpen.value = false
    await load()
  } catch (error) {
    formError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    saving.value = false
  }
}

// ── Plan §6.3 — bascule du blocage budgétaire (enforce_hard_cap) ────────────
const togglingCapId = ref(null)
const toggleHardCap = async (budget, enforce) => {
  togglingCapId.value = budget.id
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/budgets/${budget.id}`, {
      method: 'PUT',
      body: { enforce_hard_cap: enforce },
    })
    budget.enforce_hard_cap = Boolean(res?.data?.enforce_hard_cap)
  } catch (error) {
    alert(error?.data?.message || 'Impossible de modifier le blocage.')
  } finally {
    togglingCapId.value = null
  }
}

// ── Plan §6.3 — circuit de réallocation budgétaire ──────────────────────────
const reallocations = ref([])
const loadingReallocations = ref(false)
const reallocationModalOpen = ref(false)
const reallocationFromId = ref(null)
const reallocationToId = ref(null)
const reallocationAmount = ref(0)
const reallocationReason = ref('')
const reallocationError = ref('')
const reallocationSaving = ref(false)
const actingOnReallocation = ref(null)

const reallocationTargets = computed(() => budgets.value.filter((b) => b.id !== reallocationFromId.value))

const reallocationStatusMap = {
  pending: { label: 'En attente', badge: 'badge-warning' },
  approved: { label: 'Approuvé', badge: 'badge-success' },
  rejected: { label: 'Rejeté', badge: 'badge-error' },
}
const reallocationStatusLabel = (status) => reallocationStatusMap[status]?.label || status
const reallocationStatusBadge = (status) => reallocationStatusMap[status]?.badge || 'badge-neutral'

// Plan §F — burn-rate mensuel par ligne, chargé à la demande seulement
// (une ligne à la fois dépliée) plutôt qu'en une fois pour toutes les
// lignes du projet.
const expandedBudgetLineId = ref(null)
const budgetLineBurnRate = ref(null)
const loadingBurnRate = ref(false)

const toggleBudgetLineDetail = async (budget) => {
  if (expandedBudgetLineId.value === budget.id) {
    expandedBudgetLineId.value = null
    return
  }
  expandedBudgetLineId.value = budget.id
  budgetLineBurnRate.value = null
  loadingBurnRate.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/budgets/${budget.id}/monthly-burn-rate`)
    budgetLineBurnRate.value = res.data
  } catch {
    budgetLineBurnRate.value = null
  } finally {
    loadingBurnRate.value = false
  }
}

const openReallocation = (budget) => {
  reallocationFromId.value = budget?.id || budgets.value[0]?.id || null
  reallocationToId.value = null
  reallocationAmount.value = 0
  reallocationReason.value = ''
  reallocationError.value = ''
  reallocationModalOpen.value = true
}

const onReallocationSourceChange = () => {
  if (reallocationToId.value === reallocationFromId.value) reallocationToId.value = null
}

const submitReallocation = async () => {
  if (!reallocationFromId.value || !reallocationToId.value) {
    reallocationError.value = 'Choisissez une ligne source et une ligne destination.'
    return
  }
  if (reallocationFromId.value === reallocationToId.value) {
    reallocationError.value = 'La ligne source et la ligne destination doivent être différentes.'
    return
  }
  reallocationSaving.value = true
  reallocationError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/reallocations`, {
      method: 'POST',
      body: {
        from_budget_line_id: reallocationFromId.value,
        to_budget_line_id: reallocationToId.value,
        amount: reallocationAmount.value,
        reason: reallocationReason.value,
      },
    })
    reallocationModalOpen.value = false
    await Promise.all([load(), loadReallocations()])
  } catch (error) {
    reallocationError.value = error?.data?.message || 'Impossible de soumettre la demande.'
  } finally {
    reallocationSaving.value = false
  }
}

const decideReallocation = async (req, action) => {
  const verb = action === 'approve' ? 'approuver' : 'rejeter'
  const confirmed = await useConfirm().confirm({
    title: `${verb === 'approuver' ? 'Approuver' : 'Rejeter'} la réallocation de ${formatMoney(req.amount)} ?`,
    confirmLabel: verb === 'approuver' ? 'Approuver' : 'Rejeter',
    color: verb === 'approuver' ? 'neutral' : 'danger',
  })
  if (!confirmed) return
  actingOnReallocation.value = req.id
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/reallocations/${req.id}`, {
      method: 'PUT',
      body: { action },
    })
    await Promise.all([load(), loadReallocations()])
  } catch (error) {
    alert(error?.data?.message || 'Impossible de traiter la demande.')
  } finally {
    actingOnReallocation.value = null
  }
}

// ── Plan §B.6 — bailleurs multiples & tranches de financement ──────────────
const funderFormOpen = ref(false)
const funderForm = reactive({ funder_name: '', funder_country: '', contribution_amount: null, contribution_percent: null })
const savingFunder = ref(false)
const funderFormError = ref('')

const openFunderForm = () => {
  funderForm.funder_name = ''
  funderForm.funder_country = ''
  funderForm.contribution_amount = null
  funderForm.contribution_percent = null
  funderFormError.value = ''
  funderFormOpen.value = true
}

const addFunder = async () => {
  savingFunder.value = true
  funderFormError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders`, {
      method: 'POST',
      body: {
        funder_name: funderForm.funder_name,
        funder_country: funderForm.funder_country || null,
        contribution_amount: funderForm.contribution_amount || null,
        contribution_percent: funderForm.contribution_percent || null,
      },
    })
    funderFormOpen.value = false
    await loadFunders()
  } catch (error) {
    funderFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingFunder.value = false
  }
}

const removeFunder = async (pf) => {
  const confirmed = await useConfirm().confirm({
    title: `Retirer ${pf.funder?.name} du plan de financement de ce projet ?`,
    confirmLabel: 'Retirer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}`, { method: 'DELETE' })
    await loadFunders()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de retirer ce bailleur.')
  }
}

const expandedFunderId = ref(null)
const toggleFunderExpanded = (pf) => {
  expandedFunderId.value = expandedFunderId.value === pf.id ? null : pf.id
}

const trancheFormOpen = ref(null) // project_funder id, or null
const trancheForm = reactive({ label: '', expected_amount: null, expected_date: '', condition_note: '' })
const savingTranche = ref(false)
const trancheFormError = ref('')

const openTrancheForm = (pf) => {
  trancheForm.label = ''
  trancheForm.expected_amount = null
  trancheForm.expected_date = ''
  trancheForm.condition_note = ''
  trancheFormError.value = ''
  trancheFormOpen.value = pf.id
}

const addTranche = async (pf) => {
  savingTranche.value = true
  trancheFormError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}/tranches`, {
      method: 'POST',
      body: { ...trancheForm, condition_note: trancheForm.condition_note || null, expected_date: trancheForm.expected_date || null },
    })
    trancheFormOpen.value = null
    await loadFunders()
  } catch (error) {
    trancheFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingTranche.value = false
  }
}

// Plan §B.6 — enregistrement de la réception d'une tranche (comptable ou
// gestionnaire) : clé = tranche.id, même pattern que exchangeRateInputs.
const tranchereceiptInputs = reactive({})
const receiptAmount = (tranche) => tranchereceiptInputs[tranche.id] ?? tranche.expected_amount
const setReceiptAmount = (tranche, value) => { tranchereceiptInputs[tranche.id] = value === '' ? null : Number(value) }
const recordTrancheReceipt = async (pf, tranche) => {
  const amount = tranchereceiptInputs[tranche.id] ?? tranche.expected_amount
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}/tranches/${tranche.id}`, {
      method: 'PUT',
      body: { status: 'received', received_amount: amount, received_date: new Date().toISOString().slice(0, 10) },
    })
    delete tranchereceiptInputs[tranche.id]
    await loadFunders()
  } catch (error) {
    alert(error?.data?.message || 'Impossible d\'enregistrer la réception.')
  }
}

const trancheStatusMap = {
  pending: { label: 'Attendue', badge: 'badge-neutral' },
  received: { label: 'Reçue', badge: 'badge-success' },
  conditioned: { label: 'Conditionnée', badge: 'badge-warning' },
}
const trancheStatusLabel = (s) => trancheStatusMap[s]?.label || s
const trancheStatusBadge = (s) => trancheStatusMap[s]?.badge || 'badge-neutral'

// Plan comptable imposé par le bailleur — même pattern que trancheForm ci-dessus.
const accountCodeFormOpen = ref(null) // project_funder id, or null
const accountCodeForm = reactive({ code: '', label: '' })
const savingAccountCode = ref(false)
const accountCodeFormError = ref('')

const openAccountCodeForm = (pf) => {
  accountCodeForm.code = ''
  accountCodeForm.label = ''
  accountCodeFormError.value = ''
  accountCodeFormOpen.value = pf.id
}

const addAccountCode = async (pf) => {
  savingAccountCode.value = true
  accountCodeFormError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}/account-codes`, {
      method: 'POST',
      body: { ...accountCodeForm },
    })
    accountCodeFormOpen.value = null
    await loadFunders()
  } catch (error) {
    accountCodeFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingAccountCode.value = false
  }
}

const removeAccountCode = async (pf, code) => {
  const confirmed = await useConfirm().confirm({
    title: `Supprimer le code "${code.code}" ?`,
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}/account-codes/${code.id}`, { method: 'DELETE' })
    await loadFunders()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer ce code.')
  }
}

// Plan §D — règles d'éligibilité bailleur, même pattern que le plan
// comptable ci-dessus. Jamais bloquant côté serveur — juste une alerte au
// comptable à la validation (Expense.eligibility_warnings).
const eligibilityRuleFormOpen = ref(null) // project_funder id, or null
const eligibilityRuleForm = reactive({ rule_type: 'forbidden_keyword', keywords: '', max_amount: null, message: '' })
const savingEligibilityRule = ref(false)
const eligibilityRuleFormError = ref('')

const eligibilityRuleSummary = (rule) => rule.rule_type === 'forbidden_keyword'
  ? `Mots interdits : ${(rule.config_json?.keywords || []).join(', ')}`
  : `Plafond : ${formatMoney(rule.config_json?.max_amount)}`

const openEligibilityRuleForm = (pf) => {
  eligibilityRuleForm.rule_type = 'forbidden_keyword'
  eligibilityRuleForm.keywords = ''
  eligibilityRuleForm.max_amount = null
  eligibilityRuleForm.message = ''
  eligibilityRuleFormError.value = ''
  eligibilityRuleFormOpen.value = pf.id
}

const addEligibilityRule = async (pf) => {
  savingEligibilityRule.value = true
  eligibilityRuleFormError.value = ''
  try {
    const body = { rule_type: eligibilityRuleForm.rule_type, message: eligibilityRuleForm.message }
    if (eligibilityRuleForm.rule_type === 'forbidden_keyword') {
      body.keywords = eligibilityRuleForm.keywords.split(',').map((k) => k.trim()).filter(Boolean)
    } else {
      body.max_amount = eligibilityRuleForm.max_amount
    }
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}/eligibility-rules`, { method: 'POST', body })
    eligibilityRuleFormOpen.value = null
    await loadFunders()
  } catch (error) {
    eligibilityRuleFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingEligibilityRule.value = false
  }
}

const removeEligibilityRule = async (pf, rule) => {
  const confirmed = await useConfirm().confirm({
    title: 'Supprimer cette règle ?',
    description: rule.message,
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/funders/${pf.id}/eligibility-rules/${rule.id}`, { method: 'DELETE' })
    await loadFunders()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer cette règle.')
  }
}

// ── Plan §B.8 — journaux de trésorerie (caisse/banque) ──────────────────────
const journalFormOpen = ref(false)
const journalForm = reactive({ name: '', type: 'caisse', currency: '', initial_balance: 0 })
const savingJournal = ref(false)
const journalFormError = ref('')

const openJournalForm = () => {
  journalForm.name = ''
  journalForm.type = 'caisse'
  journalForm.currency = ''
  journalForm.initial_balance = 0
  journalFormError.value = ''
  journalFormOpen.value = true
}

const addJournal = async () => {
  savingJournal.value = true
  journalFormError.value = ''
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/treasury-journals`, {
      method: 'POST',
      body: { ...journalForm, currency: journalForm.currency || undefined },
    })
    journalFormOpen.value = false
    await loadJournals()
  } catch (error) {
    journalFormError.value = error?.data?.message || 'Vérifiez les champs du formulaire.'
  } finally {
    savingJournal.value = false
  }
}

const removeJournal = async (journal) => {
  const confirmed = await useConfirm().confirm({
    title: `Supprimer le journal "${journal.name}" ?`,
    confirmLabel: 'Supprimer',
    color: 'danger',
  })
  if (!confirmed) return
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/treasury-journals/${journal.id}`, { method: 'DELETE' })
    await loadJournals()
  } catch (error) {
    alert(error?.data?.message || 'Impossible de supprimer ce journal (des dépenses y sont peut-être rattachées).')
  }
}

// ── Soumission de dépense ──────────────────────────────────────────────────
const expenseFormOpen = ref(false)
// Plan §B.7/§B.8 — devise (omise = devise du projet) et journal de
// trésorerie (optionnel) de paiement.
const expenseForm = reactive({ budget_line_id: null, amount: 0, description: '', activity_id: null, currency: '', journal_id: null })
const currencyOptions = ['XOF', 'XAF', 'EUR', 'USD', 'GBP', 'CAD', 'CHF']
const expenseProofFile = ref(null)
const expenseProofFiles = ref([])
const expenseFormError = ref('')
const submittingExpense = ref(false)

const openExpenseForm = () => {
  expenseForm.budget_line_id = budgets.value[0]?.id || null
  expenseForm.amount = 0
  expenseForm.description = ''
  expenseForm.activity_id = null
  expenseForm.currency = ''
  expenseForm.journal_id = null
  expenseProofFile.value = null
  expenseProofFiles.value = []
  expenseFormError.value = ''
  invoiceScanNote.value = ''
  invoiceScanError.value = ''
  expenseFormOpen.value = true
}

const onProofFileChange = (event) => {
  expenseProofFile.value = event.target.files?.[0] || null
  invoiceScanNote.value = ''
  invoiceScanError.value = ''
}

// B/C — OCR de facture : lecture indicative seulement, l'utilisateur garde
// toujours la main pour corriger avant de cliquer "Soumettre" — jamais
// auto-rempli silencieusement ni auto-soumis.
const isImageFile = (file) => file?.type?.startsWith('image/')
const scanningInvoice = ref(false)
const invoiceScanNote = ref('')
const invoiceScanError = ref('')

const scanInvoice = async () => {
  if (!expenseProofFile.value) return
  scanningInvoice.value = true
  invoiceScanNote.value = ''
  invoiceScanError.value = ''
  try {
    const body = new FormData()
    body.append('photo', expenseProofFile.value)
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/invoices/extract`, { method: 'POST', body })
    const extracted = res?.data
    if (!extracted) {
      invoiceScanError.value = "Lecture indisponible pour cette facture — remplissez les champs manuellement."
      return
    }
    if (extracted.amount) expenseForm.amount = extracted.amount
    if (extracted.vendor) expenseForm.description = expenseForm.description || extracted.vendor
    if (extracted.suggested_budget_line_id) expenseForm.budget_line_id = extracted.suggested_budget_line_id
    invoiceScanNote.value = `Facture lue : ${formatMoney(extracted.amount)}${extracted.vendor ? ' — ' + extracted.vendor : ''} — vérifiez avant de soumettre.`
  } catch (error) {
    invoiceScanError.value = error?.data?.message || 'Impossible de lire cette facture.'
  } finally {
    scanningInvoice.value = false
  }
}

const onProofFilesChange = (event) => {
  expenseProofFiles.value = Array.from(event.target.files || [])
}

const submitExpense = async () => {
  submittingExpense.value = true
  expenseFormError.value = ''
  try {
    const body = new FormData()
    body.append('amount', expenseForm.amount)
    body.append('description', expenseForm.description)
    // Plan §6.1 — activité optionnelle.
    if (expenseForm.activity_id) body.append('activity_id', expenseForm.activity_id)
    // Plan §B.7 — devise, omise = devise du projet.
    if (expenseForm.currency) body.append('currency', expenseForm.currency)
    // Plan §B.8 — journal de trésorerie (caisse/banque) de paiement.
    if (expenseForm.journal_id) body.append('journal_id', expenseForm.journal_id)
    if (expenseProofFile.value) body.append('proof_file', expenseProofFile.value)

    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/budgets/${expenseForm.budget_line_id}/expenses`, {
      method: 'POST',
      body,
    })
    const expenseId = res?.data?.id

    // Plan §6.2 — pièces jointes multiples, une fois la dépense créée.
    if (expenseId && expenseProofFiles.value.length) {
      const files = new FormData()
      expenseProofFiles.value.forEach((file) => files.append('files[]', file))
      await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses/${expenseId}/attachments`, {
        method: 'POST',
        body: files,
      })
    }

    expenseFormOpen.value = false
    historyStatus.value = 'pending'
    await Promise.all([load(), loadHistory()])
  } catch (error) {
    expenseFormError.value = error?.data?.message || error?.data?.error || 'Vérifiez les champs du formulaire.'
  } finally {
    submittingExpense.value = false
  }
}

// ── Validation des dépenses (Coordinateur puis Comptable) ──────────────────
const actingOnExpense = ref(null)
// Plan §B.7 — un taux par dépense en attente de conversion (clé = expense.id).
const exchangeRateInputs = reactive({})

// Étape 1 — le coordinateur approuve l'opportunité (ExpensePolicy::approve).
const approveExpense = async (expense) => {
  actingOnExpense.value = expense.id
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses/${expense.id}/approve`, { method: 'PUT' })
    await Promise.all([load(), loadHistory()])
  } catch (error) {
    alert(error?.data?.message || "Impossible d'approuver cette dépense.")
  } finally {
    actingOnExpense.value = null
  }
}

// Étape 2 — le comptable valide la conformité et paie (ExpensePolicy::validate).
const validateExpense = async (expense, exchangeRate) => {
  actingOnExpense.value = expense.id
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses/${expense.id}/validate`, {
      method: 'PUT',
      body: exchangeRate ? { exchange_rate: exchangeRate } : {},
    })
    delete exchangeRateInputs[expense.id]
    await Promise.all([load(), loadHistory()])
  } catch (error) {
    alert(error?.data?.message || 'Impossible de valider cette dépense.')
  } finally {
    actingOnExpense.value = null
  }
}

const rejectTarget = ref(null)
const rejectReason = ref('')
const rejectError = ref('')

const openRejectPrompt = (expense) => {
  rejectTarget.value = expense
  rejectReason.value = ''
  rejectError.value = ''
}

const confirmReject = async () => {
  if (!rejectReason.value.trim()) {
    rejectError.value = 'Le motif du rejet est obligatoire.'
    return
  }
  actingOnExpense.value = rejectTarget.value.id
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses/${rejectTarget.value.id}/reject`, {
      method: 'PUT',
      body: { reason: rejectReason.value },
    })
    rejectTarget.value = null
    await loadHistory()
  } catch (error) {
    rejectError.value = error?.data?.message || 'Impossible de rejeter cette dépense.'
  } finally {
    actingOnExpense.value = null
  }
}

// ── Liste des dépenses (lecture : Coordinateur, SE-manager, Comptable, Super Admin) ──
const historyStatus = ref('pending')
const historyExpenses = ref([])
const loadingHistory = ref(true)

const loadHistory = async () => {
  if (!selectedProjectId.value) {
    historyExpenses.value = []
    loadingHistory.value = false
    return
  }
  loadingHistory.value = true
  try {
    // partner only ever gets 'validated' expenses back regardless of the
    // status sent (FinanceController::expenses() forces it server-side) —
    // requested explicitly here too so the client-side "no results" message
    // reads correctly without waiting on a round trip.
    const status = isPartner.value ? 'validated' : historyStatus.value
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses?status=${status}`)
    historyExpenses.value = res.data || []
  } catch {
    historyExpenses.value = []
  } finally {
    loadingHistory.value = false
  }
}

onMounted(loadProjects)
</script>

<style scoped>
.stat-icon-chip {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

/* ── Allocation Budget (donut) ─────────────────────────────────────────── */
.allocation-donut-wrap {
  position: relative;
  width: 200px;
  height: 200px;
  margin: 0 auto;
}
.allocation-donut-center {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}
.allocation-legend {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 8px 16px;
  margin-top: 24px;
}
.allocation-legend-item {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 12.5px;
  font-weight: 600;
  color: #16215a;
}
.allocation-legend-item i {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  flex-shrink: 0;
  display: inline-block;
}

/* ── Détails par Catégorie ─────────────────────────────────────────────── */
.category-detail-header {
  display: grid;
  grid-template-columns: 1.6fr 1fr 1fr 0.9fr;
  gap: 12px;
  padding: 0 4px 10px;
  font-family: 'Hanken Grotesk', sans-serif;
  font-size: 10.5px;
  font-weight: 600;
  letter-spacing: 0.04em;
  color: #8a9099;
}
.category-detail-row {
  display: grid;
  grid-template-columns: 1.6fr 1fr 1fr 0.9fr;
  align-items: center;
  gap: 12px;
  padding: 14px 4px;
  border-top: 1px solid #f0f0f4;
}
.category-icon {
  width: 32px;
  height: 32px;
  border-radius: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.category-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12.5px;
  font-weight: 600;
}
.category-status i {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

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
