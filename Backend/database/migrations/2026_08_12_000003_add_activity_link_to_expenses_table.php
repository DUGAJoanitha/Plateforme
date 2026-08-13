<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §6.1 — étape 1 (non-bloquante) : dépenses adossées aux activités.
 * activity_id est NULLABLE et onDelete('set null') : aucune dépense existante
 * n'est cassée, et la suppression d'une activité n'est jamais bloquée par une
 * dépense historique qui y serait rattachée. L'obligation (étape 2) est une
 * décision produit à part, hors périmètre "sans régression".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('activity_id')->nullable()->after('budget_line_id')->constrained('activities')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('activity_id');
        });
    }
};
