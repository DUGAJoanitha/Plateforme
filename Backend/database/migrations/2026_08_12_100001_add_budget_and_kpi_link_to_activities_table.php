<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan (fiche projet/finance avancée) §F — champs d'assignation d'activité :
 * budget_line_id (le "budget prévu" de l'activité — distinct du lien
 * expenses.activity_id qui suit les dépenses réelles) et kpi_id (sélection
 * explicite d'un indicateur existant, en complément de l'auto-création déjà
 * en place dans Activity::booted(), jamais en remplacement). Toutes deux
 * nullable : aucune activité existante n'est affectée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->foreignId('budget_line_id')->nullable()->after('goal_id')->constrained('budget_lines')->nullOnDelete();
            $table->foreignId('kpi_id')->nullable()->after('budget_line_id')->constrained('kpis')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_line_id');
            $table->dropConstrainedForeignId('kpi_id');
        });
    }
};
