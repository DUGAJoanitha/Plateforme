<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            // Set when the quick ○/✓ toggle marks the activity completed, so
            // toggling back to in_progress can restore the last manual value
            // instead of leaving progress stuck at 100.
            $table->unsignedTinyInteger('progress_before_completion')->nullable()->after('progress');
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('progress_before_completion');
        });
    }
};
