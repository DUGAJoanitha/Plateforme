<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Programme;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgrammeTest extends TestCase
{
    use RefreshDatabase;

    protected Organisation $org;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $this->org->id]);
    }

    public function test_can_create_and_list_programmes(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/programmes', ['name' => 'Développement Rural Phase 1', 'description' => 'Infrastructures rurales'])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Développement Rural Phase 1');

        $this->getJson('/api/v1/programmes')->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_programmes_are_scoped_to_organisation(): void
    {
        $otherOrg = Organisation::factory()->create();
        Programme::factory()->create(['org_id' => $otherOrg->id]);
        Programme::factory()->create(['org_id' => $this->org->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson('/api/v1/programmes')->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_show_includes_projects_and_members(): void
    {
        $programme = Programme::factory()->create(['org_id' => $this->org->id]);
        Project::factory()->create(['org_id' => $this->org->id, 'programme_id' => $programme->id]);
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $programme->members()->attach($member->id);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson("/api/v1/programmes/{$programme->id}");

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data.projects')
            ->assertJsonCount(1, 'data.members');
    }

    public function test_can_sync_group_level_members(): void
    {
        $programme = Programme::factory()->create(['org_id' => $this->org->id]);
        $memberA = User::factory()->create(['org_id' => $this->org->id]);
        $memberB = User::factory()->create(['org_id' => $this->org->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/programmes/{$programme->id}/members", [
            'user_ids' => [$memberA->id, $memberB->id],
        ])->assertStatus(200)->assertJsonCount(2, 'data.members');

        $this->putJson("/api/v1/programmes/{$programme->id}/members", [
            'user_ids' => [$memberA->id],
        ])->assertStatus(200)->assertJsonCount(1, 'data.members');
    }

    public function test_cannot_access_another_organisations_programme(): void
    {
        $otherOrg = Organisation::factory()->create();
        $programme = Programme::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson("/api/v1/programmes/{$programme->id}")->assertStatus(403);
    }

    public function test_aggregated_kpis_groups_by_name_across_projects(): void
    {
        $programme = Programme::factory()->create(['org_id' => $this->org->id]);
        $projectA = Project::factory()->create(['org_id' => $this->org->id, 'programme_id' => $programme->id]);
        $projectB = Project::factory()->create(['org_id' => $this->org->id, 'programme_id' => $programme->id]);

        // Same-name KPI across two projects: 50% and 100% performance → average 75%.
        KPI::factory()->create(['project_id' => $projectA->id, 'name' => 'Bénéficiaires formés', 'target_value' => 100, 'current_value' => 50]);
        KPI::factory()->create(['project_id' => $projectB->id, 'name' => 'Bénéficiaires formés', 'target_value' => 100, 'current_value' => 100]);
        // Distinct KPI, present in only one project.
        KPI::factory()->create(['project_id' => $projectA->id, 'name' => 'Puits construits', 'target_value' => 10, 'current_value' => 10]);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson("/api/v1/programmes/{$programme->id}/kpis/aggregated");
        $response->assertStatus(200)->assertJsonCount(2, 'data');

        $shared = collect($response->json('data'))->firstWhere('name', 'Bénéficiaires formés');
        $this->assertEquals(75.0, $shared['average_performance_%']);
        $this->assertEquals(2, $shared['projects_count']);

        $solo = collect($response->json('data'))->firstWhere('name', 'Puits construits');
        $this->assertEquals(1, $solo['projects_count']);

        // Global rate = average of all 3 KPI performances: (50 + 100 + 100) / 3 = 83.3
        $this->assertEquals(83.3, $response->json('programme_realisation_rate'));
    }

    public function test_donor_can_read_aggregated_kpis_but_response_has_no_per_project_breakdown(): void
    {
        $programme = Programme::factory()->create(['org_id' => $this->org->id]);
        $project = Project::factory()->create(['org_id' => $this->org->id, 'programme_id' => $programme->id]);
        KPI::factory()->create(['project_id' => $project->id, 'name' => 'Bénéficiaires formés', 'target_value' => 100, 'current_value' => 50]);

        $donor = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        Sanctum::actingAs($donor, ['*']);

        $response = $this->getJson("/api/v1/programmes/{$programme->id}/kpis/aggregated");
        $response->assertStatus(200);

        // Aggregated-only: each row groups by KPI name, never exposes a raw project_id/project breakdown.
        foreach ($response->json('data') as $row) {
            $this->assertArrayNotHasKey('project_id', $row);
            $this->assertArrayNotHasKey('projects', $row);
        }
    }

    public function test_cannot_access_aggregated_kpis_of_another_organisations_programme(): void
    {
        $otherOrg = Organisation::factory()->create();
        $programme = Programme::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson("/api/v1/programmes/{$programme->id}/kpis/aggregated")->assertStatus(403);
    }

    public function test_execution_overview_aggregates_physical_and_financial_execution(): void
    {
        $programme = Programme::factory()->create(['org_id' => $this->org->id]);
        $projectA = Project::factory()->create(['org_id' => $this->org->id, 'programme_id' => $programme->id]);
        $projectB = Project::factory()->create(['org_id' => $this->org->id, 'programme_id' => $programme->id]);

        // Physical: 2 completed / 4 activities total → 50%.
        Activity::factory()->create(['project_id' => $projectA->id, 'status' => 'completed']);
        Activity::factory()->create(['project_id' => $projectA->id, 'status' => 'in_progress']);
        Activity::factory()->create(['project_id' => $projectB->id, 'status' => 'completed']);
        Activity::factory()->create(['project_id' => $projectB->id, 'status' => 'pending']);

        // Financial: allocated 1000, spent 400 → 40%.
        BudgetLine::factory()->create(['project_id' => $projectA->id, 'allocated' => 600, 'spent' => 300]);
        BudgetLine::factory()->create(['project_id' => $projectB->id, 'allocated' => 400, 'spent' => 100]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson("/api/v1/programmes/{$programme->id}/execution-overview")
            ->assertStatus(200)
            ->assertJsonPath('data.projects_count', 2)
            ->assertJsonPath('data.physical_execution.completed_activities', 2)
            ->assertJsonPath('data.physical_execution.total_activities', 4)
            ->assertJsonPath('data.physical_execution.completion_rate_%', 50)
            ->assertJsonPath('data.financial_execution.allocated', 1000)
            ->assertJsonPath('data.financial_execution.spent', 400)
            ->assertJsonPath('data.financial_execution.consumption_rate_%', 40);
    }

    public function test_execution_overview_returns_zeroes_without_activities_or_budget(): void
    {
        $programme = Programme::factory()->create(['org_id' => $this->org->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson("/api/v1/programmes/{$programme->id}/execution-overview")
            ->assertStatus(200)
            ->assertJsonPath('data.physical_execution.total_activities', 0)
            ->assertJsonPath('data.physical_execution.completion_rate_%', 0)
            ->assertJsonPath('data.financial_execution.consumption_rate_%', 0);
    }

    public function test_cannot_access_execution_overview_of_another_organisations_programme(): void
    {
        $otherOrg = Organisation::factory()->create();
        $programme = Programme::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson("/api/v1/programmes/{$programme->id}/execution-overview")->assertStatus(403);
    }
}
