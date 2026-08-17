<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationDispatchTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private User $coordinator;
    // ExpensePolicy::approve() now refuses self-approval — needs a second
    // coordinator distinct from whoever submitted the expense.
    private User $approvingCoordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $this->approvingCoordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
    }

    public function test_critical_risk_creation_notifies_coordinator(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Risque majeur',
            'description' => 'Risque majeur',
            'category' => 'Technique',
            'probability' => 5,
            'impact' => 5,
        ])->assertStatus(201);

        $notification = \App\Models\Notification::where('user_id', $this->coordinator->id)->where('type', 'risk_alert')->first();
        $this->assertNotNull($notification);
        $risk = \App\Models\Risk::where('project_id', $this->project->id)->first();
        $this->assertSame("/risks?project={$this->project->id}&risk={$risk->id}", $notification->link);
    }

    public function test_non_critical_risk_does_not_notify(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Risque mineur',
            'description' => 'Risque mineur',
            'category' => 'Technique',
            'probability' => 1,
            'impact' => 1,
        ])->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $this->coordinator->id, 'type' => 'risk_alert']);
    }

    public function test_kpi_reaching_target_notifies_coordinator(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 0]);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 100,
            'collected_at' => now()->toDateString(),
        ])->assertStatus(201);

        $notification = \App\Models\Notification::where('user_id', $this->coordinator->id)->where('type', 'kpi_milestone')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/kpis?project={$this->project->id}&kpi={$kpi->id}", $notification->link);
    }

    /**
     * 2-step workflow (ExpensePolicy): the coordinator always gets the
     * primary, actionable "please approve this" notification, regardless of
     * amount — the informational threshold instead decides whether the
     * ACCOUNTANT gets an early heads-up before the expense even reaches
     * their own step.
     */
    public function test_expense_over_threshold_notifies_accountant_for_information_only(): void
    {
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        $seManager = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000000, 'spent' => 0]);

        Sanctum::actingAs($seManager, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 600000, 'description' => 'Gros achat']
        );
        $submit->assertStatus(201)->assertJsonPath('data.requires_coordinator_notification', true);
        $expenseId = $submit->json('data.id');

        // The coordinator gets the real, actionable "approve this" notification...
        $coordinatorNotif = \App\Models\Notification::where('user_id', $this->coordinator->id)->where('type', 'budget_alert')->first();
        $this->assertNotNull($coordinatorNotif);
        $this->assertSame("/finance?project={$this->project->id}&budget_line={$budget->id}", $coordinatorNotif->link);

        // ...and, since it's over threshold, the accountant gets an early
        // informational heads-up too, even before the coordinator has acted.
        $accountantNotif = \App\Models\Notification::where('user_id', $accountant->id)->where('type', 'budget_alert')->first();
        $this->assertNotNull($accountantNotif);

        // The accountant still can't act on it before the coordinator approves.
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);

        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200);
    }

    public function test_small_expense_does_not_send_the_extra_accountant_heads_up(): void
    {
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        $seManager = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 0]);

        Sanctum::actingAs($seManager, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport']
        );
        $submit->assertStatus(201)->assertJsonPath('data.requires_coordinator_notification', false);
        $expenseId = $submit->json('data.id');

        // Below threshold: no extra heads-up for the accountant...
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $accountant->id,
            'type' => 'budget_alert',
        ]);
        // ...but the coordinator still gets the normal "please approve" one — it's not threshold-gated.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->coordinator->id,
            'type' => 'budget_alert',
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);

        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200);
    }

    /**
     * Cahier des charges (module financier), exemple 1 : un budget alloué
     * pour une rubrique, des dépenses qui le dépassent → le système doit
     * "détecter" le dépassement, jamais l'empêcher purement et simplement —
     * la décision d'accepter ou rejeter reste au comptable
     * (test_submitting_a_single_expense_over_the_allocation_is_never_blocked
     * covers the direct, single-expense case). This one covers the same
     * outcome reached two expenses at a time, each individually within
     * budget when submitted (spent only actually increments on validation —
     * see FinanceController::validateExpense()), only overrunning once both
     * are approved.
     */
    public function test_validating_expenses_that_together_exceed_the_budget_detects_the_overrun(): void
    {
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        $budget = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'category' => 'Communication',
            'allocated' => 2_000_000,
            'spent' => 0,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseA = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 1_300_000, 'description' => 'Campagne radio']
        )->json('data.id');
        $expenseB = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 1_200_000, 'description' => 'Supports imprimés']
        )->json('data.id');
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseA}/approve")->assertStatus(200);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseB}/approve")->assertStatus(200);

        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseA}/validate")->assertStatus(200);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseB}/validate")->assertStatus(200);

        $this->assertSame(2_500_000.0, (float) $budget->fresh()->spent);

        $notification = \App\Models\Notification::where('type', 'budget_alert')
            ->where('user_id', $accountant->id)
            ->where('title', 'Dépassement budgétaire détecté')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('Communication', $notification->body);
    }

    /**
     * The direct case: a single expense submitted for more than a budget
     * line's ENTIRE remaining balance is never rejected outright — the app
     * flags the overrun immediately (before the accountant has even made a
     * decision) rather than preventing the member from submitting it at all.
     */
    public function test_submitting_a_single_expense_over_the_allocation_is_never_blocked(): void
    {
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        $budget = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'category' => 'Communication',
            'allocated' => 2_000_000,
            'spent' => 0,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 2_500_000, 'description' => 'Campagne complète']
        );

        $response->assertStatus(201);
        $this->assertDatabaseHas('expenses', ['id' => $response->json('data.id'), 'status' => 'pending']);

        $notification = \App\Models\Notification::where('type', 'budget_alert')
            ->where('user_id', $accountant->id)
            ->where('title', 'Dépassement budgétaire détecté')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('Communication', $notification->body);
    }

    /**
     * Cahier des charges, exemple 2: une dépense de 700 000 FCFA nécessite
     * automatiquement la validation du comptable (accepté ou rejeté) — mais
     * seulement APRÈS l'approbation d'opportunité du coordinateur (2-step
     * workflow) ; aucun autre rôle ne peut effectuer le paiement final,
     * quel que soit le montant, pas même le coordinateur qui a approuvé
     * l'opportunité un instant plus tôt.
     */
    public function test_a_700000_expense_can_only_be_paid_by_the_accountant_after_coordinator_approval(): void
    {
        $accountant = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'accountant']);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 5_000_000, 'spent' => 0]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 700_000, 'description' => 'Achat matériel']
        )->json('data.id');

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'status' => 'pending']);

        // The accountant can't pay before the coordinator's opportunity approval.
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(403);

        // A different coordinator approves the opportunity (self-approval is
        // refused — ExpensePolicy::approve())...
        Sanctum::actingAs($this->approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'coordinator_approved');
        // ...but still has no payment authority themselves.
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(403);

        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'validated');
    }
}
