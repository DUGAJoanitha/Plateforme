<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Priorité 3 of the activity-tracking additions: a manual "Relancer" action
 * (ActivityController::remind) needs to read as distinct from the
 * automatic overdue notification raised daily by notifications:scan-overdue
 * (see ScanOverdueActivities) — same "who's this from" signal the Inbox
 * already gives comments ("shared" vs "mentioned"). Same rename-dance as
 * 2026_07_26_193909_expand_notification_types_and_add_link_to_notifications_table
 * for widening an enum column across SQLite/Postgres/MySQL alike.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('type_migrating')->nullable();
        });

        DB::statement('UPDATE notifications SET type_migrating = type');

        // Whether notifications_type_index actually exists varies by
        // connection: present on SQLite (the test DB — dropping the column
        // first fails there with "error in index ... after drop column"),
        // absent on this project's Postgres dev DB (the original
        // 2026_07_26_193909 migration's own index() call apparently never
        // landed there). Attempt the drop and swallow a missing-index
        // failure rather than hard-coding either assumption.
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
        // loss for any 'overdue_manual' rows already created (same trade-off
        // as the migration this one mirrors).
    }
};
