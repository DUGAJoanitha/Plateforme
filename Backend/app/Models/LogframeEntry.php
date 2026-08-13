<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan §5.2 — entrée du Cadre Logique / Cadre de Résultats. Table de
 * composition : relie un niveau de la chaîne de résultats (via goal_id,
 * hiérarchie §5.1) à un indicateur KPI existant (kpi_id), avec moyens de
 * vérification et hypothèses. On compose des données déjà saisies plutôt que
 * de dupliquer une saisie.
 */
class LogframeEntry extends Model
{
    use HasFactory;

    public const LEVELS = ['global', 'specific', 'result'];

    protected $table = 'logframe_entries';

    protected $fillable = [
        'project_id',
        'goal_id',
        'kpi_id',
        'level',
        'means_of_verification',
        'assumptions',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class, 'goal_id');
    }

    public function kpi(): BelongsTo
    {
        return $this->belongsTo(KPI::class, 'kpi_id');
    }
}
