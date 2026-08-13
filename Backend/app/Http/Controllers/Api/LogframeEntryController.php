<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Http\Resources\LogframeEntryResource;
use App\Models\LogframeEntry;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group 📋 Cadre Logique
 *
 * CRUD des entrées du Cadre Logique / Cadre de Résultats (plan §5.2). Chaque
 * entrée compose un niveau de la chaîne de résultats (via goal_id, hiérarchie
 * §5.1) avec un indicateur KPI existant (kpi_id) : on ne duplique aucune
 * donnée déjà saisie, on la relie. Les FK sont toutes optionnelles.
 */
class LogframeEntryController extends Controller
{
    use AuthorizesOrganisation;

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [LogframeEntry::class, $project]);

        return response()->json([
            'data' => LogframeEntryResource::collection(
                $project->logframeEntries()
                    ->with(['goal:id,title,level', 'kpi:id,name,unit,target_value,current_value'])
                    ->orderBy('level')
                    ->latest()
                    ->get()
            ),
        ]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', [LogframeEntry::class, $project]);

        $validated = $this->validateEntry($request);

        $entry = $project->logframeEntries()->create($validated)
            ->load(['goal:id,title,level', 'kpi:id,name,unit,target_value,current_value']);

        return response()->json([
            'message' => 'Entrée du cadre logique enregistrée',
            'data' => new LogframeEntryResource($entry),
        ], 201);
    }

    public function update(Request $request, Project $project, LogframeEntry $entry): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('update', $entry);

        $validated = $this->validateEntry($request, true);

        $entry->update($validated);
        $entry->load(['goal:id,title,level', 'kpi:id,name,unit,target_value,current_value']);

        return response()->json([
            'message' => 'Entrée du cadre logique mise à jour',
            'data' => new LogframeEntryResource($entry),
        ]);
    }

    public function destroy(Project $project, LogframeEntry $entry): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('delete', $entry);

        $entry->delete();

        return response()->json(['message' => 'Entrée du cadre logique supprimée']);
    }

    private function validateEntry(Request $request, bool $partial = false): array
    {
        $rules = [
            'level' => ['required', Rule::in(LogframeEntry::LEVELS)],
            'goal_id' => 'nullable|exists:goals,id',
            'kpi_id' => 'nullable|exists:kpis,id',
            'means_of_verification' => 'nullable|string',
            'assumptions' => 'nullable|string',
        ];

        if ($partial) {
            foreach ($rules as $key => $rule) {
                if ($key === 'level') {
                    $rules[$key] = ['sometimes', 'nullable', Rule::in(LogframeEntry::LEVELS)];
                    continue;
                }
                $rules[$key] = 'sometimes|' . $rule;
            }
        }

        return $request->validate($rules);
    }
}
