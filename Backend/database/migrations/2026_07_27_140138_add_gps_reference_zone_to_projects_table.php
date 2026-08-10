<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-project GPS plausibility bounds for EvidenceValidationService, replacing
 * the hardcoded Togo bounding box. Defaults match the previous hardcoded
 * values so existing behaviour is unchanged until an org explicitly
 * reconfigures a project for its own operating area. Setting all four to
 * null disables the GPS-plausibility check entirely for that project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->decimal('reference_lat_min', 10, 6)->nullable()->default(6.0);
            $table->decimal('reference_lat_max', 10, 6)->nullable()->default(11.2);
            $table->decimal('reference_lng_min', 10, 6)->nullable()->default(-0.2);
            $table->decimal('reference_lng_max', 10, 6)->nullable()->default(1.8);
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['reference_lat_min', 'reference_lat_max', 'reference_lng_min', 'reference_lng_max']);
        });
    }
};
