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
        Schema::create('budget_forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedInteger('horizon_months');
            $table->decimal('current_spent', 15, 2);
            $table->decimal('budget_allocated', 15, 2);
            $table->decimal('burn_rate_monthly', 15, 2);
            $table->decimal('projected_spend', 15, 2);
            $table->boolean('will_over_budget');
            $table->decimal('months_until_depleted', 8, 1)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('budget_forecasts');
    }
};
