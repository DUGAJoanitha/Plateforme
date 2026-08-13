<?php

namespace Tests\Feature\Api;

use App\Models\Goal;
use App\Models\KPI;
use App\Models\LogframeEntry;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LogframeEntryTest extends TestCase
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

    public function test_manager_can_create_and_list_logframe_entries(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id, 'level' => 'global']);
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/logframe", [
            'level' => 'global',
            'goal_id' => $goal->id,
            'kpi_id' => $kpi->id,
            'means_of_verification' => 'Rapports de collecte trimestriels.',
            'assumptions' => 'Le financement est confirmé.',
        ])->assertStatus(201)
            ->assertJsonPath('data.level', 'global')
            ->assertJsonPath('data.goal.title', $goal->title)
            ->assertJsonPath('data.kpi.name', $kpi->name);

        $this->getJson("/api/v1/projects/{$this->project->id}/logframe")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_entry_can_reference_only_a_goal_or_a_kpi(): void
    {
        $goal = Goal::factory()->create(['project_id' => $this->project->id, 'level' => 'specific']);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/logframe", [
            'level' => 'specific',
            'goal_id' => $goal->id,
        ])->assertStatus(201)
            ->assertJsonPath('data.goal.title', $goal->title)
            ->assertJsonPath('data.kpi', null);

        $this->getJson("/api/v1/projects/{$this->project->id}/logframe")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_manager_can_update_and_delete_an_entry(): void
    {
        $entry = LogframeEntry::factory()->create(['project_id' => $this->project->id, 'level' => 'global']);
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/logframe/{$entry->id}", [
            'level' => 'result',
            'kpi_id' => $kpi->id,
            'means_of_verification' => 'Enquêtes de satisfaction.',
        ])->assertStatus(200)
            ->assertJsonPath('data.level', 'result')
            ->assertJsonPath('data.kpi.name', $kpi->name);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/logframe/{$entry->id}")->assertStatus(200);
        $this->assertDatabaseMissing('logframe_entries', ['id' => $entry->id]);
    }

    public function test_field_agent_cannot_manage_logframe(): void
    {
        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/logframe", [
            'level' => 'specific',
        ])->assertStatus(403);

        $this->getJson("/api/v1/projects/{$this->project->id}/logframe")->assertStatus(403);
    }

    public function test_rejects_invalid_level(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/logframe", [
            'level' => 'nope',
        ])->assertStatus(422);
    }
}
