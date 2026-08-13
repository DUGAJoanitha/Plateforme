<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.9 — plan de compte : un simple champ libre filtrable, pas une
 * table de plan comptable normalisée (over-engineering pour un besoin non
 * encore formalisé — le cahier des charges lui-même ne demandait qu'un
 * VARCHAR(20) sur la ligne budgétaire).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->string('account_code', 20)->nullable()->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->dropColumn('account_code');
        });
    }
};
