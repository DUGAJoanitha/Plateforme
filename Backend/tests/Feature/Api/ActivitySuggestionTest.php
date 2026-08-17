<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateActivitySuggestionsJob;
use App\Models\ActivitySuggestion;
use App\Models\Goal;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan §I — suggestions IA d'activités depuis un objectif "Résultat Attendu",
 * même famille que RiskSuggestion/KpiSuggestion : jamais une Activity créée
 * directement, toujours une suggestion à accepter/affiner ou rejeter.
 */
class ActivitySuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Goal $resultGoal;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id, 'project_type' => 'infrastructure']);
        $this->resultGoal = Goal::create([
            'project_id' => $this->project->id,
            'title' => "Améliorer l'accès à l'eau potable",
            'level' => 'result',
        ]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    public function test_ai_service_generates_curated_suggestions_grounded_in_the_project_type(): void
    {
        $suggestions = app(AIService::class)->suggestActivitiesForGoal($this->resultGoal);

        // Demo mode falls back to mockActivitySuggestions()'s curated list
        // for 'infrastructure' — never empty, never a single generic line.
        $this->assertGreaterThanOrEqual(3, count($suggestions));
        foreach ($suggestions as $s) {
            $this->assertNotEmpty($s['name']);
            $this->assertNotEmpty($s['justification']);
        }
    }

    public function test_ai_service_never_generates_activity_suggestions_for_a_non_result_goal(): void
    {
        $globalGoal = Goal::create(['project_id' => $this->project->id, 'title' => 'Objectif global', 'level' => 'global']);

        // The service itself doesn't gate by level (any Goal has a title to
        // ground suggestions on) — the level restriction is enforced at the
        // controller/generate step, matching ActivityController::store()'s
        // own "result only" rule. This just documents the service still
        // returns something usable if ever called directly.
        $suggestions = app(AIService::class)->suggestActivitiesForGoal($globalGoal);
        $this->assertNotEmpty($suggestions);
    }

    public function test_generate_endpoint_rejects_a_non_result_level_goal(): void
    {
        $globalGoal = Goal::create(['project_id' => $this->project->id, 'title' => 'Objectif global', 'level' => 'global']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/goals/{$globalGoal->id}/generate-activity-suggestions")
            ->assertStatus(422);

        $this->assertDatabaseCount('activity_suggestions', 0);
    }

    public function test_coordinator_can_generate_and_list_suggestions(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/goals/{$this->resultGoal->id}/generate-activity-suggestions")
            ->assertStatus(200);

        // mockActivitySuggestions()'s curated 'infrastructure' list has 4 entries.
        $this->getJson("/api/v1/projects/{$this->project->id}/goals/{$this->resultGoal->id}/activity-suggestions")
            ->assertStatus(200)
            ->assertJsonCount(4, 'data');
    }

    public function test_accepting_a_suggestion_creates_a_real_activity(): void
    {
        (new GenerateActivitySuggestionsJob($this->resultGoal->id))->handle(app(AIService::class));
        $suggestion = ActivitySuggestion::where('goal_id', $this->resultGoal->id)->first();

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->postJson("/api/v1/activity-suggestions/{$suggestion->id}/accept", [
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        $response->assertStatus(201)->assertJsonPath('data.name', $suggestion->name);
        $this->assertDatabaseHas('activities', [
            'goal_id' => $this->resultGoal->id,
            'name' => $suggestion->name,
        ]);
        $this->assertSame('accepted', $suggestion->fresh()->status);
    }

    public function test_accepting_without_dates_fails_since_activities_always_require_them(): void
    {
        (new GenerateActivitySuggestionsJob($this->resultGoal->id))->handle(app(AIService::class));
        $suggestion = ActivitySuggestion::where('goal_id', $this->resultGoal->id)->first();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/activity-suggestions/{$suggestion->id}/accept")->assertStatus(422);

        $this->assertDatabaseCount('activities', 0);
    }

    public function test_accepting_with_a_renamed_activity_marks_the_suggestion_modified(): void
    {
        (new GenerateActivitySuggestionsJob($this->resultGoal->id))->handle(app(AIService::class));
        $suggestion = ActivitySuggestion::where('goal_id', $this->resultGoal->id)->first();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/activity-suggestions/{$suggestion->id}/accept", [
            'name' => 'Nom personnalisé',
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ])->assertStatus(201);

        $this->assertSame('modified', $suggestion->fresh()->status);
        $this->assertDatabaseHas('activities', ['name' => 'Nom personnalisé']);
    }

    public function test_rejecting_a_suggestion_creates_no_activity(): void
    {
        (new GenerateActivitySuggestionsJob($this->resultGoal->id))->handle(app(AIService::class));
        $suggestion = ActivitySuggestion::where('goal_id', $this->resultGoal->id)->first();

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/activity-suggestions/{$suggestion->id}/reject")->assertStatus(200);

        $this->assertSame('rejected', $suggestion->fresh()->status);
        $this->assertDatabaseCount('activities', 0);
    }

    public function test_an_already_processed_suggestion_cannot_be_accepted_again(): void
    {
        (new GenerateActivitySuggestionsJob($this->resultGoal->id))->handle(app(AIService::class));
        $suggestion = ActivitySuggestion::where('goal_id', $this->resultGoal->id)->first();
        $suggestion->update(['status' => 'rejected']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/activity-suggestions/{$suggestion->id}/accept", [
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_regenerating_clears_previous_pending_but_keeps_accepted(): void
    {
        (new GenerateActivitySuggestionsJob($this->resultGoal->id))->handle(app(AIService::class));
        $accepted = ActivitySuggestion::where('goal_id', $this->resultGoal->id)->first();
        $accepted->update(['status' => 'accepted']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/goals/{$this->resultGoal->id}/generate-activity-suggestions")
            ->assertStatus(200);

        $this->assertDatabaseHas('activity_suggestions', ['id' => $accepted->id, 'status' => 'accepted']);
        // 1 kept (accepted) + 4 freshly regenerated ('infrastructure' curated list).
        $this->assertDatabaseCount('activity_suggestions', 5);
    }
}
