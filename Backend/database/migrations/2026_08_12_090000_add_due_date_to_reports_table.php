<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 — rappels d'échéance des rapports: a Report can carry an optional
 * due date so SendReportReminders can warn the requesting user ahead of time,
 * mirroring SendActivityReminders for activities. Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->date('due_date')->nullable()->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('due_date');
        });
    }
};
