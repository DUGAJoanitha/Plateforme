<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §D — règles d'éligibilité imposées par un bailleur (ex: "l'alcool
 * n'est jamais éligible", "tout achat > 500 000 FCFA exige des devis
 * comparatifs"). Jamais bloquant côté serveur — voir
 * FunderEligibilityService::evaluate() — une violation lève seulement une
 * alerte visible au comptable à la validation, la décision finale reste
 * humaine (les règles bailleur ont des exceptions dans la vraie vie).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funder_eligibility_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funder_id')->constrained('funders')->cascadeOnDelete();
            $table->enum('rule_type', ['forbidden_keyword', 'amount_cap']);
            // forbidden_keyword: {"keywords": ["alcool", "boisson alcoolisée"]}
            // amount_cap: {"max_amount": 500000}
            $table->json('config_json');
            $table->string('message');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funder_eligibility_rules');
    }
};
