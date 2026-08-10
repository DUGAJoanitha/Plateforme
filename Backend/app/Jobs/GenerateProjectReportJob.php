<?php

namespace App\Jobs;

use App\Models\Project;
use App\Services\ReportGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateProjectReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private readonly int $projectId,
        private readonly string $type = 'summary',
        private readonly string $format = 'pdf',
    ) {
    }

    public function handle(ReportGenerationService $reportGenerator): void
    {
        $project = Project::find($this->projectId);

        if (!$project) {
            return;
        }

        try {
            $reportGenerator->generate(
                $project,
                $this->type,
                $this->format,
                null,
                "Rapport mensuel automatique — {$project->name} — ".now()->format('F Y')
            );
        } catch (\Exception $e) {
            Log::error("GenerateProjectReportJob failed for project {$this->projectId}: {$e->getMessage()}");
        }
    }
}
