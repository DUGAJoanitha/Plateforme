<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Priorité 3 of the activity-tracking additions: a manual "Relancer" action
 * for an overdue assignee, distinct from the daily automated scan
 * (ScanOverdueActivities, type 'overdue') — this one fires type
 * 'overdue_manual', operator-initiated, and is cooldown-limited to prevent
 * repeated-click spam (4h per activity/recipient pair).
 */
class ActivityReminderTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $agent;
    private Activity $overdueActivity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->overdueActivity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->subDays(3),
        ]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_coordinator_can_remind_an_overdue_assignee(): void
    {
        $coordinator = $this->loginAs('coordinator');

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")
            ->assertStatus(200);

        $notification = Notification::where('user_id', $this->agent->id)->where('type', 'overdue_manual')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/projects/{$this->project->id}", $notification->link);
        $this->assertStringContainsString($coordinator->name, $notification->body);
    }

    public function test_se_manager_and_super_admin_can_also_remind(): void
    {
        foreach (['se_manager', 'super_admin'] as $role) {
            $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
            $activity = Activity::factory()->create([
                'project_id' => $this->project->id,
                'responsible_id' => $agent->id,
                'status' => 'in_progress',
                'end_date' => now()->subDay(),
            ]);

            $this->loginAs($role);
            $this->postJson("/api/v1/activities/{$activity->id}/remind/{$agent->id}")->assertStatus(200);
        }
    }

    public function test_field_agent_accountant_and_partner_cannot_remind(): void
    {
        foreach (['field_agent', 'accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")
                ->assertStatus(403);
        }
    }

    public function test_cannot_remind_for_an_activity_that_is_not_overdue(): void
    {
        $this->loginAs('coordinator');
        $onTrack = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->addWeek(),
        ]);

        $this->postJson("/api/v1/activities/{$onTrack->id}/remind/{$this->agent->id}")->assertStatus(422);
    }

    public function test_cannot_remind_a_user_not_assigned_to_the_activity(): void
    {
        $this->loginAs('coordinator');
        $outsider = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$outsider->id}")->assertStatus(422);
    }

    public function test_can_remind_a_pivot_assignee_not_just_the_responsible_user(): void
    {
        $this->loginAs('coordinator');
        $pivotAssignee = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->overdueActivity->assignees()->attach($pivotAssignee->id);

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$pivotAssignee->id}")
            ->assertStatus(200);
    }

    // ── cooldown ─────────────────────────────────────────────────────────

    public function test_cooldown_blocks_a_second_reminder_within_4_hours(): void
    {
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")
            ->assertStatus(200);

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")
            ->assertStatus(429);

        $this->assertSame(1, Notification::where('user_id', $this->agent->id)->where('type', 'overdue_manual')->count());
    }

    public function test_cooldown_expires_after_4_hours(): void
    {
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")
            ->assertStatus(200);

        Carbon::setTestNow(now()->addHours(4)->addMinute());

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")
            ->assertStatus(200);

        $this->assertSame(2, Notification::where('user_id', $this->agent->id)->where('type', 'overdue_manual')->count());

        Carbon::setTestNow();
    }

    public function test_cooldown_is_scoped_per_activity_and_does_not_block_reminders_on_a_different_activity(): void
    {
        $this->loginAs('coordinator');
        $otherActivity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->subDay(),
        ]);

        $this->postJson("/api/v1/activities/{$this->overdueActivity->id}/remind/{$this->agent->id}")->assertStatus(200);
        $this->postJson("/api/v1/activities/{$otherActivity->id}/remind/{$this->agent->id}")->assertStatus(200);

        $this->assertSame(2, Notification::where('user_id', $this->agent->id)->where('type', 'overdue_manual')->count());
    }
}
