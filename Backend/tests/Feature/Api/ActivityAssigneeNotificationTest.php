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
 * syncAssignees() (the activity_user pivot, actually used by the project
 * page's member-badge picker) previously sent no notification at all, unlike
 * store()/update()'s responsible_id path — a real gap since this pivot is
 * the mechanism actually in use, not responsible_id.
 */
class ActivityAssigneeNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Activity $activity;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $this->project->members()->attach($this->coordinator->id);
    }

    public function test_newly_assigned_user_is_notified(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->project->members()->attach($agent->id);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/assignees",
            ['user_ids' => [$agent->id]]
        )->assertStatus(200);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $agent->id,
            'type' => 'assigned',
        ]);
    }

    public function test_self_assignment_also_notifies(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/assignees",
            ['user_ids' => [$this->coordinator->id]]
        )->assertStatus(200);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->coordinator->id,
            'type' => 'assigned',
        ]);
    }

    public function test_already_assigned_users_are_not_renotified(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->project->members()->attach($agent->id);
        $this->activity->assignees()->attach($agent->id);

        Sanctum::actingAs($this->coordinator, ['*']);
        // Re-syncing with the same list (agent still included) shouldn't re-notify.
        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/assignees",
            ['user_ids' => [$agent->id]]
        )->assertStatus(200);

        $this->assertSame(
            0,
            \App\Models\Notification::where('user_id', $agent->id)->where('type', 'assigned')->count()
        );
    }

    public function test_activity_assigned_this_way_appears_in_my_work_tasks(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->project->members()->attach($agent->id);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/assignees",
            ['user_ids' => [$agent->id]]
        )->assertStatus(200);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->getJson('/api/v1/my-work/tasks')->assertStatus(200);
        $allIds = collect($response->json('data'))->flatten(1)->pluck('id');

        $this->assertTrue($allIds->contains($this->activity->id));
    }
}
