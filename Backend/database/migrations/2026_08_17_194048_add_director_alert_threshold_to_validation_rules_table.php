<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan §H — second, higher informational threshold: crossing it notifies
 * super_admin (the org's "direction") in addition to the accountant's own
 * threshold_amount heads-up. Null = disabled (no such notification for this
 * org) — deliberately opt-in, not a new default every org suddenly gets.
 * Purely informational like threshold_amount: never a new approval step,
 * never touches ExpensePolicy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validation_rules', function (Blueprint $table) {
            $table->decimal('director_alert_threshold', 15, 2)->nullable()->after('threshold_amount');
        });
    }

    public function down(): void
    {
        Schema::table('validation_rules', function (Blueprint $table) {
            $table->dropColumn('director_alert_threshold');
        });
    }
};
