<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Plan §5.2 — entrée du Cadre Logique / Cadre de Résultats. Expose le but
 * relié (hiérarchie §5.1) et l'indicateur KPI relié (composition, aucune
 * duplication de données), plus les moyens de vérification et hypothèses.
 */
class LogframeEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'level' => $this->level,
            'goal_id' => $this->goal_id,
            'goal' => $this->whenLoaded('goal', fn () => $this->goal ? [
                'id' => $this->goal->id,
                'title' => $this->goal->title,
                'level' => $this->goal->level,
            ] : null),
            'kpi_id' => $this->kpi_id,
            'kpi' => $this->whenLoaded('kpi', fn () => $this->kpi ? [
                'id' => $this->kpi->id,
                'name' => $this->kpi->name,
                'unit' => $this->kpi->unit,
                'target_value' => $this->kpi->target_value,
                'current_value' => $this->kpi->current_value,
            ] : null),
            'means_of_verification' => $this->means_of_verification,
            'assumptions' => $this->assumptions,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
