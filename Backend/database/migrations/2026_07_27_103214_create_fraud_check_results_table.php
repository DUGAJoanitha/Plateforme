<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fraud_check_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('field_submission_id')->constrained('field_submissions')->onDelete('cascade');
            $table->string('check_type');
            $table->string('result'); // pass | flagged | warning
            $table->json('details_json')->nullable();
            $table->timestamps();

            $table->index('field_submission_id');
            $table->index('result');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fraud_check_results');
    }
};
