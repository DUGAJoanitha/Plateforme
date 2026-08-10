<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distinguishes the automatic closure report (fired once an activity is
 * marked completed, see Activity::generateClosureReport()) from the
 * existing on-demand narrative report (ActivityController::generateReport).
 *
 * No DB-level uniqueness constraint on (activity_id, type='closure') —
 * SQLite/Postgres support partial unique indexes but MySQL doesn't, and
 * this app needs to run on all three. The "one active closure report per
 * activity" invariant is enforced purely in Activity::generateClosureReport()
 * via updateOrCreate(), not at the schema level.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_reports', function (Blueprint $table) {
            $table->string('type')->default('on_demand')->after('activity_id');
            $table->text('manual_notes')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('activity_reports', function (Blueprint $table) {
            $table->dropColumn(['type', 'manual_notes']);
        });
    }
};
