<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI-suggested KPIs from the project's type (config/project_types.php's
 * kpi_templates — defined since Partie E but never actually consumed by
 * anything until now). Exact same pattern as risk_suggestions: a starting
 * checklist to accept/refine or reject, never a direct KPI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kpi_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->float('target_value');
            $table->text('justification')->nullable();
            $table->enum('status', ['pending', 'accepted', 'rejected', 'modified'])->default('pending');
            $table->timestamps();

            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kpi_suggestions');
    }
};
