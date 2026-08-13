<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §1.5 — "bailleur" (funder/donor) et "zone géographique" comme attributs
 * du projet. Colonnes dédiées (filtrables/recherchables en base), nulles par
 * défaut : aucun projet existant n'est impacté et la création reste possible
 * sans les renseigner (rétrocompatibilité totale).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('funder_name')->nullable()->after('project_type');
            $table->string('geographic_zone')->nullable()->after('funder_name');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['funder_name', 'geographic_zone']);
        });
    }
};
