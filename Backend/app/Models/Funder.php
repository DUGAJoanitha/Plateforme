<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plan §B.6 — un Bailleur comme entité financière (peut financer plusieurs
 * projets, à des pourcentages/montants différents), distincte du rôle
 * utilisateur `partner` (compte de connexion en lecture seule) et de
 * `projects.funder_name` (texte libre, conservé tel quel).
 */
class Funder extends Model
{
    use HasFactory;

    protected $fillable = [
        'org_id',
        'name',
        'country',
    ];

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class, 'org_id');
    }

    public function projectFunders(): HasMany
    {
        return $this->hasMany(ProjectFunder::class, 'funder_id');
    }

    public function accountCodes(): HasMany
    {
        return $this->hasMany(FunderAccountCode::class, 'funder_id');
    }

    public function eligibilityRules(): HasMany
    {
        return $this->hasMany(FunderEligibilityRule::class, 'funder_id');
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_funders')
            ->withPivot(['id', 'contribution_amount', 'contribution_percent'])
            ->withTimestamps();
    }
}
