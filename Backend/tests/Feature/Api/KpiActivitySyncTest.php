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

/**
 * Third KPI type ('activity'), mirroring 'financial' exactly: value is
 * never typed by hand, kept in sync automatically with real activity data
 * (KPI::syncFromActivities(), triggered from Activity::booted()) — closes
 * the "generated from actions taken in the project" half of the gap; the
 * Finance half (KPI::syncFromBudget()) already existed and already worked.
 */
class KpiActivitySyncTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Goal $goal;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($this->coordinator, ['*']);
    }

    public function test_creating_an_activity_kpi_computes_target_and_current_from_the_goals_activities(): void
    {
        Activity::factory()->count(2)->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id, 'status' => 'pending']);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id, 'status' => 'completed']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'Activités terminées',
            'type' => 'activity',
            'goal_id' => $this->goal->id,
            'frequency' => 'monthly',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.target_value', 3)
            ->assertJsonPath('data.current_value', 1)
            ->assertJsonPath('data.unit', 'activités');
    }

    public function test_completing_an_activity_auto_updates_the_linked_kpi(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id, 'status' => 'pending']);
        $kpi = KPI::factory()->activityType()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id]);
        $kpi->syncFromActivities();
        $this->assertSame(0.0, $kpi->fresh()->current_value);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", ['status' => 'completed'])
            ->assertStatus(200);

        $kpi->refresh();
        $this->assertSame(1.0, $kpi->current_value);
        $this->assertSame(1.0, $kpi->target_value);
        $this->assertDatabaseHas('kpi_measures', ['kpi_id' => $kpi->id, 'source' => 'activity_sync', 'value' => 1]);
    }

    public function test_a_project_wide_activity_kpi_aggregates_every_goal(): void
    {
        $otherGoal = Goal::factory()->create(['project_id' => $this->project->id]);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id, 'status' => 'completed']);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $otherGoal->id, 'status' => 'completed']);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $otherGoal->id, 'status' => 'pending']);

        $kpi = KPI::factory()->activityType()->create(['project_id' => $this->project->id, 'goal_id' => null]);
        $kpi->syncFromActivities();

        $this->assertSame(3.0, $kpi->fresh()->target_value);
        $this->assertSame(2.0, $kpi->fresh()->current_value);
    }

    public function test_an_unrelated_projects_activity_never_affects_this_kpi(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $otherGoal = Goal::factory()->create(['project_id' => $otherProject->id]);

        $kpi = KPI::factory()->activityType()->create(['project_id' => $this->project->id, 'goal_id' => null]);
        $kpi->syncFromActivities();

        Activity::factory()->create(['project_id' => $otherProject->id, 'goal_id' => $otherGoal->id, 'status' => 'completed']);

        $this->assertSame(0.0, $kpi->fresh()->current_value);
    }

    public function test_manual_measure_entry_is_rejected_for_an_activity_kpi(): void
    {
        $kpi = KPI::factory()->activityType()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id]);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 10,
            'collected_at' => now()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_editing_an_activity_kpi_cannot_override_target_value_or_unit_by_hand(): void
    {
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id, 'status' => 'completed']);
        $kpi = KPI::factory()->activityType()->create(['project_id' => $this->project->id, 'goal_id' => $this->goal->id]);
        $kpi->syncFromActivities();

        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}", [
            'target_value' => 999,
            'unit' => 'FCFA',
        ])->assertStatus(200);

        $kpi->refresh();
        $this->assertNotEquals(999, $kpi->target_value);
        $this->assertSame('activités', $kpi->unit);
    }

    // ── End-to-end confirmation the Finance half already worked ────────────

    public function test_validating_an_expense_auto_updates_a_financial_kpi(): void
    {
        $budgetLine = \App\Models\BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000, 'spent' => 0]);
        $kpi = KPI::factory()->financial()->create(['project_id' => $this->project->id, 'budget_line_id' => $budgetLine->id]);
        $kpi->syncFromBudget();
        $this->assertSame(0.0, $kpi->fresh()->current_value);

        $expense = \App\Models\Expense::factory()->create([
            'budget_line_id' => $budgetLine->id,
            'amount' => 1500,
            // Already past the coordinator's opportunity approval — see
            // ExpensePolicy::validate, which requires this status.
            'status' => 'coordinator_approved',
        ]);

        // Only an accountant may validate an expense (ExpensePolicy::validate).
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expense->id}/validate")
            ->assertStatus(200);

        $kpi->refresh();
        $this->assertSame(1500.0, $kpi->current_value);
        $this->assertDatabaseHas('kpi_measures', ['kpi_id' => $kpi->id, 'source' => 'budget_sync', 'value' => 1500]);
    }
}
