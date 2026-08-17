<?php

namespace Tests\Feature\Api;

use App\Jobs\ExtractKpiFromCommentJob;
use App\Models\Comment;
use App\Models\KPI;
use App\Models\KpiExtractionSuggestion;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A2 — extraction automatique d'indicateurs depuis du texte libre. La
 * fonctionnalité la plus sensible du plan IA : verrouille que rien n'écrit
 * jamais directement dans kpi_measures sans passage par une suggestion
 * explicitement acceptée par un humain.
 */
class KpiExtractionSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
    }

    public function test_posting_a_project_comment_dispatches_the_extraction_job(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Nous avons distribué des kits à 45 femmes et 30 hommes ce matin.']);

        Queue::assertPushed(ExtractKpiFromCommentJob::class);
    }

    public function test_activity_comments_never_dispatch_the_extraction_job(): void
    {
        Queue::fake();
        $activity = \App\Models\Activity::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/comments", ['content' => '45 femmes ce matin']);

        Queue::assertNotPushed(ExtractKpiFromCommentJob::class);
    }

    public function test_job_creates_pending_suggestions_never_writes_a_measure_directly(): void
    {
        $womenKpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project', 'name' => 'Femmes bénéficiaires', 'unit' => 'personnes', 'current_value' => 0]);
        $menKpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project', 'name' => 'Hommes bénéficiaires', 'unit' => 'personnes', 'current_value' => 0]);
        $comment = Comment::factory()->create([
            'project_id' => $this->project->id,
            'content' => 'Nous avons distribué des kits à 45 femmes et 30 hommes ce matin.',
        ]);

        (new ExtractKpiFromCommentJob($comment->id))->handle(app(AIService::class));

        $this->assertDatabaseHas('kpi_extraction_suggestions', [
            'kpi_id' => $womenKpi->id, 'suggested_value' => 45, 'status' => 'pending',
        ]);
        $this->assertDatabaseHas('kpi_extraction_suggestions', [
            'kpi_id' => $menKpi->id, 'suggested_value' => 30, 'status' => 'pending',
        ]);
        // Never a direct write — this is the whole point of the safety gate.
        $this->assertDatabaseCount('kpi_measures', 0);
        $this->assertSame(0.0, $womenKpi->fresh()->current_value);
        $this->assertSame(0.0, $menKpi->fresh()->current_value);
    }

    public function test_job_creates_no_suggestion_when_the_project_has_no_project_type_kpis(): void
    {
        // A financial/activity KPI exists, but never a target for text extraction.
        KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'financial']);
        $comment = Comment::factory()->create(['project_id' => $this->project->id, 'content' => '45 femmes ce matin']);

        (new ExtractKpiFromCommentJob($comment->id))->handle(app(AIService::class));

        $this->assertDatabaseCount('kpi_extraction_suggestions', 0);
    }

    public function test_job_creates_no_suggestion_when_text_has_no_extractable_match(): void
    {
        KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project', 'name' => 'Femmes bénéficiaires']);
        $comment = Comment::factory()->create(['project_id' => $this->project->id, 'content' => 'La réunion s\'est bien passée aujourd\'hui.']);

        (new ExtractKpiFromCommentJob($comment->id))->handle(app(AIService::class));

        $this->assertDatabaseCount('kpi_extraction_suggestions', 0);
    }

    public function test_accepting_a_suggestion_creates_a_measure_and_updates_the_kpi(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project', 'target_value' => 100, 'current_value' => 0]);
        $suggestion = KpiExtractionSuggestion::create([
            'project_id' => $this->project->id, 'kpi_id' => $kpi->id,
            'suggested_value' => 45, 'confidence' => 0.6, 'excerpt' => 'kits à 45 femmes', 'status' => 'pending',
        ]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/kpi-extraction-suggestions/{$suggestion->id}/accept")->assertStatus(201);

        $this->assertDatabaseHas('kpi_measures', ['kpi_id' => $kpi->id, 'value' => 45, 'source' => 'ai_extraction']);
        $this->assertSame(45.0, $kpi->fresh()->current_value);
        $this->assertSame('accepted', $suggestion->fresh()->status);
    }

    public function test_accepting_a_suggestion_allows_correcting_the_value(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project', 'target_value' => 100, 'current_value' => 0]);
        $suggestion = KpiExtractionSuggestion::create([
            'project_id' => $this->project->id, 'kpi_id' => $kpi->id,
            'suggested_value' => 45, 'confidence' => 0.5, 'excerpt' => 'x', 'status' => 'pending',
        ]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/kpi-extraction-suggestions/{$suggestion->id}/accept", ['value' => 48])->assertStatus(201);

        $this->assertDatabaseHas('kpi_measures', ['kpi_id' => $kpi->id, 'value' => 48]);
    }

    public function test_rejecting_a_suggestion_creates_nothing(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project']);
        $suggestion = KpiExtractionSuggestion::create([
            'project_id' => $this->project->id, 'kpi_id' => $kpi->id,
            'suggested_value' => 45, 'confidence' => 0.5, 'excerpt' => 'x', 'status' => 'pending',
        ]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/kpi-extraction-suggestions/{$suggestion->id}/reject")->assertStatus(200);

        $this->assertSame('rejected', $suggestion->fresh()->status);
        $this->assertDatabaseCount('kpi_measures', 0);
    }

    public function test_cannot_accept_an_already_processed_suggestion(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project']);
        $suggestion = KpiExtractionSuggestion::create([
            'project_id' => $this->project->id, 'kpi_id' => $kpi->id,
            'suggested_value' => 45, 'confidence' => 0.5, 'excerpt' => 'x', 'status' => 'accepted',
        ]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/kpi-extraction-suggestions/{$suggestion->id}/accept")->assertStatus(422);
    }

    public function test_extraction_suggestions_endpoint_lists_only_pending_for_the_project(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'type' => 'project']);
        KpiExtractionSuggestion::create(['project_id' => $this->project->id, 'kpi_id' => $kpi->id, 'suggested_value' => 45, 'confidence' => 0.5, 'excerpt' => 'x', 'status' => 'pending']);
        KpiExtractionSuggestion::create(['project_id' => $this->project->id, 'kpi_id' => $kpi->id, 'suggested_value' => 10, 'confidence' => 0.5, 'excerpt' => 'y', 'status' => 'accepted']);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/extraction-suggestions")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }
}
