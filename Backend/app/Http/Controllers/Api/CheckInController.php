<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Models\CheckIn;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group ✅ Check-ins
 *
 * Publications de statut rapide et périodiques d'un membre sur un projet
 * (on_track / at_risk / blocked + note courte), visibles par le coordinateur
 * et le reste de l'équipe du projet. Distinct du fil de discussion (Comment).
 */
class CheckInController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $checkIns = $project->checkIns()->with('user:id,name')->latest()->get();

        return response()->json(['data' => $checkIns]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['on_track', 'at_risk', 'blocked'])],
            'note' => 'nullable|string|max:1000',
        ]);

        $checkIn = $project->checkIns()->create([
            'user_id' => $request->user()->id,
            'status' => $validated['status'],
            'note' => $validated['note'] ?? null,
        ])->load('user:id,name');

        return response()->json(['message' => 'Check-in publié', 'data' => $checkIn], 201);
    }
}
