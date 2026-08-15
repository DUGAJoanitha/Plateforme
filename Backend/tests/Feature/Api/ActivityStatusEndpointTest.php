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
 * PUT /activities/{activity}/status — explicit status picker for "Mon
 * travail" (TaskGroup.vue), same authorization as updateProgress()/
 * toggleCompletion() (manager, or whoever is actually assigned).
 */
class ActivityStatusEndpointTest extends TestCase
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

    public function test_assignee_can_set_status_to_in_progress(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'pending']);
        $activity->assignees()->attach($agent->id);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'in_progress'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress');
    }

    public function test_setting_status_to_completed_forces_progress_to_100_and_saves_prior_value(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'progress' => 45]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'completed'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.progress', 100);

        $this->assertDatabaseHas('activities', [
            'id' => $activity->id,
            'progress_before_completion' => 45,
        ]);
    }

    public function test_leaving_completed_restores_prior_progress(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'completed',
            'progress' => 100,
            'progress_before_completion' => 70,
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'in_progress'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.progress', 70);
    }

    public function test_cannot_set_an_out_of_range_status(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'cancelled'])
            ->assertStatus(422);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'awaiting_validation'])
            ->assertStatus(422);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'blocked'])
            ->assertStatus(422);
    }

    public function test_unassigned_field_agent_cannot_set_status(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'in_progress'])
            ->assertStatus(403);
    }

    public function test_cannot_set_status_while_awaiting_field_validation(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'awaiting_validation']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'completed'])
            ->assertStatus(422);
    }

    /**
     * A freshly assigned activity ("en attente") going straight to
     * "terminée" in one step skips the "en cours" that would normally show
     * the work actually happened — the intermediate step is required.
     */
    public function test_cannot_jump_directly_from_pending_to_completed(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'pending', 'progress' => 0]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'completed'])
            ->assertStatus(422);

        $this->assertDatabaseHas('activities', ['id' => $activity->id, 'status' => 'pending', 'progress' => 0]);
    }

    /**
     * "En cours" displayed next to 0% reads as a contradiction — moving into
     * in_progress nudges a still-zero progress off zero automatically.
     */
    public function test_setting_status_to_in_progress_bumps_zero_progress_into_a_plausible_range(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'pending', 'progress' => 0]);

        $response = $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'in_progress'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress');

        $progress = $response->json('data.progress');
        $this->assertGreaterThanOrEqual(15, $progress);
        $this->assertLessThanOrEqual(45, $progress);
    }

    public function test_setting_status_to_in_progress_does_not_override_existing_progress(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'pending', 'progress' => 30]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/status", ['status' => 'in_progress'])
            ->assertStatus(200)
            ->assertJsonPath('data.progress', 30);
    }
}
