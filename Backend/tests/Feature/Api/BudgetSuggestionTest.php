<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Models\BudgetSuggestion;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Priority 3 of the dynamic project-creation correction: AI-suggested budget
 * lines are a distinct, reviewable step — never created directly as
 * BudgetLine rows.
 */
class BudgetSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create([
            'org_id' => $this->org->id,
            'budget_total' => 100000,
            'project_type' => 'intervention_terrain',
        ]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_ai_service_generates_a_full_budget_breakdown(): void
    {
        $suggestions = app(AIService::class)->generateBudgetSuggestion($this->project);

        $this->assertCount(6, $suggestions);
        $total = collect($suggestions)->sum('suggested_amount');
        $this->assertEquals(100000.0, $total);

        $personnel = collect($suggestions)->firstWhere('category', 'Personnel');
        $this->assertEquals(40000.0, $personnel['suggested_amount']);
        $this->assertNotEmpty($personnel['justification']);
    }

    public function test_creating_a_project_persists_budget_suggestions_via_the_dispatched_job(): void
    {
        // QUEUE_CONNECTION=sync in tests (phpunit.xml) — the job dispatched
        // by ProjectController::store() runs immediately, so the suggestions
        // should already exist right after the request completes.
        $this->loginAs('coordinator');

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Projet test',
            'budget_total' => 50000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'project_type' => 'intervention_terrain',
        ]);

        $response->assertStatus(201);
        $projectId = $response->json('data.id');

        $this->assertDatabaseHas('budget_suggestions', [
            'project_id' => $projectId,
            'category' => 'Personnel',
            'status' => 'pending',
        ]);
    }

    public function test_accountant_and_coordinator_can_regenerate_suggestions(): void
    {
        foreach (['accountant', 'coordinator'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/finance/generate-suggestions")
                ->assertStatus(200);
        }
    }

    public function test_listing_suggestions_is_read_only_and_does_not_regenerate(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));

        $this->loginAs('coordinator');
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/suggestions")
            ->assertStatus(200)
            ->assertJsonCount(6, 'data');

        // Calling the read-only listing again must not create duplicates.
        $this->getJson("/api/v1/projects/{$this->project->id}/finance/suggestions")
            ->assertStatus(200)
            ->assertJsonCount(6, 'data');
        $this->assertDatabaseCount('budget_suggestions', 6);
    }

    public function test_field_agent_cannot_generate_suggestions(): void
    {
        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/generate-suggestions")->assertStatus(403);
    }

    public function test_regenerating_clears_previous_pending_suggestions_but_keeps_accepted(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $accepted = BudgetSuggestion::where('project_id', $this->project->id)->first();
        $accepted->update(['status' => 'accepted']);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$this->project->id}/finance/generate-suggestions")->assertStatus(200);

        $this->assertDatabaseHas('budget_suggestions', ['id' => $accepted->id, 'status' => 'accepted']);
        $this->assertDatabaseCount('budget_suggestions', 7); // 1 kept (accepted) + 6 freshly regenerated
    }

    public function test_accepting_a_suggestion_creates_a_real_budget_line(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = BudgetSuggestion::where('project_id', $this->project->id)->where('category', 'Logistique')->first();

        $this->loginAs('coordinator');
        $response = $this->postJson("/api/v1/budget-suggestions/{$suggestion->id}/accept");

        $response->assertStatus(201)->assertJsonPath('data.category', 'Logistique');
        $this->assertDatabaseHas('budget_lines', ['project_id' => $this->project->id, 'category' => 'Logistique']);
        $this->assertSame('accepted', $suggestion->fresh()->status);
    }

    public function test_accepting_with_an_override_marks_the_suggestion_modified(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = BudgetSuggestion::where('project_id', $this->project->id)->where('category', 'Formation')->first();

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/budget-suggestions/{$suggestion->id}/accept", [
            'suggested_amount' => 12345,
        ])->assertStatus(201);

        $this->assertSame('modified', $suggestion->fresh()->status);
        $this->assertDatabaseHas('budget_lines', ['project_id' => $this->project->id, 'category' => 'Formation', 'allocated' => 12345]);
    }

    public function test_rejecting_a_suggestion_creates_no_budget_line(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = BudgetSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/budget-suggestions/{$suggestion->id}/reject")->assertStatus(200);

        $this->assertSame('rejected', $suggestion->fresh()->status);
        $this->assertDatabaseCount('budget_lines', 0);
    }

    public function test_field_agent_cannot_accept_or_reject_suggestions(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = BudgetSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/budget-suggestions/{$suggestion->id}/accept")->assertStatus(403);
        $this->postJson("/api/v1/budget-suggestions/{$suggestion->id}/reject")->assertStatus(403);
    }

    public function test_an_already_processed_suggestion_cannot_be_accepted_again(): void
    {
        (new GenerateBudgetSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = BudgetSuggestion::where('project_id', $this->project->id)->first();
        $suggestion->update(['status' => 'rejected']);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/budget-suggestions/{$suggestion->id}/accept")->assertStatus(422);
    }

    // ── Partie E: suggestions are keyed off project_type, not sector ───────

    public function test_ai_service_rejects_a_project_without_a_type(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'budget_total' => 50000, 'project_type' => null]);

        $this->expectException(\App\Exceptions\ProjectTypeRequiredException::class);
        app(AIService::class)->generateBudgetSuggestion($typeless);
    }

    public function test_regenerate_endpoint_returns_422_for_a_project_without_a_type(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'budget_total' => 50000, 'project_type' => null]);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$typeless->id}/finance/generate-suggestions")
            ->assertStatus(422)
            ->assertJsonPath('message', "Ce projet n'a pas de type défini. Choisissez un type de projet pour activer les suggestions IA.");

        $this->assertDatabaseCount('budget_suggestions', 0);
    }

    public function test_setting_project_type_after_the_fact_makes_suggestions_work(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'budget_total' => 50000, 'project_type' => null]);

        $this->loginAs('coordinator');
        $this->putJson("/api/v1/projects/{$typeless->id}", ['project_type' => 'training'])->assertStatus(200);

        $this->postJson("/api/v1/projects/{$typeless->id}/finance/generate-suggestions")->assertStatus(200);
        $this->assertDatabaseCount('budget_suggestions', 6);
    }

    public function test_creating_a_project_without_a_type_does_not_dispatch_suggestion_jobs(): void
    {
        Queue::fake();
        $this->loginAs('coordinator');

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Projet sans type',
            'budget_total' => 50000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);

        $response->assertStatus(201);
        Queue::assertNotPushed(GenerateBudgetSuggestionsJob::class);
    }
}
