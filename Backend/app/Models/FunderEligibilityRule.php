<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une règle d'éligibilité imposée par un bailleur (ex: alcool jamais
 * éligible, achat > seuil exige des devis comparatifs) — évaluée à la
 * soumission d'une dépense par FunderEligibilityService, jamais bloquante :
 * une violation lève une alerte visible au comptable, la décision reste
 * humaine.
 */
class FunderEligibilityRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'funder_id',
        'rule_type',
        'config_json',
        'message',
    ];

    protected $casts = [
        'config_json' => 'json',
    ];

    public function funder(): BelongsTo
    {
        return $this->belongsTo(Funder::class, 'funder_id');
    }
}
