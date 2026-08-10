<?php

namespace App\Jobs;

use App\Models\BudgetSuggestion;
use App\Models\Project;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched (non-blocking) right after a project is created — see
 * ProjectController::store(). Also reused by
 * FinanceController::generateBudgetSuggestions() for the "Régénérer
 * l'estimation IA" button (same persistence logic, called synchronously there
 * since the user is waiting on a button click, not project creation).
 */
class GenerateBudgetSuggestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $projectId)
    {
    }

    public function handle(AIService $aiService): void
    {
        $project = Project::find($this->projectId);
        if (!$project) {
            return;
        }

        foreach ($aiService->generateBudgetSuggestion($project) as $suggestion) {
            BudgetSuggestion::create([
                'project_id' => $project->id,
                'category' => $suggestion['category'],
                'suggested_amount' => $suggestion['suggested_amount'],
                'justification' => $suggestion['justification'],
                'status' => 'pending',
            ]);
        }
    }
}
