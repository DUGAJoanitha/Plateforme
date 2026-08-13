<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.8 — quel journal (caisse/banque) a payé cette dépense. Nullable :
 * aucune dépense existante n'est affectée, et une dépense peut toujours être
 * soumise sans (comme aujourd'hui) si l'organisation ne suit pas encore ses
 * journaux de trésorerie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('journal_id')->nullable()->after('budget_line_id')->constrained('treasury_journals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('journal_id');
        });
    }
};
