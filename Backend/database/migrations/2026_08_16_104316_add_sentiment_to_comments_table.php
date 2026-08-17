<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A1 — analyse de sentiment des retours (commentaires projet/activité).
 * Nullable/absent tant que l'analyse n'a pas encore tourné (job asynchrone,
 * voir AnalyzeCommentSentimentJob) — jamais un blocage de la création du
 * commentaire lui-même.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->enum('sentiment', ['positive', 'neutral', 'negative', 'tense'])->nullable()->after('content');
            $table->timestamp('sentiment_analyzed_at')->nullable()->after('sentiment');
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn(['sentiment', 'sentiment_analyzed_at']);
        });
    }
};
