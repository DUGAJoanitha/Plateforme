<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Models\Funder;
use App\Models\FunderTranche;
use App\Models\Project;
use App\Models\ProjectFunder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group 💰 Bailleurs
 *
 * Plan (fiche projet/finance avancée) §B.6 — plan de financement multi-
 * bailleurs et tranches de versement. Distinct du rôle utilisateur
 * `partner` (compte de connexion) et de `projects.funder_name` (texte
 * libre, jamais modifié par ce contrôleur).
 */
class FunderController extends Controller
{
    use AuthorizesOrganisation;

    private const WITH = ['funder', 'tranches'];

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', ProjectFunder::class);

        return response()->json([
            'data' => $project->projectFunders()->with(self::WITH)->get(),
        ]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', ProjectFunder::class);

        $validated = $request->validate([
            // Soit un bailleur existant de l'organisation, soit un nouveau nom.
            'funder_id' => ['nullable', Rule::exists('funders', 'id')->where('org_id', $project->org_id)],
            'funder_name' => 'required_without:funder_id|nullable|string|max:255',
            'funder_country' => 'nullable|string|max:255',
            'contribution_amount' => 'nullable|numeric|min:0',
            'contribution_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        $funder = isset($validated['funder_id'])
            ? Funder::findOrFail($validated['funder_id'])
            : Funder::create([
                'org_id' => $project->org_id,
                'name' => $validated['funder_name'],
                'country' => $validated['funder_country'] ?? null,
            ]);

        if ($project->projectFunders()->where('funder_id', $funder->id)->exists()) {
            abort(422, "\"{$funder->name}\" finance déjà ce projet — modifiez sa part existante plutôt que d'en recréer une.");
        }

        $projectFunder = ProjectFunder::create([
            'project_id' => $project->id,
            'funder_id' => $funder->id,
            'contribution_amount' => $validated['contribution_amount'] ?? null,
            'contribution_percent' => $validated['contribution_percent'] ?? null,
        ])->load(self::WITH);

        return response()->json([
            'message' => 'Bailleur ajouté au plan de financement',
            'data' => $projectFunder,
        ], 201);
    }

    public function update(Request $request, Project $project, ProjectFunder $projectFunder): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($projectFunder->project_id !== $project->id, 404);
        $this->authorize('update', $projectFunder);

        $validated = $request->validate([
            'contribution_amount' => 'nullable|numeric|min:0',
            'contribution_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        $projectFunder->update($validated);

        return response()->json([
            'message' => 'Financement mis à jour',
            'data' => $projectFunder->load(self::WITH),
        ]);
    }

    public function destroy(Project $project, ProjectFunder $projectFunder): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($projectFunder->project_id !== $project->id, 404);
        $this->authorize('delete', $projectFunder);

        $projectFunder->delete();

        return response()->json(['message' => 'Bailleur retiré du plan de financement']);
    }

    public function storeTranche(Request $request, Project $project, ProjectFunder $projectFunder): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($projectFunder->project_id !== $project->id, 404);
        $this->authorize('create', FunderTranche::class);

        $validated = $request->validate([
            'label' => 'required|string|max:255',
            'expected_amount' => 'required|numeric|min:0.01',
            'expected_date' => 'nullable|date',
            'condition_note' => 'nullable|string',
        ]);

        $tranche = $projectFunder->tranches()->create([
            ...$validated,
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'Tranche de financement enregistrée',
            'data' => $tranche,
        ], 201);
    }

    public function updateTranche(Request $request, Project $project, ProjectFunder $projectFunder, FunderTranche $tranche): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($projectFunder->project_id !== $project->id, 404);
        abort_if($tranche->project_funder_id !== $projectFunder->id, 404);

        $validated = $request->validate([
            'label' => 'sometimes|string|max:255',
            'expected_amount' => 'sometimes|numeric|min:0.01',
            'expected_date' => 'nullable|date',
            'condition_note' => 'nullable|string',
            'status' => ['sometimes', Rule::in(FunderTranche::STATUSES)],
            'received_amount' => 'sometimes|numeric|min:0',
            'received_date' => 'nullable|date',
        ]);

        // Marking a tranche 'received' (or editing the received amount) is
        // the narrower recordReceipt ability (also open to the accountant);
        // anything else touching the tranche's structure needs the manager
        // 'update' ability.
        $touchesReceipt = array_intersect(array_keys($validated), ['status', 'received_amount', 'received_date']);
        $touchesStructure = array_diff(array_keys($validated), ['status', 'received_amount', 'received_date']);

        if (!empty($touchesStructure)) {
            $this->authorize('update', $tranche);
        } elseif (!empty($touchesReceipt)) {
            $this->authorize('recordReceipt', $tranche);
        }

        $tranche->update($validated);

        return response()->json([
            'message' => 'Tranche mise à jour',
            'data' => $tranche->fresh(),
        ]);
    }

    public function destroyTranche(Project $project, ProjectFunder $projectFunder, FunderTranche $tranche): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($projectFunder->project_id !== $project->id, 404);
        abort_if($tranche->project_funder_id !== $projectFunder->id, 404);
        $this->authorize('delete', $tranche);

        $tranche->delete();

        return response()->json(['message' => 'Tranche supprimée']);
    }
}
