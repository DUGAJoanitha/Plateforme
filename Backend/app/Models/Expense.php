<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Expense extends Model
{
    use HasFactory;

    protected $table = 'expenses';

    protected $fillable = [
        'budget_line_id',
        // Plan §6.1 — étape 1 : lien optionnel vers une activité.
        'activity_id',
        'amount',
        'description',
        'proof_url',
        'status',
        'requires_coordinator_notification',
        'validated_by',
        'validated_at',
        'submitted_by',
        // Plan §B.7 — multi-devises : voir la migration pour la sémantique
        // exacte de chaque champ (currency null = devise du projet).
        'currency',
        'exchange_rate',
        'amount_in_reference_currency',
        // Plan §B.8 — journal de trésorerie (caisse/banque) d'où sort l'argent.
        'journal_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'requires_coordinator_notification' => 'boolean',
        'validated_at' => 'datetime',
        'exchange_rate' => 'decimal:6',
        'amount_in_reference_currency' => 'decimal:2',
    ];

    // A1: the accountant needs a visible "no proof" signal without the
    // frontend having to know proof_url's raw shape — same accessor +
    // $appends pattern already used for FieldSubmission::photo_urls.
    // Deliberately informational only: validateExpense() never checks this,
    // by design (see ExpensePolicy's docblock) — a missing proof warns, it
    // never blocks.
    protected $appends = ['has_proof'];

    public function getHasProofAttribute(): bool
    {
        return $this->proof_url !== null;
    }

    /**
     * Plan §B.7 — devise dans laquelle cette dépense a été payée : la sienne
     * si précisée, sinon celle du projet (comportement implicite historique
     * — toutes les dépenses créées avant ce champ sont dans ce cas).
     */
    public function getEffectiveCurrency(): string
    {
        return $this->currency ?? $this->budgetLine->project->reference_currency;
    }

    /**
     * true si cette dépense est dans une devise différente de celle du
     * projet et n'a donc pas encore de taux de change confirmé — le
     * comptable doit en fixer un avant validation (voir
     * FinanceController::validateExpense()).
     */
    public function needsExchangeRate(): bool
    {
        return $this->currency !== null
            && $this->currency !== $this->budgetLine->project->reference_currency
            && $this->exchange_rate === null;
    }

    /**
     * Get the budget line this expense belongs to
     */
    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'budget_line_id');
    }

    /**
     * Plan §B.8 — journal (caisse/banque) d'où cette dépense a été payée.
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(TreasuryJournal::class, 'journal_id');
    }

    /**
     * Plan §6.1 — l'activité (optionnelle) à laquelle cette dépense est
     * adossée. Null pour les dépenses existantes (rétrocompatible).
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    /**
     * Plan §6.2 — pièces jointes multiples (factures, reçus, ordres de
     * mission...), en complément du champ unique proof_url historique.
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(ExpenseAttachment::class, 'expense_id');
    }

    /**
     * Get the user who validated this expense
     */
    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Get the user who submitted this expense
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Mark expense as validated
     */
    public function validate(User $user): void
    {
        $this->update([
            'status' => 'validated',
            'validated_by' => $user->id,
            'validated_at' => now(),
        ]);
    }

    /**
     * Mark expense as rejected
     */
    public function reject(User $user): void
    {
        $this->update([
            'status' => 'rejected',
            'validated_by' => $user->id,
            'validated_at' => now(),
        ]);
    }
}
