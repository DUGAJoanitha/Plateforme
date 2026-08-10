<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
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
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'budget_total' => $this->budget_total,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'risk_score' => $this->risk_score,
            'organisation_id' => $this->org_id,
            'programme_id' => $this->programme_id,
            'project_type' => $this->project_type,
            'project_type_label' => $this->typePreset()['label'] ?? null,
            'programme' => $this->whenLoaded('programme', fn() => new ProgrammeResource($this->programme)),
            'custom_fields' => $this->custom_fields,
            'members' => $this->whenLoaded('members', fn() => $this->members->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->role,
                'avatar_url' => $u->avatar_url,
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
