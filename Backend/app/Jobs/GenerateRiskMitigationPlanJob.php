<?php

namespace App\Jobs;

use App\Models\Risk;
use App\Services\AIService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * AIService::generateMitigationPlan() calls a real LLM and can take several
 * seconds (thinking-model latency) — running it inline inside
 * RiskController::store()/acceptSuggestion() blocked the HTTP response for
 * that long, and a client that timed out and retried would silently create a
 * duplicate Risk (the first request had already finished server-side by the
 * time the client gave up). Dispatched right after the Risk row exists, so
 * the request returns immediately with mitigation still null — the frontend
 * already treats a null mitigation as "not yet available" the same way a
 * fresh manual risk briefly looked before this change.
 */
class GenerateRiskMitigationPlanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $riskId)
    {
    }

    public function handle(AIService $aiService): void
    {
        $risk = Risk::find($this->riskId);

        if (!$risk || $risk->mitigation !== null) {
            return;
        }

        $risk->update(['mitigation' => $aiService->generateMitigationPlan($risk)]);
    }
}
