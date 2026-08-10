<template>
  <div class="space-y-6">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <StatCard icon="CreditCard" :value="data.pending_expenses.length" label="Dépenses en attente" />
      <StatCard icon="AlertTriangle" :value="data.over_budget_projects.length" label="Projets en dépassement" badge-class="badge-error" />
      <StatCard icon="Wallet" :value="formatMoney(totalAllocated)" label="Budget total alloué" />
      <StatCard icon="TrendingUp" :value="data.forecasts.filter(f => f.over_forecast).length" label="Prévisions à risque" badge-class="badge-warning" />
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <GaugeWidget
        title="Taux de consommation budgétaire global"
        :value="data.budget_consumption_rate"
        :thresholds="[{ upTo: 70, color: '#2e7d32' }, { upTo: 90, color: '#c9963a' }, { upTo: Infinity, color: '#ba1a1a' }]"
      />
      <LineChartWidget
        title="Évolution des dépenses validées"
        subtitle="12 derniers mois"
        :labels="expensesTrendLabels"
        :data="monthlyValidatedData"
        unit=" FCFA"
      />
      <BarChartWidget
        title="Dépenses par statut"
        :labels="['En attente', 'Validées', 'Rejetées']"
        :datasets="[{ label: 'Dépenses', data: expensesByStatusCounts, color: ['#c9963a', '#2e7d32', '#ba1a1a'] }]"
      />
      <ComboChartWidget
        title="Dépenses mensuelles vs budget cumulé alloué"
        subtitle="12 derniers mois"
        :labels="expensesTrendLabels"
        bar-label="Dépenses validées"
        :bar-data="monthlyValidatedData"
        bar-color="#16215a"
        line-label="Budget cumulé alloué"
        :line-data="cumulativeAllocatedData"
        line-color="#4a8fa8"
      />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <div class="flex items-center justify-between mb-4">
          <h2 class="font-display font-medium text-sm" style="color:#16215a">File d'attente des dépenses</h2>
          <NuxtLink to="/finance" class="text-xs font-semibold font-mono-label" style="color:#16215a">Valider →</NuxtLink>
        </div>
        <div v-if="!data.pending_expenses.length" class="text-xs" style="color:#8a9099">Aucune dépense en attente.</div>
        <div v-else class="space-y-2">
          <div v-for="e in data.pending_expenses" :key="e.id" class="flex items-center justify-between p-3 rounded-lg" style="background:#ffffff">
            <div class="min-w-0">
              <p class="text-xs font-semibold truncate" style="color:#8a9099">{{ e.description }}</p>
              <p class="font-mono-label text-xs mt-0.5" style="color:#8a9099">{{ e.budget_line?.category }}</p>
            </div>
            <div class="text-right flex-shrink-0">
              <p class="text-xs font-bold" style="color:#16215a">{{ formatMoney(e.amount) }}</p>
              <span v-if="e.requires_coordinator_notification" class="badge badge-warning text-xs mt-1">Notifié au coordinateur</span>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Budgets par projet</h2>
        <div v-if="!data.budget_overview.length" class="text-xs mb-2" style="color:#8a9099">Aucun budget enregistré.</div>
        <div v-else class="space-y-4">
          <BudgetBar v-for="b in data.budget_overview" :key="b.project_id" :label="b.project_name" :allocated="b.allocated" :spent="b.spent" />
        </div>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Prévisions financières</h2>
        <div v-if="!data.forecasts.length" class="text-xs" style="color:#8a9099">Aucune prévision disponible.</div>
        <div v-else class="space-y-2">
          <div v-for="f in data.forecasts" :key="f.project_id" class="flex items-center justify-between text-xs p-2 rounded-lg" style="background:#ffffff">
            <span style="color:#8a9099">{{ f.project_name }}</span>
            <span class="font-mono-label font-bold" :style="`color:${f.over_forecast ? '#93000a' : '#4a8fa8'}`">
              {{ formatMoney(f.projected_total_spend) }} projeté
            </span>
          </div>
        </div>
      </div>

      <div class="card">
        <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Validations récentes</h2>
        <div v-if="!data.recent_validations.length" class="text-xs" style="color:#8a9099">Aucune validation récente.</div>
        <div v-else class="space-y-2">
          <div v-for="v in data.recent_validations" :key="v.id" class="flex items-center justify-between text-xs p-2 rounded-lg" style="background:#ffffff">
            <span style="color:#8a9099">{{ formatMoney(v.amount) }} · {{ v.validator?.name || '—' }}</span>
            <span class="badge text-xs" :class="v.status === 'validated' ? 'badge-success' : 'badge-error'">{{ v.status === 'validated' ? 'Validée' : 'Rejetée' }}</span>
          </div>
        </div>
      </div>
    </div>

    <div class="card">
      <h2 class="font-display font-medium text-sm mb-4" style="color:#16215a">Accès rapide</h2>
      <div class="flex flex-wrap gap-2">
        <NuxtLink to="/finance" class="btn-secondary">Valider une dépense</NuxtLink>
        <NuxtLink to="/finance" class="btn-secondary">Ajouter un budget</NuxtLink>
        <NuxtLink to="/reports" class="btn-secondary">Export comptable</NuxtLink>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import GaugeWidget from '~/components/widgets/GaugeWidget.vue'
import LineChartWidget from '~/components/widgets/LineChartWidget.vue'
import BarChartWidget from '~/components/widgets/BarChartWidget.vue'
import ComboChartWidget from '~/components/widgets/ComboChartWidget.vue'

const props = defineProps({
  data: { type: Object, required: true },
})

const totalAllocated = computed(() => props.data.budget_overview.reduce((sum, b) => sum + Number(b.allocated || 0), 0))
const formatMoney = (v) => v ? `${(Number(v) / 1000000).toFixed(1)}M FCFA` : '0 FCFA'

const formatMonth = (ym) => new Date(`${ym}-01`).toLocaleDateString('fr-FR', { month: 'short', year: '2-digit' })

const expensesTrendLabels = computed(() => (props.data.expenses_vs_budget_trend || []).map((t) => formatMonth(t.month)))
const monthlyValidatedData = computed(() => (props.data.expenses_vs_budget_trend || []).map((t) => t.monthly_validated_total))
const cumulativeAllocatedData = computed(() => (props.data.expenses_vs_budget_trend || []).map((t) => t.cumulative_allocated))

const expensesByStatusCounts = computed(() => {
  const s = props.data.expenses_by_status || {}
  return [s.pending || 0, s.validated || 0, s.rejected || 0]
})
</script>
