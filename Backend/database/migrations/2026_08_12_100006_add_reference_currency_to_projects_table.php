<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §B.7 — devise de référence du projet. Nullable + défaut 'XOF' (FCFA,
 * la devise implicite partout ailleurs dans le code aujourd'hui — voir le
 * message en dur "FCFA" dans FinanceController) : tout projet existant se
 * comporte exactement comme avant, en FCFA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('reference_currency', 3)->default('XOF')->after('project_type');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('reference_currency');
        });
    }
};
