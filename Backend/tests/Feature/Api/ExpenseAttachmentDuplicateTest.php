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

/**
 * Plan §E — détection de doublons de justificatifs entre dépenses (même
 * mécanisme de hash que FieldSubmission::photo_hashes, appliqué à
 * ExpenseAttachment). Jamais bloquant : seulement une alerte visible au
 * comptable avant sa décision de paiement.
 */
class ExpenseAttachmentDuplicateTest extends TestCase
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

    private function submitExpense(string $description = 'Transport'): int
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        return $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 5000, 'description' => $description]
        )->json('data.id');
    }

    private function attach(int $expenseId, string $filename, string $content): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/attachments",
            ['files' => [UploadedFile::fake()->createWithContent($filename, $content)]]
        )->assertStatus(201);
    }

    public function test_the_exact_same_file_reused_on_two_expenses_is_flagged(): void
    {
        $expenseA = $this->submitExpense('Carburant');
        $expenseB = $this->submitExpense('Fournitures');
        $sameBytes = "%PDF-1.4 identical receipt content\n";

        $this->attach($expenseA, 'facture.pdf', $sameBytes);
        $this->attach($expenseB, 'facture-recopiee.pdf', $sameBytes);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');

        $rowA = collect($expenses)->firstWhere('id', $expenseA);
        $rowB = collect($expenses)->firstWhere('id', $expenseB);
        $this->assertNotEmpty($rowA['duplicate_attachment_warning']);
        $this->assertNotEmpty($rowB['duplicate_attachment_warning']);
    }

    public function test_different_files_are_never_flagged(): void
    {
        $expenseA = $this->submitExpense('Carburant');
        $expenseB = $this->submitExpense('Fournitures');

        $this->attach($expenseA, 'facture-a.pdf', 'Contenu unique A');
        $this->attach($expenseB, 'facture-b.pdf', 'Contenu unique B, totalement différent');

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');

        foreach ($expenses as $row) {
            $this->assertArrayNotHasKey('duplicate_attachment_warning', $row);
        }
    }

    public function test_submitting_a_duplicate_never_blocks_the_upload(): void
    {
        $expenseA = $this->submitExpense();
        $expenseB = $this->submitExpense();
        $sameBytes = 'identical bytes';

        $this->attach($expenseA, 'a.pdf', $sameBytes);

        // Still 201 — never blocked, see attach()'s own assertStatus(201).
        $this->attach($expenseB, 'b.pdf', $sameBytes);

        $this->assertDatabaseCount('expense_attachments', 2);
    }

    public function test_coordinator_never_sees_the_duplicate_warning(): void
    {
        $expenseA = $this->submitExpense('Carburant');
        $expenseB = $this->submitExpense('Fournitures');
        $sameBytes = 'identical bytes for coordinator visibility test';

        $this->attach($expenseA, 'a.pdf', $sameBytes);
        $this->attach($expenseB, 'b.pdf', $sameBytes);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');
        foreach ($expenses as $row) {
            $this->assertArrayNotHasKey('duplicate_attachment_warning', $row);
        }
    }

    public function test_a_file_reused_on_the_same_expense_alone_is_not_flagged(): void
    {
        $expenseId = $this->submitExpense();
        $sameBytes = 'same file attached twice to its own expense';

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/attachments",
            ['files' => [
                UploadedFile::fake()->createWithContent('a.pdf', $sameBytes),
                UploadedFile::fake()->createWithContent('a-copy.pdf', $sameBytes),
            ]]
        )->assertStatus(201);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');
        $this->assertArrayNotHasKey('duplicate_attachment_warning', $expenses[0]);
    }
}
