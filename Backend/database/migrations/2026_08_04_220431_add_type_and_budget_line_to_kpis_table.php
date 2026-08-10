<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Distinguishes a "project" KPI (manually measured, or fed by field
     * collection — e.g. beneficiaries trained) from a "financial" KPI, whose
     * target/current value is never typed by hand: it's kept in sync with
     * real Finance data (see KPI::syncFromBudget()). budget_line_id is only
     * meaningful for a financial KPI — null means it tracks the whole
     * project's aggregate budget rather than one specific budget line.
     */
    public function up(): void
    {
        Schema::table('kpis', function (Blueprint $table) {
            $table->enum('type', ['project', 'financial'])->default('project')->after('project_id');
            $table->foreignId('budget_line_id')->nullable()->after('type')->constrained('budget_lines')->nullOnDelete();
        });

        // current_value used to mean "value of the latest measure" — it now
        // means the cumulative sum of every measure ever recorded (see
        // KPI::recalculateCurrentValueFromMeasures()). Every existing KPI is
        // 'project' type at this point (the column above just introduced
        // 'financial'), so this backfill applies to all of them uniformly.
        DB::table('kpis')->get(['id'])->each(function ($kpi) {
            $sum = (float) DB::table('kpi_measures')
                ->where('kpi_id', $kpi->id)
                ->whereNull('deleted_at')
                ->sum('value');

            DB::table('kpis')->where('id', $kpi->id)->update(['current_value' => $sum]);
        });
    }

    public function down(): void
    {
        Schema::table('kpis', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_line_id');
            $table->dropColumn('type');
        });
    }
};
