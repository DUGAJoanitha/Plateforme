<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Same audit-trail pattern as budget_forecasts: a row per computation of
     * Project::risk_score (AIService::predictRisks()/calculateRiskScore()),
     * so "why was this project at 82 on this date" can be answered instead
     * of only ever seeing the latest overwritten value.
     */
    public function up(): void
    {
        Schema::create('risk_score_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->float('risk_score');
            $table->string('risk_level');
            $table->json('factors')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('risk_score_history');
    }
};
