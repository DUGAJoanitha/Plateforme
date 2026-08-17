<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\TreasuryJournal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan (fiche projet/finance avancée) §B.8 — journaux de trésorerie
 * (caisse/banque) avec solde temps réel.
 */
class TreasuryJournalTest extends TestCase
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
        $this->budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000000, 'spent' => 0]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    public function test_coordinator_can_create_a_journal_defaulting_to_project_currency(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/treasury-journals", [
            'name' => 'Caisse Lomé',
            'type' => 'caisse',
            'initial_balance' => 500000,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.currency', 'XOF')
            ->assertJsonPath('data.initial_balance', '500000.00');
    }

    public function test_field_agent_cannot_create_a_journal(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/treasury-journals", [
            'name' => 'x', 'type' => 'caisse',
        ])->assertStatus(403);
    }

    public function test_balance_decreases_only_when_expenses_are_validated(): void
    {
        $journal = TreasuryJournal::create([
            'project_id' => $this->project->id, 'name' => 'Caisse', 'type' => 'caisse',
            'currency' => 'XOF', 'initial_balance' => 100000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 30000, 'description' => 'Carburant', 'journal_id' => $journal->id]
        )->assertStatus(201)->json('data.id');

        $this->assertSame(100000.0, $journal->fresh()->getCurrentBalance());

        // Approval must come from a coordinator OTHER than the submitter —
        // self-approval is refused (ExpensePolicy::approve()).
        $approvingCoordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(200);

        $this->assertSame(70000.0, $journal->fresh()->getCurrentBalance());
    }

    public function test_cannot_pay_an_expense_from_a_journal_in_a_different_currency(): void
    {
        $journal = TreasuryJournal::create([
            'project_id' => $this->project->id, 'name' => 'Compte EUR', 'type' => 'banque',
            'currency' => 'EUR', 'initial_balance' => 10000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        // Expense defaults to XOF (project reference currency) — mismatch with the EUR journal.
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 100, 'description' => 'x', 'journal_id' => $journal->id]
        )->assertStatus(422);
    }

    public function test_cannot_delete_a_journal_with_expenses(): void
    {
        $journal = TreasuryJournal::create([
            'project_id' => $this->project->id, 'name' => 'Caisse', 'type' => 'caisse',
            'currency' => 'XOF', 'initial_balance' => 100000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'x', 'journal_id' => $journal->id]
        )->assertStatus(201);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/treasury-journals/{$journal->id}")
            ->assertStatus(422);
    }
}
