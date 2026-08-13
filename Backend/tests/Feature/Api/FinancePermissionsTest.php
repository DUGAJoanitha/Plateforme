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
 * Locks in the final Finance business rule: the accountant is the ONLY role
 * that may validate or reject an expense, regardless of amount — there is no
 * escalation path to any other role. Conversely, the accountant is never the
 * one who submits an expense (separation of duties) — that's the coordinator
 * or the responsable S&E. The informational threshold only ever decides
 * whether the coordinator is cc'd on a notification (see
 * NotificationDispatchTest for that behaviour); it never grants them action.
 */
class FinancePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private BudgetLine $budget;
    private User $accountant;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000000, 'spent' => 0]);
        $this->accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    private function submitExpenseAsCoordinator(int $amount = 5000): int
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => $amount, 'description' => 'Transport']
        );

        return $response->json('data.id');
    }

    // ── field_agent: no finance capability at all ──────────────────────────

    public function test_field_agent_cannot_create_budget_line(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", [
            'category' => 'Logistique',
            'allocated' => 10000,
        ])->assertStatus(403);
    }

    /**
     * field_agent is the one actually incurring field-level expenses
     * (transport, small purchases) — allowed to submit, same as
     * coordinator/se_manager, but still never allowed to validate/reject
     * their own or anyone else's (see test_field_agent_cannot_validate_expense
     * below) — separation of duties preserved.
     */
    public function test_field_agent_can_submit_expense(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        )->assertStatus(201);
    }

    /**
     * A field agent's read access to the expense ledger is scoped to their
     * own submissions only — never the full project ledger a manager sees.
     */
    public function test_field_agent_only_sees_their_own_submitted_expenses(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Mine']
        )->assertStatus(201);

        Sanctum::actingAs($otherAgent, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 6000, 'description' => 'Not mine']
        )->assertStatus(201);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses");

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame('Mine', $response->json('data.0.description'));
    }

    /**
     * field_agent can see the budget line categories to submit an expense
     * against (BudgetLinePolicy::viewCategories) but stays locked out of the
     * broader manager-level financial views — summary and monthly-series —
     * a narrower ability on purpose, not a side effect of a blanket grant.
     */
    public function test_field_agent_can_list_budget_categories_but_not_summary_or_monthly_series(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets")->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/monthly-series")->assertStatus(403);
    }

    public function test_field_agent_cannot_validate_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);
    }

    public function test_field_agent_cannot_reject_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'x'])
            ->assertStatus(403);
    }

    // ── coordinator: read + notification only, never validate/reject ───────

    public function test_coordinator_cannot_validate_expense_even_over_threshold(): void
    {
        // 600 000 crosses the 500 000 default informational threshold.
        $expenseId = $this->submitExpenseAsCoordinator(600000);
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);
    }

    public function test_coordinator_cannot_reject_expense_even_over_threshold(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator(600000);
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'x'])
            ->assertStatus(403);
    }

    public function test_coordinator_can_read_budgets_and_summary(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets")->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200);
    }

    /**
     * CDC: le coordinateur voit budget/dépensé/reste/alertes mais pas le
     * détail des factures (justificatif) ni le motif détaillé de la dépense
     * — réservés au comptable. se_manager, même palier, suit la même règle.
     */
    public function test_coordinator_and_se_manager_do_not_see_proof_or_description_on_expenses(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        Expense::find($expenseId)->update(['proof_url' => 'expenses/receipt.pdf']);

        foreach (['coordinator', 'se_manager'] as $role) {
            $viewer = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
            Sanctum::actingAs($viewer, ['*']);

            $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->assertStatus(200);
            $this->assertArrayNotHasKey('proof_url', $response->json('data.0'));
            $this->assertArrayNotHasKey('description', $response->json('data.0'));
            // has_proof stays visible: it's just a yes/no signal, not the document itself.
            $this->assertTrue($response->json('data.0.has_proof'));
        }
    }

    public function test_accountant_still_sees_proof_and_description_on_expenses(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        Expense::find($expenseId)->update(['proof_url' => 'expenses/receipt.pdf']);

        Sanctum::actingAs($this->accountant, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->assertStatus(200);

        $this->assertSame('expenses/receipt.pdf', $response->json('data.0.proof_url'));
        $this->assertSame('Transport', $response->json('data.0.description'));
    }

    public function test_se_manager_can_read_and_submit_but_not_validate(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets")->assertStatus(200);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 1000, 'description' => 'x']
        )->assertStatus(201);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(403);
    }

    // ── super_admin: NOT exempted from the accountant-only validate/reject rule ──

    public function test_super_admin_cannot_validate_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $superAdmin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);
    }

    public function test_super_admin_cannot_reject_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $superAdmin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'x'])
            ->assertStatus(403);
    }

    // ── partner (merged Bailleur/Partenaire role): aggregate KPI figures only ──

    /**
     * partner (Bailleur) gets only the aggregated figures — total budget,
     * consumption %, category rollups, 12-month chart — never the per-line
     * budget table or the raw expense ledger (exact per-expense amounts,
     * descriptions, justificatifs, vendor names). Matches the CDC's
     * "Budget prévu, Consommé %, Graphiques globaux" / "PAS Montants exacts,
     * Détails dépenses, Noms fournisseurs".
     */
    public function test_partner_can_read_aggregated_summary_but_not_budgets_or_expenses(): void
    {
        $this->submitExpenseAsCoordinator();
        $partner = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        // partner/bailleur is scoped to project(s) it funds (authorizeProject).
        $this->project->members()->syncWithoutDetaching([$partner->id]);
        Sanctum::actingAs($partner, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/monthly-series")->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->assertStatus(403);
    }

    public function test_partner_cannot_create_submit_or_validate_anything(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $partner = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        Sanctum::actingAs($partner, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", ['category' => 'x', 'allocated' => 100])->assertStatus(403);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 100, 'description' => 'x']
        )->assertStatus(403);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(403);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'x'])->assertStatus(403);
    }

    // ── accountant: unrestricted, regardless of amount ──────────────────────

    public function test_accountant_can_validate_regardless_of_amount(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator(600000); // over the informational threshold
        Sanctum::actingAs($this->accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'validated');
    }
}
