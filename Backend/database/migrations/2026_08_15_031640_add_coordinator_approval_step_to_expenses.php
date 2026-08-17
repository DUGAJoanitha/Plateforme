<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Introduces the coordinator "opportunity approval" step between submission
 * and the accountant's final payment validation — see ExpensePolicy for the
 * full separation-of-duties rule this enables. Same drop/recreate pattern as
 * 2026_07_27_014516_merge_funder_role_into_partner.php, needed because
 * Laravel's enum() compiles differently per driver (native type on MySQL,
 * varchar + CHECK on Postgres/SQLite) so there's no single portable ALTER.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('status_migrating')->nullable();
            $table->foreignId('coordinator_approved_by')->nullable()->after('validated_at')->constrained('users')->nullOnDelete();
            $table->timestamp('coordinator_approved_at')->nullable()->after('coordinator_approved_by');
        });

        DB::statement('UPDATE expenses SET status_migrating = status');

        // The original create_expenses_table migration indexed 'status' —
        // that index must be dropped before the column itself, or SQLite's
        // table-rebuild-based dropColumn() fails trying to reconcile an
        // index that still references the about-to-vanish column.
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->enum('status', ['pending', 'coordinator_approved', 'validated', 'rejected'])->default('pending')->after('description');
        });

        DB::statement('UPDATE expenses SET status = status_migrating');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('status_migrating');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('status_migrating')->nullable();
        });

        DB::statement("UPDATE expenses SET status_migrating = CASE WHEN status = 'coordinator_approved' THEN 'pending' ELSE status END");

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->enum('status', ['pending', 'validated', 'rejected'])->default('pending')->after('description');
        });

        DB::statement('UPDATE expenses SET status = status_migrating');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('status_migrating');
            $table->index('status');
            $table->dropConstrainedForeignId('coordinator_approved_by');
            $table->dropColumn('coordinator_approved_at');
        });
    }
};
