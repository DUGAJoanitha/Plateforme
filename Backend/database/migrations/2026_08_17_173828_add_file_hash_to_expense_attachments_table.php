<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §E — même mécanisme que FieldSubmission::photo_hashes : un sha256 du
 * fichier calculé à l'upload, pour détecter une même facture soumise deux
 * fois comme justificatif (par erreur ou par fraude). Jamais bloquant —
 * voir FinanceController::expenses(), qui n'en fait qu'une alerte visible
 * au comptable avant sa décision de paiement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_attachments', function (Blueprint $table) {
            $table->string('file_hash', 64)->nullable()->after('file_path');
            $table->index('file_hash');
        });
    }

    public function down(): void
    {
        Schema::table('expense_attachments', function (Blueprint $table) {
            $table->dropIndex(['file_hash']);
            $table->dropColumn('file_hash');
        });
    }
};
