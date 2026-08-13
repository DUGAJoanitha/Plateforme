<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plan §B.8 — un compte caisse/banque duquel une dépense est effectivement
 * payée. Solde toujours recalculé à la volée (jamais stocké) à partir des
 * dépenses validées qui lui sont rattachées — une seule source de vérité.
 */
class TreasuryJournal extends Model
{
    use HasFactory;

    protected $table = 'treasury_journals';

    protected $fillable = [
        'project_id',
        'name',
        'type',
        'currency',
        'initial_balance',
    ];

    protected $casts = [
        'initial_balance' => 'decimal:2',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'journal_id');
    }

    /**
     * Solde temps réel : initial - dépenses validées payées depuis ce
     * journal, dans SA devise (`amount`, pas le montant converti — un
     * journal ne mélange jamais les devises, voir la contrainte à la
     * soumission de la dépense).
     */
    public function getCurrentBalance(): float
    {
        return (float) $this->initial_balance
            - (float) $this->expenses()->where('status', 'validated')->sum('amount');
    }
}
