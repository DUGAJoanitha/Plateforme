<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan §D — règles d'éligibilité bailleur (FunderEligibilityRule +
 * FunderEligibilityService) : jamais bloquantes, une violation détectée à
 * la soumission d'une dépense devient une alerte informative
 * (Expense::eligibility_warnings) visible au comptable avant sa décision.
 */
class FunderEligibilityRuleTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    // ── CRUD ─────────────────────────────────────────────────────────────

    public function test_accountant_can_add_a_forbidden_keyword_rule(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'Union Européenne'])
            ->json('data.id');

        $this->loginAs('accountant');
        $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/eligibility-rules", [
            'rule_type' => 'forbidden_keyword',
            'keywords' => ['alcool', 'boisson alcoolisée'],
            'message' => "Les boissons alcoolisées ne sont jamais éligibles sur les fonds de l'UE.",
        ])->assertStatus(201)->assertJsonPath('data.rule_type', 'forbidden_keyword');

        $this->assertDatabaseCount('funder_eligibility_rules', 1);
    }

    public function test_accountant_can_add_an_amount_cap_rule(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'USAID'])
            ->json('data.id');

        $this->loginAs('accountant');
        $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/eligibility-rules", [
            'rule_type' => 'amount_cap',
            'max_amount' => 500,
            'message' => 'Tout achat > 500 exige une facture normalisée et 3 devis comparatifs.',
        ])->assertStatus(201)->assertJsonPath('data.config_json.max_amount', 500);
    }

    public function test_field_agent_cannot_manage_eligibility_rules(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'GIZ'])
            ->json('data.id');

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/eligibility-rules", [
            'rule_type' => 'amount_cap', 'max_amount' => 100, 'message' => 'x',
        ])->assertStatus(403);
    }

    public function test_coordinator_can_remove_a_rule(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'AFD'])
            ->json('data.id');
        $ruleId = $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/eligibility-rules", [
            'rule_type' => 'amount_cap', 'max_amount' => 100, 'message' => 'x',
        ])->json('data.id');

        $this->deleteJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/eligibility-rules/{$ruleId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('funder_eligibility_rules', ['id' => $ruleId]);
    }

    // ── Évaluation à la soumission d'une dépense ────────────────────────

    private function fundProjectWithRule(array $ruleOverrides): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'Union Européenne'])
            ->json('data.id');
        $this->loginAs('accountant');
        $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/eligibility-rules", $ruleOverrides)
            ->assertStatus(201);
    }

    public function test_a_forbidden_keyword_in_the_description_produces_a_warning_never_a_block(): void
    {
        $this->fundProjectWithRule([
            'rule_type' => 'forbidden_keyword',
            'keywords' => ['alcool'],
            'message' => 'Alcool non éligible.',
        ]);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 15000, 'description' => "Achat d'alcool pour le pot de clôture"]
        );

        // Never blocked — still 201.
        $response->assertStatus(201);
        $this->assertDatabaseHas('expenses', ['id' => $response->json('data.id')]);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');
        $this->assertNotEmpty($expenses[0]['eligibility_warnings']);
        $this->assertStringContainsString('Alcool non éligible', $expenses[0]['eligibility_warnings'][0]);
    }

    public function test_amount_within_a_cap_produces_no_warning(): void
    {
        $this->fundProjectWithRule([
            'rule_type' => 'amount_cap',
            'max_amount' => 500000,
            'message' => 'Devis comparatifs requis.',
        ]);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 200000, 'description' => 'Transport']
        )->json('data.id');

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'eligibility_warnings' => null]);
    }

    public function test_amount_over_the_cap_produces_a_warning(): void
    {
        $this->fundProjectWithRule([
            'rule_type' => 'amount_cap',
            'max_amount' => 500000,
            'message' => 'Devis comparatifs requis au-delà de 500 000.',
        ]);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 2000000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 700000, 'description' => 'Ordinateurs portables']
        )->json('data.id');

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');
        $expense = collect($expenses)->firstWhere('id', $expenseId);
        $this->assertNotEmpty($expense['eligibility_warnings']);
    }

    public function test_project_without_a_funder_produces_no_warnings(): void
    {
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 15000, 'description' => "Achat d'alcool"]
        )->json('data.id');

        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'eligibility_warnings' => null]);
    }

    public function test_field_agent_never_sees_eligibility_warnings_on_their_own_submission(): void
    {
        $this->fundProjectWithRule([
            'rule_type' => 'forbidden_keyword',
            'keywords' => ['alcool'],
            'message' => 'Alcool non éligible.',
        ]);
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 100000]);

        $agent = $this->loginAs('field_agent');
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$budget->id}/expenses",
            ['amount' => 15000, 'description' => "Achat d'alcool pour le pot de clôture"]
        )->json('data.id');

        Sanctum::actingAs($agent, ['*']);
        $expenses = $this->getJson("/api/v1/projects/{$this->project->id}/finance/expenses")->json('data');
        $this->assertArrayNotHasKey('eligibility_warnings', $expenses[0]);
    }
}
