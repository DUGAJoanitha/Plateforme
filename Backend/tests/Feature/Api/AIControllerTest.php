<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Project;
use App\Models\Risk;
use App\Models\RiskScoreHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AIControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        
        config(['services.openai.key' => 'test-key']);

        $org = \App\Models\Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $org->id]);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_it_can_predict_risks()
    {
        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/predict-risks");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                'risk_score',
                'risk_level',
                'risk_factors',
                'predicted_at',
            ]
        ]);
    }

    /**
     * Regression test for the dead-code bug: calculateRiskScore() used to
     * filter critical risks with `score >= 75`, but Risk::score caps at 25
     * (probability × impact, both 1-5) — that threshold could never match,
     * so a declared CRITICAL risk silently never affected the project's
     * global AI risk score or its risk_factors. This would have caught it.
     */
    public function test_active_critical_risk_contributes_to_risk_score_and_appears_in_risk_factors(): void
    {
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'probability' => 5,
            'impact' => 5, // score = 25 → CRITICAL (Risk::CRITICAL_THRESHOLD = 20)
            'status' => 'identified',
            'description' => 'Rupture de stock du fournisseur principal',
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/predict-risks");

        $response->assertStatus(200);
        // No activities/budget/kpis on this project — the only possible
        // contribution to risk_score is the critical-risk bucket (+5 for 1 risk).
        $response->assertJsonPath('data.risk_score', 5);

        $factors = collect($response->json('data.risk_factors'));
        $declaredRiskFactor = $factors->firstWhere('type', 'declared_risk');
        $this->assertNotNull($declaredRiskFactor, 'Expected a declared_risk factor for the active CRITICAL risk.');
        $this->assertSame('CRITICAL', $declaredRiskFactor['severity']);
        $this->assertStringContainsString('Rupture de stock du fournisseur principal', $declaredRiskFactor['description']);
    }

    public function test_closed_critical_risk_does_not_contribute_to_risk_score_or_factors(): void
    {
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'probability' => 5,
            'impact' => 5,
            'status' => 'closed',
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/predict-risks");

        $response->assertStatus(200);
        $response->assertJsonPath('data.risk_score', 0);
        $this->assertEmpty($response->json('data.risk_factors'));
    }

    /**
     * Regression test for the risk_score <-> isOnTrack() decoupling
     * (AIService::calculateRiskScore() now uses KPI::onTrackThreshold()
     * against the project's PREVIOUS risk_score explicitly, instead of
     * calling KPI::isOnTrack() — which itself reads project.risk_score).
     * With no risk_score set yet, the threshold is the default 70%.
     */
    public function test_off_track_kpi_contributes_to_risk_score(): void
    {
        KPI::factory()->create([
            'project_id' => $this->project->id,
            'type' => 'project',
            'target_value' => 100,
            'current_value' => 50, // 50% performance, below the 70% default threshold
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/predict-risks");

        $response->assertStatus(200)
            ->assertJsonPath('data.risk_score', 20); // 1/1 KPI off-track * 20
    }

    /**
     * Regression test: predict-risks used to only `$project->update(...)`,
     * losing any explanation of why a project was at a given score on a
     * given day. It must now also append a RiskScoreHistory row (see
     * Project::recordRiskScore()).
     */
    public function test_predict_risks_records_risk_score_history(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/predict-risks");

        $response->assertStatus(200);
        $this->assertSame(
            round((float) $response->json('data.risk_score'), 1),
            (float) RiskScoreHistory::where('project_id', $this->project->id)->latest('id')->first()->risk_score
        );
        $this->project->refresh();
        $this->assertEquals($response->json('data.risk_score'), $this->project->risk_score);
    }

    /**
     * AIService::backtestBudgetForecasts(): a forecast whose horizon hasn't
     * elapsed yet must not be scored (no ground truth to compare against
     * yet); once it matures it must be, against the project's live spend.
     */
    public function test_budget_forecast_accuracy_only_evaluates_matured_forecasts(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        // horizon_months=3, created "now" -> matures in 3 months, not yet.
        $this->postJson("/api/v1/projects/{$this->project->id}/ai/budget-forecast", ['horizon_months' => 3])
            ->assertStatus(200);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/ai/budget-forecast/accuracy");

        $response->assertStatus(200)
            ->assertJsonPath('data.evaluated_count', 0)
            ->assertJsonPath('data.pending_count', 1)
            ->assertJsonPath('data.mean_absolute_percentage_error', null);

        // Backdate the forecast so its horizon has now elapsed.
        \App\Models\BudgetForecast::where('project_id', $this->project->id)
            ->update(['created_at' => now()->subMonths(4)]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/ai/budget-forecast/accuracy");

        $response->assertStatus(200)
            ->assertJsonPath('data.evaluated_count', 1)
            ->assertJsonPath('data.pending_count', 0);
    }

    public function test_it_can_forecast_budget()
    {
        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/budget-forecast", [
            'horizon_months' => 6
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                'current_spent',
                'budget_allocated',
                'projected_spend',
                'will_over_budget',
            ]
        ]);
    }

    /**
     * Fixed, hand-computed dataset: a project started exactly 4 months ago,
     * with 40 000 spent out of 50 000 allocated.
     *   burn_rate_monthly   = spent / months_elapsed          = 40000 / 4   = 10000
     *   projected_spend     = spent + burn_rate * horizon(3)  = 40000 + 30000 = 70000
     *   will_over_budget    = projected_spend(70000) > allocated(50000)     = true
     *   months_until_depleted = remaining(10000) / burn_rate(10000)        = 1.0
     */
    public function test_forecast_budget_computes_correct_projection_for_known_dataset(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->project->org_id,
            'start_date' => now()->subMonths(4),
        ]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 50000, 'spent' => 40000]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$project->id}/ai/budget-forecast", [
            'horizon_months' => 3,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.current_spent', 40000)
            ->assertJsonPath('data.budget_allocated', 50000)
            ->assertJsonPath('data.burn_rate_monthly', 10000)
            ->assertJsonPath('data.projected_spend', 70000)
            ->assertJsonPath('data.will_over_budget', true)
            ->assertJsonPath('data.months_until_depleted', 1)
            ->assertJsonPath('data.horizon_months', 3);
    }

    public function test_forecast_budget_does_not_flag_over_budget_when_projection_stays_under_allocation(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->project->org_id,
            'start_date' => now()->subMonths(4),
        ]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 120000, 'spent' => 40000]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$project->id}/ai/budget-forecast", [
            'horizon_months' => 3,
        ]);

        // burn_rate = 40000/4 = 10000 ; projected = 40000 + 30000 = 70000 <= 120000
        $response->assertStatus(200)
            ->assertJsonPath('data.projected_spend', 70000)
            ->assertJsonPath('data.will_over_budget', false)
            ->assertJsonPath('data.months_until_depleted', 8);
    }

    public function test_it_can_chat_with_ai()
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => ['content' => 'Voici la réponse de l\'IA.']
                    ]
                ],
                'usage' => ['total_tokens' => 50]
            ], 200)
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/ai/chat", [
            'message' => 'Comment améliorer ce projet ?',
            'project_id' => $this->project->id,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.response', 'Voici la réponse de l\'IA.');
    }

    public function test_it_uses_gemini_when_gemini_key_is_configured(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]],
                ],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson('/api/v1/ai/chat', [
            'message' => 'Comment améliorer ce projet ?',
            'project_id' => $this->project->id,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.response', 'Réponse de Gemini.');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    /**
     * Regression test: /ai/chat used to send only the current message —
     * every follow-up question was answered with zero memory of the
     * conversation so far, even though the frontend displays a continuous
     * thread. The `history` the frontend now sends must reach Gemini's
     * `contents`, with 'assistant' mapped to Gemini's 'model' role.
     */
    public function test_chat_replays_history_to_gemini_as_conversation_turns(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]]],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/v1/ai/chat', [
            'message' => 'Et pour le mois prochain ?',
            'history' => [
                ['role' => 'user', 'content' => 'Quel est le budget consommé ?'],
                ['role' => 'assistant', 'content' => 'Le budget est consommé à 40%.'],
            ],
        ])->assertStatus(200);

        Http::assertSent(function ($request) {
            $contents = $request->data()['contents'] ?? [];

            // contents[2] (the current turn) is wrapped in the data-context
            // preamble by AIService::chat() — only its tail is the raw message.
            return count($contents) === 3
                && $contents[0]['role'] === 'user' && $contents[0]['parts'][0]['text'] === 'Quel est le budget consommé ?'
                && $contents[1]['role'] === 'model' && $contents[1]['parts'][0]['text'] === 'Le budget est consommé à 40%.'
                && $contents[2]['role'] === 'user' && str_ends_with($contents[2]['parts'][0]['text'], 'Et pour le mois prochain ?');
        });
    }

    /**
     * Regression test: the contextual "✨ Analyser avec l'IA" widget
     * persisted conversation history (AIConversation) and displayed it as a
     * continuous thread, but never replayed it to the model — a second call
     * on the same context+question was answered with no memory of the first.
     */
    public function test_contextual_analyze_replays_prior_exchange_to_gemini(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => 'Le budget est consommé à 40%.']]]]], 'usageMetadata' => ['totalTokenCount' => 20]])
                ->push(['candidates' => [['content' => ['parts' => [['text' => 'Le mois prochain, il faudra ralentir.']]]]], 'usageMetadata' => ['totalTokenCount' => 20]]),
        ]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'dashboard',
            'user_question' => 'Quel est le budget consommé ?',
        ])->assertStatus(200);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'dashboard',
            'user_question' => 'Et pour le mois prochain ?',
        ])->assertStatus(200);

        Http::assertSentCount(2);
        Http::assertSent(function ($request) {
            $contents = $request->data()['contents'] ?? [];

            // Only the second call should carry the first exchange as history.
            // contents[2] (the current turn) is wrapped in "Contexte : ...\n\n
            // Question : ..." by AIService::contextualAnalyze() — only its
            // tail is the raw question.
            return count($contents) === 3
                && $contents[0]['parts'][0]['text'] === 'Quel est le budget consommé ?'
                && $contents[1]['role'] === 'model' && $contents[1]['parts'][0]['text'] === 'Le budget est consommé à 40%.'
                && str_ends_with($contents[2]['parts'][0]['text'], 'Et pour le mois prochain ?');
        });
    }

    /**
     * Regression test for the unthrottled AI endpoints: a real (billed /
     * quota-limited) provider key must not be reachable an unbounded number
     * of times per minute from a single account.
     */
    public function test_chat_endpoint_is_throttled(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        for ($i = 0; $i < 15; $i++) {
            $this->postJson('/api/v1/ai/chat', ['message' => "Question {$i}"])->assertStatus(200);
        }

        $this->postJson('/api/v1/ai/chat', ['message' => 'Une de trop'])->assertStatus(429);
    }

    /**
     * The chat must reason over the CURRENT real state of the caller's
     * organisation, not a canned script — this locks in that the live
     * project/budget/activity data actually reaches the model as context,
     * and that it stays scoped to the caller's own org (no cross-org leak,
     * consistent with every other endpoint in this API).
     */
    public function test_chat_grounds_the_prompt_in_the_callers_own_organisation_data(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        // The budget line is created BEFORE budget_total, not after: setting
        // budget_total on a project with zero lines auto-seeds a "Budget
        // général" default line (see Project::booted()), which would add
        // its own allocated/spent into the sums this test's assertion below
        // matches on. Creating this line first means that hook sees an
        // existing line and skips, leaving the org-wide totals exactly
        // this one line's numbers, as the test expects.
        BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000000, 'spent' => 300000]);
        $this->project->update(['name' => 'Programme Eau Potable', 'budget_total' => 5000000]);

        $otherOrg = \App\Models\Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id, 'name' => 'Projet Concurrent Confidentiel']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]]],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/v1/ai/chat', ['message' => 'Quel est le budget de ce projet ?'])
            ->assertStatus(200);

        Http::assertSent(function ($request) use ($otherProject) {
            $body = json_encode($request->data());
            $containsOwnData = str_contains($body, 'Programme Eau Potable') && str_contains($body, '1000000');
            $leaksOtherOrg = str_contains($body, $otherProject->name);

            return $containsOwnData && !$leaksOtherOrg;
        });
    }

    public function test_chat_system_prompt_explains_the_platform_and_instructs_vous(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]]],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/v1/ai/chat', ['message' => 'Bonjour'])->assertStatus(200);

        Http::assertSent(function ($request) {
            $systemInstruction = $request->data()['system_instruction']['parts'][0]['text'] ?? '';

            return str_contains($systemInstruction, 'NEXOVA')
                && str_contains($systemInstruction, 'Vouvoie')
                && str_contains($systemInstruction, 'comptable');
        });
    }

    /**
     * The assistant must decline questions unrelated to the platform and
     * redirect back to the project's own context, rather than answering as
     * a general-purpose chatbot (recipes, trivia, jokes...).
     */
    public function test_chat_system_prompt_instructs_declining_off_topic_questions(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]]],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/v1/ai/chat', ['message' => 'Raconte-moi une blague'])->assertStatus(200);

        Http::assertSent(function ($request) {
            $systemInstruction = $request->data()['system_instruction']['parts'][0]['text'] ?? '';

            return str_contains($systemInstruction, "n'a aucun rapport")
                && str_contains($systemInstruction, "ramène la conversation");
        });
    }
}
