<?php

namespace App\Console\Commands;

use App\Jobs\GenerateProjectReportJob;
use App\Models\Project;
use Illuminate\Console\Command;

/**
 * Dispatches an automatic "summary" report generation job for every
 * active/on_hold project. Scheduled monthly — see routes/console.php.
 */
class GenerateMonthlyReports extends Command
{
    protected $signature = 'reports:generate-monthly';

    protected $description = 'Génère automatiquement un rapport de synthèse mensuel pour chaque projet actif';

    public function handle(): int
    {
        $projects = Project::whereIn('status', ['active', 'on_hold'])->get();

        foreach ($projects as $project) {
            GenerateProjectReportJob::dispatch($project->id, 'summary', 'pdf');
        }

        $this->info("Rapports mensuels planifiés pour {$projects->count()} projet(s).");

        return self::SUCCESS;
    }
}
