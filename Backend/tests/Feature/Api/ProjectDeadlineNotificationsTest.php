<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Project-level counterpart to the activity reminder/overdue tests in
 * InboxNotificationsTest — SendActivityReminders/ScanOverdueActivities only
 * ever look at Activity.end_date, nothing previously scanned Project.end_date
 * itself (see App\Console\Commands\SendProjectDeadlineReminders and
 * ScanOverdueProjects).
 */
class ProjectDeadlineNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected Organisation $org;
    protected User $coordinator;
    protected User $seManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->coordinator = User::factory()->create(['role' => 'coordinator', 'org_id' => $this->org->id]);
        $this->seManager = User::factory()->create(['role' => 'se_manager', 'org_id' => $this->org->id]);
    }

    public function test_scan_overdue_projects_notifies_coordinator_and_se_manager_once_per_day(): void
    {
        Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'end_date' => now()->subDays(3),
        ]);

        Artisan::call('notifications:scan-overdue-projects');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->coordinator->id, 'type' => 'overdue']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->seManager->id, 'type' => 'overdue']);
        $this->assertDatabaseCount('notifications', 2);

        // Running it again the same day must not duplicate either notification.
        Artisan::call('notifications:scan-overdue-projects');
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_scan_overdue_projects_ignores_completed_and_cancelled_projects(): void
    {
        Project::factory()->create(['org_id' => $this->org->id, 'status' => 'completed', 'end_date' => now()->subDays(3)]);
        Project::factory()->create(['org_id' => $this->org->id, 'status' => 'cancelled', 'end_date' => now()->subDays(3)]);

        Artisan::call('notifications:scan-overdue-projects');

        $this->assertDatabaseMissing('notifications', ['type' => 'overdue']);
    }

    public function test_scan_overdue_projects_ignores_projects_not_yet_due(): void
    {
        Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active', 'end_date' => now()->addWeek()]);

        Artisan::call('notifications:scan-overdue-projects');

        $this->assertDatabaseMissing('notifications', ['type' => 'overdue']);
    }

    public function test_send_project_reminders_notifies_within_the_default_14_day_window(): void
    {
        Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'end_date' => now()->addDays(10),
        ]);

        Artisan::call('notifications:send-project-reminders');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->coordinator->id, 'type' => 'reminder']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->seManager->id, 'type' => 'reminder']);
    }

    public function test_send_project_reminders_respects_a_configured_window(): void
    {
        config(['projects.reminder_days_before_deadline' => 5]);

        Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'end_date' => now()->addDays(5),
        ]);

        Artisan::call('notifications:send-project-reminders');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->coordinator->id, 'type' => 'reminder']);
    }

    public function test_send_project_reminders_ignores_deadlines_beyond_the_window(): void
    {
        Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'end_date' => now()->addDays(30),
        ]);

        Artisan::call('notifications:send-project-reminders');

        $this->assertDatabaseMissing('notifications', ['type' => 'reminder']);
    }

    public function test_send_project_reminders_does_not_duplicate_same_day(): void
    {
        Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'end_date' => now()->addDays(7),
        ]);

        Artisan::call('notifications:send-project-reminders');
        $countAfterFirst = \App\Models\Notification::count();

        Artisan::call('notifications:send-project-reminders');
        $this->assertSame($countAfterFirst, \App\Models\Notification::count());
    }

    public function test_notification_link_points_to_the_project_page(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'end_date' => now()->subDay(),
        ]);

        Artisan::call('notifications:scan-overdue-projects');

        $notification = \App\Models\Notification::where('user_id', $this->coordinator->id)->first();
        $this->assertSame("/projects/{$project->id}", $notification->link);
    }
}
