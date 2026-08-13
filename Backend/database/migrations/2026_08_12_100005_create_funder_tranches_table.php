<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.6 — suivi des tranches de financement (versements attendus/reçus)
 * par bailleur et par projet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funder_tranches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_funder_id')->constrained('project_funders')->cascadeOnDelete();
            $table->string('label');
            $table->decimal('expected_amount', 15, 2);
            $table->decimal('received_amount', 15, 2)->default(0);
            $table->date('expected_date')->nullable();
            $table->date('received_date')->nullable();
            $table->enum('status', ['pending', 'received', 'conditioned'])->default('pending');
            $table->text('condition_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funder_tranches');
    }
};
