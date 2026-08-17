<?php

namespace Tests\Feature\Api;

use App\Models\BudgetLine;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Plan §B/C — OCR de facture : lit une photo de justificatif et suggère une
 * ligne budgétaire, sans jamais rien enregistrer elle-même. La soumission
 * réelle de la dépense reste un acte séparé et explicite (submitExpense()).
 */
class FinanceInvoiceOcrTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private BudgetLine $budgetA;
    private BudgetLine $budgetB;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->budgetA = BudgetLine::factory()->create(['project_id' => $this->project->id, 'category' => 'Carburant']);
        $this->budgetB = BudgetLine::factory()->create(['project_id' => $this->project->id, 'category' => 'Fournitures de bureau']);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    private function scan(): \Illuminate\Testing\TestResponse
    {
        Storage::fake('public');
        $photo = UploadedFile::fake()->image('facture.jpg', 400, 300);

        return $this->postJson(
            "/api/v1/projects/{$this->project->id}/finance/invoices/extract",
            ['photo' => $photo]
        );
    }

    public function test_demo_mode_never_fabricates_an_amount(): void
    {
        // No Gemini/OpenAI key configured in the test env — useMock stays
        // true, and extractInvoiceData() must return null rather than a
        // guessed figure (mirrors AIService::estimateHeadcount()).
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->scan()->assertStatus(200)->assertJsonPath('data', null);
    }

    public function test_nothing_is_persisted_by_a_scan(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->scan()->assertStatus(200);

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('expense_attachments', 0);
    }

    public function test_accountant_cannot_scan_an_invoice(): void
    {
        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->scan()->assertStatus(403);
    }

    public function test_field_agent_can_scan_an_invoice(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->scan()->assertStatus(200);
    }

    public function test_extraction_suggests_a_real_budget_line_from_the_project(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.openai.key' => null]);
        $this->app->forgetInstance(\App\Services\AIService::class);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([
                    'amount' => 31500,
                    'vendor' => 'Total Station Tokoin',
                    'date' => '2026-08-12',
                    'suggested_budget_line_id' => $this->budgetA->id,
                    'confidence' => 0.95,
                ])]]]]],
                'usageMetadata' => ['totalTokenCount' => 60],
            ], 200),
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->scan()
            ->assertStatus(200)
            ->assertJsonPath('data.amount', 31500)
            ->assertJsonPath('data.suggested_budget_line_id', $this->budgetA->id);
    }

    public function test_a_suggested_line_id_not_in_this_project_is_dropped_not_trusted(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.openai.key' => null]);
        $this->app->forgetInstance(\App\Services\AIService::class);

        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $foreignLine = BudgetLine::factory()->create(['project_id' => $otherProject->id]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([
                    'amount' => 5000,
                    'vendor' => 'x',
                    'date' => null,
                    'suggested_budget_line_id' => $foreignLine->id,
                    'confidence' => 0.4,
                ])]]]]],
                'usageMetadata' => ['totalTokenCount' => 40],
            ], 200),
        ]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->scan()
            ->assertStatus(200)
            ->assertJsonPath('data.amount', 5000)
            ->assertJsonPath('data.suggested_budget_line_id', null);
    }
}
