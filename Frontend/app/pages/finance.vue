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
      <select v-model="selectedProjectId" class="input-field w-auto min-w-[260px]" style="padding-top:8px;padding-bottom:8px" @change="load">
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
    </div>
    <p v-if="reportError" class="text-xs font-medium" style="color:#ba1a1a">{{ reportError }}</p>

    <!-- Bento Grid Stats -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
      <div class="card flex flex-col justify-between h-32">
        <div class="flex items-start justify-between">
          <span class="font-mono-label text-xs" style="color:#8a9099">BUDGET TOTAL</span>
          <span class="stat-icon-chip" style="background:rgba(22,33,90,0.08);color:#16215a"><LucideIcon name="Landmark" class="w-4 h-4" /></span>
        </div>
        <div>
          <div class="font-display text-3xl font-bold" style="color:#16215a">{{ formatMoney(summary.total_budget) }}</div>
          <p v-if="selectedProjectId" class="text-xs mt-1 flex items-center gap-1" style="color:#2e7d32">
            <LucideIcon name="TrendingUp" class="w-3.5 h-3.5" /> Allocation active sur ce projet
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
              <th class="table-header px-6 py-4"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td class="px-6 py-4 text-sm" colspan="6" style="color:#8a9099">Chargement...</td>
            </tr>
            <tr v-else-if="!budgets.length">
              <td class="px-6 py-4 text-sm" colspan="6" style="color:#8a9099">Aucune ligne budgétaire pour ce projet.</td>
            </tr>
            <tr
              v-for="budget in budgets"
              v-else
              :id="`budget-line-${budget.id}`"
              :key="budget.id"
              class="table-row"
              :style="highlightBudgetLineId === budget.id ? 'background:rgba(136,69,49,0.08)' : ''"
            >
              <td class="px-6 py-4 font-semibold text-sm" style="color:#16215a">{{ budget.category }}</td>
              <td class="px-6 py-4 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(budget.allocated) }}</td>
              <td class="px-6 py-4 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(budget.spent) }}</td>
              <td class="px-6 py-4 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(budget.balance) }}</td>
              <td class="px-6 py-4">
                <div class="flex flex-col gap-1">
                  <span class="badge" :class="budget.should_alert ? 'badge-error' : 'badge-brand'">{{ Math.round(budget.consumption_percentage) }}%</span>
                  <span v-if="budget.overrun_percentage > 0" class="font-mono-label text-[10px]" style="color:#ba1a1a">Dépassement budgétaire détecté (+{{ budget.overrun_percentage }}%)</span>
                </div>
              </td>
              <td class="px-6 py-4 text-right">
                <AIAssistantButton v-if="!isPartner" context-type="budget" :context-id="budget.id" label="Analyser cet écart" />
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
        <div class="md:col-span-2">
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Description</label>
          <textarea v-model="expenseForm.description" class="input-field" rows="2" placeholder="Motif de la dépense..."></textarea>
        </div>
        <div class="md:col-span-2">
          <label class="block text-xs font-semibold text-on-surface mb-1.5">Justificatif (PDF, image, Excel)</label>
          <input type="file" accept=".pdf,.jpg,.jpeg,.png,.xlsx" class="input-field" @change="onProofFileChange" />
        </div>
      </div>
      <p v-if="expenseFormError" class="text-xs font-medium" style="color:#ba1a1a">{{ expenseFormError }}</p>
      <div class="flex gap-2">
        <button class="btn-primary" :disabled="submittingExpense" @click="submitExpense">{{ submittingExpense ? 'Envoi...' : 'Soumettre' }}</button>
        <button class="btn-secondary" @click="expenseFormOpen = false">Annuler</button>
      </div>
    </div>

    <!-- Liste des Dépenses Récentes — table unifiée (en attente / validées /
         rejetées via le même filtre), plutôt que deux sections séparées :
         Approuver/Rejeter reste strictement réservé au comptable
         (ExpensePolicy::validate/reject), les autres rôles voient la même
         liste en lecture seule. Pas pour le Bailleur (ledger détaillé, hors
         périmètre CDC pour ce rôle). -->
    <div v-if="!isPartner" class="table-container">
      <div class="p-6 flex items-center justify-between flex-wrap gap-3" style="border-bottom:1px solid #e7e8ea">
        <h3 class="font-display text-base font-bold" style="color:#16215a">Liste des Dépenses Récentes</h3>
        <select v-model="historyStatus" class="input-field w-auto" style="padding-top:6px;padding-bottom:6px" @change="loadHistory">
          <option value="pending">En attente</option>
          <option value="validated">Validées</option>
          <option value="rejected">Rejetées</option>
        </select>
      </div>
      <div v-if="loadingHistory" class="p-6 text-sm" style="color:#8a9099">Chargement...</div>
      <div v-else-if="!historyExpenses.length" class="p-6 text-sm" style="color:#8a9099">
        Aucune dépense {{ historyStatus === 'pending' ? 'en attente' : historyStatus === 'validated' ? 'validée' : 'rejetée' }}.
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
                <p class="font-mono-label text-xs mt-0.5" style="color:#8a9099">{{ e.budget_line?.category }}</p>
              </td>
              <td class="px-6 py-3 font-mono-label text-sm tabular-nums" style="color:#16215a">{{ formatMoney(e.amount) }}</td>
              <td class="px-6 py-3 text-center">
                <LucideIcon :name="e.has_proof ? 'FileCheck2' : 'FileX2'" class="w-4 h-4 mx-auto" :style="e.has_proof ? 'color:#4a8fa8' : 'color:#c7cbd1'" />
              </td>
              <td class="px-6 py-3">
                <div class="flex flex-col gap-1 items-start">
                  <span class="badge text-xs" :class="expenseStatusBadge(e.status)">{{ expenseStatusLabel(e.status) }}</span>
                  <span v-if="e.requires_coordinator_notification" class="badge badge-warning text-xs">Notifié coordinateur</span>
                  <span v-if="exceedsAllocation(e)" class="badge badge-error text-xs" title="Cette dépense dépasse le solde disponible de la ligne budgétaire">Dépassement détecté</span>
                </div>
              </td>
              <td class="px-6 py-3">
                <div v-if="isAccountant && e.status === 'pending'" class="flex items-center gap-2 flex-shrink-0">
                  <button class="btn-primary" style="padding:6px 14px;font-size:12px" :disabled="actingOnExpense === e.id" @click="validateExpense(e)">Approuver</button>
                  <button class="btn-secondary" style="padding:6px 14px;font-size:12px;color:#ba1a1a;border-color:#ba1a1a" :disabled="actingOnExpense === e.id" @click="openRejectPrompt(e)">Rejeter</button>
                </div>
                <span v-else-if="e.status === 'validated'" class="text-xs italic" style="color:#8a9099">Approuvé par {{ e.validator?.name || '—' }}</span>
                <span v-else-if="e.status === 'rejected'" class="text-xs italic" style="color:#8a9099">Rejeté par {{ e.validator?.name || '—' }}</span>
                <span v-else class="text-xs" style="color:#c7cbd1">—</span>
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
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { Doughnut } from 'vue-chartjs'
import GaugeWidget from '~/components/widgets/GaugeWidget.vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import ComboChartWidget from '~/components/widgets/ComboChartWidget.vue'

