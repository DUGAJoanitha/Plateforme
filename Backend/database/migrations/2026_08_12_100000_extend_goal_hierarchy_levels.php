<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan (fiche projet/finance avancée) §E — chaîne de résultats à 3 niveaux :
 * Objectif Général (global) → Objectif Spécifique (specific) → Résultat
 * Attendu (result). 'result' est le niveau auquel une Activité doit
 * obligatoirement se rattacher (voir ActivityController::store) et devient
 * le nouveau défaut : 'level' n'a jamais été exposé côté API
 * (GoalController ne le validait pas), donc TOUS les objectifs existants
 * sont fonctionnellement déjà des "Résultats Attendus" — c'est le seul
 * niveau qui a jamais porté des activités. Les remapper de 'specific' vers
 * 'result' ne change donc aucun comportement observable ; ça corrige juste
 * leur étiquette pour que la nouvelle contrainte de rattachement (Activité →
 * Goal de niveau 'result') ne bloque aucun projet existant.
 *
 * Widens the enum by add+drop rather than a driver-specific ALTER ...
 * MODIFY/CHECK statement, matching 2026_08_06_163846's precedent, so it
 * stays portable across pgsql (real usage) and sqlite (test suite) without
 * needing doctrine/dbal for a column ->change().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->string('level_tmp')->nullable()->after('level');
        });

        DB::statement("UPDATE goals SET level_tmp = level");

        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('level');
        });

        Schema::table('goals', function (Blueprint $table) {
            $table->enum('level', ['global', 'specific', 'result'])->default('result')->after('goal_group_id');
        });

        // 'specific' was the only value ever written (level was never
        // exposed via the API) — it always meant "the level that holds
        // activities", i.e. what 'result' means now.
        DB::statement("UPDATE goals SET level = 'result' WHERE level_tmp = 'specific'");
        DB::statement("UPDATE goals SET level = level_tmp WHERE level_tmp = 'global'");

        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('level_tmp');
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->string('level_tmp')->nullable()->after('level');
        });

        DB::statement("UPDATE goals SET level_tmp = 'specific' WHERE level = 'result'");
        DB::statement("UPDATE goals SET level_tmp = level WHERE level != 'result'");

        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('level');
        });

        Schema::table('goals', function (Blueprint $table) {
            $table->enum('level', ['global', 'specific'])->default('specific')->after('goal_group_id');
        });

        DB::statement("UPDATE goals SET level = level_tmp");

        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('level_tmp');
        });
    }
};
