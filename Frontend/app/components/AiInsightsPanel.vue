<template>
  <div class="card">
    <div class="flex items-center gap-2 mb-4">
      <LucideIcon name="Sparkles" class="w-4 h-4" style="color:#16215a" />
      <h2 class="font-display font-medium text-sm" style="color:#16215a">Insights IA</h2>
    </div>

    <div v-if="!riskScores.length && !recommendations.length" class="text-xs" style="color:#8a9099">
      Aucun insight disponible pour le moment.
    </div>

    <template v-else>
      <div v-if="riskScores.length" class="mb-4">
        <p class="font-mono-label text-xs mb-2" style="color:#8a9099">Score de risque par projet</p>
        <div class="space-y-2">
          <div v-for="r in riskScores" :key="r.project_id" class="flex items-center justify-between text-xs">
            <span class="truncate" style="color:#8a9099">{{ r.project_name }}</span>
            <span class="badge" :class="riskBadge(r.risk_score)">{{ Math.round(r.risk_score) }}</span>
          </div>
        </div>
      </div>

      <div v-if="recommendations.length">
        <p class="font-mono-label text-xs mb-2" style="color:#8a9099">Recommandations actives</p>
        <div class="space-y-2">
          <div v-for="rec in recommendations" :key="rec.id" class="p-3 rounded-lg" style="background:#ffffff;border:1px solid #e7e8ea">
            <div class="flex items-center gap-2 mb-1">
              <p class="text-xs font-semibold" style="color:#16215a">{{ parseContent(rec.content).title }}</p>
              <span class="badge" :class="priorityBadge(parseContent(rec.content).priority)">{{ parseContent(rec.content).priority }}</span>
            </div>
            <p class="text-xs" style="color:#8a9099">{{ parseContent(rec.content).description }}</p>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
defineProps({
  riskScores: { type: Array, default: () => [] },
  recommendations: { type: Array, default: () => [] },
})

const riskBadge = (score) => {
  if (score >= 75) return 'badge-error'
  if (score >= 50) return 'badge-warning'
  return 'badge-success'
}

// content is stored server-side as a JSON-encoded {type,title,description,
// priority} (see App\Console\Commands\ScanProjectPredictions) — the PDF
// report already decodes it the same way (resources/views/reports/project.blade.php).
const parseContent = (content) => {
  try {
    const parsed = typeof content === 'string' ? JSON.parse(content) : content
    return {
      title: parsed?.title || 'Recommandation',
      description: parsed?.description || (typeof content === 'string' ? content : ''),
      priority: (parsed?.priority || 'medium').toUpperCase(),
    }
  } catch {
    return { title: 'Recommandation', description: String(content || ''), priority: 'MEDIUM' }
  }
}

const priorityBadge = (priority) => {
  if (priority === 'CRITICAL') return 'badge-error'
  if (priority === 'HIGH') return 'badge-warning'
  return 'badge-success'
}
</script>
