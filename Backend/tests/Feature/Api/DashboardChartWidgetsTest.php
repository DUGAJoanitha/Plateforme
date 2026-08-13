<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\KPI;
use App\Models\KPIMeasure;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * New chart-widget aggregations added to the SE-manager and accountant
 * dashboards (Gauge/Line/Bar/Combo widgets) — structure and exactness of
 * the underlying calculations, not the frontend rendering.
 */
class DashboardChartWidgetsTest extends TestCase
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

    private function seManagerJson(): array
    {
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);

        return $this->getJson('/api/v1/me-officer/dashboard')->assertStatus(200)->json('data');
    }

    private function accountantJson(): array
    {
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        return $this->getJson('/api/v1/accountant/dashboard')->assertStatus(200)->json('data');
    }

    public function test_se_manager_dashboard_exposes_the_three_new_chart_series(): void
    {
        $data = $this->seManagerJson();

        $this->assertArrayHasKey('realisation_rate_trend', $data);
        $this->assertArrayHasKey('projects_by_risk_level', $data);
        $this->assertArrayHasKey('activities_trend', $data);
        $this->assertCount(12, $data['realisation_rate_trend']);
        $this->assertCount(12, $data['activities_trend']);
        $this->assertEqualsCanonicalizing(['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'], array_keys($data['projects_by_risk_level']));
    }

    public function test_realisation_rate_trend_averages_this_months_measures_correctly(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100]);
        KPIMeasure::factory()->create(['kpi_id' => $kpi->id, 'value' => 50, 'collected_at' => now()]);

        $data = $this->seManagerJson();
        $currentMonth = end($data['realisation_rate_trend']);

        $this->assertSame(now()->format('Y-m'), $currentMonth['month']);
        $this->assertEquals(50.0, $currentMonth['avg_realisation_rate']);
    }

    public function test_projects_by_risk_level_uses_the_most_severe_active_risk_per_project(): void
    {
        // Critical (25 = 5x5), still active.
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'probability' => 5,
            'impact' => 5,
            'status' => 'identified',
        ]);

        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        // No active risk at all -> falls into LOW, the scale's floor bucket.

        $data = $this->seManagerJson();

        $this->assertSame(1, $data['projects_by_risk_level']['CRITICAL']);
        $this->assertGreaterThanOrEqual(1, $data['projects_by_risk_level']['LOW']);
    }

    public function test_projects_by_risk_level_ignores_closed_risks(): void
    {
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'probability' => 5,
            'impact' => 5,
            'status' => 'closed',
        ]);

        $data = $this->seManagerJson();

        $this->assertSame(0, $data['projects_by_risk_level']['CRITICAL']);
        $this->assertSame(1, $data['projects_by_risk_level']['LOW']);
    }

    public function test_activities_trend_counts_completions_and_cumulative_overdue_rate(): void
    {
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'completed',
            'end_date' => now()->subDays(2),
        ]);
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
            'end_date' => now()->subDays(5), // overdue, still open
        ]);

        $data = $this->seManagerJson();
        $currentMonth = end($data['activities_trend']);

        $this->assertSame(1, $currentMonth['completed_count']);
        // 1 of the 2 activities due by this month is overdue.
        $this->assertEquals(50.0, $currentMonth['cumulative_overdue_rate']);
    }

    public function test_accountant_dashboard_exposes_the_three_new_chart_series(): void
    {
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000, 'spent' => 200]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 100, 'status' => 'pending']);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 200, 'status' => 'validated', 'validated_at' => now()]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 50, 'status' => 'rejected']);

        $data = $this->accountantJson();

        $this->assertEquals(20.0, $data['budget_consumption_rate']);
        $this->assertSame(['pending' => 1, 'validated' => 1, 'rejected' => 1], $data['expenses_by_status']);

        $this->assertCount(12, $data['expenses_vs_budget_trend']);
        $currentMonth = end($data['expenses_vs_budget_trend']);
        $this->assertSame(now()->format('Y-m'), $currentMonth['month']);
        $this->assertEquals(200.0, $currentMonth['monthly_validated_total']);
        $this->assertEquals(1000.0, $currentMonth['cumulative_allocated']);
    }

    public function test_finance_monthly_series_reflects_validated_expenses_and_consumption(): void
    {
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000, 'spent' => 300]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 300, 'status' => 'validated', 'validated_at' => now()]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 999, 'status' => 'pending']);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/monthly-series")->assertStatus(200);
        $series = $response->json('data');

        $this->assertCount(12, $series);
        $current = end($series);
        $this->assertSame(now()->format('Y-m'), $current['month']);
        $this->assertEquals(300.0, $current['monthly_spent']);
        $this->assertEquals(30.0, $current['cumulative_consumption_percentage']);
    }

    public function test_finance_monthly_series_is_restricted_to_finance_roles(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/monthly-series")->assertStatus(403);
    }

    /**
     * partner (Bailleur/Partenaire) gets aggregate-only finance figures —
     * see BudgetLinePolicy::viewSummary — and this 12-month chart is part
     * of the "Graphiques globaux" the CDC grants them, unlike field_agent
     * above (fully excluded) or the raw per-line budgets()/expenses().
     */
    public function test_partner_can_read_finance_monthly_series(): void
    {
        $partner = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        // partner/bailleur is scoped to project(s) it funds (authorizeProject).
        $this->project->members()->syncWithoutDetaching([$partner->id]);
        Sanctum::actingAs($partner, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/monthly-series")->assertStatus(200);
    }
}
