<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A field form is now scoped to the one activity it was created for (chosen
 * from activities already assigned to a field agent) — the coordinator's
 * "gestion des formulaires terrain" workflow requires it going forward (see
 * FieldController::storeForm()'s validation), which is what actually keeps
 * a form out of every OTHER agent's list: FieldController::listForms()
 * scopes a field_agent's view to forms whose activity_id is one of their
 * own assigned activities.
 *
 * Nullable at the DB level (not NOT NULL like Activity.goal_id was) — this
 * only gates the create endpoint from now on, existing rows are left as
 * project-wide (activity_id null) rather than forcing a backfill against a
 * guessed activity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_forms', function (Blueprint $table) {
            $table->foreignId('activity_id')->nullable()->after('project_id')->constrained('activities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('field_forms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('activity_id');
        });
    }
};
