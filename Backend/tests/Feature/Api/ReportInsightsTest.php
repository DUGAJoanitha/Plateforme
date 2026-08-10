<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportInsightsTest extends TestCase
{
    use RefreshDatabase;

    protected Organisation $org;
    protected User $user;
    protected Project $project;
    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $this->org->id]);
        $this->member = User::factory()->create(['role' => 'field_agent', 'org_id' => $this->org->id]);
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    public function test_tasks_lists_activities_across_organisation_projects(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $this->member->id]);
        Activity::factory()->create(['project_id' => $otherProject->id, 'responsible_id' => $this->member->id]);

        $otherOrg = Organisation::factory()->create();
        $otherOrgProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        Activity::factory()->create(['project_id' => $otherOrgProject->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson('/api/v1/reports/tasks')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_tasks_can_be_filtered_by_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        Activity::factory()->create(['project_id' => $this->project->id]);
        Activity::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson("/api/v1/reports/tasks?project_id={$this->project->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_projects_overview_returns_progress_and_budget_stats(): void
    {
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed']);
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/reports/projects-overview');

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'name', 'activities_total', 'progress_%', 'budget_consumption_%']]]);

        $overview = collect($response->json('data'))->firstWhere('id', $this->project->id);
        $this->assertSame(2, $overview['activities_total']);
        $this->assertEquals(50.0, $overview['progress_%']);
    }

    public function test_workload_groups_by_member(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->member->id,
            'status' => 'in_progress',
            'end_date' => now()->subDay(),
        ]);
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->member->id,
            'status' => 'completed',
        ]);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/reports/workload');

        $response->assertStatus(200);
        $memberStats = collect($response->json('data'))->firstWhere('user_id', $this->member->id);
        $this->assertSame(1, $memberStats['open_count']);
        $this->assertSame(1, $memberStats['late_count']);
        $this->assertSame(2, $memberStats['total_assigned']);
    }

    public function test_can_post_and_list_check_ins(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/check-ins", [
            'status' => 'at_risk',
            'note' => 'Retard fournisseur logistique',
        ])->assertStatus(201)->assertJsonPath('data.status', 'at_risk');

        $this->getJson("/api/v1/projects/{$this->project->id}/check-ins")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_check_in_requires_valid_status(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/check-ins", [
            'status' => 'invalid_status',
        ])->assertStatus(422);
    }

    public function test_cannot_check_in_on_another_organisations_project(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$otherProject->id}/check-ins", [
            'status' => 'on_track',
        ])->assertStatus(403);
    }
}
