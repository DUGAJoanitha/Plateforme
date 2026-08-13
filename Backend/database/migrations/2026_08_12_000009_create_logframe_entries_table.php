<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §5.2 — Cadre Logique / Cadre de Résultats. Table de composition :
 * chaque entrée relie un niveau de la chaîne de résultats (via goal_id,
 * réutilisant la hiérarchie §5.1) à un indicateur KPI existant (kpi_id, FK
 * vers kpis — pas de duplication), avec moyens de vérification et hypothèses.
 * Toutes les FK sont nullables : on compose les données déjà saisies plutôt
 * que de dupliquer la saisie. Aucun impact sur les tables/endpoints existants.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('logframe_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('goal_id')->nullable()->constrained('goals')->nullOnDelete();
            $table->foreignId('kpi_id')->nullable()->constrained('kpis')->nullOnDelete();
            $table->enum('level', ['global', 'specific', 'result'])->default('specific');
            $table->text('means_of_verification')->nullable();
            $table->text('assumptions')->nullable();
            $table->timestamps();

            $table->index('project_id');
            $table->index('goal_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('logframe_entries');
    }
};
