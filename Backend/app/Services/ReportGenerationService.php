<?php

namespace App\Services;

use App\Exports\ProjectDetailExport;
use App\Models\AIRecommendation;
use App\Models\Project;
use App\Models\Report;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Generates a project Report (PDF or Excel), used both by the on-demand
 * ReportController::generate() endpoint and by the monthly scheduled job.
 */
class ReportGenerationService
{
    public function __construct(private readonly AIService $aiService)
    {
    }

    public function generate(Project $project, string $type, string $format = 'pdf', ?int $userId = null, ?string $title = null, ?string $dueDate = null): Report
    {
        $project->load(['organisation', 'activities', 'kpis', 'budgetLines.expenses.attachments', 'risks']);

        $totalActivities = $project->activities->count();
        $completedActs = $project->activities->where('status', 'completed')->count();
        $delayedActs = $project->activities->filter(fn ($a) => $a->isDelayed())->count();
        $kpiTotal = $project->kpis->count();
        $kpiOnTrack = $project->kpis->filter(fn ($k) => $k->isOnTrack())->count();
        $budgetAlloc = $project->budgetLines->sum('allocated');
        $budgetSpent = $project->budgetLines->sum('spent');
        $budgetPct = $budgetAlloc > 0 ? round(($budgetSpent / $budgetAlloc) * 100) : 0;
        $progressPct = $totalActivities > 0 ? round(($completedActs / $totalActivities) * 100) : 0;

        $stats = [
            'progress_pct' => $progressPct,
            'budget_pct' => $budgetPct,
            'kpi_on_track' => $kpiOnTrack,
            'kpi_total' => $kpiTotal,
            'delayed_activities' => $delayedActs,
        ];

        $aiRecommendations = AIRecommendation::where('project_id', $project->id)
            ->whereNull('read_at')
            ->latest('generated_at')
            ->take(5)
            ->get();

        if ($aiRecommendations->isEmpty()) {
            $analysis = $this->aiService->analyzeProject($project);
            $aiRecommendations = collect($analysis['recommendations'] ?? [])->map(function ($rec) use ($project) {
                return AIRecommendation::create([
                    'project_id' => $project->id,
                    'type' => $rec['type'],
                    'content' => json_encode($rec),
                    'confidence' => 0.75,
                    'generated_at' => now(),
                ]);
            });
        }

        // A6 — brouillon de synthèse rédigée, contraint aux $stats déjà
        // calculées ci-dessus + aux difficultés déjà identifiées par les
        // recommandations IA existantes (jamais un nouveau chiffre inventé).
        $difficulties = $aiRecommendations->map(function ($rec) {
            $content = is_array($rec->content) ? $rec->content : json_decode($rec->content, true);

            return $content['description'] ?? null;
        })->filter()->values()->all();
        $narrative = $this->aiService->generateReportNarrative($project, $stats, $difficulties);

        $reportTitle = $title ?? "Rapport {$type} — {$project->name} — ".now()->format('d/m/Y');
        $report = Report::create([
            'project_id' => $project->id,
            'user_id' => $userId,
            'title' => $reportTitle,
            'due_date' => $dueDate,
            'type' => $type,
            'status' => 'pending',
            'parameters' => ['type' => $type],
        ]);

        $viewData = [
            'report' => $report,
            'project' => $project,
            'stats' => $stats,
            'narrative' => $narrative,
            'aiRecommendations' => $aiRecommendations,
            'activities' => in_array($type, ['activities', 'full']) ? $project->activities : collect(),
            'kpis' => in_array($type, ['summary', 'full']) ? $project->kpis : collect(),
            'budgetLines' => in_array($type, ['financial', 'full']) ? $project->budgetLines : collect(),
            'risks' => $this->selectRisksForReport($project, $type),
            // Plan §6.4 — détail dépense par dépense (avec pièces jointes),
            // réservé à 'funder' : les autres types restent au niveau des
            // lignes budgétaires (voir 'budgetLines' ci-dessus). category est
            // dénormalisée ici plutôt que via $expense->budgetLine — cette
            // relation belongsTo n'est pas peuplée par l'eager load
            // budgetLines.expenses (hasMany) ci-dessus, la remonter coûterait
            // une requête par dépense.
            'funderExpenses' => $type === 'funder'
                ? $project->budgetLines->flatMap(fn ($line) => $line->expenses->map(function ($expense) use ($line) {
                    $expense->budget_line_category = $line->category;

                    return $expense;
                }))->sortByDesc('created_at')->values()
                : collect(),
        ];

        try {
            $filename = 'reports/'.Str::slug($reportTitle).'-'.$report->id;

            if ($format === 'excel') {
                $filename .= '.xlsx';
                \Maatwebsite\Excel\Facades\Excel::store(new ProjectDetailExport($project, $stats), $filename, 'public');
            } else {
                $filename .= '.pdf';
                $pdf = Pdf::loadView('reports.project', $viewData)
                    ->setPaper('a4', 'portrait')
                    ->setOptions(['isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false]);

                Storage::disk('public')->put($filename, $pdf->output());
            }

            $report->update([
                'status' => 'generated',
                'file_path' => $filename,
                'parameters' => array_merge($report->parameters ?? [], ['format' => $format]),
            ]);
        } catch (\Exception $e) {
            $report->update(['status' => 'failed']);
            throw $e;
        }

        return $report->fresh();
    }

    /**
     * Risks appear in every report type (unlike activities/kpis/budgetLines,
     * which are only shown for their matching type + 'full') — a risk
     * register is considered baseline context regardless of the report's
     * focus. Density still varies with type though: 'full' is the exhaustive
     * report, so it lists every still-active risk; every other type caps to
     * the top N by severity to keep the lighter report formats actually
     * light. N=5 matches the existing take(5) used above for AI
     * recommendations, for a consistent "top 5" convention. Requires
     * $project->risks to already be loaded (see generate()).
     */
    public function selectRisksForReport(Project $project, string $type): \Illuminate\Support\Collection
    {
        $activeRisks = $project->risks->where('status', '!=', 'closed')
            ->sortByDesc('score')
            ->values();

        return $type === 'full' ? $activeRisks : $activeRisks->take(5)->values();
    }
}
