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

    // ========== Hiérarchie Objectif -> Activité -> Ligne budgétaire ==========
    // Le comptable peut, à la création d'une ligne, rattacher directement
    // les activités qui l'utiliseront (direction inverse d'Activity.budget_line_id,
    // qui existait déjà — voir §6.1 ci-dessus).

    public function test_creating_a_budget_line_can_link_activities_to_it(): void
    {
        $activityA = Activity::factory()->create(['project_id' => $this->project->id]);
        $activityB = Activity::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $budgetId = $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", [
            'category' => 'Carburant mission terrain',
            'allocated' => 500000,
            'activity_ids' => [$activityA->id, $activityB->id],
        ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('activities', ['id' => $activityA->id, 'budget_line_id' => $budgetId]);
        $this->assertDatabaseHas('activities', ['id' => $activityB->id, 'budget_line_id' => $budgetId]);
    }

    public function test_creating_a_budget_line_without_activity_ids_links_nothing(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", [
            'category' => 'Logistique',
            'allocated' => 100000,
        ])->assertStatus(201);

        $this->assertDatabaseCount('activities', 0);
    }

    public function test_cannot_link_a_budget_line_to_an_activity_from_another_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $foreignActivity = Activity::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", [
            'category' => 'Logistique',
            'allocated' => 100000,
            'activity_ids' => [$foreignActivity->id],
        ])->assertStatus(422);
    }

    /**
     * GET .../activities previously never exposed budget_line_id at all —
     * write-only from this endpoint's perspective, even though the frontend
     * edit form (openEditActivity()) reads it straight from this response to
     * pre-fill the budget-line dropdown, so an activity with a real link
     * always looked unlinked the moment you reopened its edit form.
     */
    public function test_activity_list_exposes_its_linked_budget_line(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/budgets", [
            'category' => 'Carburant',
            'allocated' => 200000,
            'activity_ids' => [$activity->id],
        ])->assertStatus(201);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/activities")->assertStatus(200);
        $row = collect($response->json('data'))->firstWhere('id', $activity->id);

        $this->assertNotNull($row['budget_line_id']);
        $this->assertSame('Carburant', $row['budget_line']['category']);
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

    /**
     * Le bailleur doit pouvoir "vérifier visuellement les factures d'achat
     * validées" (cahier des charges) — un lien réel, pas juste un compteur.
     * Le coordinateur/responsable S&E, eux, ne voient jamais le contenu des
     * pièces jointes (seulement leur existence, via has_proof côté dépense).
     */
    public function test_partner_and_accountant_see_attachment_urls_but_coordinator_does_not(): void
    {
        $expenseId = $this->submitExpense();
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/attachments",
            ['files' => [UploadedFile::fake()->create('facture.pdf', 100)]]
        )->assertStatus(201);

        // Approval must come from a coordinator OTHER than the submitter —
        // self-approval is refused (ExpensePolicy::approve()).
        $approvingCoordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($approvingCoordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/approve")->assertStatus(200);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")->assertStatus(200);

        $accountantView = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses?status=validated")->json('data.0');
        $this->assertNotNull($accountantView['attachments'][0]['url']);

        $partner = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        $this->project->members()->attach($partner->id);
        Sanctum::actingAs($partner, ['*']);
        $partnerView = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data.0');
        $this->assertNotNull($partnerView['attachments'][0]['url']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $coordinatorView = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses?status=validated")->json('data.0');
        $this->assertArrayNotHasKey('url', $coordinatorView['attachments'][0]);
        $this->assertArrayNotHasKey('file_path', $coordinatorView['attachments'][0]);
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
