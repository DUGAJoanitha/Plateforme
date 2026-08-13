<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §5.4 — historique d'évolution des hypothèses ("hypothèses évolutives"),
 * même pattern que risk_histories pour Risk : chaque changement de statut est
 * tracé, jamais écrasé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assumption_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assumption_id')->constrained('assumptions')->cascadeOnDelete();
            $table->string('old_status')->nullable();
            $table->string('new_status');
            $table->text('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('assumption_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assumption_history');
    }
};
