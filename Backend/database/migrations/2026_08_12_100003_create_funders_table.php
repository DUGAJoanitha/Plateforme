<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan (fiche projet/finance avancée) §B.6 — un Bailleur comme entité
 * financière à part entière (multi-financeurs, tranches), distincte du rôle
 * utilisateur `partner` (un compte de connexion en lecture seule) et de
 * `projects.funder_name` (texte libre, un seul nom, gardé tel quel pour
 * rétrocompatibilité — voir project_funders.php). Scopé par organisation,
 * comme le reste du modèle multi-tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('name');
            $table->string('country')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funders');
    }
};
