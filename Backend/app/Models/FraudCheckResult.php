<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FraudCheckResult extends Model
{
    use HasFactory;

    protected $table = 'fraud_check_results';

    protected $fillable = [
        'field_submission_id',
        'check_type',
        'result',
        'details_json',
    ];

    protected $casts = [
        'details_json' => 'json',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(FieldSubmission::class, 'field_submission_id');
    }
}
