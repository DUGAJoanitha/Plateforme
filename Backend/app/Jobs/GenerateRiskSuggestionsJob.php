<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\RiskSuggestion;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched (non-blocking) right after a project is created — see
 * ProjectController::store(). Also reused by
 * RiskController::generateSuggestions() for the "Régénérer" button.
 */
class GenerateRiskSuggestionsJob implements ShouldQueue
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

        foreach ($aiService->generateRiskSuggestions($project) as $suggestion) {
            RiskSuggestion::create([
                'project_id' => $project->id,
                'title' => $suggestion['title'],
                'category' => $suggestion['category'],
                'probability' => $suggestion['probability'],
                'impact' => $suggestion['impact'],
                'justification' => $suggestion['justification'],
                'status' => 'pending',
            ]);
        }
    }
}
