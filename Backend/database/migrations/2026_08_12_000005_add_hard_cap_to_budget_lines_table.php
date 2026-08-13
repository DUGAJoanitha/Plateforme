<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §6.3 — gestion du dépassement de budget : paramètre de configuration
 * par ligne budgétaire. Défaut false = comportement actuel strictement
 * conservé (détection notificative uniquement) ; quand true,
 * FinanceController::submitExpense rejette une dépense qui dépasserait
 * l'enveloppe. Activation à la demande, jamais imposée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->boolean('enforce_hard_cap')->default(false)->after('alert_threshold');
        });
    }

    public function down(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->dropColumn('enforce_hard_cap');
        });
    }
};
