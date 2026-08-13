<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssumptionHistory extends Model
{
    use HasFactory;

    protected $table = 'assumption_history';

    protected $fillable = [
        'assumption_id',
        'old_status',
        'new_status',
        'changed_by',
        'note',
    ];

    public function assumption(): BelongsTo
    {
        return $this->belongsTo(Assumption::class, 'assumption_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
