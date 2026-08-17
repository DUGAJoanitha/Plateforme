<?php

namespace App\Jobs;

use App\Models\Comment;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A1 — même raison de dispatcher plutôt qu'appeler en ligne que
 * GenerateRiskMitigationPlanJob : AIService::analyzeSentiment() peut
 * prendre plusieurs secondes (latence LLM), ne doit jamais bloquer la
 * réponse à la création du commentaire.
 */
class AnalyzeCommentSentimentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $commentId)
    {
    }

    public function handle(AIService $aiService): void
    {
        $comment = Comment::find($this->commentId);

        if (!$comment || $comment->sentiment !== null) {
            return;
        }

        $result = $aiService->analyzeSentiment($comment->content);

        $comment->update([
            'sentiment' => $result['sentiment'],
            'sentiment_analyzed_at' => now(),
        ]);
    }
}
