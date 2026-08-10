<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Jobs\GenerateRiskSuggestionsJob;
use App\Models\User;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    private User $user;
    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organisation = Organisation::factory()->create();
        $this->user = User::factory()->create([
            'org_id' => $this->organisation->id,
            'role' => 'coordinator',
        ]);
    }

    /**
     * Test can list projects
     */
    public function test_can_list_projects(): void
    {
        Project::factory(5)->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson('/api/v1/projects');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'status',
                        'budget_total',
                    ],
                ],
            ])
            ->assertJsonCount(5, 'data');
    }

    /**
     * Test can create project
     */
    public function test_can_create_project(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson('/api/v1/projects', [
                'name' => 'Water Project 2025',
                'description' => 'Provide clean water',
                'budget_total' => 50000,
                'start_date' => '2025-06-01',
                'end_date' => '2026-06-01',
            ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'status',
                    'budget_total',
                ],
            ]);

        $this->assertDatabaseHas('projects', [
            'name' => 'Water Project 2025',
            'org_id' => $this->organisation->id,
        ]);
    }

    /**
     * Priority 1 of the dynamic project-creation correction: sector
     * extra_fields (custom_fields), team members, and non-blocking AI
     * suggestion job dispatch.
     */
    public function test_project_types_endpoint_exposes_the_catalogue_without_kpi_or_risk_data(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/project-types');

        $response->assertStatus(200)->assertJsonCount(6, 'data');
        $other = collect($response->json('data'))->firstWhere('key', 'other');
        $this->assertSame('Autre', $other['label']);
        $this->assertSame([], $other['extra_fields']);
        $this->assertArrayNotHasKey('kpi_templates', $other);
        $this->assertArrayNotHasKey('risk_categories', $other);

        $intervention = collect($response->json('data'))->firstWhere('key', 'intervention_terrain');
        $this->assertCount(2, $intervention['extra_fields']);
        $this->assertSame('zone_intervention', $intervention['extra_fields'][0]['name']);
    }

    public function test_can_create_project_with_custom_fields_and_team_and_dispatches_suggestion_jobs(): void
    {
        Queue::fake();

        $member = User::factory()->create(['org_id' => $this->organisation->id, 'role' => 'coordinator']);
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Projet Sahel',
            'description' => 'Programme humanitaire',
            'budget_total' => 50000,
            'start_date' => '2026-06-01',
            'end_date' => '2027-06-01',
            'project_type' => 'intervention_terrain',
            'custom_fields' => ['intervention_zone' => 'Région du Sahel', 'funding_source' => 'Dons privés'],
            'member_ids' => [$member->id],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.custom_fields.intervention_zone', 'Région du Sahel');

        $projectId = $response->json('data.id');
        $this->assertDatabaseHas('project_user', ['project_id' => $projectId, 'user_id' => $member->id]);

        Queue::assertPushed(GenerateBudgetSuggestionsJob::class);
        Queue::assertPushed(GenerateRiskSuggestionsJob::class);
        // KPIs are deliberately NOT suggested at project creation — see
        // ProjectController::store() — so GenerateKpiSuggestionsJob (kept in
        // the codebase, just unwired) must never be dispatched here.
        Queue::assertNotPushed(\App\Jobs\GenerateKpiSuggestionsJob::class);
    }

    /**
     * Test can view project
     */
    public function test_can_view_project(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson("/api/v1/projects/{$project->id}");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'id' => $project->id,
                    'name' => $project->name,
                ],
            ]);
    }

    /**
     * Test can update project
     */
    public function test_can_update_project(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->putJson("/api/v1/projects/{$project->id}", [
                'name' => 'Updated Project Name',
                'budget_total' => 75000,
            ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'name' => 'Updated Project Name',
            'budget_total' => 75000,
        ]);
    }

    /**
     * Priority 2 of the field-collection security correction: the GPS
     * plausibility bounds used by EvidenceValidationService are per-project,
     * not a hardcoded Togo box.
     */
    public function test_can_update_gps_reference_zone(): void
    {
        $project = Project::factory()->create(['org_id' => $this->organisation->id]);

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/v1/projects/{$project->id}", [
            'reference_lat_min' => 5.0,
            'reference_lat_max' => 12.0,
            'reference_lng_min' => -1.0,
            'reference_lng_max' => 2.0,
        ])->assertStatus(200);

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'reference_lat_min' => 5.0,
            'reference_lat_max' => 12.0,
            'reference_lng_min' => -1.0,
            'reference_lng_max' => 2.0,
        ]);
    }

    public function test_can_disable_gps_reference_zone_by_setting_it_to_null(): void
    {
        $project = Project::factory()->create(['org_id' => $this->organisation->id]);

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/v1/projects/{$project->id}", [
            'reference_lat_min' => null,
            'reference_lat_max' => null,
            'reference_lng_min' => null,
            'reference_lng_max' => null,
        ])->assertStatus(200);

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'reference_lat_min' => null,
            'reference_lat_max' => null,
        ]);
    }

    /**
     * Test can delete project
     */
    public function test_can_delete_project(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->deleteJson("/api/v1/projects/{$project->id}");

        $response->assertStatus(200);

        $this->assertSoftDeleted('projects', [
            'id' => $project->id,
        ]);
    }

    /**
     * Regression test: ProjectController::riskScore()'s local getRiskLevel()
     * used to threshold at 75/50/25, but the average it classifies is an
     * average of Risk::score (capped at 25 each) — that average could never
     * cross 75 or 50, so a project full of CRITICAL risks was always
     * reported as LOW/MEDIUM. Thresholds now match Risk::CRITICAL_THRESHOLD.
     */
    public function test_risk_score_endpoint_classifies_critical_average_correctly(): void
    {
        $project = Project::factory()->create(['org_id' => $this->organisation->id]);
        Risk::factory()->create(['project_id' => $project->id, 'probability' => 5, 'impact' => 5]); // score 25
        Risk::factory()->create(['project_id' => $project->id, 'probability' => 5, 'impact' => 5]); // score 25

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson("/api/v1/projects/{$project->id}/risk-score");

        $response->assertStatus(200)
            ->assertJsonPath('risk_score', 25)
            ->assertJsonPath('risk_level', 'CRITICAL');
    }

    /**
     * Test can view project dashboard
     */
    public function test_can_view_project_dashboard(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson("/api/v1/projects/{$project->id}/dashboard");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'activities',
                    'kpis',
                    'budget',
                    'risks',
                ],
            ]);
    }

    /**
     * Test unauthenticated user cannot access projects
     */
    public function test_unauthenticated_user_cannot_access_projects(): void
    {
        $response = $this->getJson('/api/v1/projects');

        $response->assertStatus(401);
    }

    /**
     * Test user cannot access other org projects
     */
    public function test_user_cannot_access_other_org_projects(): void
    {
        $otherOrg = Organisation::factory()->create();
        $project = Project::factory()->create([
            'org_id' => $otherOrg->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson("/api/v1/projects/{$project->id}");

        $response->assertStatus(403);
    }
}
