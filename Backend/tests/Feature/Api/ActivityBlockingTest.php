<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * block()/unblock() were previously dead code: block() had no authorization
 * at all (any org member could call it) and only a TODO where a notification
 * should have been. Team members are meant to evolve their own activity's
 * status themselves (not just toggle completion) — blocking is the concrete
 * missing piece of that. Also locks in that ANY status change (not just
 * completion) now reaches the responsable S&E, not only assignees.
 */
class ActivityBlockingTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Activity $activity;
    private User $seManager;
    private User $assignee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);
        $this->seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        $this->assignee = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->project->members()->attach($this->assignee->id);
        $this->activity->assignees()->attach($this->assignee->id);
    }

    public function test_the_assignee_can_block_their_own_activity(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/block",
            ['reason' => 'Attente de pièces détachées']
        )->assertStatus(200)->assertJsonPath('data.status', 'blocked');

        $this->assertDatabaseHas('activities', ['id' => $this->activity->id, 'status' => 'blocked']);
    }

    public function test_an_unrelated_org_member_cannot_block_the_activity(): void
    {
        $outsider = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        Sanctum::actingAs($outsider, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/block",
            ['reason' => 'Peu importe']
        )->assertStatus(403);
    }

    public function test_blocking_requires_a_reason(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/block",
            []
        )->assertStatus(422);
    }

    public function test_blocking_notifies_the_se_manager_with_the_reason(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/block",
            ['reason' => 'Attente de pièces détachées']
        )->assertStatus(200);

        $notification = Notification::where('user_id', $this->seManager->id)
            ->where('type', 'activity_update')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('bloquée', $notification->body);
        $this->assertStringContainsString('Attente de pièces détachées', $notification->body);
    }

    public function test_blocking_does_not_fire_the_completion_notification(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/block",
            ['reason' => 'Bloqué']
        )->assertStatus(200);

        $this->assertSame(
            0,
            Notification::where('user_id', $this->seManager->id)->where('type', 'activity_completed')->count()
        );
    }

    public function test_the_assignee_can_unblock_their_activity(): void
    {
        $this->activity->update(['status' => 'blocked']);

        Sanctum::actingAs($this->assignee, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/unblock")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress');
    }

    public function test_unblocking_an_activity_that_is_not_blocked_fails(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/unblock")
            ->assertStatus(422);
    }

    /**
     * The broader principle: EVERY status transition (not only completion,
     * not only blocking) should reach the responsable S&E — a manager
     * changing status via the general edit form must trigger it too.
     */
    public function test_any_status_change_via_the_edit_form_notifies_the_se_manager(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);
        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}",
            ['status' => 'cancelled']
        )->assertStatus(200);

        $notification = Notification::where('user_id', $this->seManager->id)
            ->where('type', 'activity_update')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('annulée', $notification->body);
    }
}
