<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssumptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'goal_id' => $this->goal_id,
            'goal' => $this->whenLoaded('goal', fn () => $this->goal?->title),
            'description' => $this->description,
            'status' => $this->status,
            'contingency_plan' => $this->contingency_plan,
            'owner_id' => $this->owner_id,
            'owner' => $this->whenLoaded('owner', fn () => $this->owner?->name),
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
