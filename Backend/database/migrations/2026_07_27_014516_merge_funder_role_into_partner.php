<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Business rule change: 'funder' and 'partner' were always granted identical
 * permissions everywhere (BudgetLinePolicy, ExpensePolicy, KPIPolicy all omit
 * both equally; DashboardController routed both to the same donor() method) —
 * they are merged into a single role, keeping the 'partner' slug (displayed
 * as "Bailleur/Partenaire" in the UI) to minimize churn, per explicit product
 * decision. Existing 'funder' users are converted to 'partner' before the
 * enum is narrowed, so no data is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1) Convert data first, while both values are still valid under the old enum.
        DB::table('users')->where('role', 'funder')->update(['role' => 'partner']);

        // 2) Narrow the enum from 7 to 6 values (drop/recreate, since Laravel's
        // enum() on Postgres is a varchar + CHECK constraint, not a native type —
        // same pattern used for notifications.type earlier in this project).
        Schema::table('users', function (Blueprint $table) {
            $table->string('role_migrating')->nullable();
        });

        DB::statement('UPDATE users SET role_migrating = role');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['super_admin', 'coordinator', 'se_manager', 'field_agent', 'accountant', 'partner'])
                ->default('field_agent');
        });

        DB::statement('UPDATE users SET role = role_migrating');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role_migrating');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role_migrating')->nullable();
        });

        DB::statement('UPDATE users SET role_migrating = role');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['super_admin', 'coordinator', 'se_manager', 'field_agent', 'accountant', 'funder', 'partner'])
                ->default('field_agent');
        });

        DB::statement('UPDATE users SET role = role_migrating');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role_migrating');
        });
    }
};
