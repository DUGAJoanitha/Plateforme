<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Goal;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GoalTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $org->id]);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_can_create_and_list_goals(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Réduire la malnutrition infantile',
            'description' => 'Objectif stratégique du programme',
            'due_date' => now()->addMonth()->toDateString(),
        ])->assertStatus(201)->assertJsonPath('data.title', 'Réduire la malnutrition infantile');

        $this->getJson("/api/v1/projects/{$this->project->id}/goals")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_progress_is_zero_with_no_linked_activities(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");

        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);
        $this->assertEquals(0, $goalData['progress_percent']);
        $this->assertSame('not_started', $goalData['computed_status']);
    }

    public function test_progress_is_computed_from_linked_activities(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $completed = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed']);
        $pending = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/activities", [
            'activity_ids' => [$completed->id, $pending->id],
        ])->assertStatus(200);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertEquals(50.0, $goalData['progress_percent']);
        $this->assertSame('in_progress', $goalData['computed_status']);

        // Priority 2 of the project-page correction needs progress/dates on
        // each linked activity, not just id/name/status.
        $linkedActivity = collect($goalData['activities'])->firstWhere('id', $completed->id);
        $this->assertArrayHasKey('progress', $linkedActivity);
        $this->assertArrayHasKey('start_date', $linkedActivity);
        $this->assertArrayHasKey('end_date', $linkedActivity);
    }

    public function test_goal_is_achieved_when_all_linked_activities_are_completed(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $completed = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed']);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/activities", [
            'activity_ids' => [$completed->id],
        ]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertEquals(100.0, $goalData['progress_percent']);
        $this->assertSame('achieved', $goalData['computed_status']);
    }

    public function test_goal_is_late_when_overdue_and_incomplete(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id, 'due_date' => now()->subDay()->toDateString()]);
        $pending = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/activities", [
            'activity_ids' => [$pending->id],
        ]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertSame('late', $goalData['computed_status']);
    }

    public function test_progress_is_computed_from_linked_kpis_only(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        // 60/100 = 60% performance
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 60]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/kpis", [
            'kpi_ids' => [$kpi->id],
        ])->assertStatus(200);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertEquals(60.0, $goalData['progress_percent']);
        $this->assertSame('in_progress', $goalData['computed_status']);
    }

    public function test_kpi_progress_is_clamped_at_100_per_indicator_when_overachieved(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        // 150/100 = 150% performance, must be clamped to 100 before averaging
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 150]);

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/kpis", ['kpi_ids' => [$kpi->id]]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertEquals(100.0, $goalData['progress_percent']);
        $this->assertSame('achieved', $goalData['computed_status']);
    }

    public function test_progress_blends_activities_and_kpis_as_a_simple_average(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        // Activities: 1/2 completed = 50%
        $completed = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed']);
        $pending = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);
        // KPI: 30/100 = 30%
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 30]);

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/activities", [
            'activity_ids' => [$completed->id, $pending->id],
        ]);
        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/kpis", ['kpi_ids' => [$kpi->id]]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        // (50 + 30) / 2 = 40
        $this->assertEquals(40.0, $goalData['progress_percent']);
    }

    public function test_goal_response_includes_linked_kpis(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'name' => 'Puits construits']);

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/kpis", ['kpi_ids' => [$kpi->id]]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);

        $this->assertCount(1, $goalData['kpis']);
        $this->assertSame('Puits construits', $goalData['kpis'][0]['name']);
    }

    /**
     * A Goal no longer auto-generates a tracking KPI on creation (reverted —
     * it produced permanently-unused "0%" KPIs whenever nobody recorded a
     * measurement). Manual KPI creation + syncKpis() is the only way to
     * attach one now.
     */
    public function test_creating_a_goal_does_not_auto_generate_a_kpi(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Réduire la malnutrition infantile',
        ]);

        $response->assertStatus(201)->assertJsonCount(0, 'data.kpis');
        $this->assertDatabaseCount('kpis', 0);
    }

    public function test_rejects_a_due_date_already_in_the_past(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Objectif rétroactif',
            'due_date' => now()->subDay()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_can_create_goal_group_and_attach_goal(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $group = $this->postJson("/api/v1/projects/{$this->project->id}/goal-groups", ['name' => 'Trimestre 1'])
            ->assertStatus(201)
            ->json('data');

        $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Objectif du trimestre',
            'goal_group_id' => $group['id'],
        ])->assertStatus(201)->assertJsonPath('data.goal_group_id', $group['id']);
    }

    public function test_cannot_manage_goals_on_another_organisations_project(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$otherProject->id}/goals", ['title' => 'Intrusion'])
            ->assertStatus(403);
    }

    public function test_can_update_and_delete_goal(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}", ['title' => 'Titre modifié'])
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'Titre modifié');

        $this->deleteJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}")->assertStatus(200);
        $this->assertDatabaseMissing('goals', ['id' => $goal->id]);
    }

    /**
     * Cahier des charges hierarchy: Programme → Projet → Objectif →
     * Activité — goal_id is mandatory on Activity, so a Goal can't be
     * deleted out from under activities that structurally need one.
     */
    public function test_cannot_delete_a_goal_that_still_has_activities(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}")->assertStatus(422);
        $this->assertDatabaseHas('goals', ['id' => $goal->id]);
    }

    public function test_can_delete_a_goal_once_its_activities_are_moved_elsewhere(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $otherGoal = Goal::factory()->create(['project_id' => $this->project->id]);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$otherGoal->id}/activities", [
            'activity_ids' => [$activity->id],
        ])->assertStatus(200);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}")->assertStatus(200);
        $this->assertDatabaseHas('activities', ['id' => $activity->id, 'goal_id' => $otherGoal->id]);
    }

    /**
     * syncActivities() reassigns/moves an activity that was linked to a
     * DIFFERENT goal — goal_id being mandatory means this is a move, not an
     * additional many-to-many link.
     */
    public function test_sync_activities_moves_an_activity_from_its_previous_goal(): void
    {
        $originGoal = Goal::factory()->create(['project_id' => $this->project->id]);
        $destinationGoal = Goal::factory()->create(['project_id' => $this->project->id]);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $originGoal->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$destinationGoal->id}/activities", [
            'activity_ids' => [$activity->id],
        ])->assertStatus(200);

        $this->assertDatabaseHas('activities', ['id' => $activity->id, 'goal_id' => $destinationGoal->id]);
    }

    /**
     * An activity omitted from the list keeps its current goal — syncActivities()
     * only ever assigns/moves the ids it's given, never detaches anyone else.
     */
    public function test_sync_activities_never_touches_activities_not_in_the_list(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $otherGoal = Goal::factory()->create(['project_id' => $this->project->id]);
        $untouched = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $otherGoal->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}/activities", [
            'activity_ids' => [],
        ])->assertStatus(200);

        $this->assertDatabaseHas('activities', ['id' => $untouched->id, 'goal_id' => $otherGoal->id]);
    }

    /**
     * Plan (fiche projet/finance avancée) §E — chaîne de résultats à 3
     * niveaux : global (Impact) → specific (Outcome) → result (Résultat
     * Attendu). Omis, un nouvel objectif reste 'result' (comportement
     * historique préservé).
     */
    public function test_a_new_goal_defaults_to_result_level(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Point d\'eau réhabilité',
        ]);

        $response->assertStatus(201)->assertJsonPath('data.level', 'result');
    }

    public function test_can_build_a_three_tier_results_chain(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $impact = $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Réduire la pauvreté hydrique',
            'level' => 'global',
        ])->assertStatus(201)->json('data');

        $outcome = $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => 'Accès à l\'eau potable amélioré',
            'level' => 'specific',
            'parent_goal_id' => $impact['id'],
        ])->assertStatus(201)->json('data');

        $result = $this->postJson("/api/v1/projects/{$this->project->id}/goals", [
            'title' => '5 points d\'eau réhabilités',
            'level' => 'result',
            'parent_goal_id' => $outcome['id'],
        ])->assertStatus(201)->json('data');

        $this->assertSame($outcome['id'], $result['parent_goal_id']);
        $this->assertSame($impact['id'], $outcome['parent_goal_id']);
    }

    /**
     * A goal already carrying activities can't be moved off the 'result'
     * level — those activities structurally require a Résultat Attendu
     * parent.
     */
    public function test_cannot_move_a_goal_with_activities_away_from_result_level(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/goals/{$goal->id}", [
            'level' => 'global',
        ])->assertStatus(422);
    }
}
