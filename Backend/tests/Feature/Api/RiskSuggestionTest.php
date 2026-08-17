<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateRiskSuggestionsJob;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\RiskSuggestion;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Priority 4 of the dynamic project-creation correction: AI-suggested risks
 * are a distinct, reviewable step — never created directly as Risk rows.
 * An accepted suggestion becomes a real Risk with identified_by left null,
 * marking it as AI-originated (as opposed to a manually-declared Risk, which
 * always has identified_by set to the declaring user).
 */
class RiskSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create(['sector' => 'ngo']);
        $this->project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => 'intervention_terrain']);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_ai_service_generates_curated_concrete_suggestions_for_the_project_type(): void
    {
        $suggestions = app(AIService::class)->generateRiskSuggestions($this->project);

        // Demo mode (no AI key configured in tests) falls back to
        // AIService::mockRiskSuggestions()'s curated list for
        // 'intervention_terrain' — 3 concrete, specific entries, not one
        // generic "Risque {catégorie} lié au type de projet" per category.
        $this->assertCount(3, $suggestions);
        $this->assertSame('Climatique', $suggestions[0]['category']);
        $this->assertStringContainsString('saison des pluies', $suggestions[0]['title']);
        $this->assertEquals(4, $suggestions[0]['probability']);
        $this->assertEquals(4, $suggestions[0]['impact']);
        $this->assertNotEmpty($suggestions[0]['justification']);
        // Every suggested category must belong to the type's own taxonomy.
        $typeCategories = config('project_types.options.intervention_terrain.risk_categories');
        foreach ($suggestions as $s) {
            $this->assertContains($s['category'], $typeCategories);
        }
    }

    public function test_creating_a_project_persists_risk_suggestions_via_the_dispatched_job(): void
    {
        $this->loginAs('coordinator');

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Projet test',
            'budget_total' => 50000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'project_type' => 'intervention_terrain',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('risk_suggestions', [
            'project_id' => $response->json('data.id'),
            'status' => 'pending',
        ]);
    }

    public function test_coordinator_and_se_manager_can_generate_and_list_suggestions(): void
    {
        foreach (['coordinator', 'se_manager'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/risks/generate-suggestions")->assertStatus(200);
            $this->getJson("/api/v1/projects/{$this->project->id}/risks/suggestions")->assertStatus(200);
        }
    }

    public function test_field_agent_and_partner_cannot_generate_suggestions(): void
    {
        foreach (['field_agent', 'partner'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/risks/generate-suggestions")->assertStatus(403);
        }
    }

    public function test_listing_suggestions_is_read_only_and_does_not_regenerate(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));

        $this->loginAs('coordinator');
        $this->getJson("/api/v1/projects/{$this->project->id}/risks/suggestions")->assertStatus(200)->assertJsonCount(3, 'data');
        $this->getJson("/api/v1/projects/{$this->project->id}/risks/suggestions")->assertStatus(200)->assertJsonCount(3, 'data');
        $this->assertDatabaseCount('risk_suggestions', 3);
    }

    public function test_accepting_a_suggestion_creates_a_real_risk_with_no_human_identified_by(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = RiskSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $response = $this->postJson("/api/v1/risk-suggestions/{$suggestion->id}/accept");

        $response->assertStatus(201)->assertJsonPath('data.title', $suggestion->title);
        $this->assertDatabaseHas('risks', [
            'project_id' => $this->project->id,
            'title' => $suggestion->title,
            'identified_by' => null,
        ]);
        $this->assertSame('accepted', $suggestion->fresh()->status);
        $this->assertNotNull($response->json('data.mitigation'));
    }

    public function test_accepting_with_an_override_marks_the_suggestion_modified(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = RiskSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/risk-suggestions/{$suggestion->id}/accept", [
            'probability' => 5,
        ])->assertStatus(201);

        $this->assertSame('modified', $suggestion->fresh()->status);
        $this->assertDatabaseHas('risks', ['project_id' => $this->project->id, 'title' => $suggestion->title, 'probability' => 5]);
    }

    public function test_rejecting_a_suggestion_creates_no_risk(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = RiskSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/risk-suggestions/{$suggestion->id}/reject")->assertStatus(200);

        $this->assertSame('rejected', $suggestion->fresh()->status);
        $this->assertDatabaseCount('risks', 0);
    }

    public function test_field_agent_cannot_accept_or_reject_suggestions(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = RiskSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/risk-suggestions/{$suggestion->id}/accept")->assertStatus(403);
        $this->postJson("/api/v1/risk-suggestions/{$suggestion->id}/reject")->assertStatus(403);
    }

    public function test_an_already_processed_suggestion_cannot_be_accepted_again(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = RiskSuggestion::where('project_id', $this->project->id)->first();
        $suggestion->update(['status' => 'rejected']);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/risk-suggestions/{$suggestion->id}/accept")->assertStatus(422);
    }

    public function test_regenerating_clears_previous_pending_but_keeps_accepted(): void
    {
        (new GenerateRiskSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $accepted = RiskSuggestion::where('project_id', $this->project->id)->first();
        $accepted->update(['status' => 'accepted']);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$this->project->id}/risks/generate-suggestions")->assertStatus(200);

        $this->assertDatabaseHas('risk_suggestions', ['id' => $accepted->id, 'status' => 'accepted']);
        $this->assertDatabaseCount('risk_suggestions', 4); // 1 kept + 3 freshly regenerated
    }

    // ── Partie E: suggestions are keyed off project_type, not sector ───────

    public function test_ai_service_rejects_a_project_without_a_type(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);

        $this->expectException(\App\Exceptions\ProjectTypeRequiredException::class);
        app(AIService::class)->generateRiskSuggestions($typeless);
    }

    public function test_regenerate_endpoint_returns_422_for_a_project_without_a_type(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$typeless->id}/risks/generate-suggestions")
            ->assertStatus(422)
            ->assertJsonPath('message', "Ce projet n'a pas de type défini. Choisissez un type de projet pour activer les suggestions IA.");

        $this->assertDatabaseCount('risk_suggestions', 0);
    }

    public function test_setting_project_type_after_the_fact_makes_suggestions_work(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);

        $this->loginAs('coordinator');
        $this->putJson("/api/v1/projects/{$typeless->id}", ['project_type' => 'advocacy'])->assertStatus(200);

        $this->postJson("/api/v1/projects/{$typeless->id}/risks/generate-suggestions")->assertStatus(200);
        // 'advocacy' has 2 curated mockRiskSuggestions() entries.
        $this->assertDatabaseCount('risk_suggestions', 2);
    }

    public function test_legacy_project_without_a_type_still_works_normally_for_everything_else(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);

        $this->loginAs('coordinator');
        // Manual risk declaration, activities, KPIs — none of that depends
        // on project_type, only the AI suggestion endpoints do.
        $this->postJson("/api/v1/projects/{$typeless->id}/risks", [
            'title' => 'Retard logistique',
            'description' => 'Retard possible sur la livraison du matériel.',
            'category' => 'Logistique',
            'probability' => 3,
            'impact' => 3,
        ])->assertStatus(201);
    }
}
