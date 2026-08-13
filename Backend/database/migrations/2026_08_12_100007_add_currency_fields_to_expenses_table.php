<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.7 — multi-devises sur les dépenses.
 *  - currency (nullable) : devise dans laquelle l'agent a réellement payé.
 *    Null = devise de référence du projet (comportement actuel, implicite).
 *  - exchange_rate : taux appliqué pour convertir vers la devise de
 *    référence — SEUL le comptable le fixe, au moment de la validation
 *    (FinanceController::validateExpense). Reste null tant que non fixé.
 *  - amount_in_reference_currency : montant converti, celui qui alimente
 *    réellement budget_lines.spent (jamais `amount` brut dès qu'une devise
 *    étrangère est en jeu). Pour une dépense en devise de référence (le cas
 *    par défaut, 100% de l'historique), calculé immédiatement à la
 *    soumission avec un taux de 1 — identique à `amount`, donc aucun calcul
 *    existant (spent, committed, TEF/TEB/IPC) ne change de résultat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('currency', 3)->nullable()->after('amount');
            $table->decimal('exchange_rate', 12, 6)->nullable()->after('currency');
            $table->decimal('amount_in_reference_currency', 15, 2)->nullable()->after('exchange_rate');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn(['currency', 'exchange_rate', 'amount_in_reference_currency']);
        });
    }
};
