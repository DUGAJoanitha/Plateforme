<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The original `type` enum only covered org-wide alerts (budget/kpi/risk/system).
 * The Inbox module (see NotificationController + app/pages/inbox.vue) needs
 * per-user tabs — Attribué / Mentionné / Partagé / En retard / Rappels — so the
 * enum is widened to include: assigned, mentioned, shared, overdue, reminder.
 * Also adds `link`, the target the Inbox item navigates to when clicked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('type_migrating')->nullable();
        });

        DB::statement('UPDATE notifications SET type_migrating = type');

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn('type');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('type', [
                'budget_alert', 'activity_update', 'kpi_milestone', 'risk_alert', 'system_message',
                'assigned', 'mentioned', 'shared', 'overdue', 'reminder',
            ])->default('system_message')->after('user_id');
            $table->string('link')->nullable()->after('data_json');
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
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('link');
        });
    }
};
