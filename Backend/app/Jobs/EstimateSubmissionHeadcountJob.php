<?php

namespace App\Jobs;

use App\Models\FieldSubmission;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A4 — même raison de dispatcher plutôt qu'appeler en ligne que
 * GenerateRiskMitigationPlanJob/AnalyzeCommentSentimentJob : un appel vision
 * peut prendre plusieurs secondes, ne doit jamais bloquer la réponse de
 * soumission. Estime uniquement la PREMIÈRE photo de la soumission — une
 * simplification délibérée (une soumission avec plusieurs photos garde son
 * comptage sur la plus représentative en pratique, la photo de groupe).
 */
class EstimateSubmissionHeadcountJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $submissionId)
    {
    }

    public function handle(AIService $aiService): void
    {
        $submission = FieldSubmission::find($this->submissionId);

        if (!$submission || $submission->photo_headcount_estimate !== null) {
            return;
        }

        $photos = $submission->photos_json ?? [];
        if (is_string($photos)) {
            $photos = json_decode($photos, true) ?? [];
        }
        $firstPhoto = $photos[0] ?? null;
        if (!$firstPhoto) {
            return;
        }

        $result = $aiService->estimateHeadcount($firstPhoto);
        if ($result === null) {
            return;
        }

        $submission->update([
            'photo_headcount_estimate' => $result['count'],
            'photo_headcount_confidence' => $result['confidence'],
        ]);
    }
}
