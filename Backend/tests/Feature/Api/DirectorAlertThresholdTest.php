<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Models\ValidationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan §H — second, higher informational threshold: crossing it notifies
 * super_admin (the org's "direction") in addition to the accountant's own
 * courtesy heads-up. Purely informational — never a new approval step, the
 * 2-step ExpensePolicy workflow is untouched regardless of amount.
 */
class DirectorAlertThresholdTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private BudgetLine $budget;
    private User $coordinator;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 10000000, 'spent' => 0]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $this->superAdmin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
    }

    public function test_no_rule_configured_means_no_director_notification_regardless_of_amount(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 9000000, 'description' => 'Achat exceptionnel']
        )->assertStatus(201);

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->superAdmin->id,
            'title' => 'Dépense de montant élevé soumise (pour information)',
        ]);
    }

    public function test_amount_over_the_director_threshold_notifies_super_admin(): void
    {
        ValidationRule::factory()->create([
            'organisation_id' => $this->org->id,
            'active' => true,
            'director_alert_threshold' => 5000000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 6000000, 'description' => 'Achat de véhicules']
        )->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->superAdmin->id,
            'title' => 'Dépense de montant élevé soumise (pour information)',
        ]);

        // Never a new approval step — still exactly 'pending', waiting on
        // the same coordinator-then-accountant workflow as any other amount.
        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'status' => 'pending']);
    }

    public function test_amount_under_the_director_threshold_does_not_notify(): void
    {
        ValidationRule::factory()->create([
            'organisation_id' => $this->org->id,
            'active' => true,
            'director_alert_threshold' => 5000000,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 1000000, 'description' => 'Transport']
        )->assertStatus(201);

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->superAdmin->id,
            'title' => 'Dépense de montant élevé soumise (pour information)',
        ]);
    }

    public function test_an_inactive_rule_never_notifies_even_above_threshold(): void
    {
        ValidationRule::factory()->create([
            'organisation_id' => $this->org->id,
            'active' => false,
            'director_alert_threshold' => 100,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 9000000, 'description' => 'Achat exceptionnel']
        )->assertStatus(201);

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->superAdmin->id,
            'title' => 'Dépense de montant élevé soumise (pour information)',
        ]);
    }

    public function test_the_2step_approval_workflow_is_unaffected_by_the_director_threshold(): void
    {
        ValidationRule::factory()->create([
            'organisation_id' => $this->org->id,
            'active' => true,
            'director_alert_threshold' => 100,
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $expenseId = $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/budgets/{$this->budget->id}/expenses",
            ['amount' => 500000, 'description' => 'Matériel']
        )->json('data.id');

        // super_admin has no special approval power just because they were notified.
        Sanctum::actingAs($this->superAdmin, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/finance/expenses/{$expenseId}/validate")
            ->assertStatus(403);
    }
}
