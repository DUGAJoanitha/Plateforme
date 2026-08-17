<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateRiskMitigationPlanJob;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RiskTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_can_create_and_list_risks(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Retard fournisseur matériel',
            'description' => 'Retard de livraison matériel',
            'category' => 'Logistique',
            'probability' => 4,
            'impact' => 5,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.score', 20)
            ->assertJsonPath('data.risk_level', 'CRITICAL')
            ->assertJsonPath('data.status', 'identified') // DB default must reflect in the create response, not just in the DB row
            ->assertJsonPath('data.identified_by', $this->user->id);

        $this->assertNotNull($response->json('data.identified_at'));

        Sanctum::actingAs($this->user, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/risks")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    /**
     * The mitigation plan is never left blank for a human to compose — it's
     * generated automatically the moment the risk exists (see
     * AIService::generateMitigationPlan()), even for a manually-declared risk.
     */
    public function test_mitigation_plan_is_generated_automatically_on_creation(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Retard fournisseur matériel',
            'description' => 'Retard de livraison matériel',
            'category' => 'Logistique',
            'probability' => 4,
            'impact' => 5,
        ]);

        $response->assertStatus(201);
        $this->assertNotNull($response->json('data.mitigation'));
        $this->assertNotSame('', $response->json('data.mitigation'));
    }

    /**
     * Locks in the fix for a real duplicate-risk bug found while testing
     * live: generateMitigationPlan() calls a real LLM and can take several
     * seconds — running it inline blocked the HTTP response long enough that
     * a client timing out and retrying could create the same risk twice
     * (confirmed by reproducing it against the running dev server). Moving
     * it to a dispatched job means store() returns as soon as the Risk row
     * exists, well before a client-side timeout could plausibly fire.
     */
    public function test_mitigation_generation_is_dispatched_as_a_job_not_called_inline(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Retard fournisseur matériel',
            'description' => 'Retard de livraison matériel',
            'category' => 'Logistique',
            'probability' => 4,
            'impact' => 5,
        ])->assertStatus(201);

        Queue::assertPushed(GenerateRiskMitigationPlanJob::class, 1);
    }

    public function test_cannot_create_risk_for_other_org_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => Organisation::factory()->create()->id]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$otherProject->id}/risks", [
            'title' => 'Test',
            'description' => 'Test',
            'category' => 'Technique',
            'probability' => 1,
            'impact' => 1,
        ])->assertStatus(403);
    }

    public function test_can_update_and_delete_risk(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'probability' => 2, 'impact' => 2]);
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'mitigated'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'mitigated');

        Sanctum::actingAs($this->user, ['*']);
        $this->deleteJson("/api/v1/risks/{$risk->id}")->assertStatus(200);
        $this->assertDatabaseMissing('risks', ['id' => $risk->id]);
    }

    // ── B1 — propriétaire de risque ─────────────────────────────────────────

    public function test_can_assign_and_read_back_a_risk_owner(): void
    {
        $owner = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Rupture de stock intrants',
            'description' => 'x',
            'category' => 'Logistique',
            'probability' => 3,
            'impact' => 3,
            'owner_id' => $owner->id,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.owner_id', $owner->id)
            ->assertJsonPath('data.owner.name', $owner->name);

        // The index() listing must also expose the owner (used by the risk list UI), not just show().
        $this->getJson("/api/v1/projects/{$this->project->id}/risks")
            ->assertJsonPath('data.0.owner.name', $owner->name);
    }

    // ── B2 — courbe de tendance du score de risque ──────────────────────────

    public function test_score_history_endpoint_returns_stored_snapshots(): void
    {
        \App\Models\RiskScoreHistory::create(['project_id' => $this->project->id, 'risk_score' => 20, 'risk_level' => 'LOW']);
        \App\Models\RiskScoreHistory::create(['project_id' => $this->project->id, 'risk_score' => 65, 'risk_level' => 'HIGH']);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/risks/score-history")
            ->assertStatus(200);

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(20.0, (float) $response->json('data.0.risk_score'));
        $this->assertSame(65.0, (float) $response->json('data.1.risk_score'));
    }

    public function test_score_history_is_scoped_to_the_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->project->org_id]);
        \App\Models\RiskScoreHistory::create(['project_id' => $otherProject->id, 'risk_score' => 90, 'risk_level' => 'CRITICAL']);

        Sanctum::actingAs($this->user, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/risks/score-history")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    // ── A7/B5 — moteur de recommandations basé sur l'historique (version simple) ──

    public function test_a_resolution_note_can_be_recorded_when_closing_a_risk(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'monitoring']);
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", [
            'status' => 'closed',
            'resolution_note' => 'Changement de fournisseur logistique.',
        ])->assertStatus(200);

        $this->assertSame('Changement de fournisseur logistique.', $risk->fresh()->resolution_note);
    }

    public function test_closing_a_risk_without_a_resolution_note_is_never_blocked(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'monitoring']);
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'closed'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'closed');
    }

    public function test_mitigation_plan_references_a_similar_past_resolution_in_mock_mode(): void
    {
        $resolved = Risk::factory()->create([
            'project_id' => $this->project->id,
            'category' => 'Logistique',
            'title' => 'Retard de livraison de kits sanitaires',
            'status' => 'closed',
            'closed_at' => now()->subDays(10),
            'resolution_note' => 'Changement de fournisseur pour un acteur local plus rapide.',
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Retard de livraison de matériel médical',
            'description' => 'x',
            'category' => 'Logistique',
            'probability' => 4,
            'impact' => 4,
        ]);

        $mitigation = $response->json('data.mitigation');
        $this->assertStringContainsString($resolved->title, $mitigation);
        $this->assertStringContainsString('Changement de fournisseur pour un acteur local plus rapide.', $mitigation);
    }

    public function test_mitigation_plan_ignores_a_resolved_risk_from_a_different_category(): void
    {
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'category' => 'Financier',
            'status' => 'closed',
            'closed_at' => now()->subDays(5),
            'resolution_note' => 'Réallocation budgétaire.',
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/risks", [
            'title' => 'Retard fournisseur',
            'description' => 'x',
            'category' => 'Logistique',
            'probability' => 3,
            'impact' => 3,
        ]);

        $this->assertStringNotContainsString('Réallocation budgétaire.', $response->json('data.mitigation'));
    }
}
