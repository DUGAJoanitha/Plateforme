<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Same idempotency pattern as risks.source_type/source_id (see
     * 2026_08_04_223647_add_source_to_risks_table.php): lets
     * App\Console\Commands\ScanProjectPredictions recognise a condition it
     * already raised a recommendation for — updating it in place instead of
     * spamming a new row every day — and auto-resolve (mark read) once that
     * condition clears.
     */
    public function up(): void
    {
        Schema::table('ai_recommendations', function (Blueprint $table) {
            $table->string('source_type')->nullable()->after('type');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');

            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_recommendations', function (Blueprint $table) {
            $table->dropIndex(['source_type', 'source_id']);
            $table->dropColumn(['source_type', 'source_id']);
        });
    }
};
