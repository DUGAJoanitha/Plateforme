<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds 'flagged_fraud' to field_submissions.status so the automated evidence
 * checks (EvidenceValidationService) can actually block a suspicious
 * submission from being validated, instead of just leaving it 'pending' with
 * an ignorable ai_flags note. Same drop/recreate pattern used for
 * users.role and notifications.type — enum() on Postgres is a varchar +
 * CHECK constraint, not a native type, so it can't be widened in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->string('status_migrating')->nullable();
        });

        DB::statement('UPDATE field_submissions SET status_migrating = status');

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->enum('status', ['pending', 'synced', 'validated', 'rejected', 'flagged_fraud'])->default('pending');
        });

        DB::statement('UPDATE field_submissions SET status = status_migrating');

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('status_migrating');
            $table->index('status');
        });
    }

    public function down(): void
    {
        DB::table('field_submissions')->where('status', 'flagged_fraud')->update(['status' => 'pending']);

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->string('status_migrating')->nullable();
        });

        DB::statement('UPDATE field_submissions SET status_migrating = status');

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->enum('status', ['pending', 'synced', 'validated', 'rejected'])->default('pending');
        });

        DB::statement('UPDATE field_submissions SET status = status_migrating');

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('status_migrating');
            $table->index('status');
        });
    }
};
