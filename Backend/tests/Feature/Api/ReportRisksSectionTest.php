<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use App\Services\ReportGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Task 1: the risk register is now always passed to reports/project.blade.php
 * (previously loaded by ReportGenerationService but never handed to the view)
 * and rendered for every report type, capped outside 'full'. Two levels are
 * tested: the selection/capping logic directly (ReportGenerationService::
 * selectRisksForReport, DomPDF output is compressed binary and can't be
 * text-searched), and the actual Blade template's rendering of that data.
 */
class ReportRisksSectionTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    private function makeRisk(int $probability, int $impact, string $status = 'identified'): Risk
    {
        return Risk::factory()->create([
            'project_id' => $this->project->id,
            'probability' => $probability,
            'impact' => $impact,
            'status' => $status,
        ]);
    }

    public function test_select_risks_for_report_excludes_closed_risks(): void
    {
        $active = $this->makeRisk(5, 5, 'identified');
        $this->makeRisk(5, 5, 'closed');

        $this->project->load('risks');
        $selected = app(ReportGenerationService::class)->selectRisksForReport($this->project, 'full');

        $this->assertCount(1, $selected);
        $this->assertSame($active->id, $selected->first()->id);
    }

    public function test_select_risks_for_report_sorts_by_severity_descending(): void
    {
        $low = $this->makeRisk(1, 1);
        $critical = $this->makeRisk(5, 5);
        $medium = $this->makeRisk(3, 3);

        $this->project->load('risks');
        $selected = app(ReportGenerationService::class)->selectRisksForReport($this->project, 'full');

        $this->assertSame([$critical->id, $medium->id, $low->id], $selected->pluck('id')->all());
    }

    public function test_select_risks_for_report_caps_at_five_outside_full_mode(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->makeRisk(4, 4);
        }

        $this->project->load('risks');
        $service = app(ReportGenerationService::class);

        foreach (['summary', 'financial', 'activities'] as $type) {
            $this->assertCount(5, $service->selectRisksForReport($this->project, $type), "type={$type}");
        }
        $this->assertCount(8, $service->selectRisksForReport($this->project, 'full'));
    }

    public function test_blade_template_renders_the_risks_section_for_every_report_type(): void
    {
        $risk = $this->makeRisk(5, 5, 'identified');
        $risk->update(['title' => 'Rupture de la chaîne logistique', 'mitigation' => 'Stock tampon régional']);

        $this->project->load(['organisation', 'activities', 'kpis', 'budgetLines.expenses', 'risks']);

        $stats = ['progress_pct' => 0, 'budget_pct' => 0, 'kpi_on_track' => 0, 'kpi_total' => 0, 'delayed_activities' => 0];

        foreach (['summary', 'financial', 'activities', 'full'] as $type) {
            $risks = app(ReportGenerationService::class)->selectRisksForReport($this->project, $type);

            $html = view('reports.project', [
                'report' => (object) ['title' => 'Test', 'user' => null],
                'project' => $this->project,
                'stats' => $stats,
                'aiRecommendations' => collect(),
                'activities' => collect(),
                'kpis' => collect(),
                'budgetLines' => collect(),
                'risks' => $risks,
            ])->render();

            $this->assertStringContainsString('Registre des Risques', $html, "type={$type}");
            $this->assertStringContainsString('Rupture de la chaîne logistique', $html, "type={$type}");
            $this->assertStringContainsString('CRITICAL', $html, "type={$type}");
            $this->assertStringContainsString('Stock tampon régional', $html, "type={$type}");
        }
    }

    public function test_blade_template_hides_the_risks_section_when_there_are_no_active_risks(): void
    {
        $this->makeRisk(5, 5, 'closed');
        $this->project->load(['organisation', 'activities', 'kpis', 'budgetLines.expenses', 'risks']);

        $stats = ['progress_pct' => 0, 'budget_pct' => 0, 'kpi_on_track' => 0, 'kpi_total' => 0, 'delayed_activities' => 0];
        $risks = app(ReportGenerationService::class)->selectRisksForReport($this->project, 'full');

        $html = view('reports.project', [
            'report' => (object) ['title' => 'Test', 'user' => null],
            'project' => $this->project,
            'stats' => $stats,
            'aiRecommendations' => collect(),
            'activities' => collect(),
            'kpis' => collect(),
            'budgetLines' => collect(),
            'risks' => $risks,
        ])->render();

        $this->assertStringNotContainsString('Registre des Risques', $html);
    }

    public function test_generating_a_pdf_report_completes_successfully_with_active_risks_present(): void
    {
        $this->makeRisk(5, 5);
        \Illuminate\Support\Facades\Storage::fake('public');

        $org = $this->project->org_id;
        $user = User::factory()->create(['org_id' => $org, 'role' => 'coordinator']);
        Sanctum::actingAs($user, ['*']);

        foreach (['summary', 'financial', 'activities', 'full'] as $type) {
            $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
                'type' => $type,
                'format' => 'pdf',
            ]);

            $response->assertStatus(201)->assertJsonPath('data.status', 'generated');
        }
    }
}
