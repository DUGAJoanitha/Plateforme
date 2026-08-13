<?php

namespace Tests\Feature\Api;

use App\Models\Funder;
use App\Models\FunderTranche;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectFunder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan (fiche projet/finance avancée) §B.6 — plan de financement
 * multi-bailleurs et tranches de versement.
 */
class FunderTest extends TestCase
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

    public function test_coordinator_can_add_a_new_funder_by_name(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/funders", [
            'funder_name' => 'Union Européenne',
            'funder_country' => 'Belgique',
            'contribution_amount' => 3000000,
            'contribution_percent' => 60,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.funder.name', 'Union Européenne')
            ->assertJsonPath('data.contribution_amount', '3000000.00');

        $this->assertDatabaseHas('funders', ['name' => 'Union Européenne', 'org_id' => $this->org->id]);
        $this->assertDatabaseHas('project_funders', ['project_id' => $this->project->id]);
    }

    public function test_a_single_funder_can_finance_multiple_projects(): void
    {
        $funder = Funder::create(['org_id' => $this->org->id, 'name' => 'Banque Mondiale']);
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_id' => $funder->id, 'contribution_percent' => 40])
            ->assertStatus(201);
        $this->postJson("/api/v1/projects/{$otherProject->id}/funders", ['funder_id' => $funder->id, 'contribution_percent' => 100])
            ->assertStatus(201);

        $this->assertSame(2, $funder->fresh()->projectFunders()->count());
    }

    public function test_cannot_add_the_same_funder_twice_to_a_project(): void
    {
        $funder = Funder::create(['org_id' => $this->org->id, 'name' => 'USAID']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_id' => $funder->id])
            ->assertStatus(201);
        $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_id' => $funder->id])
            ->assertStatus(422);
    }

    public function test_field_agent_cannot_add_a_funder(): void
    {
        $this->loginAs('field_agent');

        $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'x'])
            ->assertStatus(403);
    }

    public function test_partner_can_list_funders_only_for_their_own_project(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'Ambassade de France'])
            ->assertStatus(201);

        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);

        $partner = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        $this->project->members()->attach($partner->id);
        Sanctum::actingAs($partner, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/funders")->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/projects/{$otherProject->id}/funders")->assertStatus(403);
    }

    public function test_can_track_tranches_and_receipt_status(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", [
            'funder_name' => 'Coopération Suisse',
            'contribution_amount' => 5000000,
        ])->json('data.id');

        $tranche1 = $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches", [
            'label' => 'Tranche 1',
            'expected_amount' => 2500000,
        ])->assertStatus(201)->json('data');

        $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches", [
            'label' => 'Tranche 2',
            'expected_amount' => 2500000,
            'condition_note' => 'Conditionnée par le rapport intermédiaire',
        ])->assertStatus(201);

        // The accountant records the receipt of tranche 1.
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches/{$tranche1['id']}", [
            'status' => 'received',
            'received_amount' => 2500000,
            'received_date' => now()->toDateString(),
        ])->assertStatus(200)->assertJsonPath('data.status', 'received');

        $projectFunder = ProjectFunder::find($projectFunderId);
        $this->assertSame(2500000.0, $projectFunder->total_received);
    }

    public function test_accountant_cannot_edit_tranche_structure_only_receipt(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'ONG X'])
            ->json('data.id');
        $trancheId = $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches", [
            'label' => 'Tranche 1', 'expected_amount' => 100000,
        ])->json('data.id');

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        // Receipt fields: allowed.
        $this->putJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches/{$trancheId}", [
            'status' => 'received', 'received_amount' => 100000,
        ])->assertStatus(200);

        // Structural field (label): not allowed for accountant.
        $this->putJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches/{$trancheId}", [
            'label' => 'Renommée',
        ])->assertStatus(403);
    }

    public function test_field_agent_cannot_record_a_tranche_receipt(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $projectFunderId = $this->postJson("/api/v1/projects/{$this->project->id}/funders", ['funder_name' => 'ONG Y'])
            ->json('data.id');
        $trancheId = $this->postJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches", [
            'label' => 'Tranche 1', 'expected_amount' => 100000,
        ])->json('data.id');

        $this->loginAs('field_agent');
        $this->putJson("/api/v1/projects/{$this->project->id}/funders/{$projectFunderId}/tranches/{$trancheId}", [
            'status' => 'received', 'received_amount' => 100000,
        ])->assertStatus(403);
    }
}
