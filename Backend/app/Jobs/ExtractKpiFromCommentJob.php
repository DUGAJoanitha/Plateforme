<?php

namespace App\Jobs;

use App\Models\Comment;
use App\Models\KPI;
use App\Models\KpiExtractionSuggestion;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A2 — extraction automatique d'indicateurs depuis un commentaire de
 * projet. Scope volontairement restreint aux commentaires DE PROJET (pas
 * les commentaires d'activité) : c'est là que se postent les points
 * d'avancement du type "45 femmes et 30 hommes ce matin", et ça limite le
 * volume d'appels LLM à ce qui a une vraie chance de contenir un chiffre
 * exploitable. Ne crée jamais de KPIMeasure directement — uniquement des
 * suggestions à valider (voir KpiExtractionSuggestionController).
 */
class ExtractKpiFromCommentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $commentId)
    {
    }

    public function handle(AIService $aiService): void
    {
        $comment = Comment::find($this->commentId);
        if (!$comment || !$comment->project_id) {
            return;
        }

        // Only KPIs the S&E has actually defined for this project — never
        // guessed into existence (see AIService::extractKpiValues() docblock).
        $kpis = KPI::where('project_id', $comment->project_id)->where('type', 'project')->get();
        if ($kpis->isEmpty()) {
            return;
        }

        $extractions = $aiService->extractKpiValues($comment->content, $kpis);

        foreach ($extractions as $extraction) {
            KpiExtractionSuggestion::create([
                'project_id' => $comment->project_id,
                'comment_id' => $comment->id,
                'kpi_id' => $extraction['kpi_id'],
                'suggested_value' => $extraction['value'],
                'confidence' => $extraction['confidence'],
                'excerpt' => $extraction['excerpt'],
                'status' => 'pending',
            ]);
        }
    }
}
