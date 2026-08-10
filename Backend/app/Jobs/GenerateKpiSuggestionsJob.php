<?php

namespace App\Jobs;

use App\Models\KpiSuggestion;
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
 * KPIController::generateSuggestions() for the "Régénérer" button.
 */
class GenerateKpiSuggestionsJob implements ShouldQueue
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

        foreach ($aiService->generateKpiSuggestions($project) as $suggestion) {
            KpiSuggestion::create([
                'project_id' => $project->id,
                'name' => $suggestion['name'],
                'unit' => $suggestion['unit'],
                'target_value' => $suggestion['target_value'],
                'justification' => $suggestion['justification'],
                'status' => 'pending',
            ]);
        }
    }
}
