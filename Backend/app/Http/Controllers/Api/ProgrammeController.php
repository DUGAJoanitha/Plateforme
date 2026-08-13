<?php

namespace App\Http\Controllers\Api;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Programme;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group ✅ Programmes (Portfolios)
 *
 * Un programme regroupe plusieurs projets (voir Programme::projects) et peut
 * avoir des membres assignés au niveau du groupe (voir Programme::members),
 * distinct de l'affectation individuelle par projet.
 */
class ProgrammeController extends \App\Http\Controllers\Controller
{
    private function authorizeOrg(Programme $programme): void
    {
        if ($programme->org_id !== auth()->user()->org_id && auth()->user()->role !== 'super_admin') {
            abort(403, 'Unauthorized access to this programme');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Programme::withCount('projects')->with('members:id,name,role');

        if ($user->role !== 'super_admin') {
            $query->where('org_id', $user->org_id);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        $programme = Programme::create([
            ...$validated,
            'org_id' => $request->user()->org_id,
        ]);

        return response()->json(['message' => 'Programme créé', 'data' => $programme], 201);
    }

    public function show(Programme $programme): JsonResponse
    {
        $this->authorizeOrg($programme);

        $programme->load(['projects:id,name,programme_id,status,budget_total', 'members:id,name,role']);

        return response()->json(['data' => $programme]);
    }

    public function update(Request $request, Programme $programme): JsonResponse
    {
        $this->authorizeOrg($programme);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        $programme->update($validated);

        return response()->json(['message' => 'Programme mis à jour', 'data' => $programme]);
    }

    public function destroy(Programme $programme): JsonResponse
    {
        $this->authorizeOrg($programme);

        $programme->delete();

        return response()->json(['message' => 'Programme supprimé']);
    }

    /**
     * PUT /api/v1/programmes/{programme}/members
     * Remplace la liste des membres assignés au programme (niveau groupe).
     */
    public function syncMembers(Request $request, Programme $programme): JsonResponse
    {
        $this->authorizeOrg($programme);

        $validated = $request->validate([
            'user_ids' => 'array',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        $validIds = User::where('org_id', $programme->org_id)
            ->whereIn('id', $validated['user_ids'] ?? [])
            ->pluck('id');

        $programme->members()->sync($validIds);

        return response()->json(['message' => 'Membres mis à jour', 'data' => $programme->load('members:id,name,role')]);
    }

    /**
     * GET /api/v1/programmes/{programme}/kpis/aggregated
     * Regroupe par nom les KPI de tous les projets du programme (moyenne de
     * performance, nombre de projets contribuant à chaque indicateur, taux de
     * réalisation global du programme). Ne renvoie jamais le détail par
     * projet sous-jacent — c'est cette agrégation même qui rend l'endpoint
     * sûr pour un bailleur, sans besoin de bloquer son accès comme sur les
     * KPI bruts d'un projet (voir KPIPolicy).
     */
    /**
     * GET /api/v1/programmes/{programme}/kpis/aggregated
     * Regroupe par nom les KPI de tous les projets du programme (moyenne de
     * performance, nombre de projets contribuant à chaque indicateur, taux de
     * réalisation global du programme). Ne renvoie jamais le détail par
     * projet sous-jacent — c'est cette agrégation même qui rend l'endpoint
     * sûr pour un bailleur, sans besoin de bloquer son accès comme sur les
     * KPI bruts d'un projet (voir KPIPolicy).
     */
    public function aggregatedKpis(Programme $programme): JsonResponse
    {
        $this->authorizeOrg($programme);

        $projectIds = $programme->projects()->pluck('id');

        $kpis = KPI::whereIn('project_id', $projectIds)->get();

        $grouped = $kpis->groupBy('name')->map(fn ($group) => [
            'name' => $group->first()->name,
            'unit' => $group->first()->unit,
            'projects_count' => $group->pluck('project_id')->unique()->count(),
            'average_performance_%' => round($group->avg(fn (KPI $kpi) => $kpi->calculatePerformance()), 1),
        ])->values();

        return response()->json([
            'data' => $grouped,
            'programme_realisation_rate' => $kpis->count() ? round($kpis->avg(fn (KPI $kpi) => $kpi->calculatePerformance()), 1) : 0,
            'projects_count' => $projectIds->count(),
            'kpis_count' => $kpis->count(),
        ]);
    }

    /**
     * GET /api/v1/programmes/{programme}/execution-overview
     * Agrège, au niveau programme, le taux d'exécution physique (% d'activités
     * complétées) et financier (% du budget consommé) de l'ensemble des projets
     * enfants. Réutilise les données déjà saisies (Activity.status,
     * BudgetLine.allocated/spent) — aucune nouvelle logique métier, juste une
     * agrégation additive. Le taux physique suit le même calcul que le projet
     * (completed / total), le taux financier agrège spent/allocated toutes
     * lignes budgétaires confondues.
     */
    public function executionOverview(Programme $programme): JsonResponse
    {
        $this->authorizeOrg($programme);

        $projectIds = $programme->projects()->pluck('id');

        $totalActivities = Activity::whereIn('project_id', $projectIds)->count();
        $completedActivities = Activity::whereIn('project_id', $projectIds)->where('status', 'completed')->count();

        $allocated = (float) BudgetLine::whereIn('project_id', $projectIds)->sum('allocated');
        $spent = (float) BudgetLine::whereIn('project_id', $projectIds)->sum('spent');

        return response()->json([
            'data' => [
                'projects_count' => $projectIds->count(),
                'physical_execution' => [
                    'completed_activities' => $completedActivities,
                    'total_activities' => $totalActivities,
                    'completion_rate_%' => $totalActivities > 0 ? round(($completedActivities / $totalActivities) * 100, 1) : 0,
                ],
                'financial_execution' => [
                    'allocated' => $allocated,
                    'spent' => $spent,
                    'consumption_rate_%' => $allocated > 0 ? round(($spent / $allocated) * 100, 1) : 0,
                ],
            ],
        ]);
    }
}
