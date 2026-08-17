<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RiskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'source_type' => $this->source_type,
            'is_auto_detected' => $this->isAutoDetected(),
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'probability' => $this->probability,
            'impact' => $this->impact,
            'score' => $this->score,
            'risk_level' => $this->getRiskLevel(),
            'mitigation' => $this->mitigation,
            'status' => $this->status,
            'owner_id' => $this->owner_id,
            'owner' => $this->whenLoaded('owner', fn () => $this->owner ? ['id' => $this->owner->id, 'name' => $this->owner->name] : null),
            'identified_by' => $this->identified_by,
            'identified_at' => $this->identified_at,
            'closed_at' => $this->closed_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'history' => $this->whenLoaded('histories', fn () => $this->histories->map(fn ($h) => [
                'id' => $h->id,
                'previous_status' => $h->previous_status,
                'new_status' => $h->new_status,
                'changed_by' => $h->changedBy?->name,
                'changed_at' => $h->changed_at,
                'note' => $h->note,
            ])),
        ];
    }
}
