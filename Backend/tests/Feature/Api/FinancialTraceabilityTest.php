<?php

namespace Tests\Feature\Api;

use App\Models\BudgetForecast;
use App\Models\BudgetLine;
use App\Models\FinancialAuditLog;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialTraceabilityTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private BudgetLine $budget;
    private User $accountant;
    private User $coordinator;
    // ExpensePolicy::approve()/reject() now refuse self-approval — needs a
    // second coordinator distinct from the submitter.
    private User $approvingCoordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 0]);
        $this->accountant = User::factory()->create(['org_id' => $org->id, 'role' => 'accountant']);
        $this->coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $this->approvingCoordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
    }

    public function test_submitting_an_expense_logs_a_financial_audit_entry(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );
        $expenseId = $submit->json('data.id');

        $this->assertDatabaseHas('financial_audit_logs', [
            'expense_id' => $expenseId,
            'action' => 'submitted',
            'performed_by' => $this->coordinator->id,
        ]);
    }

    public function test_validating_an_expense_logs_a_financial_audit_entry(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );
        $expenseId = $submit->json('data.id');
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);

        Sanctum::actingAs($this->accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200);

        $this->assertDatabaseHas('financial_audit_logs', [
            'expense_id' => $expenseId,
            'action' => 'validated',
            'performed_by' => $this->accountant->id,
        ]);
    }

    public function test_rejecting_an_expense_logs_a_financial_audit_entry_with_the_reason(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );
        $expenseId = $submit->json('data.id');
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);

        Sanctum::actingAs($this->accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'Justificatif illisible'])
            ->assertStatus(200);

        $this->assertDatabaseHas('financial_audit_logs', [
            'expense_id' => $expenseId,
            'action' => 'rejected',
            'performed_by' => $this->accountant->id,
            'notes' => 'Justificatif illisible',
        ]);
    }

    public function test_audit_log_accumulates_across_the_expense_lifecycle(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );
        $expenseId = $submit->json('data.id');
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve");

        Sanctum::actingAs($this->accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate");

        // submitted + coordinator_approved + validated.
        $this->assertSame(3, FinancialAuditLog::where('expense_id', $expenseId)->count());
    }

    public function test_forecast_budget_persists_a_budget_forecast_snapshot(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->project->org_id,
            'start_date' => now()->subMonths(2),
        ]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100000, 'spent' => 40000]);

        Sanctum::actingAs($this->accountant, ['*']);
        $this->postJson("/api/v1/projects/{$project->id}/ai/budget-forecast", ['horizon_months' => 3])
            ->assertStatus(200);

        $this->assertDatabaseCount('budget_forecasts', 1);
        $this->assertDatabaseHas('budget_forecasts', [
            'project_id' => $project->id,
            'horizon_months' => 3,
        ]);
    }

    public function test_each_forecast_call_persists_a_new_snapshot(): void
    {
        Sanctum::actingAs($this->accountant, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/ai/budget-forecast", ['horizon_months' => 3]);
        $this->postJson("/api/v1/projects/{$this->project->id}/ai/budget-forecast", ['horizon_months' => 6]);

        $this->assertSame(2, BudgetForecast::where('project_id', $this->project->id)->count());
    }
}
