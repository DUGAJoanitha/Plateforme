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
 * "Mon travail" now lets an assignee update their own activity's progress/
 * status directly (TaskGroup.vue), without opening the project page — same
 * PUT endpoints projects/[id].vue already uses, so no divergence. This
 * covers: (a) MyWorkController::tasks() exposing project_id/progress so the
 * frontend can build those calls, (b) the SE-manager completion alert this
 * triggers, scoped to completion only and to se_manager only.
 */
class MyWorkTaskUpdateTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $fieldAgent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->fieldAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
    }

    public function test_my_work_tasks_exposes_project_id_and_progress_for_activities(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->fieldAgent->id,
            'status' => 'in_progress',
            'progress' => 40,
            'end_date' => now()->addDays(3),
        ]);

        Sanctum::actingAs($this->fieldAgent, ['*']);

        $response = $this->getJson('/api/v1/my-work/tasks')->assertStatus(200);
        $item = collect($response->json('data.upcoming'))->first();

        $this->assertSame($this->project->id, $item['project_id']);
        $this->assertSame(40, $item['progress']);
    }

    public function test_assignee_can_update_progress_directly_from_my_work_endpoints(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->fieldAgent->id,
            'status' => 'in_progress',
            'progress' => 20,
        ]);

        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", ['progress' => 75])
            ->assertStatus(200)
            ->assertJsonPath('data.progress', 75);

        $this->assertDatabaseHas('activities', ['id' => $activity->id, 'progress' => 75]);
    }

    /**
     * Recording real progress on a still-"pending" activity is itself proof
     * the work has started — the same "en cours"/0% contradiction as
     * setStatus(), just entered through the progress field instead.
     */
    public function test_recording_progress_on_a_pending_activity_moves_it_to_in_progress(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->fieldAgent->id,
            'status' => 'pending',
            'progress' => 0,
        ]);

        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/progress", ['progress' => 15])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.progress', 15);
    }

    public function test_completing_an_activity_notifies_se_managers_of_the_organisation(): void
    {
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->fieldAgent->id,
            'status' => 'in_progress',
        ]);

        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $seManager->id,
            'type' => 'activity_completed',
        ]);
    }

    public function test_completion_notification_is_not_sent_to_other_roles(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->fieldAgent->id,
            'status' => 'in_progress',
        ]);

        Sanctum::actingAs($this->fieldAgent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $coordinator->id, 'type' => 'activity_completed']);
        $this->assertDatabaseMissing('notifications', ['user_id' => $accountant->id, 'type' => 'activity_completed']);
    }

    public function test_non_completion_status_change_does_not_trigger_the_completion_notification(): void
    {
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", ['status' => 'blocked'])
            ->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $seManager->id, 'type' => 'activity_completed']);
    }

    public function test_completing_twice_in_a_row_only_notifies_once(): void
    {
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->fieldAgent->id,
            'status' => 'in_progress',
        ]);

        Sanctum::actingAs($this->fieldAgent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);
        // Second call flips it back to in_progress (toggle), not another completion.
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);

        $this->assertSame(
            1,
            Notification::where('user_id', $seManager->id)->where('type', 'activity_completed')->count()
        );
    }
}
