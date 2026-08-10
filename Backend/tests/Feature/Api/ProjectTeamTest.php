<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\ActivityReport;
use App\Models\Goal;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Partie B of the project-lifecycle consolidation: a dedicated project_user
 * pivot already existed (populated only at creation) — these endpoints let a
 * manager add/remove members after the fact, and the activity assignment
 * pickers (responsible_id, assignees) are now backend-enforced to that same
 * team, not every org member.
 */
class ProjectTeamTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    // ── add ──────────────────────────────────────────────────────────────

    public function test_coordinator_and_se_manager_can_add_a_team_member(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $member = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

            $this->postJson("/api/v1/projects/{$this->project->id}/team", ['user_id' => $member->id])
                ->assertStatus(201);

            $this->assertDatabaseHas('project_user', ['project_id' => $this->project->id, 'user_id' => $member->id]);
        }
    }

    public function test_field_agent_cannot_add_a_team_member(): void
    {
        $this->loginAs('field_agent');
        $member = User::factory()->create(['org_id' => $this->org->id]);

        $this->postJson("/api/v1/projects/{$this->project->id}/team", ['user_id' => $member->id])
            ->assertStatus(403);
    }

    public function test_cannot_add_a_user_from_a_different_organisation(): void
    {
        $otherOrg = Organisation::factory()->create();
        $outsider = User::factory()->create(['org_id' => $otherOrg->id]);

        $this->loginAs('coordinator');

        $this->postJson("/api/v1/projects/{$this->project->id}/team", ['user_id' => $outsider->id])
            ->assertStatus(422);
    }

    public function test_adding_the_same_member_twice_does_not_duplicate(): void
    {
        $this->loginAs('coordinator');
        $member = User::factory()->create(['org_id' => $this->org->id]);

        $this->postJson("/api/v1/projects/{$this->project->id}/team", ['user_id' => $member->id])->assertStatus(201);
        $this->postJson("/api/v1/projects/{$this->project->id}/team", ['user_id' => $member->id])->assertStatus(201);

        $this->assertSame(1, $this->project->members()->where('users.id', $member->id)->count());
    }

    // ── remove + cascade ─────────────────────────────────────────────────

    public function test_coordinator_can_remove_a_team_member(): void
    {
        $this->loginAs('coordinator');
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $this->project->members()->attach($member->id);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/team/{$member->id}")->assertStatus(200);

        $this->assertDatabaseMissing('project_user', ['project_id' => $this->project->id, 'user_id' => $member->id]);
    }

    public function test_field_agent_cannot_remove_a_team_member(): void
    {
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $this->project->members()->attach($member->id);

        $this->loginAs('field_agent');
        $this->deleteJson("/api/v1/projects/{$this->project->id}/team/{$member->id}")->assertStatus(403);
    }

    /**
     * The explicit rule: removing a member with assigned activities is
     * ALLOWED, never blocked — those activities cascade back to
     * unassigned rather than erroring or being deleted.
     */
    public function test_removing_a_member_with_assigned_activities_cascades_to_unassigned(): void
    {
        $this->loginAs('coordinator');
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $this->project->members()->attach($member->id);

        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $member->id,
        ]);
        $activity->assignees()->attach($member->id);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/team/{$member->id}")->assertStatus(200);

        $this->assertDatabaseHas('activities', ['id' => $activity->id, 'responsible_id' => null]);
        $this->assertDatabaseMissing('activity_user', ['activity_id' => $activity->id, 'user_id' => $member->id]);
    }

    /**
     * AI-generated activity reports are history — never erased by a team
     * change, since ActivityReport never references the assignee.
     */
    public function test_removing_a_member_does_not_erase_activity_report_history(): void
    {
        $this->loginAs('coordinator');
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $this->project->members()->attach($member->id);

        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $member->id]);
        $report = ActivityReport::create([
            'activity_id' => $activity->id,
            'content' => "L'activité est à 50%, à jour.",
            'generated_at' => now(),
            'generated_by' => $member->id,
        ]);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/team/{$member->id}");

        $this->assertDatabaseHas('activity_reports', ['id' => $report->id]);
    }

    // ── activity assignment scoped to the team, not the whole org ──────

    public function test_cannot_assign_an_activity_to_a_non_team_member(): void
    {
        $this->loginAs('coordinator');
        $outsider = User::factory()->create(['org_id' => $this->org->id]); // in the org, but not on the project team

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Distribution',
            'responsible_id' => $outsider->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_can_assign_an_activity_to_a_team_member(): void
    {
        $this->loginAs('coordinator');
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $this->project->members()->attach($member->id);
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Distribution',
            'goal_id' => $goal->id,
            'responsible_id' => $member->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
        ])->assertStatus(201);
    }

    public function test_sync_assignees_rejects_a_non_team_member(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $outsider = User::factory()->create(['org_id' => $this->org->id]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/assignees", [
            'user_ids' => [$outsider->id],
        ])->assertStatus(422);
    }

    public function test_sync_assignees_accepts_team_members(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $member = User::factory()->create(['org_id' => $this->org->id]);
        $this->project->members()->attach($member->id);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/assignees", [
            'user_ids' => [$member->id],
        ])->assertStatus(200);
    }
}
