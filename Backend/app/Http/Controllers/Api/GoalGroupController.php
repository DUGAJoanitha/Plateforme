<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Models\GoalGroup;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group ✅ Objectifs (OKR)
 *
 * Regroupements d'objectifs (ex. "Trimestre 1", "Axe santé") au sein d'un projet.
 */
class GoalGroupController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        return response()->json(['data' => $project->goalGroups()->withCount('goals')->get()]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(['name' => 'required|string|max:255']);

        $group = $project->goalGroups()->create($validated);

        return response()->json(['message' => 'Groupe créé', 'data' => $group], 201);
    }

    public function destroy(Project $project, GoalGroup $goalGroup): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goalGroup->project_id !== $project->id, 404);

        $goalGroup->delete();

        return response()->json(['message' => 'Groupe supprimé']);
    }
}
