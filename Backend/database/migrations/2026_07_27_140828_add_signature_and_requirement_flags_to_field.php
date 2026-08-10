<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-form evidence requirements (Priority 4). No dedicated Attachment module
 * exists in this project (checked before writing this migration) — signature
 * storage follows the same pattern already used for field-submission photos:
 * a path on the public disk, referenced by a *_url column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_forms', function (Blueprint $table) {
            $table->boolean('requires_photo')->default(false);
            $table->boolean('requires_gps')->default(false);
            $table->boolean('requires_signature')->default(false);
        });

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->string('signature_url')->nullable()->after('photo_hashes');
        });
    }

    public function down(): void
    {
        Schema::table('field_forms', function (Blueprint $table) {
            $table->dropColumn(['requires_photo', 'requires_gps', 'requires_signature']);
        });

        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn('signature_url');
        });
    }
};
