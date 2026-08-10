<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Priority 2 of the Risk module correction: adds the fields identified as
 * missing against the cahier des charges reference (title, category, owner,
 * who/when identified, when closed), and aligns the status enum's spelling
 * with the rest of the spec ('monitored' -> 'monitoring') while adding the
 * missing 'occurred' value (risk materialized). Existing data is preserved:
 * identified_at backfills from created_at, closed_at backfills from
 * updated_at for already-closed risks, 'monitored' rows are converted to
 * 'monitoring' before the enum is narrowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('risks', function (Blueprint $table) {
            $table->string('title')->nullable()->after('id');
            $table->string('category')->nullable()->after('title');
            $table->foreignId('owner_id')->nullable()->after('mitigation')->constrained('users')->nullOnDelete();
            $table->foreignId('identified_by')->nullable()->after('owner_id')->constrained('users')->nullOnDelete();
            $table->timestamp('identified_at')->nullable()->after('identified_by');
            $table->timestamp('closed_at')->nullable()->after('identified_at');
        });

        DB::statement("UPDATE risks SET identified_at = created_at WHERE identified_at IS NULL");
        DB::statement("UPDATE risks SET closed_at = updated_at WHERE status = 'closed' AND closed_at IS NULL");

        // 1) Convert data first, while 'monitored' is still a valid enum value.
        DB::table('risks')->where('status', 'monitored')->update(['status' => 'monitoring']);

        // 2) Widen/rename the enum (drop/recreate — enum() on Postgres is a
        // varchar + CHECK constraint, not a native type; same pattern used
        // for users.role, notifications.type, field_submissions.status).
        Schema::table('risks', function (Blueprint $table) {
            $table->string('status_migrating')->nullable();
        });

        DB::statement('UPDATE risks SET status_migrating = status');

        Schema::table('risks', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('risks', function (Blueprint $table) {
            $table->enum('status', ['identified', 'monitoring', 'mitigated', 'occurred', 'closed'])->default('identified');
        });

        DB::statement('UPDATE risks SET status = status_migrating');

        Schema::table('risks', function (Blueprint $table) {
            $table->dropColumn('status_migrating');
        });
    }

    public function down(): void
    {
        DB::table('risks')->where('status', 'occurred')->update(['status' => 'monitoring']);
        DB::table('risks')->where('status', 'monitoring')->update(['status' => 'monitored']);

        Schema::table('risks', function (Blueprint $table) {
            $table->string('status_migrating')->nullable();
        });

        DB::statement('UPDATE risks SET status_migrating = status');

        Schema::table('risks', function (Blueprint $table) {
            $table->dropColumn('status');
        });

        Schema::table('risks', function (Blueprint $table) {
            $table->enum('status', ['identified', 'monitored', 'mitigated', 'closed'])->default('identified');
        });

        DB::statement('UPDATE risks SET status = status_migrating');

        Schema::table('risks', function (Blueprint $table) {
            $table->dropColumn('status_migrating');
        });

        Schema::table('risks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('identified_by');
            $table->dropConstrainedForeignId('owner_id');
            $table->dropColumn(['title', 'category', 'identified_at', 'closed_at']);
        });
    }
};
