<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('field_forms', function (Blueprint $table) {
            // Optional link at the form-type level (not per submission): when set,
            // a validated submission of this form auto-generates a KPIMeasure.
            $table->foreignId('kpi_id')->nullable()->after('project_id')->constrained('kpis')->nullOnDelete();
            // Which key of the submission's data_json JSON holds the numeric value to record.
            $table->string('kpi_value_field')->nullable()->after('kpi_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('field_forms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kpi_id');
            $table->dropColumn('kpi_value_field');
        });
    }
};
