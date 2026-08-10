<?php

namespace App\Console\Commands;

use App\Models\AIRecommendation;
use App\Models\Project;
use App\Services\AIService;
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

    public function __construct(private readonly AIService $aiService)
    {
        parent::__construct();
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
        $project->update(['risk_score' => $result['risk_score']]);

        $headline = $this->aiService->describeFailureRisk($result['risk_score'], $result['risk_level']);

        if ($headline) {
            $this->upsertRecommendation(
                $project,
                'general_insight',
                'failure_risk',
                null,
                'Score de risque projet',
                $headline,
                $result['risk_level'],
                0.85
            );
        } else {
            $this->resolveRecommendation($project, 'failure_risk', null);
        }

        return 1;
    }

    private function forecastActivityDelays(Project $project): int
    {
        $count = 0;

        foreach ($project->activities as $activity) {
            $forecast = $this->aiService->isActivityTrendingLate($activity);

            if (!$forecast) {
                $this->resolveRecommendation($project, 'forecasted_delay', $activity->id);
                continue;
            }

            $this->upsertRecommendation(
                $project,
                'activity_delay',
                'forecasted_delay',
                $activity->id,
                'Retard prévisible',
                "L'activité \"{$activity->name}\" avance à {$forecast['progress_pct']}% alors que {$forecast['elapsed_pct']}% de son délai est déjà écoulé — accélérer pour éviter un retard.",
                'HIGH',
                0.7
            );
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
                $this->resolveRecommendation($project, 'budget_reduction', $budgetLine->id);
                continue;
            }

            $this->upsertRecommendation(
                $project,
                'budget_warning',
                'budget_reduction',
                $budgetLine->id,
                'Réduction budgétaire suggérée',
                "Réduire les dépenses de \"{$budgetLine->category}\" de {$suggestion['reduction_pct']}% : "
                    . "au rythme actuel, la ligne atteindrait {$suggestion['projected_total']} d'ici la fin du projet, "
                    . "au-delà des {$budgetLine->allocated} alloués.",
                $suggestion['reduction_pct'] >= 20 ? 'CRITICAL' : 'HIGH',
                0.75
            );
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
                $this->resolveRecommendation($project, 'kpi_off_track', $kpi->id);
                continue;
            }

            $performance = round($kpi->calculatePerformance(), 1);

            $this->upsertRecommendation(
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

    /**
     * Same JSON shape as the pre-existing AIRecommendation writers
     * (AIController::analyze(), ReportGenerationService) — content stays a
     * JSON-encoded {type,title,description,priority}, so the PDF report
     * template (already decodes it) keeps working unchanged.
     */
    private function upsertRecommendation(
        Project $project,
        string $type,
        string $sourceType,
        ?int $sourceId,
        string $title,
        string $description,
        string $priority,
        float $confidence
    ): void {
        $content = json_encode(compact('type', 'title', 'description', 'priority'), JSON_UNESCAPED_UNICODE);

        $existing = AIRecommendation::where('project_id', $project->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNull('read_at')
            ->first();

        if ($existing) {
            $existing->update(['content' => $content, 'confidence' => $confidence, 'generated_at' => now()]);

            return;
        }

        AIRecommendation::create([
            'project_id' => $project->id,
            'type' => $type,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'content' => $content,
            'confidence' => $confidence,
            'generated_at' => now(),
        ]);
    }

    /**
     * The condition that raised this recommendation no longer holds —
     * dismiss it the same way a human would once resolved, rather than
     * leaving a stale recommendation sitting unread forever.
     */
    private function resolveRecommendation(Project $project, string $sourceType, ?int $sourceId): void
    {
        AIRecommendation::where('project_id', $project->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
