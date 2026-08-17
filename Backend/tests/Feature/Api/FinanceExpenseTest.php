<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinanceExpenseTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private BudgetLine $budget;
    private User $coordinator;
    // ExpensePolicy::approve() now refuses self-approval — a coordinator who
    // submitted an expense can no longer be the one who approves it — so
    // tests need a second coordinator to actually reach the 200 path.
    private User $approvingCoordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 0]);
        $this->coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $this->approvingCoordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
    }

    /** Submits an expense as the coordinator (the accountant never submits — see ExpensePolicy::create) and returns its id. */
    private function submitExpenseAsCoordinator(array $overrides = []): int
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            array_merge(['amount' => 5000, 'description' => 'Transport'], $overrides)
        );

        return $submit->json('data.id');
    }

    /** Approves the opportunity step as a different coordinator (step 1 of 2 — see ExpensePolicy::approve). */
    private function approveAsCoordinator(int $expenseId): void
    {
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);
    }

    public function test_accountant_cannot_submit_expense(): void
    {
        // The accountant validates/rejects expenses — never submits one
        // themselves (separation of duties, see ExpensePolicy::create).
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );

        $response->assertStatus(403);
        $this->assertDatabaseMissing('expenses', ['budget_line_id' => $this->budget->id, 'amount' => 5000]);
    }

    public function test_coordinator_can_submit_expense(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        )->assertStatus(201);
    }

    public function test_se_manager_can_submit_expense(): void
    {
        $seManager = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        )->assertStatus(201);
    }

    public function test_accountant_can_validate_expense_and_budget_spent_updates(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'validated');

        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'spent' => 5000]);
    }

    public function test_coordinator_can_reject_expense_from_pending(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        // Must be a coordinator OTHER than the submitter — same self-approval
        // guard applies to reject() (ExpensePolicy::reject()).
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'Hors planning'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');
    }

    public function test_accountant_can_reject_expense_with_reason(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'Justificatif illisible'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');
    }

    public function test_accountant_cannot_reject_expense_still_pending_coordinator_approval(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'x'])
            ->assertStatus(403);
    }

    public function test_reject_requires_a_reason(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject")
            ->assertStatus(422);
    }

    public function test_cannot_submit_expense_for_other_org_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => Organisation::factory()->create()->id]);
        $otherBudget = BudgetLine::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$otherProject->id}/finance/budgets/{$otherBudget->id}/expenses",
            ['amount' => 100, 'description' => 'x']
        )->assertStatus(403);
    }

    // ── A1: "no proof" is a visible warning, never a validation blocker ────

    public function test_has_proof_is_false_when_no_proof_file_was_submitted(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );

        $submit->assertStatus(201)->assertJsonPath('data.has_proof', false);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses?status=pending")
            ->assertJsonPath('data.0.has_proof', false);
    }

    public function test_has_proof_is_true_when_a_proof_file_was_submitted(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            [
                'amount' => 5000,
                'description' => 'Transport',
                'proof_file' => UploadedFile::fake()->create('recu.pdf', 10, 'application/pdf'),
            ]
        );

        $submit->assertStatus(201)->assertJsonPath('data.has_proof', true);

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses?status=pending")
            ->assertJsonPath('data.0.has_proof', true);
    }

    public function test_expense_without_proof_can_still_be_validated_successfully(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        // The missing proof must never block validation — informational only.
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'validated');

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'status' => 'validated']);
        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'spent' => 5000]);
    }

    public function test_can_list_expenses_filtered_by_status(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate");

        $this->submitExpenseAsCoordinator(['amount' => 2000, 'description' => 'Fournitures']);

        Sanctum::actingAs($accountant, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses?status=pending")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses?status=validated")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    /**
     * Plan §B.4 — "Fonds engagés" (pending, réservés mais pas encore
     * décaissés) vs "Fonds décaissés" (validated) : les deux figurent
     * désormais côte à côte dans finance/summary, sans changer `spent`
     * (toujours uniquement les dépenses validées) ni le comportement
     * existant de `remaining`.
     */
    public function test_summary_exposes_committed_separately_from_spent(): void
    {
        $pendingId = $this->submitExpenseAsCoordinator(['amount' => 3000, 'description' => 'Carburant']);
        $validatedId = $this->submitExpenseAsCoordinator(['amount' => 2000, 'description' => 'Hébergement']);
        $this->approveAsCoordinator($validatedId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$validatedId}/validate")->assertStatus(200);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200);

        $response->assertJsonPath('summary.total_spent', 2000)
            ->assertJsonPath('summary.total_committed', 3000)
            ->assertJsonPath('summary.remaining', 98000)
            ->assertJsonPath('summary.remaining_after_commitments', 95000);

        $category = collect($response->json('by_category'))->first();
        $this->assertSame(3000.0, (float) $category['committed']);

        // The pending expense itself is untouched — this is purely additive.
        $this->assertDatabaseHas('expenses', ['id' => $pendingId, 'status' => 'pending']);
    }

    /**
     * Plan §B.5 — TEF/TEB/burn rate/IPC exposés comme métriques nommées.
     * Budget 100 000, décaissé 40 000 → TEF 40%. Physique : 2 activités
     * dont 1 terminée → TEP 50%. IPC = 50/40 = 1.25 ≥ 1 → vert.
     */
    public function test_indicators_computes_tef_tep_and_ipc(): void
    {
        $goal = \App\Models\Goal::factory()->create(['project_id' => $this->project->id]);
        \App\Models\Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id, 'status' => 'completed']);
        \App\Models\Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id, 'status' => 'in_progress']);

        $expenseId = $this->submitExpenseAsCoordinator(['amount' => 40000, 'description' => 'Matériel']);
        $this->approveAsCoordinator($expenseId);
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(200);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/indicators")->assertStatus(200);

        $response->assertJsonPath('data.tef_percent', 40)
            ->assertJsonPath('data.tep_percent', 50)
            ->assertJsonPath('data.completed_activities', 1)
            ->assertJsonPath('data.total_activities', 2)
            ->assertJsonPath('data.ipc', 1.25)
            ->assertJsonPath('data.ipc_status', 'green');
    }

    public function test_indicators_is_readable_by_partner_but_not_field_agent(): void
    {
        $partner = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'partner']);
        $this->project->members()->attach($partner->id);
        Sanctum::actingAs($partner, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/indicators")->assertStatus(200);

        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/indicators")->assertStatus(403);
    }

    /**
     * Plan §B.7 — une dépense sans devise précisée (100% de l'historique)
     * reste identique en tout point : taux 1, montant converti = montant
     * brut, `spent` incrémenté exactement comme avant.
     */
    public function test_expense_without_currency_behaves_exactly_as_before(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator(['amount' => 5000]);
        $this->assertDatabaseHas('expenses', [
            'id' => $expenseId, 'currency' => null, 'exchange_rate' => '1.000000', 'amount_in_reference_currency' => '5000.00',
        ]);
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(200);

        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'spent' => 5000]);
    }

    /**
     * Plan §B.7 — une dépense en devise étrangère n'a pas encore de taux :
     * elle est exclue du "committed" tant que le comptable ne l'a pas
     * converti.
     */
    public function test_foreign_currency_expense_is_excluded_from_committed_until_converted(): void
    {
        $this->submitExpenseAsCoordinator(['amount' => 1000, 'currency' => 'EUR']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200);
        $response->assertJsonPath('summary.total_committed', 0);
    }

    /**
     * Plan §B.7 — le comptable est SEUL à pouvoir fixer le taux de change,
     * et doit le faire pour valider une dépense en devise étrangère.
     */
    public function test_validating_a_foreign_currency_expense_requires_an_exchange_rate(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator(['amount' => 1000, 'currency' => 'EUR']);
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(422);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate", ['exchange_rate' => 655.957])
            ->assertStatus(200);

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'amount_in_reference_currency' => '655957.00']);
        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'spent' => 655957]);
    }

    public function test_coordinator_cannot_set_an_exchange_rate(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator(['amount' => 1000, 'currency' => 'EUR']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate", ['exchange_rate' => 655.957])
            ->assertStatus(403);
    }

    // ── 2-step approval workflow (coordinator opportunity -> accountant payment) ──

    public function test_coordinator_can_approve_a_pending_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        // Must be a coordinator OTHER than the submitter — self-approval is
        // refused (ExpensePolicy::approve()).
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'coordinator_approved');

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'status' => 'coordinator_approved', 'coordinator_approved_by' => $this->approvingCoordinator->id]);
    }

    public function test_coordinator_cannot_approve_their_own_submitted_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")
            ->assertStatus(403)
            ->assertJsonPath('message', "Vous avez soumis cette dépense vous-même — un autre coordinateur doit valider son opportunité.");

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'status' => 'pending']);
    }

    public function test_coordinator_cannot_reject_their_own_submitted_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/reject", ['reason' => 'x'])
            ->assertStatus(403)
            ->assertJsonPath('message', "Vous avez soumis cette dépense vous-même — un autre coordinateur doit statuer sur son opportunité.");
    }

    public function test_accountant_cannot_validate_before_coordinator_approval(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);
        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'status' => 'pending']);
    }

    public function test_coordinator_cannot_validate_or_pay_an_expense(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);
    }

    public function test_se_manager_and_field_agent_cannot_approve_opportunity(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();

        $seManager = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(403);

        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(403);
    }

    public function test_cannot_approve_an_already_approved_expense_twice(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")
            ->assertStatus(403);
    }

    public function test_coordinator_approval_and_payment_are_tracked_by_distinct_actors_and_timestamps(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator();
        $this->approveAsCoordinator($expenseId);

        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(200);

        $this->assertDatabaseHas('expenses', [
            'id' => $expenseId,
            'status' => 'validated',
            'coordinator_approved_by' => $this->approvingCoordinator->id,
            'validated_by' => $accountant->id,
        ]);
    }

    /**
     * A pending AND a coordinator_approved expense are both still "engaged"
     * funds — see BudgetLine::getCommitted().
     */
    public function test_coordinator_approved_expense_still_counts_as_committed(): void
    {
        $expenseId = $this->submitExpenseAsCoordinator(['amount' => 3000]);
        $this->approveAsCoordinator($expenseId);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200);
        $response->assertJsonPath('summary.total_committed', 3000);
    }
}
