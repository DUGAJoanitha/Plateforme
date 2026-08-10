<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class OrganisationResource extends JsonResource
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
            'type' => $this->type,
            'sector' => $this->sector,
            // Settings Priority 7: the full suggested preset for the org's
            // current sector, shown read-only (these are starting points, see
            // config/sectors.php — general vocabulary only since Partie E;
            // extra_fields here is vestigial and no longer rendered anywhere,
            // KPI/risk suggestions now come from project_type instead).
            'sector_preset' => $this->sectorPreset(),
            'logo_path' => $this->logo_path,
            'logo_url' => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null,
            'country' => $this->country,
            'settings_json' => $this->settings_json,
            'onboarding_completed' => $this->onboarding_completed_at !== null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
