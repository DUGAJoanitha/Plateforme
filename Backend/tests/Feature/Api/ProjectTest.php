<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Jobs\GenerateKpiSuggestionsJob;
use App\Jobs\GenerateRiskSuggestionsJob;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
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
            // Antidated start_date (Plan §1.1) deliberately kept in the
            // past here to exercise that exact allowance; end_date is
            // relative to now() rather than hardcoded, since it must be
            // >= today and a fixed past-looking literal goes stale by
            // definition as time passes.
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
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
        Queue::assertNotPushed(GenerateKpiSuggestionsJob::class);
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
     * Test can update project (non-régression : se_manager garde l'accès
     * complet au budget/aux dates — Plan §2.3).
     */
    public function test_can_update_project(): void
    {
        $seManager = User::factory()->create([
            'org_id' => $this->organisation->id,
            'role' => 'se_manager',
        ]);

        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($seManager, ['*']);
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
     * Plan §2.3 — le Coordinateur garde l'édition globale (name/description/
     * status) mais les clés budget_total/start_date/end_date sont retirées
     * silencieusement de son payload : elles restent la prérogative du
     * Responsable S&E / super_admin.
     */
    public function test_coordinator_cannot_update_budget_or_dates(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
            'budget_total' => 50000,
            'start_date' => '2025-01-01 00:00:00',
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/v1/projects/{$project->id}", [
            'name' => 'Renamed By Coordinator',
            'budget_total' => 75000,
            'start_date' => '2024-01-01',
        ])->assertStatus(200);

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'name' => 'Renamed By Coordinator',
            'budget_total' => 50000,
            'start_date' => '2025-01-01 00:00:00',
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
     * Test can delete project (Plan §2.1 — un projet qui a des activités/
     * dépenses est archivé en soft-delete, comportement historique conservé).
     */
    public function test_can_delete_project(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);
        Activity::factory()->create(['project_id' => $project->id]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->deleteJson("/api/v1/projects/{$project->id}");

        $response->assertStatus(200);

        $this->assertSoftDeleted('projects', [
            'id' => $project->id,
        ]);
    }

    /**
     * Plan §2.1 — cas inverse : un projet sans aucune activité ni dépense
     * est supprimé définitivement (forceDelete), comportement nouveau listé
     * comme "toléré" par la demande.
     */
    public function test_deleting_empty_project_is_permanent(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->organisation->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->deleteJson("/api/v1/projects/{$project->id}");

        $response->assertStatus(200)
            ->assertJson(['deleted_permanently' => true]);

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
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
