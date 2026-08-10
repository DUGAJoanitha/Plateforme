<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Locks in KPIPolicy — the same class of fix already applied to Finance
 * (BudgetLinePolicy/ExpensePolicy): no role should reach a KPI endpoint it
 * isn't explicitly granted, and the dead 'manage_kpis'/'collect_kpis'
 * strings are gone in favour of a real, enforced Policy.
 */
class KPIPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private KPI $kpi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 50]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    // ── store (manual creation is the normal flow — Goals no longer
    // auto-generate a tracking KPI) ─────────────────────────────────────────

    public function test_super_admin_can_store_kpi_directly(): void
    {
        $this->loginAs('super_admin');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'Bénéficiaires formés', 'target_value' => 100, 'unit' => 'personnes', 'frequency' => 'monthly',
        ])->assertStatus(201);
    }

    public function test_coordinator_can_store_kpi_directly(): void
    {
        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'Bénéficiaires formés', 'target_value' => 100, 'unit' => 'personnes', 'frequency' => 'monthly',
        ])->assertStatus(201);
    }

    public function test_se_manager_can_store_kpi_directly(): void
    {
        $this->loginAs('se_manager');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'Bénéficiaires formés', 'target_value' => 100, 'unit' => 'personnes', 'frequency' => 'monthly',
        ])->assertStatus(201);
    }

    public function test_field_agent_cannot_store_kpi(): void
    {
        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'x', 'target_value' => 100, 'unit' => 'x', 'frequency' => 'monthly',
        ])->assertStatus(403);
    }

    public function test_accountant_cannot_store_kpi(): void
    {
        $this->loginAs('accountant');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'x', 'target_value' => 100, 'unit' => 'x', 'frequency' => 'monthly',
        ])->assertStatus(403);
    }

    public function test_donor_cannot_store_kpi(): void
    {
        $this->loginAs('partner');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'x', 'target_value' => 100, 'unit' => 'x', 'frequency' => 'monthly',
        ])->assertStatus(403);
    }

    // ── update ───────────────────────────────────────────────────────────

    public function test_coordinator_can_update_kpi(): void
    {
        $this->loginAs('coordinator');
        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}", ['name' => 'Renamed'])
            ->assertStatus(200);
    }

    public function test_field_agent_cannot_update_kpi(): void
    {
        $this->loginAs('field_agent');
        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}", ['name' => 'x'])
            ->assertStatus(403);
    }

    public function test_donor_cannot_update_kpi(): void
    {
        $this->loginAs('partner');
        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}", ['name' => 'x'])
            ->assertStatus(403);
    }

    // ── addMeasure ───────────────────────────────────────────────────────

    public function test_se_manager_can_add_measure(): void
    {
        $this->loginAs('se_manager');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/measures", [
            'value' => 60, 'collected_at' => now()->toDateString(),
        ])->assertStatus(201);
    }

    public function test_coordinator_can_add_measure(): void
    {
        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/measures", [
            'value' => 60, 'collected_at' => now()->toDateString(),
        ])->assertStatus(201);
    }

    public function test_field_agent_cannot_add_measure_directly_even_on_a_visible_kpi(): void
    {
        // Make the KPI visible to this field_agent via the field-collection link
        // (Priority 2), to prove visibility never implies write access.
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'kpi_id' => $this->kpi->id, 'kpi_value_field' => 'value']);
        FieldSubmission::factory()->create(['form_id' => $form->id, 'agent_id' => $agent->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/measures", [
            'value' => 60, 'collected_at' => now()->toDateString(),
        ])->assertStatus(403);
    }

    public function test_accountant_cannot_add_measure(): void
    {
        $this->loginAs('accountant');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/measures", [
            'value' => 60, 'collected_at' => now()->toDateString(),
        ])->assertStatus(403);
    }

    // ── index / history / performance (read) ────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_have_full_read_access(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
            Sanctum::actingAs($user, ['*']);

            $this->getJson("/api/v1/projects/{$this->project->id}/kpis")->assertStatus(200);
            $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/history")->assertStatus(200);
            $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/performance")->assertStatus(200);
        }
    }

    public function test_accountant_cannot_read_kpis(): void
    {
        $this->loginAs('accountant');
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/history")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/performance")->assertStatus(403);
    }

    public function test_partner_cannot_read_kpis_directly(): void
    {
        $this->loginAs('partner');
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/history")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/performance")->assertStatus(403);
    }

    public function test_field_agent_index_returns_only_kpis_linked_to_their_assigned_activities(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'kpi_id' => $this->kpi->id, 'kpi_value_field' => 'value']);
        FieldSubmission::factory()->create(['form_id' => $form->id, 'agent_id' => $agent->id, 'activity_id' => $activity->id]);

        // A second KPI with no field-collection link at all — must stay invisible.
        KPI::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($agent, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/kpis");
        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($this->kpi->id, $response->json('data.0.id'));
    }

    public function test_field_agent_cannot_view_history_of_an_unlinked_kpi(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        Sanctum::actingAs($agent, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/history")->assertStatus(403);
    }

    // ── destroy ──────────────────────────────────────────────────────────

    public function test_coordinator_can_delete_kpi(): void
    {
        $this->loginAs('coordinator');
        $this->deleteJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}")->assertStatus(200);
    }

    public function test_se_manager_cannot_delete_kpi(): void
    {
        $this->loginAs('se_manager');
        $this->deleteJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}")->assertStatus(403);
    }

    public function test_field_agent_cannot_delete_kpi(): void
    {
        $this->loginAs('field_agent');
        $this->deleteJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}")->assertStatus(403);
    }
}
