<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->json('photo_hashes')->nullable()->after('photos_json');
            $table->json('ai_flags')->nullable()->after('validation_notes');
        });
    }

    public function down(): void
    {
        Schema::table('field_submissions', function (Blueprint $table) {
            $table->dropColumn(['photo_hashes', 'ai_flags']);
        });
    }
};
