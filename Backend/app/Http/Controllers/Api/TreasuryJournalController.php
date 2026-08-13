<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TreasuryJournal;
use App\Support\Currencies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group 🏦 Journaux de trésorerie
 *
 * Plan (fiche projet/finance avancée) §B.8 — caisses/banques d'où sortent
 * réellement les dépenses, avec un solde temps réel.
 */
class TreasuryJournalController extends Controller
{
    use AuthorizesOrganisation;

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', TreasuryJournal::class);

        $journals = $project->treasuryJournals()->get()->map(fn (TreasuryJournal $j) => [
            ...$j->toArray(),
            'current_balance' => $j->getCurrentBalance(),
        ]);

        return response()->json(['data' => $journals]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', TreasuryJournal::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => ['required', Rule::in(['caisse', 'banque'])],
            'currency' => ['nullable', Rule::in(Currencies::CODES)],
            'initial_balance' => 'nullable|numeric|min:0',
        ]);

        $journal = $project->treasuryJournals()->create([
            ...$validated,
            'currency' => $validated['currency'] ?? $project->reference_currency,
            'initial_balance' => $validated['initial_balance'] ?? 0,
        ]);

        return response()->json([
            'message' => 'Journal de trésorerie créé',
            'data' => $journal,
        ], 201);
    }

    public function update(Request $request, Project $project, TreasuryJournal $journal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($journal->project_id !== $project->id, 404);
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'type' => ['sometimes', Rule::in(['caisse', 'banque'])],
            'initial_balance' => 'sometimes|numeric|min:0',
        ]);

        $journal->update($validated);

        return response()->json([
            'message' => 'Journal mis à jour',
            'data' => [...$journal->fresh()->toArray(), 'current_balance' => $journal->getCurrentBalance()],
        ]);
    }

    public function destroy(Project $project, TreasuryJournal $journal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($journal->project_id !== $project->id, 404);
        $this->authorize('delete', $journal);

        if ($journal->expenses()->exists()) {
            abort(422, "Ce journal a des dépenses rattachées — il ne peut pas être supprimé.");
        }

        $journal->delete();

        return response()->json(['message' => 'Journal supprimé']);
    }
}
