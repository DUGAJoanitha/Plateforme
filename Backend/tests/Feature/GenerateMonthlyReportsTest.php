<?php

namespace Tests\Feature;

use App\Jobs\GenerateProjectReportJob;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GenerateMonthlyReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_dispatches_a_job_per_active_or_on_hold_project(): void
    {
        Queue::fake();

        $org = Organisation::factory()->create();
        $active = Project::factory()->create(['org_id' => $org->id, 'status' => 'active']);
        $onHold = Project::factory()->create(['org_id' => $org->id, 'status' => 'on_hold']);
        Project::factory()->create(['org_id' => $org->id, 'status' => 'completed']);
        Project::factory()->create(['org_id' => $org->id, 'status' => 'planning']);

        $this->artisan('reports:generate-monthly')->assertSuccessful();

        Queue::assertPushed(GenerateProjectReportJob::class, 2);
    }

    public function test_job_generates_a_report_for_the_project(): void
    {
        $org = Organisation::factory()->create();
        $project = Project::factory()->create(['org_id' => $org->id, 'status' => 'active']);

        (new GenerateProjectReportJob($project->id, 'summary', 'pdf'))->handle(app(\App\Services\ReportGenerationService::class));

        $this->assertDatabaseHas('reports', [
            'project_id' => $project->id,
            'status' => 'generated',
        ]);
    }
}
