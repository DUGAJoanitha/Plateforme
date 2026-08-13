<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §5.4 — concept distinct "Hypothèse" (assumption), entièrement séparé de
 * Risk. Aucun impact sur la table risks ni sur les Risk.mitigation existants
 * (le contingency_plan structuré ne s'applique qu'aux nouvelles hypothèses).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('goal_id')->nullable()->constrained('goals')->nullOnDelete();
            $table->text('description');
            $table->enum('status', ['valid', 'at_risk', 'invalidated'])->default('valid');
            $table->text('contingency_plan')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('project_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assumptions');
    }
};
