<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FieldForm extends Model
{
    use HasFactory;

    protected $table = 'field_forms';

    protected $fillable = [
        'project_id',
        'activity_id',
        'name',
        'schema_json',
        'version',
        'description',
        'kpi_id',
        'kpi_value_field',
        'requires_photo',
        'requires_gps',
        'requires_signature',
    ];

    protected $casts = [
        'schema_json' => 'json',
        'requires_photo' => 'boolean',
        'requires_gps' => 'boolean',
        'requires_signature' => 'boolean',
    ];

    /**
     * Get the project that owns this form
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * The single activity this form was created for — chosen from activities
     * already assigned to a field agent, which is what scopes the form to
     * that agent's own list (see FieldController::listForms()). Null only
     * for forms created before this link existed.
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    /**
     * Get all submissions for this form
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(FieldSubmission::class, 'form_id');
    }

    /**
     * The KPI a validated submission of this form auto-generates a measure on
     * (see FieldController::validateSubmission). Optional — most forms have none.
     */
    public function kpi(): BelongsTo
    {
        return $this->belongsTo(KPI::class, 'kpi_id');
    }
}