definePageMeta({ layout: 'default' })

const { currentUser } = useAuth()
const isAccountant = computed(() => currentUser.value?.role === 'accountant')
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

// Matches ReportPolicy::CAN_GENERATE exactly (coordinator/se_manager/
// accountant/super_admin) — the budget-report button must only appear for
// roles the backend actually lets generate a report.
const canGenerateReport = computed(() => ['coordinator', 'se_manager', 'accountant', 'super_admin'].includes(currentUser.value?.role))

const reportMenuOpen = ref(false)
const { generateAndDownload, downloading: generatingReport, error: reportError } = useReportDownload()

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

// Deep-link from a "budget_alert" notification (NotificationService) —
// highlights and scrolls to the specific budget line once it has loaded.
const highlightBudgetLineId = ref(null)

const projects = ref([])
const selectedProjectId = ref(null)
const budgets = ref([])
const summary = ref({})
const loading = ref(true)
const formOpen = ref(false)
const saving = ref(false)
const formError = ref('')
const form = reactive({ category: '', allocated: 0 })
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
const formatDate = (value) => value ? new Date(value).toLocaleDateString('fr-FR', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'

const expenseStatusMap = {
  pending: { label: 'En attente', badge: 'badge-warning' },
  validated: { label: 'Approuvé', badge: 'badge-success' },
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
  if (!selectedProjectId.value) {
    monthlySeries.value = []
    return
  }
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/monthly-series`)
    monthlySeries.value = res.data || []
  } catch {
    monthlySeries.value = []
  }
}

const load = async () => {
  typeRequiredMessage.value = ''
  forecast.value = null
  forecastError.value = ''
  if (!selectedProjectId.value) {
    budgets.value = []
    return
  }
  loading.value = true
  try {
    // Le Bailleur n'a pas accès à /finance/budgets (BudgetLinePolicy::viewAny
    // l'exclut désormais — CDC : vue agrégée uniquement via /finance/summary).
    const [budgetsRes, summaryRes] = await Promise.all([
      isPartner.value ? Promise.resolve({ data: [] }) : apiFetch(`/v1/projects/${selectedProjectId.value}/finance/budgets`),
      apiFetch(`/v1/projects/${selectedProjectId.value}/finance/summary`),
    ])
    budgets.value = budgetsRes.data || []
    summary.value = summaryRes.summary || {}
    summary.value.alert_count = summaryRes.alert_count
    summary.value.by_category = summaryRes.by_category || []
  } catch {
    budgets.value = []
  } finally {
    loading.value = false
  }
  await Promise.all([loadSuggestions(), loadMonthlySeries()])
}

const loadSuggestions = async () => {
  if (!selectedProjectId.value) {
    suggestions.value = []
    return
  }
  loadingSuggestions.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/suggestions`)
    suggestions.value = res.data || []
  } catch {
    suggestions.value = []
  } finally {
    loadingSuggestions.value = false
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

const openCreate = () => {
  form.category = ''
  form.allocated = 0
  formError.value = ''
  formOpen.value = true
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

// ── Soumission de dépense ──────────────────────────────────────────────────
const expenseFormOpen = ref(false)
const expenseForm = reactive({ budget_line_id: null, amount: 0, description: '' })
const expenseProofFile = ref(null)
const expenseFormError = ref('')
const submittingExpense = ref(false)

const openExpenseForm = () => {
  expenseForm.budget_line_id = budgets.value[0]?.id || null
  expenseForm.amount = 0
  expenseForm.description = ''
  expenseProofFile.value = null
  expenseFormError.value = ''
  expenseFormOpen.value = true
}

const onProofFileChange = (event) => {
  expenseProofFile.value = event.target.files?.[0] || null
}

const submitExpense = async () => {
  submittingExpense.value = true
  expenseFormError.value = ''
  try {
    const body = new FormData()
    body.append('amount', expenseForm.amount)
    body.append('description', expenseForm.description)
    if (expenseProofFile.value) body.append('proof_file', expenseProofFile.value)

    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/budgets/${expenseForm.budget_line_id}/expenses`, {
      method: 'POST',
      body,
    })
    expenseFormOpen.value = false
    historyStatus.value = 'pending'
    await Promise.all([load(), loadHistory()])
  } catch (error) {
    expenseFormError.value = error?.data?.message || error?.data?.error || 'Vérifiez les champs du formulaire.'
  } finally {
    submittingExpense.value = false
  }
}

// ── Validation des dépenses (Comptable) ─────────────────────────────────────
const actingOnExpense = ref(null)

const validateExpense = async (expense) => {
  actingOnExpense.value = expense.id
  try {
    await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses/${expense.id}/validate`, { method: 'PUT' })
    await Promise.all([load(), loadHistory()])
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
  if (!selectedProjectId.value || isPartner.value) {
    historyExpenses.value = []
    loadingHistory.value = false
    return
  }
  loadingHistory.value = true
  try {
    const res = await apiFetch(`/v1/projects/${selectedProjectId.value}/finance/expenses?status=${historyStatus.value}`)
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
