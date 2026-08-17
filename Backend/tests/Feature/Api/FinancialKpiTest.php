<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A 'financial' KPI (e.g. "Taux d'exécution budgétaire") never takes a
 * hand-typed value — it's kept in sync with real Finance data by
 * KPI::syncFromBudget(), triggered automatically whenever the underlying
 * budget changes (BudgetLine::booted()/Project::booted()). Complements
 * KPITest.php (which covers the generic 'project' KPI CRUD/measure flow).
 */
class FinancialKpiTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    private Project $project;

    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id, 'budget_total' => 10_000_000]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    public function test_creating_a_financial_kpi_linked_to_a_budget_line_computes_its_value(): void
    {
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'allocated' => 5_000_000,
            'spent' => 3_500_000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => "Taux d'exécution budgétaire — Personnel",
            'type' => 'financial',
            'budget_line_id' => $budgetLine->id,
            'frequency' => 'monthly',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.type', 'financial')
            ->assertJsonPath('data.target_value', 5000000)
            ->assertJsonPath('data.current_value', 3500000)
            ->assertJsonPath('data.unit', 'FCFA')
            ->assertJsonPath('data.performance', 70);

        // Never a hand-typed field — target/current/unit came from Finance, not the request.
        $this->assertDatabaseHas('kpi_measures', [
            'kpi_id' => $response->json('data.id'),
            'value' => 3500000,
            'source' => 'budget_sync',
        ]);
    }

    /**
     * budget_line_id omitted (null) — tracks the whole project's aggregate
     * budget: budget_total vs the sum spent across every budget line.
     */
    public function test_creating_a_project_wide_financial_kpi_aggregates_all_budget_lines(): void
    {
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 4_000_000, 'spent' => 3_000_000]);
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 6_000_000, 'spent' => 4_000_000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => "Taux d'exécution budgétaire global",
            'type' => 'financial',
            'frequency' => 'monthly',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.target_value', 10000000)
            ->assertJsonPath('data.current_value', 7000000)
            ->assertJsonPath('data.performance', 70);
    }

    public function test_validating_an_expense_resyncs_the_linked_financial_kpi(): void
    {
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'allocated' => 10_000_000,
            'spent' => 5_000_000,
        ]);
        $kpi = KPI::factory()->financial()->create([
            'project_id' => $this->project->id,
            'budget_line_id' => $budgetLine->id,
            'target_value' => 10_000_000,
            'current_value' => 5_000_000,
        ]);
        $expense = Expense::factory()->create([
            'budget_line_id' => $budgetLine->id,
            // Already past the coordinator's opportunity approval — this
            // test exercises the accountant's validate() KPI side effect,
            // not the approval workflow itself (see FinanceExpenseTest).
            'status' => 'coordinator_approved',
            'amount' => 2_000_000,
            'submitted_by' => $this->coordinator->id,
        ]);
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);

        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expense->id}/validate")
            ->assertStatus(200);

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'current_value' => 7000000]);
    }

    public function test_validating_an_expense_resyncs_the_project_wide_financial_kpi_too(): void
    {
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'allocated' => 10_000_000,
            'spent' => 5_000_000,
        ]);
        // budget_line_id null — tracks the whole project, not just this line.
        $kpi = KPI::factory()->financial()->create([
            'project_id' => $this->project->id,
            'budget_line_id' => null,
            'target_value' => 10_000_000,
            'current_value' => 5_000_000,
        ]);
        $expense = Expense::factory()->create([
            'budget_line_id' => $budgetLine->id,
            'status' => 'coordinator_approved',
            'amount' => 1_500_000,
            'submitted_by' => $this->coordinator->id,
        ]);
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);

        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expense->id}/validate")
            ->assertStatus(200);

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'current_value' => 6500000]);
    }

    public function test_editing_a_budget_lines_allocated_amount_resyncs_its_financial_kpi(): void
    {
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'allocated' => 5_000_000,
            'spent' => 1_000_000,
        ]);
        $kpi = KPI::factory()->financial()->create([
            'project_id' => $this->project->id,
            'budget_line_id' => $budgetLine->id,
            'target_value' => 5_000_000,
            'current_value' => 1_000_000,
        ]);

        $budgetLine->update(['allocated' => 8_000_000]);

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'target_value' => 8000000]);
    }

    public function test_editing_the_projects_budget_total_resyncs_the_project_wide_financial_kpi(): void
    {
        $kpi = KPI::factory()->financial()->create([
            'project_id' => $this->project->id,
            'budget_line_id' => null,
            'target_value' => 10_000_000,
            'current_value' => 0,
        ]);

        // Plan §2.3 — le Coordinateur ne peut plus éditer budget_total ; on
        // exerce donc la resynchronisation avec un rôle à accès complet.
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}", ['budget_total' => 15_000_000])
            ->assertStatus(200);

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'target_value' => 15000000]);
    }

    /**
     * A financial KPI's target/current/unit stay derived from Finance even
     * through the general update endpoint — a coordinator cannot overwrite
     * them by hand, unlike a 'project' KPI's target_value/unit.
     */
    public function test_updating_a_financial_kpi_ignores_hand_typed_target_value_and_unit(): void
    {
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'allocated' => 5_000_000,
            'spent' => 1_000_000,
        ]);
        $kpi = KPI::factory()->financial()->create([
            'project_id' => $this->project->id,
            'budget_line_id' => $budgetLine->id,
            'target_value' => 5_000_000,
            'current_value' => 1_000_000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}", [
            'target_value' => 999,
            'unit' => 'personnes',
        ])->assertStatus(200);

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'target_value' => 5000000, 'unit' => 'FCFA']);
    }
}
