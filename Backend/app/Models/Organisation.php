<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organisation extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Fallback informational expense-validation threshold when this org has
     * no ValidationRule row (or an inactive one) — mirrors the historical
     * Expense::DG_VALIDATION_THRESHOLD value so existing demo data/tests
     * keep behaving the same without needing a seeded rule.
     */
    public const DEFAULT_VALIDATION_THRESHOLD = 500000;

    protected $table = 'organisations';

    protected $fillable = [
        'name',
        'type',
        'sector',
        'sector_description',
        'project_description_draft',
        'country',
        'settings_json',
        'onboarding_completed_at',
        'logo_path',
    ];

    protected $casts = [
        'settings_json' => 'json',
        'onboarding_completed_at' => 'datetime',
    ];

    /**
     * The suggested KPI templates / risk categories / vocabulary for this
     * organisation's sector (see config/sectors.php), or the generic "other"
     * preset if no sector was chosen yet.
     */
    public function sectorPreset(): array
    {
        $options = config('sectors.options');

        return $options[$this->sector] ?? $options['other'];
    }

    /**
     * Get all users belonging to this organisation
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'org_id');
    }

    /**
     * Get all projects for this organisation
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'org_id');
    }

    /**
     * Get all programmes for this organisation
     */
    public function programmes(): HasMany
    {
        return $this->hasMany(Programme::class, 'org_id');
    }

    /**
     * The organisation's configurable, informational expense-validation
     * threshold (see ValidationRuleController). One rule per organisation.
     */
    public function validationRule(): HasOne
    {
        return $this->hasOne(ValidationRule::class, 'organisation_id');
    }

    /**
     * The threshold above which a submitted expense triggers a courtesy
     * "for information" notification to the project coordinator — never a
     * validation requirement, which always belongs solely to the accountant.
     */
    public function getExpenseValidationThreshold(): float
    {
        $rule = $this->validationRule;

        return $rule && $rule->active
            ? (float) $rule->threshold_amount
            : (float) self::DEFAULT_VALIDATION_THRESHOLD;
    }

    /**
     * Plan §H — a second, higher informational threshold: crossing it
     * notifies super_admin (the org's "direction") in addition to the
     * accountant's own courtesy heads-up above. Null when no rule exists,
     * the rule is inactive, or the org never set one — deliberately opt-in,
     * unlike threshold_amount which always has a default. Never a new
     * approval step, never touches ExpensePolicy.
     */
    public function getExpenseDirectorAlertThreshold(): ?float
    {
        $rule = $this->validationRule;

        return $rule && $rule->active && $rule->director_alert_threshold !== null
            ? (float) $rule->director_alert_threshold
            : null;
    }
}
