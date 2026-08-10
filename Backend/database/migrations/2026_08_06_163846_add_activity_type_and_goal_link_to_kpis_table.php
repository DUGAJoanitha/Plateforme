<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Third KPI type, alongside 'project' (manual/field-collection) and
 * 'financial' (synced from Finance — see KPI::syncFromBudget()): 'activity',
 * whose target/current value is kept in sync with a Goal's activities
 * (KPI::syncFromActivities()) — completed count vs total, mirroring the
 * financial type's "spent vs allocated" exactly. goal_id null means it
 * tracks the whole project's activities, same "null = project-wide
 * aggregate" convention as budget_line_id.
 *
 * Widens the type enum by add+drop rather than a driver-specific ALTER ...
 * MODIFY/CHECK statement, so it stays portable across pgsql (real usage)
 * and sqlite (test suite) without needing doctrine/dbal for a column
 * ->change().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kpis', function (Blueprint $table) {
            $table->string('type_tmp')->nullable()->after('type');
        });

        DB::statement('UPDATE kpis SET type_tmp = type');

        Schema::table('kpis', function (Blueprint $table) {
            $table->dropColumn('type');
        });

        Schema::table('kpis', function (Blueprint $table) {
            $table->enum('type', ['project', 'financial', 'activity'])->default('project')->after('project_id');
        });

        DB::statement('UPDATE kpis SET type = type_tmp');

        Schema::table('kpis', function (Blueprint $table) {
            $table->dropColumn('type_tmp');
            $table->foreignId('goal_id')->nullable()->after('budget_line_id')->constrained('goals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('kpis', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goal_id');
        });

        Schema::table('kpis', function (Blueprint $table) {
            $table->string('type_tmp')->nullable()->after('type');
        });

        DB::statement("UPDATE kpis SET type_tmp = 'project' WHERE type = 'activity'");
        DB::statement("UPDATE kpis SET type_tmp = type WHERE type != 'activity'");

        Schema::table('kpis', function (Blueprint $table) {
            $table->dropColumn('type');
        });

        Schema::table('kpis', function (Blueprint $table) {
            $table->enum('type', ['project', 'financial'])->default('project')->after('project_id');
        });

        DB::statement('UPDATE kpis SET type = type_tmp');

        Schema::table('kpis', function (Blueprint $table) {
            $table->dropColumn('type_tmp');
        });
    }
};
