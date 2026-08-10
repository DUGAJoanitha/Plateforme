<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "KPI Performance & Impact" (catégorie 3): taux d'atteinte des objectifs
 * (repris de l'existant), score d'impact composite (nouveau — formule
 * validée avec l'utilisateur : 50% KPI + 30% exécution + 20% échéances),
 * et bénéficiaires atteints vs cible (heuristique par nom de KPI).
 */
class ProjectPerformanceKpisTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    public function test_impact_score_combines_kpi_activity_and_deadline_rates(): void
    {
        // Avg KPI performance: 80%.
        KPI::factory()->create(['project_id' => $this->project->id, 'name' => 'Taux d\'avancement global', 'current_value' => 80, 'target_value' => 100]);

        // 2 activities, 1 completed on time -> execution 50%, deadline compliance 100%.
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed', 'end_date' => now()->addDay()]);
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'end_date' => now()->addDays(10)]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/performance-kpis")->assertStatus(200)->json('data');

        $this->assertEquals(80.0, $data['goal_achievement_rate']);
        $this->assertEquals(50.0, $data['activity_execution_rate']);
        $this->assertEquals(100.0, $data['deadline_compliance_rate']);
        // 0.5*80 + 0.3*50 + 0.2*100 = 40 + 15 + 20 = 75
        $this->assertEquals(75.0, $data['impact_score']);
    }

    public function test_impact_score_caps_at_100_even_with_overshot_kpis(): void
    {
        KPI::factory()->create(['project_id' => $this->project->id, 'current_value' => 200, 'target_value' => 100]);
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed', 'end_date' => now()->addDay()]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/performance-kpis")->assertStatus(200)->json('data');

        $this->assertEquals(100.0, $data['goal_achievement_rate']);
        $this->assertEquals(100.0, $data['impact_score']);
    }

    public function test_beneficiaries_reached_vs_target_matches_by_kpi_name(): void
    {
        KPI::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Nombre de bénéficiaires touchés',
            'current_value' => 320,
            'target_value' => 500,
        ]);
        // Unrelated KPI, must not be counted as a beneficiary metric.
        KPI::factory()->create([
            'project_id' => $this->project->id,
            'name' => "Taux d'avancement des travaux",
            'current_value' => 10,
            'target_value' => 20,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/performance-kpis")->assertStatus(200)->json('data');

        $this->assertEquals(1, $data['beneficiaries_kpi_count']);
        $this->assertEquals(320.0, $data['beneficiaries_reached']);
        $this->assertEquals(500.0, $data['beneficiaries_target']);
        $this->assertEquals(64.0, $data['beneficiaries_rate']);
    }

    public function test_beneficiaries_rate_is_null_when_no_matching_kpi_exists(): void
    {
        KPI::factory()->create(['project_id' => $this->project->id, 'name' => "Taux d'avancement des travaux"]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/performance-kpis")->assertStatus(200)->json('data');

        $this->assertSame(0, $data['beneficiaries_kpi_count']);
        $this->assertNull($data['beneficiaries_rate']);
    }
}
