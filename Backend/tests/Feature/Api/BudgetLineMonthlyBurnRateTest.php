<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan §F — burn-rate mensuel PAR ligne budgétaire (le dashboard existant
 * ne calcule qu'un rythme global pour tout le projet — voir
 * FinanceController::monthlySeries()/indicators() — ce qui masque une ligne
 * précise qui dérape pendant que le projet dans son ensemble semble sain).
 */
class BudgetLineMonthlyBurnRateTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private BudgetLine $budget;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 0]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    private function validatedExpense(float $amount, \Carbon\Carbon $validatedAt): void
    {
        Expense::factory()->create([
            'budget_line_id' => $this->budget->id,
            'amount' => $amount,
            'amount_in_reference_currency' => $amount,
            'status' => 'validated',
            'validated_at' => $validatedAt,
            'submitted_by' => $this->coordinator->id,
        ]);
        $this->budget->increment('spent', $amount);
    }

    public function test_the_monthly_series_sums_to_the_lines_total_spent(): void
    {
        $this->validatedExpense(15000, now()->startOfMonth());
        $this->validatedExpense(20000, now()->subMonth()->startOfMonth());
        $this->validatedExpense(5000, now()->subMonths(2)->startOfMonth());

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/monthly-burn-rate")
            ->assertStatus(200)
            ->json('data');

        $this->assertCount(12, $data['monthly']);
        $sum = collect($data['monthly'])->sum('amount');
        $this->assertEquals((float) $this->budget->fresh()->spent, $sum);
    }

    public function test_pending_expenses_never_count_toward_the_monthly_series(): void
    {
        Expense::factory()->create([
            'budget_line_id' => $this->budget->id,
            'amount' => 50000,
            'status' => 'pending',
            'submitted_by' => $this->coordinator->id,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/monthly-burn-rate")
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals(0.0, collect($data['monthly'])->sum('amount'));
        $this->assertEquals(0.0, $data['average_monthly_burn']);
        $this->assertNull($data['projected_depletion_month']);
    }

    public function test_projects_a_depletion_month_from_the_average_burn(): void
    {
        // 10 000/month, balance = 100 000 -> should deplete in ~10 months.
        $this->validatedExpense(10000, now()->startOfMonth());
        $this->validatedExpense(10000, now()->subMonth()->startOfMonth());

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/monthly-burn-rate")
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals(10000.0, $data['average_monthly_burn']);
        $this->assertNotNull($data['projected_depletion_month']);
    }

    public function test_a_line_from_another_project_returns_404(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $otherBudget = BudgetLine::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$otherBudget->id}/monthly-burn-rate")
            ->assertStatus(404);
    }

    public function test_field_agent_cannot_view_the_monthly_burn_rate(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/monthly-burn-rate")
            ->assertStatus(403);
    }
}
