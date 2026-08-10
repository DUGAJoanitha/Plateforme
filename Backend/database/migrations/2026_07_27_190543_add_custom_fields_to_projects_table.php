<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the sector-specific extra_fields (config/sectors.php) submitted at
 * project creation — a flexible JSON map rather than sparse nullable columns
 * per possible field, same pattern already used for FieldForm.schema_json /
 * FieldSubmission.data_json.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->json('custom_fields')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('custom_fields');
        });
    }
};
