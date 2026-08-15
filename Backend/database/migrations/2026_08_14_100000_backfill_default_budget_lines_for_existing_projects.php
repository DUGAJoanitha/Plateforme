<?php

use App\Models\Project;
use Illuminate\Database\Migrations\Migration;

/**
 * Data backfill, not a schema change: any project created before
 * Project::booted() started seeding a default "Budget général" line
 * (see the same-day change to app/Models/Project.php) has a budget_total
 * envelope that never became a real, spendable BudgetLine — Finance shows
 * 0 FCFA for it despite the envelope being set. One-time catch-up so
 * existing projects get the same default line a new one would.
 */
return new class extends Migration
{
    public function up(): void
    {
        Project::where('budget_total', '>', 0)
            ->doesntHave('budgetLines')
            ->each(function (Project $project) {
                $project->budgetLines()->create([
                    'category' => 'Budget général',
                    'allocated' => $project->budget_total,
                ]);
            });
    }

    public function down(): void
    {
        // Irreversible by design: undoing this would mean guessing which
        // "Budget général" lines were this backfill's doing versus a
        // coordinator's own line that happens to share the name, and
        // deleting a real budget line (and any expenses since attached to
        // it) is far more destructive than leaving a harmless extra row.
    }
};
