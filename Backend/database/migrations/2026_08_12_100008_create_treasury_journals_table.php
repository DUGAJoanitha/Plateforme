<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.8 — journaux de trésorerie (caisse/banque) : d'où sort
 * effectivement l'argent d'une dépense. Un journal a sa propre devise ; les
 * dépenses payées depuis lui doivent être dans cette même devise (voir
 * FinanceController::submitExpense) pour que son solde reste un calcul
 * simple, sans conversion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name');
            $table->enum('type', ['caisse', 'banque'])->default('caisse');
            $table->string('currency', 3)->default('XOF');
            $table->decimal('initial_balance', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_journals');
    }
};
