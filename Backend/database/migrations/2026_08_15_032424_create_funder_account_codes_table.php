<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan comptable imposé par un bailleur : une liste de codes/libellés
 * suggérés que le comptable utilise à la création d'une ligne budgétaire
 * (BudgetLine.account_code reste un champ texte libre — ceci n'est qu'un
 * catalogue de suggestions, jamais une contrainte bloquante côté serveur,
 * pour ne rien casser des lignes existantes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funder_account_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funder_id')->constrained('funders')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('label');
            $table->timestamps();

            $table->unique(['funder_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funder_account_codes');
    }
};
