<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un code du plan comptable propre à un bailleur — utilisé comme suggestion
 * à la création d'une ligne budgétaire (BudgetLine.account_code), jamais
 * comme contrainte imposée côté serveur.
 */
class FunderAccountCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'funder_id',
        'code',
        'label',
    ];

    public function funder(): BelongsTo
    {
        return $this->belongsTo(Funder::class, 'funder_id');
    }
}
