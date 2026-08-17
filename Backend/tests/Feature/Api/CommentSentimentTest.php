<?php

namespace Tests\Feature\Api;

use App\Jobs\AnalyzeCommentSentimentJob;
use App\Models\Comment;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A1 — analyse de sentiment des retours (commentaires). Le job tourne en
 * mode mock en test (aucune clé LLM configurée) — heuristique par
 * mots-clés, entièrement déterministe, même garantie "jamais de fait
 * inventé" que le vrai appel LLM.
 */
class CommentSentimentTest extends TestCase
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

    public function test_posting_a_project_comment_dispatches_a_sentiment_analysis_job(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Bonjour équipe']);

        Queue::assertPushed(AnalyzeCommentSentimentJob::class);
        $this->assertNull(Comment::find($response->json('data.id'))->sentiment);
    }

    public function test_posting_an_activity_comment_dispatches_a_sentiment_analysis_job(): void
    {
        Queue::fake();
        $activity = \App\Models\Activity::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/comments", ['content' => 'Merci pour votre travail']);

        Queue::assertPushed(AnalyzeCommentSentimentJob::class);
    }

    public function test_job_fills_in_the_sentiment_via_the_mock_heuristic(): void
    {
        $comment = Comment::factory()->create(['project_id' => $this->project->id, 'content' => 'Merci beaucoup, je suis très satisfait de cette activité.']);

        (new AnalyzeCommentSentimentJob($comment->id))->handle(app(AIService::class));

        $comment->refresh();
        $this->assertSame('positive', $comment->sentiment);
        $this->assertNotNull($comment->sentiment_analyzed_at);
    }

    public function test_job_detects_a_tense_comment_distinctly_from_a_merely_negative_one(): void
    {
        $tense = Comment::factory()->create(['project_id' => $this->project->id, 'content' => 'C\'est un scandaleux manque de respect, inacceptable.']);
        $negative = Comment::factory()->create(['project_id' => $this->project->id, 'content' => 'Il y a eu un problème de retard sur la livraison.']);

        (new AnalyzeCommentSentimentJob($tense->id))->handle(app(AIService::class));
        (new AnalyzeCommentSentimentJob($negative->id))->handle(app(AIService::class));

        $this->assertSame('tense', $tense->fresh()->sentiment);
        $this->assertSame('negative', $negative->fresh()->sentiment);
    }

    public function test_job_never_reanalyzes_an_already_analyzed_comment(): void
    {
        $comment = Comment::factory()->create([
            'project_id' => $this->project->id,
            'content' => 'Merci beaucoup',
            'sentiment' => 'negative', // deliberately "wrong" to prove it's never overwritten
            'sentiment_analyzed_at' => now(),
        ]);

        (new AnalyzeCommentSentimentJob($comment->id))->handle(app(AIService::class));

        $this->assertSame('negative', $comment->fresh()->sentiment);
    }

    public function test_sentiment_summary_counts_only_analyzed_comments_from_the_last_30_days(): void
    {
        Comment::factory()->create(['project_id' => $this->project->id, 'sentiment' => 'positive', 'sentiment_analyzed_at' => now()]);
        Comment::factory()->create(['project_id' => $this->project->id, 'sentiment' => 'tense', 'sentiment_analyzed_at' => now()]);
        // Not yet analyzed — must not be silently counted as neutral.
        Comment::factory()->create(['project_id' => $this->project->id, 'sentiment' => null]);
        // Outside the 30-day window.
        $old = Comment::factory()->create(['project_id' => $this->project->id, 'sentiment' => 'negative', 'sentiment_analyzed_at' => now()]);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/comments/sentiment-summary")->assertStatus(200);

        $this->assertSame(2, $response->json('data.total_analyzed'));
        $this->assertSame(1, $response->json('data.counts.positive'));
        $this->assertSame(1, $response->json('data.counts.tense'));
        $this->assertSame(0, $response->json('data.counts.negative'));
    }

    public function test_sentiment_summary_surfaces_negative_and_tense_comments_needing_attention(): void
    {
        Comment::factory()->create(['project_id' => $this->project->id, 'content' => 'Tout va bien', 'sentiment' => 'positive', 'sentiment_analyzed_at' => now()]);
        Comment::factory()->create(['project_id' => $this->project->id, 'content' => 'Ceci est très problématique et inacceptable', 'sentiment' => 'tense', 'sentiment_analyzed_at' => now()]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/comments/sentiment-summary")->assertStatus(200);

        $needsAttention = $response->json('data.needs_attention');
        $this->assertCount(1, $needsAttention);
        $this->assertSame('tense', $needsAttention[0]['sentiment']);
    }
}
