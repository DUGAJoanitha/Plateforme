<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal audit trail for Activity.progress changes — who changed it, when,
 * old/new value. Feeds AIService::generateActivityReport() (delay/stagnation
 * detection) and the project page's activity cards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_progress_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->integer('previous_progress');
            $table->integer('new_progress');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->timestamps();

            $table->index('activity_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_progress_histories');
    }
};
