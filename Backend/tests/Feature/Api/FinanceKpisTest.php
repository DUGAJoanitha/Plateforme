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
 * "KPI Budgétaires et Financiers" (catégorie 2) : taux d'exécution budgétaire
 * et prévision budgétaire vs réel existaient déjà (FinanceController::summary
 * / AIService::forecastBudget) — ce fichier couvre les 2 métriques ajoutées
 * cette itération : écart budgétaire (% de dépassement) et délai de
 * validation des dépenses.
 */
class FinanceKpisTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $coordinator;
    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $this->accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
    }

    /**
     * The envelope set at project creation (budget_total) and the sum of
     * budget lines actually created are two different numbers until every
     * FCFA has been broken down into a line — the summary must expose both
     * instead of only the line total, which used to make the envelope
     * entered at creation look like it had vanished on the Finance page.
     */
    public function test_summary_exposes_the_project_budget_envelope_distinct_from_allocated_lines(): void
    {
        // Line created BEFORE budget_total is set: setting budget_total on a
        // project with zero lines auto-seeds a "Budget général" line worth
        // the full envelope (see Project::booted()), which would make the
        // two figures equal instead of demonstrating that they legitimately
        // diverge — e.g. the coordinator raises the envelope later without
        // revisiting Finance to allocate the difference into a line.
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 3000000, 'spent' => 0]);
        $this->project->update(['budget_total' => 12000000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200)->json();

        $this->assertEquals(3000000, $data['summary']['total_budget']);
        $this->assertEquals(12000000, $data['summary']['project_budget_envelope']);
    }

    public function test_overrun_percentage_is_zero_when_within_budget(): void
    {
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 70000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200)->json();

        $this->assertEquals(0, $data['summary']['overrun_percentage']);
    }

    public function test_overrun_percentage_reflects_project_wide_overspend(): void
    {
        // 10M allocated, 11.2M spent -> 12% over.
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000000, 'spent' => 11200000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200)->json();

        $this->assertEquals(12.0, $data['summary']['overrun_percentage']);
    }

    public function test_budget_line_overrun_percentage_exposed_per_line(): void
    {
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 150000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/budgets")->assertStatus(200)->json('data');

        $this->assertEquals(50.0, $data[0]['overrun_percentage']);
    }

    public function test_avg_validation_delay_hours_across_processed_expenses(): void
    {
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000000, 'spent' => 0]);

        // Validated 10h after submission.
        $e1 = Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 5000, 'status' => 'validated']);
        \DB::table('expenses')->where('id', $e1->id)->update([
            'created_at' => now()->subHours(10),
            'validated_at' => now(),
        ]);

        // Rejected 30h after submission.
        $e2 = Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 5000, 'status' => 'rejected']);
        \DB::table('expenses')->where('id', $e2->id)->update([
            'created_at' => now()->subHours(30),
            'validated_at' => now(),
        ]);

        // Still pending — must not count (validated_at is null).
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 5000, 'status' => 'pending']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200)->json();

        $this->assertEquals(20.0, $data['summary']['avg_validation_delay_hours']);
    }

    public function test_avg_validation_delay_above_threshold_only_counts_high_value_expenses(): void
    {
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000000, 'spent' => 0]);

        // Below the default 500 000 threshold, delayed 100h — must be excluded from the "above threshold" average.
        $small = Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 10000, 'status' => 'validated']);
        \DB::table('expenses')->where('id', $small->id)->update(['created_at' => now()->subHours(100), 'validated_at' => now()]);

        // Above threshold, delayed 40h.
        $big = Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 600000, 'status' => 'validated']);
        \DB::table('expenses')->where('id', $big->id)->update(['created_at' => now()->subHours(40), 'validated_at' => now()]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200)->json();

        $this->assertEquals(500000, $data['summary']['validation_threshold']);
        $this->assertEquals(40.0, $data['summary']['avg_validation_delay_hours_above_threshold']);
        // Overall average still includes both.
        $this->assertEquals(70.0, $data['summary']['avg_validation_delay_hours']);
    }

    public function test_validation_delay_fields_are_null_when_no_expense_processed_yet(): void
    {
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000, 'spent' => 0]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/finance/summary")->assertStatus(200)->json();

        $this->assertNull($data['summary']['avg_validation_delay_hours']);
        $this->assertNull($data['summary']['avg_validation_delay_hours_above_threshold']);
    }
}
