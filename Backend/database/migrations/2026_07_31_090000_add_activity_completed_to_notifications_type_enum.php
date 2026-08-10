<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Mon travail" tasks now update their activity directly (progress/status),
 * without going through the project page — the SE-manager needs a distinct
 * alert the moment an assignee finishes their task (Activity::
 * notifyManagersOfCompletion()), separate from 'activity_update' (which
 * notifies co-assignees on any status/progress change, not managers on
 * completion specifically). Same rename-dance as the two prior widenings of
 * this column (2026_07_26_193909, 2026_07_30_100000).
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
                'activity_completed',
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
        // loss for any 'activity_completed' rows already created.
    }
};
