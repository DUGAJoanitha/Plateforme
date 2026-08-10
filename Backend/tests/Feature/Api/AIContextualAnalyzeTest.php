<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\AIConversation;
use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AIContextualAnalyzeTest extends TestCase
{
    use RefreshDatabase;

    protected Organisation $org;
    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $this->org->id]);
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    public function test_analyze_project_context_in_mock_mode(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'project',
            'context_id' => $this->project->id,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.mode', 'rule-based')
            ->assertJsonStructure(['data' => ['response', 'mode', 'conversation_id', 'messages']]);

        $this->assertDatabaseHas('ai_conversations', [
            'user_id' => $this->user->id,
            'context_type' => 'project',
            'context_id' => $this->project->id,
        ]);
    }

    public function test_analyze_rejects_project_from_another_organisation(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'project',
            'context_id' => $otherProject->id,
        ])->assertStatus(403);
    }

    public function test_analyze_budget_context(): void
    {
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'allocated' => 1000,
            'spent' => 950,
        ]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'budget',
            'context_id' => $budgetLine->id,
        ])->assertStatus(200)->assertJsonPath('data.mode', 'rule-based');
    }

    public function test_analyze_kpi_context(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'kpi',
            'context_id' => $kpi->id,
        ])->assertStatus(200);
    }

    public function test_analyze_activity_context(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'activity',
            'context_id' => $activity->id,
        ])->assertStatus(200);
    }

    public function test_analyze_risk_context(): void
    {
        $risk = Risk::factory()->create([
            'project_id' => $this->project->id,
            'title' => 'Rupture de stock fournisseur',
            'probability' => 4,
            'impact' => 4,
        ]);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'risk',
            'context_id' => $risk->id,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.mode', 'rule-based')
            ->assertJsonStructure(['data' => ['response', 'mode', 'conversation_id', 'messages']]);
    }

    /**
     * Priority 0's RiskPolicy must still apply through this endpoint —
     * accountant/field_agent/partner cannot use the AI widget as a backdoor
     * to raw risk detail they're blocked from reading directly.
     */
    public function test_analyze_risk_context_is_blocked_for_roles_without_risk_access(): void
    {
        $risk = Risk::factory()->create(['project_id' => $this->project->id]);

        foreach (['field_agent', 'accountant', 'partner'] as $role) {
            $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
            Sanctum::actingAs($user, ['*']);

            $this->postJson('/api/v1/ai/analyze', [
                'context_type' => 'risk',
                'context_id' => $risk->id,
            ])->assertStatus(403);
        }
    }

    public function test_analyze_dashboard_context_requires_no_context_id(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'dashboard',
            'user_question' => 'Quels projets sont critiques ?',
        ])->assertStatus(200)->assertJsonStructure(['data' => ['response']]);
    }

    public function test_analyze_requires_context_id_for_project(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'project',
        ])->assertStatus(422);
    }

    public function test_conversation_accumulates_across_calls(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'dashboard',
            'user_question' => 'Première question',
        ])->assertStatus(200);

        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'dashboard',
            'user_question' => 'Deuxième question',
        ])->assertStatus(200);

        $this->assertDatabaseCount('ai_conversations', 1);
        $conversation = AIConversation::first();
        $this->assertCount(4, $conversation->messages);
    }

    public function test_analyze_uses_real_openai_when_key_configured(): void
    {
        config(['services.openai.key' => 'test-key']);

        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'Analyse IA détaillée du projet.']]],
                'usage' => ['total_tokens' => 42],
            ], 200),
        ]);

        // Recreate the service so the constructor picks up the faked config.
        $this->app->forgetInstance(\App\Services\AIService::class);

        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'project',
            'context_id' => $this->project->id,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.mode', 'openai')
            ->assertJsonPath('data.response', 'Analyse IA détaillée du projet.');
    }

    /**
     * The "✨ Analyser avec l'IA" widgets share the same tone/vouvoiement and
     * off-topic-redirect instructions as the general chat (sharedToneInstructions()/
     * stayOnTopicInstruction() in AIService) — this locks that in for the budget
     * context specifically, since these widgets also accept a free-text follow-up
     * question and could otherwise drift back into a robotic, off-topic-answering tone.
     */
    public function test_analyze_budget_context_prompt_includes_tone_and_off_topic_instructions(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);
        $this->app->forgetInstance(\App\Services\AIService::class);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]]],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        $budgetLine = BudgetLine::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'budget',
            'context_id' => $budgetLine->id,
        ])->assertStatus(200);

        Http::assertSent(function ($request) {
            $systemInstruction = $request->data()['system_instruction']['parts'][0]['text'] ?? '';

            return str_contains($systemInstruction, 'Vouvoie')
                && str_contains($systemInstruction, 'sans rapport avec ce projet ou la plateforme');
        });
    }

    public function test_analyze_activity_context_prompt_includes_tone_and_off_topic_instructions(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);
        $this->app->forgetInstance(\App\Services\AIService::class);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Réponse de Gemini.']]]]],
                'usageMetadata' => ['totalTokenCount' => 30],
            ], 200),
        ]);

        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/v1/ai/analyze', [
            'context_type' => 'activity',
            'context_id' => $activity->id,
        ])->assertStatus(200);

        Http::assertSent(function ($request) {
            $systemInstruction = $request->data()['system_instruction']['parts'][0]['text'] ?? '';

            return str_contains($systemInstruction, 'Vouvoie')
                && str_contains($systemInstruction, 'sans rapport avec ce projet ou la plateforme');
        });
    }
}
