<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityProgressHistory extends Model
{
    use HasFactory;

    protected $table = 'activity_progress_histories';

    protected $fillable = [
        'activity_id',
        'previous_progress',
        'new_progress',
        'changed_by',
        'changed_at',
    ];

    protected $casts = [
        'previous_progress' => 'integer',
        'new_progress' => 'integer',
        'changed_at' => 'datetime',
    ];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
