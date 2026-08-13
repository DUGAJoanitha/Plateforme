<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §5.3 — désagrégation des KPIs. kpi_measure_breakdowns ventile une
 * mesure par dimension (genre, tranche d'âge, région, catégorie — valeur
 * libre configurable). Ne touche jamais kpi_measures.value (le total reste
 * indépendant) : la ventilation est un complément optionnel, jamais requis,
 * donc les mesures existantes restent valides sans ventilation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kpi_measure_breakdowns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kpi_measure_id')->constrained('kpi_measures')->cascadeOnDelete();
            $table->string('dimension', 50);
            $table->string('breakdown_key', 100);
            $table->decimal('value', 15, 2);
            $table->timestamps();

            $table->index('kpi_measure_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kpi_measure_breakdowns');
    }
};
