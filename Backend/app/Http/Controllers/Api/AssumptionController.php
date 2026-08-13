<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Http\Resources\AssumptionResource;
use App\Models\Assumption;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group ⚠️ Hypothèses
 *
 * CRUD des hypothèses de projet (le champ contingency_plan structuré
 * remplace l'usage informel du texte libre de Risk.mitigation pour les
 * NOUVELLES hypothèses uniquement — les Risk.mitigation existants ne sont
 * jamais modifiés).
 */
class AssumptionController extends Controller
{
    use AuthorizesOrganisation;

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [Assumption::class, $project]);

        return response()->json([
            'data' => AssumptionResource::collection(
                $project->assumptions()->with('goal:id,title')->latest()->get()
            ),
        ]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', [Assumption::class, $project]);

        $validated = $request->validate([
            'description' => 'required|string',
            'goal_id' => 'nullable|exists:goals,id',
            'status' => ['nullable', Rule::in(Assumption::STATUSES)],
            'contingency_plan' => 'nullable|string',
            'owner_id' => 'nullable|exists:users,id',
        ]);

        $assumption = $project->assumptions()->create([
            ...$validated,
            'status' => $validated['status'] ?? 'valid',
        ])->refresh();

        return response()->json([
            'message' => 'Hypothèse enregistrée avec succès',
            'data' => new AssumptionResource($assumption),
        ], 201);
    }

    public function show(Assumption $assumption): JsonResponse
    {
        $this->authorizeProject($assumption->project);
        $this->authorize('view', $assumption);

        $assumption->load(['histories.changedBy:id,name', 'goal:id,title']);

        return response()->json([
            'data' => new AssumptionResource($assumption),
        ]);
    }

    public function update(Request $request, Assumption $assumption): JsonResponse
    {
        $this->authorizeProject($assumption->project);
        $this->authorize('update', $assumption);

        $validated = $request->validate([
            'description' => 'string',
            'goal_id' => 'nullable|exists:goals,id',
            'status' => [Rule::in(Assumption::STATUSES)],
            'contingency_plan' => 'nullable|string',
            'owner_id' => 'nullable|exists:users,id',
            'status_change_note' => 'nullable|string',
        ]);

        // Transient — read by Assumption's updated() hook to log
        // AssumptionHistory, never itself persisted.
        $assumption->statusChangeNote = $validated['status_change_note'] ?? null;
        unset($validated['status_change_note']);

        $assumption->update($validated);

        return response()->json([
            'message' => 'Hypothèse mise à jour',
            'data' => new AssumptionResource($assumption),
        ]);
    }

    public function destroy(Assumption $assumption): JsonResponse
    {
        $this->authorizeProject($assumption->project);
        $this->authorize('delete', $assumption);

        $assumption->delete();

        return response()->json(['message' => 'Hypothèse supprimée']);
    }
}
