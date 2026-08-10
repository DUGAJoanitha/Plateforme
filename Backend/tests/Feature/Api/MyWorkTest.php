<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MyWorkTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['org_id' => $org->id]);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_tasks_groups_overdue_today_and_upcoming(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->user->id,
            'status' => 'in_progress',
            'end_date' => now()->subDays(3),
        ]);
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->user->id,
            'status' => 'in_progress',
            'end_date' => now(),
        ]);
        $this->user->personalTasks()->create([
            'title' => 'Tâche future',
            'due_date' => now()->addDays(5)->toDateString(),
        ]);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/my-work/tasks');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data.overdue')
            ->assertJsonCount(1, 'data.today')
            ->assertJsonCount(1, 'data.upcoming')
            ->assertJsonPath('summary.overdue_count', 1)
            ->assertJsonPath('summary.today_count', 1);
    }

    public function test_tasks_excludes_completed_activities_and_other_users_activities(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->user->id,
            'status' => 'completed',
            'end_date' => now()->subDay(),
        ]);

        $otherUser = User::factory()->create(['org_id' => $this->project->org_id]);
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $otherUser->id,
            'status' => 'in_progress',
            'end_date' => now(),
        ]);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/my-work/tasks');

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('summary.today_count'));
        $this->assertSame(0, $response->json('summary.overdue_count'));
    }

    /**
     * Partie D of the project-lifecycle consolidation: the project page's
     * assignee picker (Objectifs & Activités tab) works exclusively through
     * the activity_user pivot, never responsible_id — "Mon travail" must
     * surface those too, not just the legacy single responsible_id.
     */
    public function test_tasks_includes_activities_assigned_via_the_pivot_not_just_responsible_id(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => null,
            'status' => 'in_progress',
            'end_date' => now(),
        ]);
        $activity->assignees()->attach($this->user->id);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/my-work/tasks');

        $response->assertStatus(200)
            ->assertJsonPath('summary.today_count', 1);
    }

    public function test_tasks_does_not_duplicate_when_user_is_both_responsible_and_assignee(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $this->user->id,
            'status' => 'in_progress',
            'end_date' => now(),
        ]);
        $activity->assignees()->attach($this->user->id);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson('/api/v1/my-work/tasks');

        $response->assertStatus(200)->assertJsonCount(1, 'data.today');
    }

    public function test_created_returns_only_my_personal_tasks(): void
    {
        $this->user->personalTasks()->create(['title' => 'Ma tâche']);
        $otherUser = User::factory()->create(['org_id' => $this->project->org_id]);
        $otherUser->personalTasks()->create(['title' => 'Pas ma tâche']);

        Sanctum::actingAs($this->user, ['*']);

        $this->getJson('/api/v1/my-work/created')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Ma tâche');
    }
}
