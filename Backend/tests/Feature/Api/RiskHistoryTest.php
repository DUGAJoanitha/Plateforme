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
 * Priority 7: every status transition on a Risk is logged automatically —
 * no manual bookkeeping, no gap for 'occurred'/'closed' specifically.
 */
class RiskHistoryTest extends TestCase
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

    public function test_status_change_creates_a_history_row(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'identified']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'monitoring'])->assertStatus(200);

        $this->assertDatabaseHas('risk_histories', [
            'risk_id' => $risk->id,
            'previous_status' => 'identified',
            'new_status' => 'monitoring',
            'changed_by' => $this->coordinator->id,
        ]);
    }

    public function test_transition_to_occurred_is_logged(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'monitoring']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'occurred'])->assertStatus(200);

        $this->assertDatabaseHas('risk_histories', [
            'risk_id' => $risk->id,
            'previous_status' => 'monitoring',
            'new_status' => 'occurred',
        ]);
    }

    public function test_transition_to_closed_is_logged_and_sets_closed_at(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'mitigated']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'closed']);
        $response->assertStatus(200);
        $this->assertNotNull($response->json('data.closed_at'));

        $this->assertDatabaseHas('risk_histories', [
            'risk_id' => $risk->id,
            'previous_status' => 'mitigated',
            'new_status' => 'closed',
        ]);
    }

    public function test_updating_a_non_status_field_creates_no_history_row(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'identified']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['mitigation' => 'Nouveau plan'])->assertStatus(200);

        $this->assertDatabaseCount('risk_histories', 0);
    }

    public function test_note_is_recorded_when_provided(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'identified']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", [
            'status' => 'mitigated',
            'status_change_note' => 'Plan de mitigation validé avec le fournisseur.',
        ])->assertStatus(200);

        $this->assertDatabaseHas('risk_histories', [
            'risk_id' => $risk->id,
            'note' => 'Plan de mitigation validé avec le fournisseur.',
        ]);
    }

    public function test_show_endpoint_includes_history(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'identified']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'monitoring']);
        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'mitigated']);

        $response = $this->getJson("/api/v1/risks/{$risk->id}");
        $response->assertStatus(200)->assertJsonCount(2, 'data.history');
    }

    public function test_multiple_transitions_each_create_their_own_row(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id, 'status' => 'identified']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'monitoring']);
        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'occurred']);
        $this->putJson("/api/v1/risks/{$risk->id}", ['status' => 'closed']);

        $this->assertDatabaseCount('risk_histories', 3);
    }
}
