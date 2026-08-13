<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §6.3 — circuit de réallocation budgétaire. Table entièrement nouvelle
 * : aucun comportement existant de BudgetLine/Expense n'est modifié. Le statut
 * pending est la valeur par défaut ; approved_by/approved_at ne sont
 * renseignés qu'au moment de la décision (comptable ou gestionnaire).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_reallocation_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_budget_line_id')->constrained('budget_lines')->cascadeOnDelete();
            $table->foreignId('to_budget_line_id')->constrained('budget_lines')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->timestamp('approved_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('from_budget_line_id');
            $table->index('to_budget_line_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_reallocation_requests');
    }
};
