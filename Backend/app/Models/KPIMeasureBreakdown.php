<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan §5.3 — désagrégation d'une mesure KPI par dimension
 * (genre, tranche d'âge, région, catégorie...). Ne touche jamais
 * kpi_measures.value (le total reste indépendant) — complément optionnel,
 * jamais requis.
 */
class KPIMeasureBreakdown extends Model
{
    use HasFactory;

    protected $table = 'kpi_measure_breakdowns';

    protected $fillable = [
        'kpi_measure_id',
        'dimension',
        'breakdown_key',
        'value',
    ];

    protected $casts = [
        'value' => 'decimal:2',
    ];

    public function measure(): BelongsTo
    {
        return $this->belongsTo(KPIMeasure::class, 'kpi_measure_id');
    }
}
