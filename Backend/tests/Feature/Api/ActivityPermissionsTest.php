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
 * Locks in ActivityPolicy — the same class of fix already applied to
 * Finance/KPI/Field/Risk. update()/assign()/delete() are manager-only
 * (coordinator/se_manager/super_admin); updateProgress() is broader — a
 * manager OR whoever is actually assigned to the activity.
 */
class ActivityPermissionsTest extends TestCase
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

    // ── update (general fields) ─────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_update_activity(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $activity = Activity::factory()->create(['project_id' => $this->project->id]);
            $this->loginAs($role);

            $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
                'name' => 'Nom modifié',
            ])->assertStatus(200);
        }
    }

    public function test_field_agent_accountant_and_partner_cannot_update_activity(): void
    {
        foreach (['field_agent', 'accountant', 'partner'] as $role) {
            $activity = Activity::factory()->create(['project_id' => $this->project->id]);
            $this->loginAs($role);

            $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
                'name' => 'x',
            ])->assertStatus(403);
        }
    }

    // ── updateProgress ───────────────────────────────────────────────────

    public function test_manager_can_update_progress_even_when_not_assigned(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 10]);
        $this->loginAs('coordinator');

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 40,
        ])->assertStatus(200);
    }

    public function test_responsible_user_can_update_their_own_progress(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id, 'progress' => 10]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 60,
        ])->assertStatus(200)->assertJsonPath('data.progress', 60);
    }

    public function test_assignee_via_pivot_can_update_progress(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 10]);
        $activity->assignees()->attach($agent->id);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 75,
        ])->assertStatus(200);
    }

    public function test_unassigned_field_agent_cannot_update_progress(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 10]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 90,
        ])->assertStatus(403);
    }

    public function test_accountant_and_partner_cannot_update_progress(): void
    {
        foreach (['accountant', 'partner'] as $role) {
            $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 10]);
            $this->loginAs($role);

            $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
                'progress' => 50,
            ])->assertStatus(403);
        }
    }

    public function test_progress_change_is_logged_in_history(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 10]);
        $this->loginAs('coordinator');

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 55,
        ])->assertStatus(200);

        $this->assertDatabaseHas('activity_progress_histories', [
            'activity_id' => $activity->id,
            'previous_progress' => 10,
            'new_progress' => 55,
        ]);
    }

    public function test_updating_a_non_progress_field_does_not_log_progress_history(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $this->loginAs('coordinator');

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
            'name' => 'Nouveau nom',
        ])->assertStatus(200);

        $this->assertDatabaseCount('activity_progress_histories', 0);
    }

    // ── assignees (managers only) ────────────────────────────────────────

    public function test_coordinator_can_sync_assignees(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $member = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->project->members()->attach($member->id);

        $this->loginAs('coordinator');
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/assignees", [
            'user_ids' => [$member->id],
        ])->assertStatus(200);

        $this->assertDatabaseHas('activity_user', ['activity_id' => $activity->id, 'user_id' => $member->id]);
    }

    public function test_field_agent_cannot_sync_assignees_even_for_their_own_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/assignees", [
            'user_ids' => [$agent->id],
        ])->assertStatus(403);
    }

    // ── delete ───────────────────────────────────────────────────────────

    public function test_coordinator_can_delete_activity(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $this->loginAs('coordinator');

        $this->deleteJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}")->assertStatus(200);
    }

    public function test_field_agent_cannot_delete_activity(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $this->loginAs('field_agent');

        $this->deleteJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}")->assertStatus(403);
    }
}
