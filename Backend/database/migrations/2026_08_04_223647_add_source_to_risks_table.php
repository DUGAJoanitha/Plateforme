<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tags a Risk as app-detected (vs. manually declared, source_type null)
     * and records which real record triggered it — an Activity, BudgetLine,
     * or KPI id, depending on source_type. Lets the detection scan
     * (ScanDetectedRisks) avoid recreating a duplicate risk for a condition
     * it already flagged, and auto-close the risk once that condition is
     * no longer true.
     */
    public function up(): void
    {
        Schema::table('risks', function (Blueprint $table) {
            $table->string('source_type')->nullable()->after('project_id');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');

            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::table('risks', function (Blueprint $table) {
            $table->dropIndex(['source_type', 'source_id']);
            $table->dropColumn(['source_type', 'source_id']);
        });
    }
};
