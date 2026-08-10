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
    ];

    protected $casts = [
        'allocated' => 'decimal:2',
        'spent' => 'decimal:2',
        'alert_threshold' => 'integer',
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
     * Get remaining balance
     */
    public function getBalance(): float
    {
        return (float) ($this->allocated - $this->spent);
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
