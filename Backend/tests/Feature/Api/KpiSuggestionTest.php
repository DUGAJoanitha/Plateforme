<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateKpiSuggestionsJob;
use App\Models\KpiSuggestion;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AI-suggested KPIs from the project's type (config/project_types.php's
 * kpi_templates) — exact mirror of RiskSuggestionTest's pipeline, closing a
 * real gap: kpi_templates existed in config since Partie E but nothing ever
 * read it before this.
 */
class KpiSuggestionTest extends TestCase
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

    public function test_ai_service_generates_one_suggestion_per_project_type_kpi_template(): void
    {
        $suggestions = app(AIService::class)->generateKpiSuggestions($this->project);

        // config/project_types.php 'intervention_terrain' has 3 kpi_templates.
        $this->assertCount(3, $suggestions);
        $this->assertSame('Nombre de bénéficiaires touchés', $suggestions[0]['name']);
        $this->assertNotEmpty($suggestions[0]['unit']);
        $this->assertGreaterThan(0, $suggestions[0]['target_value']);
        $this->assertNotEmpty($suggestions[0]['justification']);
    }

    /**
     * Unlike risk/budget suggestions, KPI suggestions are deliberately NOT
     * dispatched at project creation (see ProjectController::store()) — a
     * project's KPIs are fully automatic instead (aggregated financial/
     * activity KPIs, see KpiAutoCreationTest). This class stays as coverage
     * for the dormant-but-present suggestion pipeline, not the entry point.
     */
    public function test_creating_a_project_does_not_persist_any_kpi_suggestion(): void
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
        $this->assertDatabaseCount('kpi_suggestions', 0);
    }

    public function test_coordinator_and_se_manager_can_generate_and_list_suggestions(): void
    {
        foreach (['coordinator', 'se_manager'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/kpis/generate-suggestions")->assertStatus(200);
            $this->getJson("/api/v1/projects/{$this->project->id}/kpis/suggestions")->assertStatus(200);
        }
    }

    public function test_field_agent_and_partner_cannot_generate_suggestions(): void
    {
        foreach (['field_agent', 'partner'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/kpis/generate-suggestions")->assertStatus(403);
        }
    }

    public function test_listing_suggestions_is_read_only_and_does_not_regenerate(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));

        $this->loginAs('coordinator');
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/suggestions")->assertStatus(200)->assertJsonCount(3, 'data');
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/suggestions")->assertStatus(200)->assertJsonCount(3, 'data');
        $this->assertDatabaseCount('kpi_suggestions', 3);
    }

    public function test_accepting_a_suggestion_creates_a_real_project_type_kpi(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = KpiSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $response = $this->postJson("/api/v1/kpi-suggestions/{$suggestion->id}/accept");

        $response->assertStatus(201)->assertJsonPath('data.name', $suggestion->name);
        $this->assertDatabaseHas('kpis', [
            'project_id' => $this->project->id,
            'name' => $suggestion->name,
            'type' => 'project',
        ]);
        $this->assertSame('accepted', $suggestion->fresh()->status);
    }

    public function test_accepting_with_an_override_marks_the_suggestion_modified(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = KpiSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/kpi-suggestions/{$suggestion->id}/accept", [
            'target_value' => 500,
        ])->assertStatus(201);

        $this->assertSame('modified', $suggestion->fresh()->status);
        $this->assertDatabaseHas('kpis', ['project_id' => $this->project->id, 'name' => $suggestion->name, 'target_value' => 500]);
    }

    public function test_rejecting_a_suggestion_creates_no_kpi(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = KpiSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/kpi-suggestions/{$suggestion->id}/reject")->assertStatus(200);

        $this->assertSame('rejected', $suggestion->fresh()->status);
        $this->assertDatabaseCount('kpis', 0);
    }

    public function test_field_agent_cannot_accept_or_reject_suggestions(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = KpiSuggestion::where('project_id', $this->project->id)->first();

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/kpi-suggestions/{$suggestion->id}/accept")->assertStatus(403);
        $this->postJson("/api/v1/kpi-suggestions/{$suggestion->id}/reject")->assertStatus(403);
    }

    public function test_an_already_processed_suggestion_cannot_be_accepted_again(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $suggestion = KpiSuggestion::where('project_id', $this->project->id)->first();
        $suggestion->update(['status' => 'rejected']);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/kpi-suggestions/{$suggestion->id}/accept")->assertStatus(422);
    }

    public function test_regenerating_clears_previous_pending_but_keeps_accepted(): void
    {
        (new GenerateKpiSuggestionsJob($this->project->id))->handle(app(AIService::class));
        $accepted = KpiSuggestion::where('project_id', $this->project->id)->first();
        $accepted->update(['status' => 'accepted']);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/generate-suggestions")->assertStatus(200);

        $this->assertDatabaseHas('kpi_suggestions', ['id' => $accepted->id, 'status' => 'accepted']);
        $this->assertDatabaseCount('kpi_suggestions', 4); // 1 kept + 3 freshly regenerated
    }

    // ── Partie E: suggestions are keyed off project_type, not sector ───────

    public function test_ai_service_rejects_a_project_without_a_type(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);

        $this->expectException(\App\Exceptions\ProjectTypeRequiredException::class);
        app(AIService::class)->generateKpiSuggestions($typeless);
    }

    public function test_regenerate_endpoint_returns_422_for_a_project_without_a_type(): void
    {
        $typeless = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => null]);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/projects/{$typeless->id}/kpis/generate-suggestions")
            ->assertStatus(422)
            ->assertJsonPath('message', "Ce projet n'a pas de type défini. Choisissez un type de projet pour activer les suggestions IA.");

        $this->assertDatabaseCount('kpi_suggestions', 0);
    }
}
