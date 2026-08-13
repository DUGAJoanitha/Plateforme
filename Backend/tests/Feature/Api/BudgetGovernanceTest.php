<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\BudgetReallocationRequest;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan §2.1 (restauration), §6.1 (activité liée), §6.2 (pièces jointes
 * multiples), §6.3 (hard cap + réallocations) — entièrement additifs :
 * aucun comportement existant de BudgetLine/Expense/Project n'est modifié.
 */
class BudgetGovernanceTest extends TestCase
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

    private function submitExpense(array $overrides = []): int
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            array_merge(['amount' => 5000, 'description' => 'Transport'], $overrides)
        );

        return $submit->json('data.id');
    }

    // ========== §2.1 — restauration d'un projet archivé ==========

    public function test_super_admin_can_restore_an_archived_project(): void
    {
        // An activity forces the archive (soft-delete) path.
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        Activity::factory()->create(['project_id' => $project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->deleteJson("/api/v1/projects/{$project->id}")->assertStatus(200);

        $superAdmin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($superAdmin, ['*']);
        $this->postJson("/api/v1/projects/{$project->id}/restore")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $project->id);

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'deleted_at' => null]);
    }

    public function test_only_super_admin_can_restore_a_project(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        Activity::factory()->create(['project_id' => $project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->deleteJson("/api/v1/projects/{$project->id}")->assertStatus(200);

        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);
        $this->postJson("/api/v1/projects/{$project->id}/restore")->assertStatus(403);

        $this->assertSoftDeleted('projects', ['id' => $project->id]);
    }

    public function test_archived_projects_are_listed_only_with_include_archived(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id]);
        Activity::factory()->create(['project_id' => $project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->deleteJson("/api/v1/projects/{$project->id}")->assertStatus(200);

        $this->getJson('/api/v1/projects')->assertJsonMissing(['id' => $project->id]);
        $this->getJson('/api/v1/projects?include_archived=only')->assertJsonFragment(['id' => $project->id]);
    }

    // ========== §6.1 — dépense adossée à une activité ==========

    public function test_expense_can_be_submitted_with_an_activity(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        $expenseId = $this->submitExpense(['activity_id' => $activity->id]);

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'activity_id' => $activity->id]);
    }

    public function test_expense_submission_still_works_without_an_activity(): void
    {
        $expenseId = $this->submitExpense();

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'activity_id' => null]);
    }

    public function test_expense_cannot_link_to_an_activity_of_another_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $foreignActivity = Activity::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => 'Transport', 'activity_id' => $foreignActivity->id]
        )->assertStatus(422);
    }

    // ========== §6.2 — pièces jointes multiples ==========

    public function test_submitter_can_attach_multiple_files_to_an_expense(): void
    {
        $expenseId = $this->submitExpense();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/attachments",
            [
                'files' => [
                    UploadedFile::fake()->create('facture.pdf', 100),
                    UploadedFile::fake()->image('recu.jpg'),
                ],
            ]
        )->assertStatus(201);

        $this->assertDatabaseCount('expense_attachments', 2);
    }

    public function test_field_agent_can_only_attach_to_their_own_expense(): void
    {
        $expenseId = $this->submitExpense();

        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/attachments",
            ['files' => [UploadedFile::fake()->create('facture.pdf', 100)]]
        )->assertStatus(403);
    }

    // ========== §6.3 — blocage du dépassement (hard cap) ==========

    public function test_over_budget_expense_still_accepted_when_hard_cap_is_off(): void
    {
        // Défaut false : comportement notificatif historique inchangé.
        $this->submitExpense(['amount' => 150000]);

        $this->assertDatabaseHas('expenses', ['amount' => 150000, 'status' => 'pending']);
    }

    public function test_over_budget_expense_blocked_when_hard_cap_is_on(): void
    {
        $this->budget->update(['enforce_hard_cap' => true]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 150000, 'description' => 'Transport']
        )->assertStatus(422);

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_within_budget_expense_still_accepted_when_hard_cap_is_on(): void
    {
        $this->budget->update(['enforce_hard_cap' => true]);

        $this->submitExpense(['amount' => 90000]);

        $this->assertDatabaseHas('expenses', ['amount' => 90000, 'status' => 'pending']);
    }

    public function test_manager_can_toggle_hard_cap_on_an_existing_budget_line(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}", ['enforce_hard_cap' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.enforce_hard_cap', true);

        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'enforce_hard_cap' => true]);

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}", ['enforce_hard_cap' => false])
            ->assertStatus(200);

        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'enforce_hard_cap' => false]);
    }

    /**
     * Plan §B.9 — code comptable libre sur une ligne budgétaire, à la
     * création comme à la mise à jour.
     */
    public function test_can_set_account_code_at_creation_and_update(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $budgetId = $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", [
            'category' => 'Matériel', 'allocated' => 100000, 'account_code' => '601000',
        ])->assertStatus(201)->assertJsonPath('data.account_code', '601000')->json('data.id');

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$budgetId}", [
            'enforce_hard_cap' => false, 'account_code' => '602000',
        ])->assertStatus(200)->assertJsonPath('data.account_code', '602000');
    }

    public function test_field_agent_cannot_toggle_hard_cap(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}", ['enforce_hard_cap' => true])
            ->assertStatus(403);
    }

    // ========== §6.3 — circuit de réallocation budgétaire ==========

    public function test_reallocation_approval_transfers_allocated_between_lines(): void
    {
        $to = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 50000, 'spent' => 0]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/reallocations", [
            'from_budget_line_id' => $this->budget->id,
            'to_budget_line_id' => $to->id,
            'amount' => 20000,
            'reason' => 'Surcharge logistique',
        ])->assertStatus(201);

        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);
        $reallocationId = BudgetReallocationRequest::query()->first()->id;

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/reallocations/{$reallocationId}", ['action' => 'approve'])
            ->assertStatus(200);

        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'allocated' => 80000]);
        $this->assertDatabaseHas('budget_lines', ['id' => $to->id, 'allocated' => 70000]);
        $this->assertDatabaseHas('budget_reallocation_requests', ['id' => $reallocationId, 'status' => 'approved']);
    }

    public function test_reallocation_rejection_leaves_budget_lines_untouched(): void
    {
        $to = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 50000, 'spent' => 0]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/reallocations", [
            'from_budget_line_id' => $this->budget->id,
            'to_budget_line_id' => $to->id,
            'amount' => 20000,
        ])->assertStatus(201);

        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);
        $reallocationId = BudgetReallocationRequest::query()->first()->id;

        $this->putJson("/api/v1/projects/{$this->project->id}/finance/reallocations/{$reallocationId}", ['action' => 'reject'])
            ->assertStatus(200);

        $this->assertDatabaseHas('budget_lines', ['id' => $this->budget->id, 'allocated' => 100000]);
        $this->assertDatabaseHas('budget_lines', ['id' => $to->id, 'allocated' => 50000]);
        $this->assertDatabaseHas('budget_reallocation_requests', ['id' => $reallocationId, 'status' => 'rejected']);
    }

    public function test_reallocation_amount_cannot_exceed_source_balance(): void
    {
        $to = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 50000, 'spent' => 0]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/reallocations", [
            'from_budget_line_id' => $this->budget->id,
            'to_budget_line_id' => $to->id,
            'amount' => 200000,
        ])->assertStatus(422);
    }

    public function test_field_agent_cannot_request_a_reallocation(): void
    {
        $to = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 50000, 'spent' => 0]);

        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/reallocations", [
            'from_budget_line_id' => $this->budget->id,
            'to_budget_line_id' => $to->id,
            'amount' => 10000,
        ])->assertStatus(403);
    }
}
