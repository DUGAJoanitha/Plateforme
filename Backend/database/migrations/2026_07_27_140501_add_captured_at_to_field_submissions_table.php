<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The client-declared moment the evidence was actually captured in the field —
 * distinct from created_at/synced_at, which only reflect when the record
 * reached the server (routinely much later under offline-first sync). Needed
 * by the EXIF metadata check (Priority 3) to compare a photo's embedded
 * capture date against what the agent declared, not against the sync time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->timestamp('captured_at')->nullable()->after('gps_lng');
        });
    }

    public function down(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('captured_at');
        });
    }
};
