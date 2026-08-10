<?php

namespace App\Http\Controllers\Api;

use App\Models\Activity;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group ✅ Rapports enrichis
 *
 * Vues consolidées multi-projets pour le module Rapports : toutes les tâches,
 * vue d'ensemble des projets, et charge de travail par membre. Distinct des
 * rapports PDF/Excel générés (voir ReportController), qui restent scopés à
 * un seul projet.
 */
class ReportInsightsController extends \App\Http\Controllers\Controller
{
    /**
     * GET /api/v1/reports/tasks
     * Toutes les activités de l'organisation, filtrables par projet/statut/responsable.
     */
    public function tasks(Request $request): JsonResponse
    {
        $projectIds = $this->orgProjectIds($request);

        $query = Activity::whereIn('project_id', $projectIds)->with(['project:id,name', 'responsible:id,name']);

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->integer('project_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('responsible_id')) {
            $query->where('responsible_id', $request->integer('responsible_id'));
        }

        $activities = $query->orderBy('end_date')->get();

        return response()->json(['data' => $activities]);
    }

    /**
     * GET /api/v1/reports/projects-overview
     * Vue d'ensemble : un résumé par projet (avancement, budget, risque).
     */
    public function projectsOverview(Request $request): JsonResponse
    {
        $projectIds = $this->orgProjectIds($request);

        $projects = Project::whereIn('id', $projectIds)
            ->with(['activities', 'budgetLines'])
            ->get()
            ->map(function (Project $project) {
                $activities = $project->activities;
                $total = $activities->count();
                $completed = $activities->where('status', 'completed')->count();
                $late = $activities->filter(fn (Activity $a) => $a->isDelayed())->count();
                $allocated = $project->budgetLines->sum('allocated');
                $spent = $project->budgetLines->sum('spent');

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'status' => $project->status,
                    'risk_score' => $project->risk_score,
                    'activities_total' => $total,
                    'activities_completed' => $completed,
                    'activities_late' => $late,
                    'progress_%' => $total > 0 ? round(($completed / $total) * 100, 1) : 0,
                    'budget_consumption_%' => $allocated > 0 ? round(($spent / $allocated) * 100, 1) : 0,
                ];
            });

        return response()->json(['data' => $projects->values()]);
    }

    /**
     * GET /api/v1/reports/workload
     * Charge de travail par membre : tâches ouvertes / en retard / terminées
     * (cette semaine pour les terminées). Alimente les onglets "Charge de travail"
     * et "Rapport par membre".
     */
    public function workload(Request $request): JsonResponse
    {
        $projectIds = $this->orgProjectIds($request);

        $activities = Activity::whereIn('project_id', $projectIds)
            ->whereNotNull('responsible_id')
            ->with('responsible:id,name')
            ->get();

        $weekStart = now()->startOfWeek();

        $byMember = $activities->groupBy('responsible_id')->map(function ($memberActivities) use ($weekStart) {
            $open = $memberActivities->whereNotIn('status', ['completed', 'cancelled']);
            $late = $open->filter(fn (Activity $a) => $a->isDelayed());
            $completedThisWeek = $memberActivities->where('status', 'completed')
                ->filter(fn (Activity $a) => $a->updated_at && $a->updated_at->gte($weekStart));

            return [
                'user_id' => $memberActivities->first()->responsible_id,
                'name' => $memberActivities->first()->responsible?->name,
                'open_count' => $open->count(),
                'late_count' => $late->count(),
                'completed_this_week' => $completedThisWeek->count(),
                'total_assigned' => $memberActivities->count(),
                'completion_rate_%' => $memberActivities->count() > 0
                    ? round(($memberActivities->where('status', 'completed')->count() / $memberActivities->count()) * 100, 1)
                    : 0,
            ];
        })->values();

        return response()->json(['data' => $byMember]);
    }

    private function orgProjectIds(Request $request): array
    {
        $user = $request->user();
        $query = Project::query();
        if ($user->role !== 'super_admin') {
            $query->where('org_id', $user->org_id);
        }

        return $query->pluck('id')->all();
    }
}
