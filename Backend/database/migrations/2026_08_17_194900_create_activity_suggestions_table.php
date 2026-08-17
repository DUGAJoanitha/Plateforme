<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §I — suggestions IA d'activités depuis un objectif "Résultat Attendu",
 * même famille que risk_suggestions/kpi_suggestions : un point de départ à
 * accepter/affiner ou rejeter, jamais une Activity créée directement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('goal_id')->constrained('goals')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('justification')->nullable();
            $table->enum('status', ['pending', 'accepted', 'rejected', 'modified'])->default('pending');
            $table->timestamps();

            $table->index('goal_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_suggestions');
    }
};
