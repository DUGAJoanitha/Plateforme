<?php

namespace App\Console\Commands;

use App\Models\Activity;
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
 *   1. budget_overrun     — consumption > 90% AND physical pace < 80% of time pace
 *   2. activity_delay     — 3+ activities overdue by more than 7 days
 *   3. project_failure    — budget execution < 50% past the project's halfway mark
 *   4. low_field_activity — no field submission in the last 30 days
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
            ->with(['activities', 'budgetLines'])
            ->chunkById(50, function ($projects) use (&$created, &$closed) {
                foreach ($projects as $project) {
                    $created += $this->detectBudgetOverrun($project);
                    $created += $this->detectGlobalDelay($project);
                    $created += $this->detectProjectFailureRisk($project);
                    $created += $this->detectLowFieldActivity($project);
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
     * source_id is always the project's own id — all four rules are
     * project-level (unlike the previous per-activity/per-budget-line/
     * per-KPI granularity), so there is no narrower row to point to.
     */
    private function createDetectedRisk(Project $project, array $attributes, string $sourceType): void
    {
        $risk = $project->risks()->create([
            ...$attributes,
            'status' => 'identified',
            // null identified_by is the existing convention for an
            // AI/app-originated risk — see RiskController::acceptSuggestion().
            'identified_by' => null,
            'identified_at' => now(),
            'source_type' => $sourceType,
            'source_id' => $project->id,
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
            default => true,
        };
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
}
