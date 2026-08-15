<?php

namespace Tests\Feature\Api;

use App\Models\Goal;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Partie E of the project-lifecycle consolidation: dynamic form fields, KPI
 * templates, and risk categories now depend on the project's TYPE
 * (config/project_types.php), not the organisation's sector. This file
 * covers what's not already exercised by BudgetSuggestionTest/
 * RiskSuggestionTest/GoalTest — creation with type + custom_fields, the
 * "other" type having no extra fields, permission-gating on setting the
 * type after the fact, and full backward compatibility for legacy
 * (project_type = null) projects across every other module.
 */
class ProjectTypeTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_creating_a_project_with_a_type_accepts_its_catalogue_extra_fields(): void
    {
        $this->loginAs('coordinator');

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Distribution alimentaire',
            'budget_total' => 20000,
            'start_date' => '2026-01-01',
            'end_date' => now()->addYear()->toDateString(),
            'project_type' => 'intervention_terrain',
            'custom_fields' => ['zone_intervention' => 'Région de Kara', 'target_beneficiaries' => 500],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.project_type', 'intervention_terrain')
            ->assertJsonPath('data.project_type_label', 'Intervention terrain')
            ->assertJsonPath('data.custom_fields.zone_intervention', 'Région de Kara');
    }

    public function test_creating_a_project_with_an_invalid_type_is_rejected(): void
    {
        $this->loginAs('coordinator');

        $this->postJson('/api/v1/projects', [
            'name' => 'Projet invalide',
            'budget_total' => 20000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-06-01',
            'project_type' => 'not_a_real_type',
        ])->assertStatus(422);
    }

    public function test_other_type_has_no_extra_fields_in_the_catalogue(): void
    {
        $this->loginAs('coordinator');

        $response = $this->getJson('/api/v1/project-types');
        $other = collect($response->json('data'))->firstWhere('key', 'other');

        $this->assertSame([], $other['extra_fields']);
    }

    // ── Setting/changing the type after the fact (Partie E.5) ──────────────

    public function test_coordinator_can_set_project_type_after_the_fact(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);
        $this->loginAs('coordinator');

        $this->putJson("/api/v1/projects/{$project->id}", ['project_type' => 'research_evaluation'])
            ->assertStatus(200)
            ->assertJsonPath('data.project_type', 'research_evaluation');
    }

    public function test_field_agent_cannot_set_project_type(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);
        $this->loginAs('field_agent');

        $this->putJson("/api/v1/projects/{$project->id}", ['project_type' => 'research_evaluation'])
            ->assertStatus(403);
    }

    public function test_changing_an_already_typed_project_to_a_different_type_is_allowed(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => 'training']);
        $this->loginAs('coordinator');

        $this->putJson("/api/v1/projects/{$project->id}", ['project_type' => 'infrastructure'])
            ->assertStatus(200)
            ->assertJsonPath('data.project_type', 'infrastructure');
    }

    // ── Backward compatibility: legacy projects (project_type = null) ──────

    public function test_legacy_project_without_a_type_supports_activities_normally(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);
        $goal = Goal::factory()->create(['project_id' => $project->id]);
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/projects/{$project->id}/activities", [
            'name' => 'Activité sans type de projet',
            'goal_id' => $goal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
        ])->assertStatus(201);
    }

    public function test_legacy_project_without_a_type_supports_direct_budget_lines(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/projects/{$project->id}/finance/budgets", [
            'category' => 'Logistique',
            'allocated' => 10000,
        ])->assertStatus(201);
    }

    public function test_legacy_project_without_a_type_supports_manual_kpi_creation(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);
        $this->loginAs('super_admin');

        $this->postJson("/api/v1/projects/{$project->id}/kpis", [
            'name' => 'Puits construits',
            'target_value' => 10,
            'unit' => 'puits',
            'frequency' => 'monthly',
        ])->assertStatus(201);
    }
}
