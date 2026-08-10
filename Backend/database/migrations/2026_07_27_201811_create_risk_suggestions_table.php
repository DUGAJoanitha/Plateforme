<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI-suggested risks (Priority 4) — same pattern as budget_suggestions:
 * distinct from risks, no direct creation. An accepted suggestion becomes a
 * real Risk with identified_by left null (marks it as AI-originated, as
 * opposed to a manually-declared risk which always has identified_by set —
 * see RiskController::store()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('risk_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('title');
            $table->string('category');
            $table->integer('probability');
            $table->integer('impact');
            $table->text('justification')->nullable();
            $table->enum('status', ['pending', 'accepted', 'rejected', 'modified'])->default('pending');
            $table->timestamps();

            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('risk_suggestions');
    }
};
