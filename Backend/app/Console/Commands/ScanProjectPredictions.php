<?php

namespace App\Console\Commands;

use App\Models\AIRecommendation;
use App\Models\Project;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * "5.6 IA de prédiction et d'analyse" (cahier des charges) — distinct from
 * "5.11 Gestion des risques" (App\Console\Commands\ScanDetectedRisks), even
 * though both read the same underlying project data: this command covers
 * scoring, delay forecasting, and quantified strategic recommendations,
 * while ScanDetectedRisks turns already-manifest problems into Risk records.
 *
 * - Scoring automatique des projets : recalculates and persists
 *   Project::risk_score for every active/on_hold project (previously only
 *   ever updated by a manual "Recalculer" click).
 * - Prévision des retards : AIService::isActivityTrendingLate() catches an
 *   activity that ISN'T YET overdue but is falling behind its own pace.
 * - Analyse prédictive des budgets / Recommandations stratégiques :
 *   AIService::suggestBudgetLineReduction() turns a budget line's burn rate
 *   into a concrete "réduire de X%" figure (cahier des charges' own example).
 * - Estimation des performances : an off-track KPI becomes a recommendation,
 *   not just a number on a gauge.
 * - Example 1's "Risque élevé d'échec du projet : 82%" headline is raised
 *   as a recommendation once risk_score reaches MEDIUM or above.
 *
 * Idempotent like ScanDetectedRisks: source_type/source_id let a re-run
 * update an existing unread recommendation in place instead of duplicating
 * it, and mark it read automatically once the underlying condition clears.
 * Scheduled daily — see routes/console.php.
 */
class ScanProjectPredictions extends Command
{
    protected $signature = 'predictions:scan';

    protected $description = "Recalcule automatiquement le score de risque des projets et génère des recommandations stratégiques chiffrées (prévision des retards, réduction budgétaire, KPI hors trajectoire)";

    public function __construct(
        private readonly AIService $aiService,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct();
    }

    /**
     * A9 — "flux d'alertes Smart" : recommendations were previously pull-only
     * (a user had to open AiInsightsPanel to see them). Pushes a notification
     * the moment a CRITICAL/HIGH recommendation is genuinely NEW — not on
     * every daily re-run of an already-known, still-unresolved one, which
     * would just spam the same alert every night until someone acts on it.
     * wasRecentlyCreated is Eloquent's own flag: true only for the create()
     * branch of AIRecommendation::upsertFor(), false for its update() branch.
     */
    private function notifyIfNewAndSevere(Project $project, AIRecommendation $recommendation, string $title, string $description): void
    {
        if (!$recommendation->wasRecentlyCreated || !in_array($this->priorityOf($recommendation), ['CRITICAL', 'HIGH'], true)) {
            return;
        }

        $this->notifications->notifyOrgRoles(
            $project,
            ['coordinator', 'se_manager'],
            'ai_suggestion',
            $title,
            $description,
            "/projects/{$project->id}?tab=predictions",
            ['project_id' => $project->id, 'recommendation_id' => $recommendation->id]
        );
    }

    private function priorityOf(AIRecommendation $recommendation): ?string
    {
        $content = json_decode($recommendation->content, true);

        return isset($content['priority']) ? strtoupper($content['priority']) : null;
    }

    public function handle(): int
    {
        $scored = 0;
        $recommendations = 0;

        Project::whereIn('status', ['active', 'on_hold'])
            ->with(['activities', 'budgetLines', 'kpis', 'risks'])
            ->chunkById(50, function ($projects) use (&$scored, &$recommendations) {
                foreach ($projects as $project) {
                    $scored += $this->rescoreProject($project);
                    $recommendations += $this->forecastActivityDelays($project);
                    $recommendations += $this->suggestBudgetReductions($project);
                    $recommendations += $this->flagOffTrackKpis($project);
                }
            });

        $this->info("{$scored} projet(s) noté(s), {$recommendations} recommandation(s) créée(s)/mise(s) à jour.");

        return self::SUCCESS;
    }

    private function rescoreProject(Project $project): int
    {
        $result = $this->aiService->predictRisks($project);
        $project->recordRiskScore($result['risk_score'], $result['risk_level'], $result['risk_factors']);

        $headline = $this->aiService->describeFailureRisk($result['risk_score'], $result['risk_level']);

        if ($headline) {
            $recommendation = AIRecommendation::upsertFor(
                $project,
                'general_insight',
                'failure_risk',
                null,
                'Score de risque projet',
                $headline,
                $result['risk_level'],
                0.85
            );
            $this->notifyIfNewAndSevere($project, $recommendation, 'Risque d\'échec du projet élevé', $headline);
        } else {
            AIRecommendation::resolveFor($project, 'failure_risk', null);
        }

        return 1;
    }

    private function forecastActivityDelays(Project $project): int
    {
        $count = 0;

        foreach ($project->activities as $activity) {
            $forecast = $this->aiService->isActivityTrendingLate($activity);

            if (!$forecast) {
                AIRecommendation::resolveFor($project, 'forecasted_delay', $activity->id);
                continue;
            }

            $description = "L'activité \"{$activity->name}\" avance à {$forecast['progress_pct']}% alors que {$forecast['elapsed_pct']}% de son délai est déjà écoulé — accélérer pour éviter un retard.";
            $recommendation = AIRecommendation::upsertFor(
                $project,
                'activity_delay',
                'forecasted_delay',
                $activity->id,
                'Retard prévisible',
                $description,
                'HIGH',
                0.7
            );
            $this->notifyIfNewAndSevere($project, $recommendation, 'Retard prévisible détecté', $description);
            $count++;
        }

        return $count;
    }

    private function suggestBudgetReductions(Project $project): int
    {
        $count = 0;

        foreach ($project->budgetLines as $budgetLine) {
            $suggestion = $this->aiService->suggestBudgetLineReduction($budgetLine, $project);

            if (!$suggestion) {
                AIRecommendation::resolveFor($project, 'budget_reduction', $budgetLine->id);
                continue;
            }

            $description = "Réduire les dépenses de \"{$budgetLine->category}\" de {$suggestion['reduction_pct']}% : "
                . "au rythme actuel, la ligne atteindrait {$suggestion['projected_total']} d'ici la fin du projet, "
                . "au-delà des {$budgetLine->allocated} alloués.";
            $recommendation = AIRecommendation::upsertFor(
                $project,
                'budget_warning',
                'budget_reduction',
                $budgetLine->id,
                'Réduction budgétaire suggérée',
                $description,
                $suggestion['reduction_pct'] >= 20 ? 'CRITICAL' : 'HIGH',
                0.75
            );
            $this->notifyIfNewAndSevere($project, $recommendation, 'Alerte budgétaire', $description);
            $count++;
        }

        return $count;
    }

    private function flagOffTrackKpis(Project $project): int
    {
        $count = 0;

        // Excludes the two automatic aggregate KPIs ('financial'/'activity')
        // — off-budget/off-pace is already covered by dedicated budget/
        // activity recommendations elsewhere in this scan, not a distinct
        // "KPI" recommendation to raise a second time.
        foreach ($project->kpis->where('type', 'project') as $kpi) {
            if ($kpi->isOnTrack()) {
                AIRecommendation::resolveFor($project, 'kpi_off_track', $kpi->id);
                continue;
            }

            $performance = round($kpi->calculatePerformance(), 1);

            AIRecommendation::upsertFor(
                $project,
                'kpi_trend',
                'kpi_off_track',
                $kpi->id,
                'KPI sous-performant',
                "Le KPI \"{$kpi->name}\" est à {$performance}% de sa cible, hors trajectoire — analyser les causes racines.",
                'MEDIUM',
                0.7
            );
            $count++;
        }

        return $count;
    }

}
