<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI-suggested budget lines (Priority 3) — distinct from budget_lines, no
 * direct creation: a suggestion only becomes a real BudgetLine once an
 * accountant/coordinator/super_admin accepts it (see FinanceController).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('category');
            $table->decimal('suggested_amount', 15, 2);
            $table->text('justification')->nullable();
            $table->enum('status', ['pending', 'accepted', 'rejected', 'modified'])->default('pending');
            $table->timestamps();

            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_suggestions');
    }
};
