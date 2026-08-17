<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A2 — extraction automatique d'indicateurs depuis du texte libre (ex. "Nous
 * avons distribué des kits à 45 femmes ce matin" -> suggestion pour le KPI
 * "Femmes bénéficiaires" = 45). JAMAIS d'écriture directe dans kpi_measures
 * — c'est la fonctionnalité la plus sensible du plan IA : une extraction
 * erronée non vérifiée fausse durablement un rapport bailleur. Même pattern
 * "suggestion à valider" que risk_suggestions/budget_suggestions, jamais
 * d'auto-acceptation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kpi_extraction_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained('comments')->nullOnDelete();
            $table->foreignId('kpi_id')->constrained('kpis')->cascadeOnDelete();
            $table->decimal('suggested_value', 15, 2);
            $table->float('confidence');
            $table->text('excerpt');
            $table->enum('status', ['pending', 'accepted', 'rejected'])->default('pending');
            $table->timestamps();

            $table->index('project_id');
            $table->index(['kpi_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kpi_extraction_suggestions');
    }
};
