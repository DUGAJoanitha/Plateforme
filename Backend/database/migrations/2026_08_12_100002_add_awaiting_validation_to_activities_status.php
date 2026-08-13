<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan (fiche projet/finance avancée) §G — nouveau statut intermédiaire :
 * une activité liée à un FieldForm passe par 'awaiting_validation' entre la
 * soumission terrain (propre ou fraud-check clean) et la clôture effective,
 * qui n'arrive plus que via FieldController::validateSubmission() (le
 * Responsable S&E). Les activités sans FieldForm ne voient jamais ce statut
 * et gardent leur comportement de clôture directe inchangé.
 *
 * Widens the enum by add+drop rather than a driver-specific ALTER ...
 * MODIFY/CHECK statement, matching the kpis.type / goals.level precedents,
 * so it stays portable across pgsql (real usage) and sqlite (test suite).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->string('status_tmp')->nullable()->after('status');
        });

        DB::statement('UPDATE activities SET status_tmp = status');

        // 'status' carries an index (create_activities_table.php) — SQLite
        // refuses to drop a column that's still indexed, so the index has
        // to go first and be recreated once the widened column is back.
        Schema::table('activities', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->enum('status', ['pending', 'in_progress', 'blocked', 'awaiting_validation', 'completed', 'cancelled'])
                ->default('pending')
                ->after('end_date');
        });

        DB::statement('UPDATE activities SET status = status_tmp');

        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('status_tmp');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->string('status_tmp')->nullable()->after('status');
        });

        // No existing row can be 'awaiting_validation' pre-migration, but a
        // rollback after this feature has been used in production needs a
        // safe fallback: 'in_progress' is the closest prior equivalent
        // (submitted but not yet closed).
        DB::statement("UPDATE activities SET status_tmp = 'in_progress' WHERE status = 'awaiting_validation'");
        DB::statement("UPDATE activities SET status_tmp = status WHERE status != 'awaiting_validation'");

        Schema::table('activities', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->enum('status', ['pending', 'in_progress', 'blocked', 'completed', 'cancelled'])
                ->default('pending')
                ->after('end_date');
        });

        DB::statement('UPDATE activities SET status = status_tmp');

        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('status_tmp');
            $table->index('status');
        });
    }
};
