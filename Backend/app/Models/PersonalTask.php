<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personal task outside any project — visible only to its author. See
 * section 1.6 (centralized Create button) / 1.3 ("Mon travail" hub).
 */
class PersonalTask extends Model
{
    use HasFactory;

    protected $table = 'personal_tasks';

    protected $fillable = [
        'user_id',
        'title',
        'description',
        'due_date',
        'status',
        'completed_at',
    ];

    protected $casts = [
        'due_date' => 'date',
        'completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function markComplete(): void
    {
        $this->update(['status' => 'completed', 'completed_at' => now()]);
    }
}
