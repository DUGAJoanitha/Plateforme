<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanStaleActivitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifies_responsible_and_assignees_of_a_stale_activity(): void
    {
        $org = Organisation::factory()->create();
        $project = Project::factory()->create(['org_id' => $org->id]);
        $responsible = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);
        $assignee = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);

        $activity = Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
            'responsible_id' => $responsible->id,
        ]);
        $activity->assignees()->attach($assignee->id);
        \DB::table('activities')->where('id', $activity->id)->update(['updated_at' => now()->subDays(20)]);

        $this->artisan('notifications:scan-stale')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', ['user_id' => $responsible->id, 'type' => 'stale_activity']);
        $this->assertDatabaseHas('notifications', ['user_id' => $assignee->id, 'type' => 'stale_activity']);
    }

    public function test_does_not_notify_for_a_recently_updated_activity(): void
    {
        $org = Organisation::factory()->create();
        $project = Project::factory()->create(['org_id' => $org->id]);
        $responsible = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);

        Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
            'responsible_id' => $responsible->id,
        ]); // updated_at defaults to "now" — not stale.

        $this->artisan('notifications:scan-stale')->assertExitCode(0);

        $this->assertDatabaseMissing('notifications', ['user_id' => $responsible->id, 'type' => 'stale_activity']);
    }

    public function test_does_not_renotify_within_the_same_week(): void
    {
        $org = Organisation::factory()->create();
        $project = Project::factory()->create(['org_id' => $org->id]);
        $responsible = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);

        $activity = Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
            'responsible_id' => $responsible->id,
        ]);
        \DB::table('activities')->where('id', $activity->id)->update(['updated_at' => now()->subDays(20)]);

        $this->artisan('notifications:scan-stale');
        $this->artisan('notifications:scan-stale');

        $this->assertSame(
            1,
            Notification::where('user_id', $responsible->id)->where('type', 'stale_activity')->count()
        );
    }
}
