<?php

namespace App\Http\Controllers\Api;

use App\Models\PersonalTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group ✅ Tâches personnelles
 *
 * Tâches hors-projet, personnelles à chaque utilisateur. Voir le bouton
 * "+ Créer" centralisé et le futur hub "Mon travail".
 */
class PersonalTaskController extends \App\Http\Controllers\Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->personalTasks()->orderBy('due_date');

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'due_date' => 'nullable|date|after_or_equal:today',
        ]);

        $task = $request->user()->personalTasks()->create($validated)->refresh();

        return response()->json([
            'message' => 'Tâche créée',
            'data' => $task,
        ], 201);
    }

    public function update(Request $request, PersonalTask $personalTask): JsonResponse
    {
        if ($personalTask->user_id !== $request->user()->id) {
            abort(403);
        }

        $validated = $request->validate([
            'title' => 'string|max:255',
            'description' => 'nullable|string|max:2000',
            'due_date' => 'nullable|date',
            'status' => [Rule::in(['pending', 'completed'])],
        ]);

        if (($validated['status'] ?? null) === 'completed' && $personalTask->status !== 'completed') {
            $validated['completed_at'] = now();
        }

        $personalTask->update($validated);

        return response()->json([
            'message' => 'Tâche mise à jour',
            'data' => $personalTask,
        ]);
    }

    public function destroy(Request $request, PersonalTask $personalTask): JsonResponse
    {
        if ($personalTask->user_id !== $request->user()->id) {
            abort(403);
        }

        $personalTask->delete();

        return response()->json(['message' => 'Tâche supprimée']);
    }
}
