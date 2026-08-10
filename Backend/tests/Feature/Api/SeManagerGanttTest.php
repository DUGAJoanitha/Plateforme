<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Multi-project Gantt widget on the SE-manager dashboard — GET
 * /v1/dashboard/se-manager/gantt, complementary to the single-project
 * Gantt already on the project page (GanttChart.vue, grouped by Goal
 * there; grouped by project here using the same component).
 */
class SeManagerGanttTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
    }

    private function loginAs(string $role, ?Organisation $org = null): User
    {
        $user = User::factory()->create(['org_id' => ($org ?? $this->org)->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_returns_activities_from_multiple_distinct_projects_scoped_by_organisation(): void
    {
        $projectA = Project::factory()->create(['org_id' => $this->org->id, 'name' => 'Projet Alpha']);
        $projectB = Project::factory()->create(['org_id' => $this->org->id, 'name' => 'Projet Beta']);
        Activity::factory()->create(['project_id' => $projectA->id, 'status' => 'in_progress']);
        Activity::factory()->create(['project_id' => $projectB->id, 'status' => 'pending']);

        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        Activity::factory()->create(['project_id' => $otherProject->id, 'status' => 'in_progress']);

        $this->loginAs('se_manager');

        $response = $this->getJson('/api/v1/dashboard/se-manager/gantt');

        $response->assertStatus(200);
        $projectIdsReturned = collect($response->json('data'))->pluck('project_id')->unique()->values();
        $this->assertTrue($projectIdsReturned->contains($projectA->id));
        $this->assertTrue($projectIdsReturned->contains($projectB->id));
        $this->assertFalse($projectIdsReturned->contains($otherProject->id));

        $row = collect($response->json('data'))->firstWhere('project_id', $projectA->id);
        $this->assertSame('Projet Alpha', $row['project_name']);
        $this->assertArrayHasKey('start_date', $row);
        $this->assertArrayHasKey('end_date', $row);
        $this->assertArrayHasKey('status', $row);
        $this->assertArrayHasKey('progress', $row);
    }

    public function test_coordinator_only_sees_activities_of_projects_they_are_a_member_of(): void
    {
        $coordinator = $this->loginAs('coordinator');

        $ownProject = Project::factory()->create(['org_id' => $this->org->id, 'name' => 'Projet du coordinateur']);
        $ownProject->members()->attach($coordinator->id);
        $ownActivity = Activity::factory()->create(['project_id' => $ownProject->id, 'status' => 'in_progress']);

        // Another project in the same organisation, run by a different
        // coordinator not on this project's team — must stay invisible.
        $otherCoordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $otherProject = Project::factory()->create(['org_id' => $this->org->id, 'name' => 'Projet d\'un autre coordinateur']);
        $otherProject->members()->attach($otherCoordinator->id);
        $otherActivity = Activity::factory()->create(['project_id' => $otherProject->id, 'status' => 'in_progress']);

        $response = $this->getJson('/api/v1/dashboard/se-manager/gantt');

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($ownActivity->id));
        $this->assertFalse($ids->contains($otherActivity->id));
    }

    public function test_se_manager_sees_all_organisation_projects_regardless_of_membership(): void
    {
        $this->loginAs('se_manager');

        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        $project->members()->attach($coordinator->id); // se_manager is NOT a member
        $activity = Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress']);

        $response = $this->getJson('/api/v1/dashboard/se-manager/gantt');

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($activity->id));
    }

    public function test_coordinator_and_super_admin_can_also_access(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress']);

        foreach (['coordinator', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson('/api/v1/dashboard/se-manager/gantt')->assertStatus(200);
        }
    }

    public function test_field_agent_accountant_and_partner_cannot_access(): void
    {
        foreach (['field_agent', 'accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->getJson('/api/v1/dashboard/se-manager/gantt')->assertStatus(403);
        }
    }

    public function test_excludes_long_completed_activities_outside_the_window(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        $stale = Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'completed',
            'end_date' => now()->subYear(),
        ]);
        $active = Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
            'end_date' => now()->subDays(5), // overdue but still open — must stay visible
        ]);

        $this->loginAs('se_manager');
        $response = $this->getJson('/api/v1/dashboard/se-manager/gantt');

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($stale->id));
        $this->assertTrue($ids->contains($active->id));
    }

    public function test_includes_upcoming_activities_within_the_custom_window(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        $upcoming = Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'completed',
            'end_date' => now()->addDays(10),
        ]);

        $this->loginAs('se_manager');
        $response = $this->getJson('/api/v1/dashboard/se-manager/gantt?days=30');

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($upcoming->id));
    }
}
