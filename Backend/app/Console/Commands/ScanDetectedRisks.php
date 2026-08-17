<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\FieldSubmission;
use App\Models\Project;
use App\Models\Risk;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * "Identification des risques" per the cahier des charges is meant to be the
 * app's job, not the coordinator's — this scans every active project's real
 * data for four signals and turns each one directly into a Risk record:
 * title, category, probability/impact derived from the real severity, and an
 * AI-generated mitigation plan — no human step in between, per Direction
 * (confirmed again on the module 5.11 pass: auto-detected risks stay
 * immediately visible/notified, no draft/validation gate).
 *
 * Rules (replaces the previous per-activity/per-budget-line/per-KPI
 * granularity with these four project-level ones, per the 5.11 cahier des
 * charges):
 *   1. budget_overrun       — consumption > 90% AND physical pace < 80% of time pace
 *   2. activity_delay       — 3+ activities overdue by more than 7 days
 *   3. project_failure      — budget execution < 50% past the project's halfway mark
 *   4. low_field_activity   — no field submission in the last 30 days
 *   5. se_validation_stale  — B3 (KRI) : au moins une soumission existe mais
 *      aucune n'a été validée par le S&E depuis 45 jours (distinct de la
 *      règle 4 : celle-ci porte sur le suivi terrain lui-même, celle-ci sur
 *      le maillon de validation qui peut rester bloqué même quand le terrain
 *      continue de soumettre).
 *
 * A manual "Nouveau risque" still exists in RiskController::store() for
 * anything the app can't see coming, but it's no longer the primary path.
 * Idempotent: source_type/source_id (see the risks table's migration) let a
 * re-run recognise a condition it already flagged instead of duplicating it,
 * and auto-close the Risk once that condition resolves on its own — all four
 * rules are project-level, so source_id is always the project's own id.
 * Scanned daily, see routes/console.php.
 */
class ScanDetectedRisks extends Command
{
    protected $signature = 'risks:scan-detected';

    protected $description = "Détecte automatiquement les risques réels (dépassement budgétaire, retard global, risque d'échec projet, faible suivi terrain), crée les fiches correspondantes et clôture celles dont la cause a disparu";

    public function __construct(
        private readonly AIService $aiService,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $created = 0;
        $closed = 0;

        Project::whereIn('status', ['active', 'on_hold'])
            ->with(['activities', 'budgetLines.unitKpi'])
            ->chunkById(50, function ($projects) use (&$created, &$closed) {
                foreach ($projects as $project) {
                    $created += $this->detectBudgetOverrun($project);
                    $created += $this->detectGlobalDelay($project);
                    $created += $this->detectProjectFailureRisk($project);
                    $created += $this->detectLowFieldActivity($project);
                    $created += $this->detectSeValidationStale($project);
                    $created += $this->detectFinanceOperationalGap($project);
                    $closed += $this->autoCloseResolvedRisks($project);
                }
            });

        $this->info("{$created} risque(s) détecté(s), {$closed} clôturé(s) automatiquement.");

        return self::SUCCESS;
    }

    /**
     * Règle 1 — Dépassement budgétaire : consommation > 90% ET rythme
     * physique < 80% du rythme temporel (le budget part plus vite que le
     * chantier n'avance). budgetOverrun() alone (a single line over its own
     * alert_threshold) is deliberately not this rule anymore — this is the
     * project-wide pacing mismatch the 5.11 cahier des charges describes.
     */
    private function detectBudgetOverrun(Project $project): int
    {
        $allocated = (float) $project->budgetLines->sum('allocated');
        $spent = (float) $project->budgetLines->sum('spent');
        if ($allocated <= 0) {
            return 0;
        }
        $consumptionPct = ($spent / $allocated) * 100;
        if ($consumptionPct <= 90) {
            return 0;
        }

        $timePct = $this->timeElapsedPercentage($project);
        if ($timePct === null || $timePct <= 0) {
            return 0;
        }
        $physicalPct = $project->activities->isEmpty() ? 0 : (float) $project->activities->avg('progress');
        if (($physicalPct / $timePct) * 100 >= 80) {
            return 0;
        }

        if ($this->hasActiveDetectedRisk($project, 'budget_overrun')) {
            return 0;
        }

        $this->createDetectedRisk($project, [
            'title' => "Dépassement budgétaire : {$project->name}",
            'description' => sprintf(
                "Risque élevé de dépassement budgétaire : %s%% du budget consommé pour %s%% d'avancement physique (rythme temporel : %s%%).",
                round($consumptionPct, 1),
                round($physicalPct, 1),
                round($timePct, 1)
            ),
            'category' => 'Financier',
            'probability' => 5,
            'impact' => 5,
            'owner_id' => null,
        ], 'budget_overrun');

        return 1;
    }

    /**
     * Règle 2 — Retard global : 3 activités ou plus en retard de plus de 7
     * jours sur le même projet (remplace l'ancienne détection par activité
     * individuelle par un signal agrégé au niveau projet).
     */
    private function detectGlobalDelay(Project $project): int
    {
        $lateActivities = $project->activities->filter(
            fn (Activity $a) => $a->isDelayed() && (int) abs(now()->diffInDays($a->end_date)) > 7
        );

        if ($lateActivities->count() < 3) {
            return 0;
        }

        if ($this->hasActiveDetectedRisk($project, 'activity_delay')) {
            return 0;
        }

        $this->createDetectedRisk($project, [
            'title' => "Retard global du planning : {$project->name}",
            'description' => "{$lateActivities->count()} activités sont en retard de plus de 7 jours. Risque de dérapage du planning global.",
            'category' => 'Logistique',
            'probability' => 5,
            'impact' => 4,
            'owner_id' => null,
        ], 'activity_delay');

        return 1;
    }

    /**
     * Règle 3 — Risque d'échec projet : taux d'exécution budgétaire < 50%
     * alors que plus de la moitié du temps du projet est déjà écoulé. Le
     * pourcentage annoncé dans la description est Project::risk_score, le
     * même score composite (retards + budget + KPI hors trajectoire) que
     * ScanProjectPredictions tient à jour — jamais une valeur inventée.
     */
    private function detectProjectFailureRisk(Project $project): int
    {
        $timePct = $this->timeElapsedPercentage($project);
        if ($timePct === null || $timePct <= 50) {
            return 0;
        }

        $allocated = (float) $project->budgetLines->sum('allocated');
        $spent = (float) $project->budgetLines->sum('spent');
        $executionPct = $allocated > 0 ? ($spent / $allocated) * 100 : 0;
        if ($executionPct >= 50) {
            return 0;
        }

        if ($this->hasActiveDetectedRisk($project, 'project_failure')) {
            return 0;
        }

        $this->createDetectedRisk($project, [
            'title' => "Risque d'échec du projet : {$project->name}",
            'description' => sprintf(
                "Risque élevé d'échec : %s%% selon le modèle de prédiction. Taux d'exécution budgétaire de %s%% alors que %s%% du temps du projet est écoulé.",
                round($project->risk_score, 1),
                round($executionPct, 1),
                round($timePct, 1)
            ),
            'category' => 'Financier',
            'probability' => 5,
            'impact' => 5,
            'owner_id' => null,
        ], 'project_failure');

        return 1;
    }

    /**
     * Règle 4 — Faible suivi terrain : aucune soumission de collecte terrain
     * depuis 30 jours. Ignore les projets démarrés il y a moins de 30 jours
     * (rien d'anormal à ce qu'un tout nouveau projet n'ait encore rien
     * collecté).
     */
    private function detectLowFieldActivity(Project $project): int
    {
        if (!$project->start_date || $project->start_date->isAfter(now()->subDays(30))) {
            return 0;
        }

        $hasRecentSubmission = FieldSubmission::whereHas('form', fn ($q) => $q->where('project_id', $project->id))
            ->where('created_at', '>=', now()->subDays(30))
            ->exists();

        if ($hasRecentSubmission) {
            return 0;
        }

        if ($this->hasActiveDetectedRisk($project, 'low_field_activity')) {
            return 0;
        }

        $this->createDetectedRisk($project, [
            'title' => "Faible suivi terrain : {$project->name}",
            'description' => "Aucune donnée terrain saisie depuis 30 jours. Risque de dérive du suivi.",
            'category' => 'Technique',
            'probability' => 3,
            'impact' => 4,
            'owner_id' => null,
        ], 'low_field_activity');

        return 1;
    }

    /**
     * Règle 5 (B3, KRI) — Blocage de la validation S&E : au moins une
     * soumission terrain existe pour ce projet, mais aucune n'a été validée
     * par le S&E depuis 45 jours. `updated_at` sert de proxy pour "date de
     * validation" (pas de colonne validated_at dédiée — même convention que
     * ailleurs dans ce module). Une soumission encore 'pending'/'synced'
     * ne compte pas comme validée : c'est justement le blocage recherché.
     */
    private function detectSeValidationStale(Project $project): int
    {
        if (!$this->detectSeValidationStaleCondition($project)) {
            return 0;
        }

        if ($this->hasActiveDetectedRisk($project, 'se_validation_stale')) {
            return 0;
        }

        $this->createDetectedRisk($project, [
            'title' => "Blocage de la validation S&E : {$project->name}",
            'description' => "Aucune soumission terrain n'a été validée par le Responsable S&E depuis 45 jours. Risque de rupture du suivi terrain.",
            'category' => 'Technique',
            'probability' => 3,
            'impact' => 3,
            'owner_id' => null,
        ], 'se_validation_stale');

        return 1;
    }

    /**
     * Règle 6 (A3) — "Détecteur de mensonges" : rapproche une dépense
     * réellement décaissée sur une ligne budgétaire avec le résultat terrain
     * qu'elle est censée financer (BudgetLine.unit_kpi_id), et compare le
     * coût réel par unité livrée à la fourchette plausible que le S&E a
     * définie à la création de la ligne. Purement structuré (aucun appel
     * LLM) : c'est un rapprochement de données, pas une inférence — l'IA
     * générative n'intervient qu'après, pour rédiger la mitigation
     * (generateMitigationPlan(), déjà appelé par createDetectedRisk()).
     * Sans expected_unit_cost_min/max/unit_kpi_id renseignés sur la ligne,
     * aucune détection n'est possible pour elle — jamais bloquant.
     */
    private function detectFinanceOperationalGap(Project $project): int
    {
        $count = 0;

        foreach ($project->budgetLines as $budgetLine) {
            $count += $this->detectFinanceOperationalGapForLine($project, $budgetLine);
        }

        return $count;
    }

    private function detectFinanceOperationalGapForLine(Project $project, BudgetLine $budgetLine): int
    {
        $sourceType = 'finance_operational_gap';
        $sourceId = $budgetLine->id;

        if (!$this->financeOperationalGapCondition($budgetLine, $costPerUnit)) {
            return 0;
        }

        if ($project->risks()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('status', '!=', 'closed')->exists()) {
            return 0;
        }

        $this->createDetectedRisk($project, [
            'title' => "Écart ressources/résultats : {$budgetLine->category}",
            'description' => sprintf(
                "Écart anormal entre les ressources consommées et les résultats terrain sur \"%s\" : coût réel de %s par unité (\"%s\"), hors de la fourchette attendue (%s à %s).",
                $budgetLine->category,
                round($costPerUnit, 2),
                $budgetLine->unitKpi?->name ?? 'indicateur lié',
                $budgetLine->expected_unit_cost_min,
                $budgetLine->expected_unit_cost_max
            ),
            'category' => 'Financier',
            'probability' => 4,
            'impact' => 5,
            'owner_id' => null,
        ], $sourceType, $sourceId);

        return 1;
    }

    /**
     * Passes $costPerUnit back by reference so the caller can reuse it in
     * the description without recomputing — same value, same guard clauses.
     */
    private function financeOperationalGapCondition(BudgetLine $budgetLine, ?float &$costPerUnit = null): bool
    {
        $costPerUnit = null;

        if ($budgetLine->expected_unit_cost_min === null || $budgetLine->expected_unit_cost_max === null || $budgetLine->unit_kpi_id === null) {
            return false;
        }

        $units = (float) ($budgetLine->unitKpi?->current_value ?? 0);
        if ($units <= 0) {
            // Nothing delivered yet to compare against — not itself an
            // anomaly (that's what low_field_activity/project_failure are for).
            return false;
        }

        $costPerUnit = (float) $budgetLine->spent / $units;

        return $costPerUnit < (float) $budgetLine->expected_unit_cost_min
            || $costPerUnit > (float) $budgetLine->expected_unit_cost_max;
    }

    /**
     * % du temps du projet déjà écoulé (0-100), ou null si les dates de
     * début/fin ne permettent pas le calcul (durée nulle ou négative).
     */
    private function timeElapsedPercentage(Project $project): ?float
    {
        if (!$project->start_date || !$project->end_date) {
            return null;
        }

        $totalDays = $project->start_date->diffInDays($project->end_date);
        if ($totalDays <= 0) {
            return null;
        }

        $elapsedDays = $project->start_date->diffInDays(now()->min($project->end_date));

        return min(100, ($elapsedDays / $totalDays) * 100);
    }

    private function hasActiveDetectedRisk(Project $project, string $sourceType): bool
    {
        return $project->risks()
            ->where('source_type', $sourceType)
            ->where('source_id', $project->id)
            ->where('status', '!=', 'closed')
            ->exists();
    }

    /**
     * source_id defaults to the project's own id — rules 1-5 are
     * project-level, so there is no narrower row to point to. Rule 6
     * (finance_operational_gap) is per-budget-line, so it passes the
     * budget line's own id explicitly.
     */
    private function createDetectedRisk(Project $project, array $attributes, string $sourceType, ?int $sourceId = null): void
    {
        $risk = $project->risks()->create([
            ...$attributes,
            'status' => 'identified',
            // null identified_by is the existing convention for an
            // AI/app-originated risk — see RiskController::acceptSuggestion().
            'identified_by' => null,
            'identified_at' => now(),
            'source_type' => $sourceType,
            'source_id' => $sourceId ?? $project->id,
        ])->refresh();

        $risk->update(['mitigation' => $this->aiService->generateMitigationPlan($risk)]);

        $this->notifications->notifyOrgRoles(
            $project,
            ['coordinator', 'se_manager'],
            'risk_alert',
            'Nouveau risque détecté automatiquement',
            "Un risque a été détecté automatiquement sur \"{$project->name}\" : {$risk->title}.",
            "/risks?project={$project->id}&risk={$risk->id}",
            ['risk_id' => $risk->id, 'project_id' => $project->id]
        );
    }

    /**
     * Symmetric to detection: a condition that resolves on its own no longer
     * justifies an open risk the app created for it — closing it
     * automatically is what makes "the app decides" coherent instead of
     * leaving a permanently stuck risk that only a human could ever resolve.
     */
    private function autoCloseResolvedRisks(Project $project): int
    {
        $closed = 0;

        $detected = $project->risks()->whereNotNull('source_type')->where('status', '!=', 'closed')->get();

        foreach ($detected as $risk) {
            if ($this->isSourceStillActive($risk, $project)) {
                continue;
            }

            $risk->statusChangeNote = 'Condition résolue — clôturé automatiquement par la détection de risques.';
            $risk->update(['status' => 'closed']);
            $closed++;
        }

        return $closed;
    }

    private function isSourceStillActive(Risk $risk, Project $project): bool
    {
        return match ($risk->source_type) {
            'budget_overrun' => $this->detectBudgetOverrunCondition($project),
            'activity_delay' => $this->detectGlobalDelayCondition($project),
            'project_failure' => $this->detectProjectFailureCondition($project),
            'low_field_activity' => $this->detectLowFieldActivityCondition($project),
            'se_validation_stale' => $this->detectSeValidationStaleCondition($project),
            'finance_operational_gap' => $this->detectFinanceOperationalGapConditionForRisk($project, $risk),
            default => true,
        };
    }

    /**
     * Unlike the other 5 rules (project-level, source_id === project id),
     * this one is per-budget-line — re-evaluate the specific line the risk
     * points to (source_id), not the whole project.
     */
    private function detectFinanceOperationalGapConditionForRisk(Project $project, Risk $risk): bool
    {
        $budgetLine = $project->budgetLines->firstWhere('id', $risk->source_id);
        if (!$budgetLine) {
            return false;
        }

        return $this->financeOperationalGapCondition($budgetLine, $unusedCostPerUnit);
    }

    private function detectBudgetOverrunCondition(Project $project): bool
    {
        $allocated = (float) $project->budgetLines->sum('allocated');
        $spent = (float) $project->budgetLines->sum('spent');
        if ($allocated <= 0 || ($spent / $allocated) * 100 <= 90) {
            return false;
        }

        $timePct = $this->timeElapsedPercentage($project);
        if ($timePct === null || $timePct <= 0) {
            return false;
        }
        $physicalPct = $project->activities->isEmpty() ? 0 : (float) $project->activities->avg('progress');

        return ($physicalPct / $timePct) * 100 < 80;
    }

    private function detectGlobalDelayCondition(Project $project): bool
    {
        return $project->activities->filter(
            fn (Activity $a) => $a->isDelayed() && (int) abs(now()->diffInDays($a->end_date)) > 7
        )->count() >= 3;
    }

    private function detectProjectFailureCondition(Project $project): bool
    {
        $timePct = $this->timeElapsedPercentage($project);
        if ($timePct === null || $timePct <= 50) {
            return false;
        }

        $allocated = (float) $project->budgetLines->sum('allocated');
        $spent = (float) $project->budgetLines->sum('spent');
        $executionPct = $allocated > 0 ? ($spent / $allocated) * 100 : 0;

        return $executionPct < 50;
    }

    private function detectLowFieldActivityCondition(Project $project): bool
    {
        return !FieldSubmission::whereHas('form', fn ($q) => $q->where('project_id', $project->id))
            ->where('created_at', '>=', now()->subDays(30))
            ->exists();
    }

    private function detectSeValidationStaleCondition(Project $project): bool
    {
        $hasAnySubmission = FieldSubmission::whereHas('form', fn ($q) => $q->where('project_id', $project->id))->exists();
        if (!$hasAnySubmission) {
            return false;
        }

        $hasRecentValidation = FieldSubmission::whereHas('form', fn ($q) => $q->where('project_id', $project->id))
            ->where('status', 'validated')
            ->where('updated_at', '>=', now()->subDays(45))
            ->exists();

        return !$hasRecentValidation;
    }
}
