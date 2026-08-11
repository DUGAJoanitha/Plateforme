<?php

namespace Tests\Feature\Api;

use App\Models\AIRecommendation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression coverage for the bug fixed in AIService::callOpenAI(): a real
 * provider used to return only 'summary', so AIController::analyze() (which
 * only persists `if (!empty($result['recommendations']))`) silently created
 * zero AIRecommendation rows whenever a real Gemini/OpenAI key was
 * configured — only mock mode ever actually produced any. These tests cover
 * all three execution paths: mock, real+valid JSON, real+invalid JSON.
 */
class AIProjectAnalyzeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $org->id]);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_mock_mode_persists_recommendations(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/analyze");

        $response->assertStatus(200);
        $this->assertNotEmpty($response->json('data.recommendations'));
        $this->assertGreaterThan(0, AIRecommendation::where('project_id', $this->project->id)->count());
    }

    public function test_real_provider_with_valid_json_persists_recommendations(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        $payload = json_encode([
            'summary' => 'Le projet avance correctement mais le budget est sous tension.',
            'recommendations' => [
                [
                    'type' => 'budget_warning',
                    'title' => 'Surveiller le budget',
                    'description' => 'La ligne "Logistique" approche de son plafond.',
                    'priority' => 'HIGH',
                ],
            ],
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $payload]]]]],
                'usageMetadata' => ['totalTokenCount' => 40],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/analyze");

        $response->assertStatus(200)
            ->assertJsonPath('data.summary', 'Le projet avance correctement mais le budget est sous tension.')
            ->assertJsonCount(1, 'data.recommendations');

        $this->assertDatabaseCount('ai_recommendations', 1);
        $recommendation = AIRecommendation::where('project_id', $this->project->id)->first();
        $this->assertSame('budget_warning', $recommendation->type);
        $this->assertSame('manual_analysis', $recommendation->source_type);
    }

    public function test_real_provider_with_invalid_json_falls_back_to_rule_based_recommendations(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => 'test-gemini-key']);

        // Not valid JSON at all — simulates a provider that ignored the
        // "respond strictly in JSON" instruction and answered in prose.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => "Voici mon analyse en texte libre, sans JSON."]]]]],
                'usageMetadata' => ['totalTokenCount' => 20],
            ], 200),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/ai/analyze");

        // The old bug: this array would be empty and nothing would be persisted.
        $response->assertStatus(200);
        $this->assertNotEmpty($response->json('data.recommendations'));
        $this->assertGreaterThan(0, AIRecommendation::where('project_id', $this->project->id)->count());
    }

    public function test_analyzing_twice_does_not_duplicate_recommendations_of_the_same_type(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/ai/analyze")->assertStatus(200);
        $firstCount = AIRecommendation::where('project_id', $this->project->id)->count();

        $this->postJson("/api/v1/projects/{$this->project->id}/ai/analyze")->assertStatus(200);
        $secondCount = AIRecommendation::where('project_id', $this->project->id)->count();

        $this->assertSame($firstCount, $secondCount);
    }
}
