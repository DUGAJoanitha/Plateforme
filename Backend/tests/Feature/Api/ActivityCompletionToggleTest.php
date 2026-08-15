<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Goal;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Partie C of the project-lifecycle consolidation: the quick ○/✓ toggle next
 * to an activity's progress bar. Same authorization as updateProgress()
 * (manager OR the assigned user) — never update()'s manager-only gate.
 */
class ActivityCompletionToggleTest extends TestCase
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

    public function test_toggle_completion_is_rejected_from_pending(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'pending',
            'progress' => 0,
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(422);

        $this->assertDatabaseHas('activities', ['id' => $activity->id, 'status' => 'pending']);
    }

    public function test_marking_an_activity_complete_sets_progress_to_100(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
            'progress' => 40,
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.progress', 100);

        $this->assertDatabaseHas('activities', [
            'id' => $activity->id,
            'status' => 'completed',
            'progress' => 100,
            'progress_before_completion' => 40,
        ]);
    }

    public function test_toggling_back_restores_the_last_manual_progress_value(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
            'progress' => 65,
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.progress', 100);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.progress', 65);

        $this->assertDatabaseHas('activities', [
            'id' => $activity->id,
            'status' => 'in_progress',
            'progress' => 65,
            'progress_before_completion' => null,
        ]);
    }

    public function test_manager_can_toggle_even_when_not_assigned(): void
    {
        $this->loginAs('coordinator');
        // Explicit status: the factory's default is random across all
        // statuses including 'pending', which a plain toggle can no longer
        // complete directly (see abortIfCompletingFromPending) — this test
        // is about WHO can toggle, not about that transition rule.
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'progress' => 10]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200);
    }

    public function test_responsible_user_can_toggle_their_own_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $agent->id,
            'status' => 'in_progress',
            'progress' => 20,
        ]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');
    }

    public function test_assignee_via_pivot_can_toggle(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        // Explicit status — same reasoning as test_manager_can_toggle_even_when_not_assigned above.
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'progress' => 20]);
        $activity->assignees()->attach($agent->id);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200);
    }

    public function test_unassigned_field_agent_cannot_toggle(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 20]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(403);
    }

    public function test_accountant_and_partner_cannot_toggle(): void
    {
        foreach (['accountant', 'partner'] as $role) {
            $activity = Activity::factory()->create(['project_id' => $this->project->id, 'progress' => 10]);
            $this->loginAs($role);

            $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
                ->assertStatus(403);
        }
    }

    // ── timeline data (Goals index feeds the frontend timeline) ─────────────

    public function test_goals_index_exposes_title_deadline_and_progress_for_the_timeline(): void
    {
        $user = $this->loginAs('coordinator');
        $goal = Goal::factory()->create([
            'project_id' => $this->project->id,
            'title' => 'Réduire la malnutrition infantile',
            'due_date' => now()->addMonth()->toDateString(),
        ]);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed']);
        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/activities", [
            'activity_ids' => [$activity->id],
        ]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertSame('Réduire la malnutrition infantile', $goalData['title']);
        $this->assertNotNull($goalData['due_date']);
        $this->assertEquals(100.0, $goalData['progress_percent']);
    }
}
