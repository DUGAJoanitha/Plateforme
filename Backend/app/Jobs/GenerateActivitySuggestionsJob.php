<?php

namespace App\Jobs;

use App\Models\ActivitySuggestion;
use App\Models\Goal;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Plan §I — same non-blocking pattern as GenerateKpiSuggestionsJob/
 * GenerateRiskSuggestionsJob. Called directly (handle()) from
 * GoalController::generateActivitySuggestions() — the "Régénérer" button.
 */
class GenerateActivitySuggestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $goalId)
    {
    }

    public function handle(AIService $aiService): void
    {
        $goal = Goal::find($this->goalId);
        if (!$goal) {
            return;
        }

        foreach ($aiService->suggestActivitiesForGoal($goal) as $suggestion) {
            ActivitySuggestion::create([
                'project_id' => $goal->project_id,
                'goal_id' => $goal->id,
                'name' => $suggestion['name'],
                'description' => $suggestion['description'] ?? null,
                'justification' => $suggestion['justification'] ?? null,
                'status' => 'pending',
            ]);
        }
    }
}
