<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BudgetLine extends Model
{
    use HasFactory;

    protected $table = 'budget_lines';

    protected $fillable = [
        'project_id',
        'category',
        'allocated',
        'spent',
        'alert_threshold',
        'description',
        // Plan §6.3 — défaut false : blocage du dépassement désactivé, activable à la demande.
        'enforce_hard_cap',
        // Plan §B.9 — code comptable libre, nullable.
        'account_code',
        // A3 — fourchette de coût unitaire plausible, pour le rapprochement
        // finance <-> terrain (voir App\Console\Commands\ScanDetectedRisks::
        // detectFinanceOperationalGap()). NULL = pas de rapprochement possible.
        'expected_unit_cost_min',
        'expected_unit_cost_max',
        'unit_kpi_id',
    ];

    protected $casts = [
        'allocated' => 'decimal:2',
        'spent' => 'decimal:2',
        'alert_threshold' => 'integer',
        'enforce_hard_cap' => 'boolean',
        'expected_unit_cost_min' => 'decimal:2',
        'expected_unit_cost_max' => 'decimal:2',
    ];

    /**
     * Whenever this line's allocated/spent changes (a new expense validated,
     * a manual edit, or the line is simply created), ensure the project's
     * one aggregated financial KPI exists — fully automatic, no manual
     * creation form, no suggestion to accept: the first real budget action
     * on a project is what brings its KPI into existence — then resync every
     * financial KPI that depends on this line: the aggregate (budget_line_id
     * null) whose total shifts whenever any of the project's lines change,
     * or (if one was ever created directly, e.g. via the API/tests) one
     * tracking this exact line.
     */
    protected static function booted(): void
    {
        static::saved(function (BudgetLine $budgetLine) {
            KPI::firstOrCreate(
                ['project_id' => $budgetLine->project_id, 'type' => 'financial', 'budget_line_id' => null],
                ['name' => 'Budget consommé', 'unit' => 'FCFA', 'frequency' => 'monthly', 'target_value' => 0, 'current_value' => 0]
            );

            KPI::where('type', 'financial')
                ->where(function ($query) use ($budgetLine) {
                    $query->where('budget_line_id', $budgetLine->id)
                        ->orWhere(function ($query2) use ($budgetLine) {
                            $query2->whereNull('budget_line_id')->where('project_id', $budgetLine->project_id);
                        });
                })
                ->get()
                ->each(fn (KPI $kpi) => $kpi->syncFromBudget());
        });
    }

    /**
     * Get the project that owns this budget line
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * Get all expenses for this budget line
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'budget_line_id');
    }

    /**
     * A3 — le KPI qui mesure "combien d'unités livrées" pour cette ligne
     * (ex. "Personnes vaccinées"), utilisé pour le rapprochement finance <->
     * terrain.
     */
    public function unitKpi(): BelongsTo
    {
        return $this->belongsTo(KPI::class, 'unit_kpi_id');
    }

    /**
     * Get remaining balance
     */
    public function getBalance(): float
    {
        return (float) ($this->allocated - $this->spent);
    }

    /**
     * Plan §B.4 — "Fonds engagés" : montant des dépenses soumises mais pas
     * encore décaissées. 'pending' EST déjà l'état "engagé" du cahier des
     * charges (une dépense soumise réserve de fait le montant, même si
     * `spent` ne bouge qu'à la validation par le comptable — voir
     * FinanceController::validateExpense()) ; ceci l'expose enfin comme un
     * chiffre à part, sans migration ni changement de l'enum `status`.
     *
     * 'coordinator_approved' (le coordinateur a validé l'opportunité, en
     * attente du paiement comptable) compte aussi comme engagé — c'est même
     * un engagement plus ferme que 'pending' puisque la dépense a déjà passé
     * sa première approbation.
     */
    public function getCommitted(): float
    {
        // Plan §B.7 — amount_in_reference_currency si connu ; sinon amount
        // brut UNIQUEMENT si la dépense n'a pas de devise propre (donc déjà
        // en devise de référence — comprend aussi les lignes créées avant ce
        // champ, jamais peuplé). Une dépense en devise étrangère sans taux
        // confirmé reste exclue (NULL, ignoré par SUM) tant que le comptable
        // ne l'a pas convertie à la validation.
        return (float) $this->expenses()
            ->whereIn('status', ['pending', 'coordinator_approved'])
            ->selectRaw('SUM(COALESCE(amount_in_reference_currency, CASE WHEN currency IS NULL THEN amount END)) as total')
            ->value('total');
    }

    /**
     * Solde réellement disponible une fois les fonds engagés (pending) pris
     * en compte — distinct de getBalance() (allocated - spent uniquement),
     * qui reste inchangé pour tout code qui en dépend déjà.
     */
    public function getAvailableAfterCommitments(): float
    {
        return $this->getBalance() - $this->getCommitted();
    }

    /**
     * Check if budget is over
     */
    public function isOverBudget(): bool
    {
        return $this->spent > $this->allocated;
    }

    /**
     * Get budget consumption percentage
     */
    public function getConsumptionPercentage(): float
    {
        if ($this->allocated == 0) {
            return 0;
        }

        return ($this->spent / $this->allocated) * 100;
    }

    /**
     * Check if alert threshold is reached
     */
    public function shouldTriggerAlert(): bool
    {
        return $this->getConsumptionPercentage() >= $this->alert_threshold;
    }

    /**
     * Écart budgétaire : % de dépassement au-delà de l'alloué (0 tant que
     * spent <= allocated — ce n'est pas l'inverse de getConsumptionPercentage,
     * qui reste < 100% même en approchant l'alloué).
     */
    public function getOverrunPercentage(): float
    {
        if ($this->allocated == 0 || $this->spent <= $this->allocated) {
            return 0;
        }

        return (($this->spent - $this->allocated) / $this->allocated) * 100;
    }
}
