<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §6.2 — pièces jointes multiples sur une dépense (factures, reçus,
 * ordres de mission...). Table additive : expense.proof_url (champ unique
 * historique) reste tel quel, rétrocompatible avec les dépenses déjà saisies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('expenses')->cascadeOnDelete();
            $table->string('file_path');
            $table->enum('type', ['facture', 'recu', 'ordre_mission', 'autre'])->default('autre');
            $table->string('original_name')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('expense_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_attachments');
    }
};
