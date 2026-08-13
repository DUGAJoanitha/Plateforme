<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plan §B.6 — le plan de financement : la part que CE bailleur apporte à CE
 * projet (montant et/ou pourcentage), avec ses tranches de versement.
 */
class ProjectFunder extends Model
{
    use HasFactory;

    protected $table = 'project_funders';

    protected $fillable = [
        'project_id',
        'funder_id',
        'contribution_amount',
        'contribution_percent',
    ];

    protected $casts = [
        'contribution_amount' => 'decimal:2',
        'contribution_percent' => 'decimal:2',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function funder(): BelongsTo
    {
        return $this->belongsTo(Funder::class, 'funder_id');
    }

    public function tranches(): HasMany
    {
        return $this->hasMany(FunderTranche::class, 'project_funder_id');
    }

    /**
     * Total effectivement reçu, toutes tranches confondues — la mesure de
     * traçabilité "tranche 1 reçue, tranche 2 conditionnée" du cahier des
     * charges, agrégée au niveau du financement.
     */
    public function getTotalReceivedAttribute(): float
    {
        return (float) $this->tranches()->sum('received_amount');
    }
}
