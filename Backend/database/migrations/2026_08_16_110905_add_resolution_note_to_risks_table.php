<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A7/B5 — moteur de recommandations basé sur l'historique (version simple) :
 * quand un risque est réellement résolu, capturer ce qui a marché constitue,
 * au fil du temps, une base de résolutions passées par catégorie —
 * réutilisée par AIService::generateMitigationPlan() pour suggérer une
 * option déjà éprouvée sur un risque similaire. Nullable et jamais requis
 * côté serveur (voir RiskController::update()) pour ne rien casser des
 * flux de clôture existants — encouragé côté formulaire, pas imposé côté API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('risks', function (Blueprint $table) {
            $table->text('resolution_note')->nullable()->after('mitigation');
        });
    }

    public function down(): void
    {
        Schema::table('risks', function (Blueprint $table) {
            $table->dropColumn('resolution_note');
        });
    }
};
