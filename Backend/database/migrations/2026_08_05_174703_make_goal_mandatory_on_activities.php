<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cahier des charges hierarchy: Programme → Projet → Objectif → Activité
     * — an Activity must belong to a Goal, never directly to a Project
     * without one. Previously, activities.project_id was the only mandatory
     * link and goal_activity was an optional many-to-many (used purely for
     * Goal::progress_percent's computation) — this migration makes goal_id
     * a real, mandatory column, backfilling every existing activity first
     * so the NOT NULL constraint never fails on real data:
     *   1. an activity already linked via goal_activity gets its first
     *      linked goal;
     *   2. an activity with no link at all gets a newly created
     *      "Objectif général" per project (find-or-create), so nothing is
     *      silently dropped or left inconsistent.
     * project_id is kept (denormalized, still required) for the many
     * existing queries built around it — but ActivityController::store()
     * now derives it FROM the given goal rather than accepting it
     * independently, so goal_id becomes the only real entry point.
     */
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->foreignId('goal_id')->nullable()->after('project_id')->constrained('goals')->restrictOnDelete();
        });

        // 1. Backfill from the existing many-to-many link, one goal per activity.
        DB::table('goal_activity')
            ->orderBy('id')
            ->get()
            ->groupBy('activity_id')
            ->each(function ($links, $activityId) {
                DB::table('activities')
                    ->where('id', $activityId)
                    ->whereNull('goal_id')
                    ->update(['goal_id' => $links->first()->goal_id]);
            });

        // 2. Any activity still without a goal (never linked) gets a
        // per-project fallback Goal, created on demand.
        $orphanProjectIds = DB::table('activities')->whereNull('goal_id')->distinct()->pluck('project_id');
        foreach ($orphanProjectIds as $projectId) {
            $fallbackGoalId = DB::table('goals')->where('project_id', $projectId)->where('title', 'Objectif général')->value('id');
            if (!$fallbackGoalId) {
                $fallbackGoalId = DB::table('goals')->insertGetId([
                    'project_id' => $projectId,
                    'title' => 'Objectif général',
                    'description' => 'Objectif créé automatiquement pour les activités existantes qui n\'étaient liées à aucun objectif avant que ce lien ne devienne obligatoire.',
                    'status' => 'in_progress',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('activities')
                ->where('project_id', $projectId)
                ->whereNull('goal_id')
                ->update(['goal_id' => $fallbackGoalId]);
        }

        // SQLite (the test suite's driver — phpunit.xml) has no ALTER
        // COLUMN ... SET NOT NULL; a true DB-level constraint there would
        // require a full table rebuild. Postgres (dev/prod) gets the real
        // constraint; everywhere else, Activity::booted()'s creating guard
        // (App\Models\Activity) enforces the same rule at the application
        // layer, uniformly across drivers.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE activities ALTER COLUMN goal_id SET NOT NULL');
        }

        Schema::dropIfExists('goal_activity');
    }

    public function down(): void
    {
        Schema::create('goal_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained('goals')->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['goal_id', 'activity_id']);
        });

        DB::table('activities')->whereNotNull('goal_id')->orderBy('id')->each(function ($activity) {
            DB::table('goal_activity')->insert([
                'goal_id' => $activity->goal_id,
                'activity_id' => $activity->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goal_id');
        });
    }
};
