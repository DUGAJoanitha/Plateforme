<?php

namespace App\Http\Controllers\Api;

use App\Models\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group ✅ Mon travail
 *
 * Hub personnel de l'utilisateur : agrège les activités de projet qui lui sont
 * assignées avec ses tâches personnelles hors-projet (voir PersonalTask), pour
 * donner une vue unifiée "tout ce qui est sur mon assiette aujourd'hui".
 */
class MyWorkController extends \App\Http\Controllers\Controller
{
    /**
     * GET /api/v1/my-work/tasks
     * Vue "Tâches" : activités de projet assignées à moi + mes tâches personnelles,
     * fusionnées dans un format unique et classées par échéance (retard / aujourd'hui / à venir).
     */
    public function tasks(Request $request): JsonResponse
    {
        $user = $request->user();

        // The project page's assignee picker (Objectifs & Activités tab)
        // exclusively uses the activity_user pivot, never responsible_id —
        // both must be checked or most real assignments never surface here.
        $activities = Activity::where(function ($query) use ($user) {
                $query->where('responsible_id', $user->id)
                    ->orWhereHas('assignees', fn ($q) => $q->where('users.id', $user->id));
            })
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->with('project:id,name', 'budgetLine:id,project_id,category,allocated,spent')
            ->get()
            ->map(fn (Activity $a) => [
                'source' => 'activity',
                'id' => $a->id,
                'project_id' => $a->project_id,
                'title' => $a->name,
                'due_date' => optional($a->end_date)->toDateString(),
                'status' => $a->status,
                'progress' => $a->progress,
                'project_name' => $a->project?->name,
                // A field agent previously had no way to see what budget
                // backs their own activity short of digging through the
                // whole project's finance module — this surfaces it right
                // on their task list.
                'budget_line' => $a->budgetLine ? [
                    'id' => $a->budgetLine->id,
                    'category' => $a->budgetLine->category,
                    'allocated' => (float) $a->budgetLine->allocated,
                    'balance' => $a->budgetLine->getBalance(),
                ] : null,
            ]);

        $personalTasks = $user->personalTasks()
            ->where('status', 'pending')
            ->get()
            ->map(fn ($t) => [
                'source' => 'personal',
                'id' => $t->id,
                'title' => $t->title,
                'due_date' => optional($t->due_date)->toDateString(),
                'status' => $t->status,
                'project_name' => null,
            ]);

        $all = $activities->concat($personalTasks)->sortBy('due_date')->values();

        $today = now()->toDateString();
        $grouped = [
            'overdue' => $all->filter(fn ($t) => $t['due_date'] && $t['due_date'] < $today)->values(),
            'today' => $all->filter(fn ($t) => $t['due_date'] === $today)->values(),
            'upcoming' => $all->filter(fn ($t) => !$t['due_date'] || $t['due_date'] > $today)->values(),
        ];

        return response()->json([
            'data' => $grouped,
            'summary' => [
                'today_count' => $grouped['today']->count(),
                'overdue_count' => $grouped['overdue']->count(),
            ],
        ]);
    }

    /**
     * GET /api/v1/my-work/created
     * Vue "Tâches créées" : les tâches personnelles que j'ai moi-même créées
     * (hors-projet, donc par nature auto-attribuées).
     */
    public function created(Request $request): JsonResponse
    {
        $tasks = $request->user()->personalTasks()->orderByDesc('created_at')->get();

        return response()->json(['data' => $tasks]);
    }

    /**
     * GET /api/v1/my-work/calendar-preferences
     * Dernière vue de calendrier enregistrée par l'utilisateur (onglet
     * "Calendrier" de Mon travail) : vue (équipe/personnel), mode
     * d'affichage, filtre projet, et masquage des propres échéances.
     * Null tant que l'utilisateur n'a jamais cliqué "Enregistrer la vue".
     */
    public function calendarPreferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->calendar_preferences]);
    }

    /**
     * PUT /api/v1/my-work/calendar-preferences
     */
    public function updateCalendarPreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => 'required|in:team,personal',
            'view_mode' => 'required|in:month,week,day,agenda',
            'selected_project_ids' => 'nullable|array',
            'selected_project_ids.*' => 'integer',
            'hide_own_events' => 'boolean',
        ]);

        $request->user()->update(['calendar_preferences' => $data]);

        return response()->json(['data' => $data]);
    }
}
