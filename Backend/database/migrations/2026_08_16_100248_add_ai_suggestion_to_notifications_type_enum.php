<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A9 — "flux d'alertes Smart" : ScanProjectPredictions pousse désormais une
 * notification dès qu'une AIRecommendation CRITIQUE/ÉLEVÉE est nouvellement
 * détectée, au lieu de rester uniquement consultable dans AiInsightsPanel.
 * Same rename-dance as the prior widenings of this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('type_migrating')->nullable();
        });

        DB::statement('UPDATE notifications SET type_migrating = type');

        try {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex(['type']);
            });
        } catch (\Throwable $e) {
            // Nothing to drop on this connection — fine.
        }

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('type');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('type', [
                'budget_alert', 'activity_update', 'kpi_milestone', 'risk_alert', 'system_message',
                'assigned', 'mentioned', 'shared', 'overdue', 'reminder', 'overdue_manual',
                'activity_completed', 'stale_activity', 'ai_suggestion',
            ])->default('system_message')->after('user_id');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->index('type');
        });

        DB::statement('UPDATE notifications SET type = type_migrating');

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('type_migrating');
        });
    }

    public function down(): void
    {
        // Widening-only migration — no safe rollback that wouldn't risk data
        // loss for any 'ai_suggestion' rows already created.
    }
};
