<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Goal;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InboxNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected Organisation $org;
    protected User $coordinator;
    protected User $agent;
    protected Project $project;
    protected Goal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->coordinator = User::factory()->create(['role' => 'coordinator', 'org_id' => $this->org->id, 'name' => 'Awa Coordinatrice']);
        $this->agent = User::factory()->create(['role' => 'field_agent', 'org_id' => $this->org->id, 'name' => 'Koffi Agent']);
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        // Partie B: responsible_id/assignees are now scoped to the project
        // team, not every org member — the agent must be on the team to be
        // assignable in these tests.
        $this->project->members()->attach($this->agent->id);
        $this->goal = Goal::factory()->create(['project_id' => $this->project->id]);
    }

    public function test_assigning_activity_on_create_notifies_responsible_user(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Distribution des kits',
            'goal_id' => $this->goal->id,
            'responsible_id' => $this->agent->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
        ])->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'assigned',
        ]);
    }

    public function test_reassigning_activity_notifies_new_responsible_user(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => null]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
            'responsible_id' => $this->agent->id,
        ])->assertStatus(200);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'assigned',
        ]);
    }

    public function test_mentioning_a_user_in_a_project_comment_notifies_them(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/comments", [
            'content' => "Merci @Koffi de vérifier le stock avant vendredi.",
        ])->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'mentioned',
        ]);
    }

    public function test_commenting_notifies_prior_thread_participants_as_shared(): void
    {
        // Agent posts first — becomes a "prior participant" of the thread.
        Sanctum::actingAs($this->agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Première mise à jour.']);

        // Coordinator replies — agent should get a "shared" notification (no mention).
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Merci pour le retour.']);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'shared',
        ]);
    }

    public function test_scan_overdue_command_notifies_responsible_users_once_per_day(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->subDays(2),
        ]);

        // Assignee + the org's coordinator (see the dedicated manager-notification
        // test below for the full breakdown).
        Artisan::call('notifications:scan-overdue');
        $this->assertDatabaseCount('notifications', 2);

        // Running it again the same day should not duplicate either notification.
        Artisan::call('notifications:scan-overdue');
        $this->assertDatabaseCount('notifications', 2);
    }

    /**
     * The assignee alone knowing they're late isn't enough — the
     * coordinator/responsable S&E must be told too, so they can actually
     * relancer (follow up with) whoever is supposed to do the work.
     */
    public function test_scan_overdue_also_notifies_the_projects_coordinator_and_se_manager(): void
    {
        $seManager = User::factory()->create(['role' => 'se_manager', 'org_id' => $this->org->id]);
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Distribution des kits',
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->subDays(2),
        ]);

        Artisan::call('notifications:scan-overdue');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->agent->id, 'type' => 'overdue']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->coordinator->id, 'type' => 'overdue']);
        $this->assertDatabaseHas('notifications', ['user_id' => $seManager->id, 'type' => 'overdue']);
        $this->assertDatabaseCount('notifications', 3);

        // Same daily dedup as the assignee notification.
        Artisan::call('notifications:scan-overdue');
        $this->assertDatabaseCount('notifications', 3);
    }

    public function test_scan_overdue_ignores_completed_activities(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'completed',
            'end_date' => now()->subDays(2),
        ]);

        Artisan::call('notifications:scan-overdue');

        $this->assertDatabaseMissing('notifications', ['type' => 'overdue']);
    }

    public function test_send_reminders_notifies_users_with_upcoming_deadlines(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->addDay(),
        ]);

        Artisan::call('notifications:send-reminders');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'reminder',
        ]);
    }

    /**
     * Cahier des charges: "3 jours avant, notification automatique envoyée."
     * Previously hard-coded to 2 days in SendActivityReminders — now reads
     * config('activities.reminder_days_before_deadline'), 3 by default.
     */
    public function test_send_reminders_covers_the_full_3_day_window_by_default(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->addDays(3),
        ]);

        Artisan::call('notifications:send-reminders');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'reminder',
        ]);
    }

    public function test_send_reminders_respects_a_configured_window(): void
    {
        config(['activities.reminder_days_before_deadline' => 5]);

        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->addDays(5),
        ]);

        Artisan::call('notifications:send-reminders');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'reminder',
        ]);
    }

    public function test_send_reminders_ignores_deadlines_beyond_the_window(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'in_progress',
            'end_date' => now()->addDays(10),
        ]);

        Artisan::call('notifications:send-reminders');

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->agent->id,
            'type' => 'reminder',
        ]);
    }

    /**
     * Priorité 2 of the Inbox consolidation: "activity_update" existed only
     * as a dead enum value — now fires (Activity::booted()'s updated hook)
     * for a status change or a significant (≥20pt) progress jump that isn't
     * itself a reassignment (that case is notifyAssignment()'s job).
     */
    public function test_status_change_notifies_existing_assignees_as_activity_update(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
            'status' => 'blocked',
        ])->assertStatus(200);

        $notification = Notification::where('user_id', $this->agent->id)->where('type', 'activity_update')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/projects/{$this->project->id}", $notification->link);
    }

    public function test_small_progress_tick_does_not_trigger_activity_update(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            // Explicit 'in_progress': the factory's default is random and a
            // 'pending' starting point would make this update ALSO flip the
            // status (see ActivityController::updateProgress() — a nonzero
            // tick off 'pending' auto-advances it, by design), which is a
            // real status change and legitimately does notify. Pinning the
            // status isolates what this test actually checks: a small delta
            // alone, with no status transition involved, stays silent.
            'status' => 'in_progress',
            'progress' => 10,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 25,
        ])->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $this->agent->id, 'type' => 'activity_update']);
    }

    public function test_significant_progress_jump_triggers_activity_update(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'progress' => 10,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 40,
        ])->assertStatus(200);

        $this->assertDatabaseHas('notifications', ['user_id' => $this->agent->id, 'type' => 'activity_update']);
    }

    public function test_activity_update_does_not_self_notify_the_author_of_the_change(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->agent->id,
            'progress' => 10,
        ]);

        Sanctum::actingAs($this->agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", [
            'progress' => 60,
        ])->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $this->agent->id, 'type' => 'activity_update']);
    }

    public function test_activity_update_reaches_pivot_assignees_too(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'pending',
        ]);
        $activity->assignees()->attach($this->agent->id);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
            'status' => 'in_progress',
        ])->assertStatus(200);

        $this->assertDatabaseHas('notifications', ['user_id' => $this->agent->id, 'type' => 'activity_update']);
    }

    public function test_notification_includes_link_for_inbox_navigation(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Suivi terrain',
            'goal_id' => $this->goal->id,
            'responsible_id' => $this->agent->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
        ]);

        $notification = Notification::where('user_id', $this->agent->id)->first();
        $this->assertNotNull($notification->link);
    }
}
