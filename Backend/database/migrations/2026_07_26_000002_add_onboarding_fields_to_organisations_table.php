<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->string('sector')->nullable()->after('type');
            $table->text('sector_description')->nullable()->after('sector');
            $table->text('project_description_draft')->nullable()->after('sector_description');
            $table->timestamp('onboarding_completed_at')->nullable()->after('settings_json');
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn(['sector', 'sector_description', 'project_description_draft', 'onboarding_completed_at']);
        });
    }
};
