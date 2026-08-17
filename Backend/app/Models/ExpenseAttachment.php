<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Plan §6.2 — pièce jointe d'une dépense (facture, reçu, ordre de mission...).
 * Complément additif du champ unique expense.proof_url : une dépense peut
 * désormais porter plusieurs fichiers sans rien casser de l'existant.
 */
class ExpenseAttachment extends Model
{
    use HasFactory;

    protected $table = 'expense_attachments';

    protected $fillable = [
        'expense_id',
        'file_path',
        'file_hash',
        'type',
        'original_name',
        'uploaded_by',
    ];

    // Directly renderable/downloadable URL — file_path is only ever a raw
    // `public` disk path, unusable as-is by the frontend. Only appended when
    // FinanceController::expenses() actually eager-loads file_path (see its
    // role-conditional $attachmentColumns) — accessing it on a partial
    // load (id/expense_id only) would just yield null, harmlessly.
    protected $appends = ['url'];

    public function getUrlAttribute(): ?string
    {
        return $this->file_path ? Storage::disk('public')->url($this->file_path) : null;
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
