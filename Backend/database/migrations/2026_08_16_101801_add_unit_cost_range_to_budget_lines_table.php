<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A3 — "détecteur de mensonges" : le rapprochement finance <-> terrain
 * (ressources consommées vs résultats déclarés) a besoin d'une fourchette de
 * coût unitaire plausible, définie une fois par le S&E/comptable à la
 * création de la ligne. Sans elle, aucune détection n'est possible pour
 * cette ligne — c'est un champ optionnel, jamais rétroactif sur les lignes
 * existantes (NULL = pas de rapprochement possible, pas d'anomalie détectée).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->decimal('expected_unit_cost_min', 15, 2)->nullable()->after('account_code');
            $table->decimal('expected_unit_cost_max', 15, 2)->nullable()->after('expected_unit_cost_min');
            // Le KPI qui mesure "combien d'unités livrées" pour cette ligne
            // (ex. "Personnes vaccinées") — même convention FK que
            // Activity.budget_line_id/kpi_id et KPI.budget_line_id.
            $table->foreignId('unit_kpi_id')->nullable()->after('expected_unit_cost_max')->constrained('kpis')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_kpi_id');
            $table->dropColumn(['expected_unit_cost_min', 'expected_unit_cost_max']);
        });
    }
};
