<?php

namespace Tests\Feature\Api;

use App\Exports\ProjectDetailExport;
use App\Exports\ProjectStatusExport;
use App\Models\BudgetLine;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * ProjectStatusExport (the flat multi-project status list) was deliberately
 * left untouched while wiring ProjectDetailExport into ReportGenerationService
 * (Task 2) — this confirms both halves of that claim: the class itself still
 * behaves exactly as before, and it is no longer the class the report
 * generation pipeline reaches for.
 */
class ProjectStatusExportRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_status_export_mapping_is_unchanged(): void
    {
        $org = Organisation::factory()->create();
        $project = Project::factory()->create([
            'org_id' => $org->id,
            'name' => 'Projet Test',
            'status' => 'active',
        ]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1000, 'spent' => 250]);
        Risk::factory()->create(['project_id' => $project->id, 'probability' => 5, 'impact' => 5, 'status' => 'identified']);

        $project->load(['budgetLines', 'activities', 'risks']);

        $export = new ProjectStatusExport(collect([$project]));

        $this->assertSame('Statut des Projets', $export->title());
        $this->assertSame([
            'ID Projet', 'Nom du Projet', 'Statut', 'Date Début', 'Date Fin',
            'Budget Alloué', 'Budget Consommé', 'Taux Consommation', 'Progression', 'Risques Critiques',
        ], $export->headings());

        $row = $export->map($project);

        $this->assertSame($project->id, $row[0]);
        $this->assertSame('Projet Test', $row[1]);
        $this->assertSame('active', $row[2]);
        $this->assertSame('1000.00', $row[5]);
        $this->assertSame('250.00', $row[6]);
        $this->assertSame('25%', $row[7]);
        $this->assertSame('0%', $row[8]);
        $this->assertSame(1, $row[9], 'one CRITICAL-scored risk (5x5=25) counted');
    }

    public function test_report_generation_no_longer_uses_project_status_export(): void
    {
        Excel::fake();
        Storage::fake('public');

        $org = Organisation::factory()->create();
        $project = Project::factory()->create(['org_id' => $org->id]);
        $user = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/v1/projects/{$project->id}/reports/generate", [
            'type' => 'full',
            'format' => 'excel',
        ])->assertStatus(201);

        $filePath = \App\Models\Report::where('project_id', $project->id)->latest()->first()->file_path;

        Excel::assertStored($filePath, 'public', function ($export) {
            $this->assertInstanceOf(ProjectDetailExport::class, $export);
            $this->assertNotInstanceOf(ProjectStatusExport::class, $export);

            return true;
        });
    }
}
