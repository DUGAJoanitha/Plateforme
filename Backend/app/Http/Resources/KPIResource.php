<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class KPIResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'type' => $this->type,
            'budget_line_id' => $this->budget_line_id,
            'budget_line_category' => $this->whenLoaded('budgetLine', fn () => $this->budgetLine?->category),
            'goal_id' => $this->goal_id,
            'goal_title' => $this->whenLoaded('goal', fn () => $this->goal?->title),
            'name' => $this->name,
            'description' => $this->description,
            'target_value' => $this->target_value,
            'current_value' => $this->current_value,
            'baseline' => $this->baseline,
            'unit' => $this->unit,
            'frequency' => $this->frequency,
            'performance' => $this->calculatePerformance(),
            'is_on_track' => $this->isOnTrack(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Lightweight measure history, only present when eager-loaded (index()) —
            // feeds the sparkline chart on each KPI card without an extra request per card.
            'measures' => $this->whenLoaded('measures', fn () => $this->measures
                ->sortBy('collected_at')
                ->values()
                ->map(fn ($measure) => [
                    'id' => $measure->id,
                    'value' => $measure->value,
                    'collected_at' => $measure->collected_at,
                    'source' => $measure->source,
                ])),
        ];
    }
}
