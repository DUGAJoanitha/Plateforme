<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.6 — plan de financement : qui finance quoi, et pour combien.
 * `projects.funder_name` (texte libre, un seul bailleur) reste inchangé et
 * continue de fonctionner comme raccourci d'affichage tant que cette table
 * n'est pas renseignée — jamais supprimé, jamais migré automatiquement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_funders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('funder_id')->constrained('funders')->cascadeOnDelete();
            $table->decimal('contribution_amount', 15, 2)->nullable();
            $table->decimal('contribution_percent', 5, 2)->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'funder_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_funders');
    }
};
