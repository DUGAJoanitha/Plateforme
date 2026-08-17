<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A4 — estimation indicative du nombre de personnes présentes sur la
 * première photo jointe à une soumission (vision IA), pour comparaison
 * visuelle par le relecteur avec les données déclarées. NULL = jamais
 * calculé (pas de photo, échec du provider, ou mode démo — voir
 * AIService::estimateHeadcount()) : ne jamais confondre "pas d'estimation"
 * avec "0 personne comptée".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->unsignedSmallInteger('photo_headcount_estimate')->nullable()->after('photo_hashes');
            $table->string('photo_headcount_confidence')->nullable()->after('photo_headcount_estimate');
        });
    }

    public function down(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn(['photo_headcount_estimate', 'photo_headcount_confidence']);
        });
    }
};
