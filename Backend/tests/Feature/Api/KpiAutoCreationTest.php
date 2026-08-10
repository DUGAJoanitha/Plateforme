<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\Goal;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A project's KPIs are entirely automatic — no manual creation form, no
 * suggestion to accept: one aggregated 'financial' KPI and one aggregated
 * 'activity' KPI per project, brought into existence the moment there's a
 * real budget or activity action to compute them from (see BudgetLine::
 * booted(), Project::booted(), Activity::booted()). Deliberately never a
 * KPI per budget line/goal — a single project-wide aggregate each, to avoid
 * the "permanently-unused '0%' KPI" problem a much finer-grained
 * auto-creation caused before (see KPIPolicy::create()'s docblock).
 */
class KpiAutoCreationTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id, 'budget_total' => 0]);
    }

    public function test_creating_a_project_alone_creates_no_kpi_yet(): void
    {
        $this->assertDatabaseCount('kpis', 0);
    }

    public function test_creating_a_budget_line_auto_creates_the_projects_financial_kpi(): void
    {
        // The project-wide aggregate's target is the project's own
        // budget_total (not the sum of its lines' allocated) — see
        // KPI::syncFromBudget()'s null-budget_line_id branch.
        $this->project->update(['budget_total' => 10000]);
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000, 'spent' => 2500]);

        $kpi = KPI::where('project_id', $this->project->id)->where('type', 'financial')->whereNull('budget_line_id')->first();

        $this->assertNotNull($kpi);
        $this->assertSame('Budget consommé', $kpi->name);
        $this->assertSame(10000.0, $kpi->target_value);
        $this->assertSame(2500.0, $kpi->current_value);
        $this->assertSame('FCFA', $kpi->unit);
    }

    public function test_updating_a_budget_lines_spent_amount_resyncs_the_existing_kpi_without_duplicating_it(): void
    {
        $budgetLine = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000, 'spent' => 1000]);

        $budgetLine->update(['spent' => 4000]);

        $this->assertDatabaseCount('kpis', 1);
        $kpi = KPI::where('project_id', $this->project->id)->where('type', 'financial')->first();
        $this->assertSame(4000.0, $kpi->current_value);
    }

    public function test_setting_the_projects_budget_total_directly_also_creates_the_financial_kpi(): void
    {
        $this->project->update(['budget_total' => 50000]);

        $kpi = KPI::where('project_id', $this->project->id)->where('type', 'financial')->whereNull('budget_line_id')->first();
        $this->assertNotNull($kpi);
        $this->assertSame(50000.0, $kpi->target_value);
    }

    public function test_creating_an_activity_auto_creates_the_projects_activity_kpi(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id, 'status' => 'pending']);

        $kpi = KPI::where('project_id', $this->project->id)->where('type', 'activity')->whereNull('goal_id')->first();

        $this->assertNotNull($kpi);
        $this->assertSame('Activités réalisées', $kpi->name);
        $this->assertSame(1.0, $kpi->target_value);
        $this->assertSame(0.0, $kpi->current_value);
        $this->assertSame('activités', $kpi->unit);
    }

    public function test_completing_activities_resyncs_the_existing_activity_kpi_without_duplicating_it(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $a1 = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id, 'status' => 'pending']);
        $a2 = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id, 'status' => 'pending']);

        $a1->update(['status' => 'completed']);
        $a2->update(['status' => 'completed']);

        $this->assertDatabaseCount('kpis', 1);
        $kpi = KPI::where('project_id', $this->project->id)->where('type', 'activity')->first();
        $this->assertSame(2.0, $kpi->target_value);
        $this->assertSame(2.0, $kpi->current_value);
    }

    public function test_an_unrelated_projects_budget_line_never_creates_a_kpi_on_this_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        BudgetLine::factory()->create(['project_id' => $otherProject->id, 'allocated' => 5000]);

        $this->assertDatabaseCount('kpis', 1);
        $this->assertSame($otherProject->id, KPI::first()->project_id);
    }
}
