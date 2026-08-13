<?php

namespace Tests\Feature\Api;

use App\Models\Assumption;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssumptionTest extends TestCase
{
    use RefreshDatabase;

    protected User $coordinator;
    protected User $fieldAgent;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->coordinator = User::factory()->create(['role' => 'coordinator', 'org_id' => $org->id]);
        $this->fieldAgent = User::factory()->create(['role' => 'field_agent', 'org_id' => $org->id]);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_manager_can_list_create_and_list_assumptions(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/assumptions", [
            'description' => 'Le financement est confirmé pour le trimestre.',
            'status' => 'at_risk',
            'contingency_plan' => 'Chercher un financement alternatif.',
        ])->assertStatus(201)
            ->assertJsonPath('data.description', 'Le financement est confirmé pour le trimestre.')
            ->assertJsonPath('data.status', 'at_risk');

        $this->getJson("/api/v1/projects/{$this->project->id}/assumptions")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_defaults_to_valid_status(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/assumptions", [
            'description' => 'Hypothèse simple.',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'valid');
    }

    public function test_status_change_is_traced_in_assumption_history(): void
    {
        $assumption = Assumption::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/assumptions/{$assumption->id}", [
            'status' => 'invalidated',
            'status_change_note' => 'Le partenaire s est retiré du programme.',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'invalidated');

        $this->assertDatabaseHas('assumption_history', [
            'assumption_id' => $assumption->id,
            'old_status' => 'valid',
            'new_status' => 'invalidated',
            'changed_by' => $this->coordinator->id,
            'note' => 'Le partenaire s est retiré du programme.',
        ]);
    }

    public function test_field_agent_cannot_manage_assumptions(): void
    {
        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/assumptions", [
            'description' => 'Interdit.',
        ])->assertStatus(403);

        $this->getJson("/api/v1/projects/{$this->project->id}/assumptions")->assertStatus(403);
    }

    public function test_rejects_invalid_status(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/assumptions", [
            'description' => 'Hypothèse.',
            'status' => 'nope',
        ])->assertStatus(422);
    }

    public function test_delete_removes_assumption_and_history(): void
    {
        $assumption = Assumption::factory()->create(['project_id' => $this->project->id]);
        $assumption->histories()->create([
            'old_status' => 'valid',
            'new_status' => 'at_risk',
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->deleteJson("/api/v1/assumptions/{$assumption->id}")->assertStatus(200);

        $this->assertDatabaseMissing('assumptions', ['id' => $assumption->id]);
        $this->assertDatabaseMissing('assumption_history', ['assumption_id' => $assumption->id]);
    }
}
