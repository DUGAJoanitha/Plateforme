<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'type',
        'original_name',
        'uploaded_by',
    ];

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
