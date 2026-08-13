<?php

namespace Tests\Feature\Api;

use App\Models\Goal;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A new activity always starts 'pending' — it isn't the coordinator's call
 * to pre-judge where the work stands before it has even begun. Status only
 * evolves afterwards, driven by whoever is actually assigned (updateProgress
 * /toggleCompletion/block), never through store().
 */
class ActivityCreateStatusTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private User $coordinator;
    private Goal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $this->goal = Goal::factory()->create(['project_id' => $this->project->id]);
    }

    public function test_activity_defaults_to_pending_when_no_status_given(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $this->goal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        $response->assertStatus(201)->assertJsonPath('data.status', 'pending');
    }

    public function test_a_status_sent_at_creation_is_silently_ignored(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $this->goal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'status' => 'completed',
        ]);

        $response->assertStatus(201)->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('activities', ['name' => 'Formation initiale', 'status' => 'pending', 'progress' => 0]);
    }

    public function test_rejects_a_start_date_already_in_the_past(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $this->goal->id,
            'start_date' => now()->subDays(3)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(422);
    }

    public function test_accepts_a_start_date_of_today(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $this->goal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(201);
    }

    public function test_rejects_creation_without_a_goal_id(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('goal_id');
    }

    public function test_rejects_a_goal_id_from_another_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->project->org_id]);
        $otherGoal = Goal::factory()->create(['project_id' => $otherProject->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $otherGoal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('goal_id');
    }

    /**
     * Plan (fiche projet/finance avancée) §E — an activity may only attach
     * to a "Résultat Attendu" (level='result') objectif. A goal explicitly
     * raised to 'global'/'specific' (the two upper tiers of the results
     * chain) can no longer receive new activities.
     */
    public function test_rejects_a_goal_that_is_not_the_result_level(): void
    {
        $strategicGoal = Goal::factory()->create(['project_id' => $this->project->id, 'level' => 'global']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $strategicGoal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(422);
    }

    public function test_a_factory_default_goal_is_result_level_and_accepts_activities(): void
    {
        // create() doesn't refresh in-memory attributes left to a DB-only
        // default, so read the level back from the database directly.
        $this->assertDatabaseHas('goals', ['id' => $this->goal->id, 'level' => 'result']);
    }

    /**
     * Plan §F — champs d'assignation à la création : budget prévu, KPI lié
     * et collaborateurs (assignee_ids), tous optionnels et acceptés dès
     * store(), sans étape de modification séparée après coup.
     */
    public function test_accepts_budget_line_kpi_and_assignees_at_creation(): void
    {
        $budgetLine = \App\Models\BudgetLine::factory()->create(['project_id' => $this->project->id]);
        $kpi = \App\Models\KPI::factory()->create(['project_id' => $this->project->id]);
        $collaborator = User::factory()->create(['org_id' => $this->project->org_id]);
        $this->project->members()->attach($collaborator->id);

        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Distribution de kits',
            'goal_id' => $this->goal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'budget_line_id' => $budgetLine->id,
            'kpi_id' => $kpi->id,
            'assignee_ids' => [$collaborator->id],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.budget_line_id', $budgetLine->id)
            ->assertJsonPath('data.kpi_id', $kpi->id);

        $activityId = $response->json('data.id');
        $this->assertDatabaseHas('activity_user', ['activity_id' => $activityId, 'user_id' => $collaborator->id]);
    }

    public function test_rejects_a_budget_line_from_another_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->project->org_id]);
        $otherBudgetLine = \App\Models\BudgetLine::factory()->create(['project_id' => $otherProject->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities", [
            'name' => 'Formation initiale',
            'goal_id' => $this->goal->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'budget_line_id' => $otherBudgetLine->id,
        ])->assertStatus(422)->assertJsonValidationErrors('budget_line_id');
    }
}
