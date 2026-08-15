<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cahier des charges 5.4: "Achat matériel" doit être terminée avant
 * "Déploiement terrain" — le système bloque automatiquement la phase
 * suivante si l'achat n'est pas validé. Activity::depends_on/isBlocked()
 * already existed but were purely informational (read anywhere, enforced
 * nowhere) — this locks in the actual server-side rejection across every
 * action that can move a dependent activity forward: updateProgress(),
 * toggleCompletion(), complete(), and the general update().
 */
class ActivityDependencyBlockingTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $coordinator;
    private Activity $prerequisite;
    private Activity $dependent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);

        $this->prerequisite = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Achat matériel',
            'status' => 'in_progress',
        ]);
        $this->dependent = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Déploiement terrain',
            'status' => 'pending',
            'progress' => 0,
            'depends_on' => $this->prerequisite->id,
            'responsible_id' => $this->coordinator->id,
        ]);
    }

    // ── updateProgress ───────────────────────────────────────────────────

    public function test_progress_is_rejected_while_the_dependency_is_unfinished(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/progress",
            ['progress' => 10]
        );

        $response->assertStatus(422);
        $this->assertStringContainsString('Achat matériel', $response->json('message'));
        $this->assertDatabaseHas('activities', ['id' => $this->dependent->id, 'progress' => 0]);
    }

    public function test_resetting_progress_to_zero_is_never_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/progress",
            ['progress' => 0]
        )->assertStatus(200);
    }

    public function test_progress_is_allowed_once_the_dependency_is_completed(): void
    {
        $this->prerequisite->update(['status' => 'completed']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/progress",
            ['progress' => 10]
        )->assertStatus(200);
    }

    // ── toggleCompletion ─────────────────────────────────────────────────

    public function test_toggle_completion_is_rejected_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/toggle-completion")
            ->assertStatus(422);
        $this->assertDatabaseHas('activities', ['id' => $this->dependent->id, 'status' => 'pending']);
    }

    public function test_toggle_completion_succeeds_once_the_dependency_is_completed(): void
    {
        $this->prerequisite->update(['status' => 'completed']);
        // The dependent starts 'pending' (see setUp) — a still-pending
        // activity can't jump straight to 'completed' regardless of its
        // dependency (see ActivityStatusEndpointTest::
        // test_cannot_jump_directly_from_pending_to_completed), so it has to
        // move to 'in_progress' first, same as any real workflow.
        $this->dependent->update(['status' => 'in_progress']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');
    }

    /**
     * Un-completing (already completed, toggling back to in_progress) is
     * never blocked by a dependency — only forward progress is.
     */
    public function test_un_completing_is_never_blocked_even_if_the_dependency_regresses(): void
    {
        $this->prerequisite->update(['status' => 'completed']);
        $this->dependent->update(['status' => 'completed', 'progress' => 100]);

        // The prerequisite is later reopened — the dependent stays blocked
        // for further forward progress, but reversing its own completion
        // must still be allowed.
        $this->prerequisite->update(['status' => 'in_progress']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/toggle-completion")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress');
    }

    // ── complete() ───────────────────────────────────────────────────────

    public function test_complete_endpoint_is_rejected_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}/complete")
            ->assertStatus(422);
    }

    // ── general update() ─────────────────────────────────────────────────

    public function test_update_rejects_setting_status_to_in_progress_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}",
            ['status' => 'in_progress']
        )->assertStatus(422);
    }

    public function test_update_rejects_setting_status_to_completed_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}",
            ['status' => 'completed']
        )->assertStatus(422);
    }

    public function test_update_still_allows_setting_status_to_cancelled_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}",
            ['status' => 'cancelled']
        )->assertStatus(200);
    }

    public function test_update_still_allows_editing_unrelated_fields_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}",
            ['name' => 'Déploiement terrain (phase 1)']
        )->assertStatus(200);
    }

    public function test_update_rejects_progress_above_zero_while_blocked(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->dependent->id}",
            ['progress' => 25]
        )->assertStatus(422);
    }

    // ── an activity with no dependency is never affected ────────────────

    public function test_an_activity_without_a_dependency_is_never_blocked(): void
    {
        $standalone = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'pending',
            'responsible_id' => $this->coordinator->id,
        ]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson(
            "/api/v1/projects/{$this->project->id}/activities/{$standalone->id}/progress",
            ['progress' => 50]
        )->assertStatus(200);
    }
}
