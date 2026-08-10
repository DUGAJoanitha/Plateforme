<?php

namespace App\Http\Controllers\Api;

use App\Models\Note;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group 📝 Notes personnelles
 *
 * Notes rapides, personnelles à chaque utilisateur (jamais partagées, jamais
 * liées à un projet). Voir le bouton "+ Créer" centralisé.
 */
class NoteController extends \App\Http\Controllers\Controller
{
    public function index(Request $request): JsonResponse
    {
        $notes = $request->user()->notes()->orderByDesc('created_at')->get();

        return response()->json(['data' => $notes]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'content' => 'required|string|max:5000',
        ]);

        $note = $request->user()->notes()->create($validated);

        return response()->json([
            'message' => 'Note enregistrée',
            'data' => $note,
        ], 201);
    }

    public function destroy(Request $request, Note $note): JsonResponse
    {
        if ($note->user_id !== $request->user()->id) {
            abort(403);
        }

        $note->delete();

        return response()->json(['message' => 'Note supprimée']);
    }
}
