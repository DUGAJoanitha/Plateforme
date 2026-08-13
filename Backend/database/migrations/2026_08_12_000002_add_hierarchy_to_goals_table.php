<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §5.1 — décomposition de la chaîne de résultats sur Goal :
 *  - level (global|specific) : défaut 'specific' pour TOUS les objectifs
 *    existants → le comportement actuel est préservé, rien ne devient
 *    "global" sans action explicite.
 *  - parent_goal_id (auto-référence nullable) : hiérarchie Objectif Global →
 *    Objectif Spécifique → (éventuellement) Résultat Attendu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->enum('level', ['global', 'specific'])->default('specific')->after('goal_group_id');
            $table->foreignId('parent_goal_id')->nullable()->after('level')->constrained('goals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_goal_id');
            $table->dropColumn('level');
        });
    }
};
