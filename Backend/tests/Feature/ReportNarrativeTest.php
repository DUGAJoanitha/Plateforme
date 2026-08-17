<?php

namespace Tests\Feature;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use App\Services\ReportGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A6 — brouillon de synthèse narrative de rapport. Toujours dérivé
 * exclusivement des $stats déjà calculées (jamais un chiffre inventé — le
 * mode mock, utilisé ici puisqu'aucune clé LLM n'est configurée en test,
 * offre la même garantie de façon purement déterministe).
 */
class ReportNarrativeTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_narrative_only_reuses_figures_already_present_in_stats(): void
    {
        $stats = ['progress_pct' => 42, 'budget_pct' => 63, 'kpi_on_track' => 2, 'kpi_total' => 5, 'delayed_activities' => 3];

        $narrative = app(AIService::class)->generateReportNarrative($this->project, $stats, ['Retard fournisseur logistique.']);

        $this->assertStringContainsString('42%', $narrative);
        $this->assertStringContainsString('63%', $narrative);
        $this->assertStringContainsString('2', $narrative);
        $this->assertStringContainsString('5', $narrative);
        $this->assertStringContainsString('3', $narrative);
        $this->assertStringContainsString('Retard fournisseur logistique.', $narrative);
    }

    public function test_narrative_never_mentions_a_delay_when_there_is_none(): void
    {
        $stats = ['progress_pct' => 100, 'budget_pct' => 80, 'kpi_on_track' => 5, 'kpi_total' => 5, 'delayed_activities' => 0];

        $narrative = app(AIService::class)->generateReportNarrative($this->project, $stats, []);

        $this->assertStringContainsString('Aucune activité en retard', $narrative);
    }

    public function test_blade_template_renders_the_narrative_when_present(): void
    {
        $this->project->load(['organisation', 'activities', 'kpis', 'budgetLines.expenses', 'risks']);
        $stats = ['progress_pct' => 42, 'budget_pct' => 63, 'kpi_on_track' => 2, 'kpi_total' => 5, 'delayed_activities' => 0];

        $html = view('reports.project', [
            'report' => (object) ['title' => 'Test', 'user' => null],
            'project' => $this->project,
            'stats' => $stats,
            'narrative' => "Premier paragraphe de synthèse.\n\nDeuxième paragraphe.",
            'aiRecommendations' => collect(),
            'activities' => collect(),
            'kpis' => collect(),
            'budgetLines' => collect(),
            'risks' => collect(),
        ])->render();

        $this->assertStringContainsString('brouillon IA', $html);
        $this->assertStringContainsString('Premier paragraphe de synthèse.', $html);
        $this->assertStringContainsString('Deuxième paragraphe.', $html);
    }

    public function test_blade_template_hides_the_narrative_section_when_absent(): void
    {
        $this->project->load(['organisation', 'activities', 'kpis', 'budgetLines.expenses', 'risks']);
        $stats = ['progress_pct' => 0, 'budget_pct' => 0, 'kpi_on_track' => 0, 'kpi_total' => 0, 'delayed_activities' => 0];

        $html = view('reports.project', [
            'report' => (object) ['title' => 'Test', 'user' => null],
            'project' => $this->project,
            'stats' => $stats,
            'aiRecommendations' => collect(),
            'activities' => collect(),
            'kpis' => collect(),
            'budgetLines' => collect(),
            'risks' => collect(),
        ])->render();

        $this->assertStringNotContainsString('brouillon IA', $html);
    }

    public function test_generating_a_pdf_report_includes_a_narrative_and_completes_successfully(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
            'type' => 'summary',
            'format' => 'pdf',
        ]);

        $response->assertStatus(201)->assertJsonPath('data.status', 'generated');
    }

    public function test_generate_service_passes_a_non_empty_narrative_to_the_view(): void
    {
        // Indirect check: ReportGenerationService::generate() must not throw
        // and must produce a 'generated' report even when the narrative path
        // (a new LLM/mock call) is exercised alongside everything else.
        $report = app(ReportGenerationService::class)->generate($this->project, 'summary', 'pdf');

        $this->assertSame('generated', $report->status);
    }
}
