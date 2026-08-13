<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Locks in RiskPolicy — the same class of fix already applied to Finance/KPI/
 * Field: no role should reach a Risk endpoint it isn't explicitly granted.
 * Unlike KPI/Field, this module has no partial access for any role — it's
 * coordinator/se_manager/super_admin only, full stop. partner never sees raw
 * risk detail through any endpoint (an aggregate-only replacement exists
 * separately, see Priority 4).
 */
class RiskPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Risk $risk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->risk = Risk::factory()->create(['project_id' => $this->project->id, 'probability' => 3, 'impact' => 3]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        // partner/bailleur is scoped to project(s) it funds (authorizeProject);
        // membership is a no-op for every other role, which stays org-scoped.
        $this->project->members()->syncWithoutDetaching([$user->id]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    // ── store ────────────────────────────────────────────────────────────

    private function riskPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Retard fournisseur',
            'description' => 'Retard fournisseur',
            'category' => 'Logistique',
            'probability' => 2,
            'impact' => 2,
        ], $overrides);
    }

    public function test_coordinator_se_manager_and_super_admin_can_store_risk(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/risks", $this->riskPayload())
                ->assertStatus(201);
        }
    }

    public function test_field_agent_cannot_store_risk(): void
    {
        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/risks", $this->riskPayload())
            ->assertStatus(403);
    }

    public function test_accountant_cannot_store_risk(): void
    {
        $this->loginAs('accountant');
        $this->postJson("/api/v1/projects/{$this->project->id}/risks", $this->riskPayload())
            ->assertStatus(403);
    }

    public function test_partner_cannot_store_risk(): void
    {
        $this->loginAs('partner');
        $this->postJson("/api/v1/projects/{$this->project->id}/risks", $this->riskPayload())
            ->assertStatus(403);
    }

    // ── show (Priority 6) ───────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_show_risk(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/risks/{$this->risk->id}")
                ->assertStatus(200)
                ->assertJsonPath('data.id', $this->risk->id);
        }
    }

    public function test_field_agent_cannot_show_risk(): void
    {
        $this->loginAs('field_agent');
        $this->getJson("/api/v1/risks/{$this->risk->id}")->assertStatus(403);
    }

    public function test_accountant_cannot_show_risk(): void
    {
        $this->loginAs('accountant');
        $this->getJson("/api/v1/risks/{$this->risk->id}")->assertStatus(403);
    }

    public function test_partner_cannot_show_risk(): void
    {
        $this->loginAs('partner');
        $this->getJson("/api/v1/risks/{$this->risk->id}")->assertStatus(403);
    }

    // ── update ───────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_update_risk(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->putJson("/api/v1/risks/{$this->risk->id}", ['status' => 'monitoring'])
                ->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_update_risk(): void
    {
        $this->loginAs('field_agent');
        $this->putJson("/api/v1/risks/{$this->risk->id}", ['status' => 'monitoring'])->assertStatus(403);
    }

    public function test_accountant_cannot_update_risk(): void
    {
        $this->loginAs('accountant');
        $this->putJson("/api/v1/risks/{$this->risk->id}", ['status' => 'monitoring'])->assertStatus(403);
    }

    public function test_partner_cannot_update_risk(): void
    {
        $this->loginAs('partner');
        $this->putJson("/api/v1/risks/{$this->risk->id}", ['status' => 'monitoring'])->assertStatus(403);
    }

    // ── index (read) ─────────────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_have_full_read_access(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/risks")->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_read_risks(): void
    {
        $this->loginAs('field_agent');
        $this->getJson("/api/v1/projects/{$this->project->id}/risks")->assertStatus(403);
    }

    public function test_accountant_cannot_read_risks(): void
    {
        $this->loginAs('accountant');
        $this->getJson("/api/v1/projects/{$this->project->id}/risks")->assertStatus(403);
    }

    /**
     * Explicit confirmation: partner never reaches raw risk detail
     * (description, mitigation, probability, impact) through this endpoint —
     * a 403 here, not a filtered/redacted 200.
     */
    public function test_partner_cannot_read_risks_directly(): void
    {
        $this->loginAs('partner');
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/risks");

        $response->assertStatus(403);
        $response->assertJsonMissing(['description' => $this->risk->description]);
    }

    // ── destroy ──────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_delete_risk(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $risk = Risk::factory()->create(['project_id' => $this->project->id]);
            $this->loginAs($role);
            $this->deleteJson("/api/v1/risks/{$risk->id}")->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_delete_risk(): void
    {
        $this->loginAs('field_agent');
        $this->deleteJson("/api/v1/risks/{$this->risk->id}")->assertStatus(403);
    }

    public function test_accountant_cannot_delete_risk(): void
    {
        $this->loginAs('accountant');
        $this->deleteJson("/api/v1/risks/{$this->risk->id}")->assertStatus(403);
    }

    public function test_partner_cannot_delete_risk(): void
    {
        $this->loginAs('partner');
        $this->deleteJson("/api/v1/risks/{$this->risk->id}")->assertStatus(403);
    }

    // ── summary (Priority 4: aggregate-only replacement for partner) ────

    public function test_partner_can_read_the_aggregate_summary_but_never_raw_detail(): void
    {
        $this->loginAs('partner');
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/risks/summary");

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['active_risks_count', 'critical_or_high_count']]);
        $response->assertJsonMissing(['description' => $this->risk->description]);
    }

    public function test_coordinator_se_manager_and_super_admin_can_read_summary(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/risks/summary")->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_read_summary(): void
    {
        $this->loginAs('field_agent');
        $this->getJson("/api/v1/projects/{$this->project->id}/risks/summary")->assertStatus(403);
    }

    public function test_accountant_cannot_read_summary(): void
    {
        $this->loginAs('accountant');
        $this->getJson("/api/v1/projects/{$this->project->id}/risks/summary")->assertStatus(403);
    }
}
