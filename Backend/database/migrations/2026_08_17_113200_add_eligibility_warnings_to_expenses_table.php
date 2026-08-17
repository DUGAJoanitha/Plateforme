<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §D — résultat (jamais bloquant) de FunderEligibilityService::evaluate()
 * à la soumission, visible au comptable avant sa décision de paiement.
 * Null tant qu'aucune règle bailleur n'existe pour ce projet, ou qu'aucune
 * n'est violée — jamais une raison de rejeter automatiquement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->json('eligibility_warnings')->nullable()->after('proof_url');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('eligibility_warnings');
        });
    }
};
