<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Report;
use App\Services\ReportGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReportController extends Controller
{
    use AuthorizesOrganisation;

    public function __construct(protected ReportGenerationService $reportGenerator) {}

    /**
     * GET /api/v1/projects/{project}/reports
     * Lister les rapports d'un projet.
     */
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', Report::class);

        $reports = Report::where('project_id', $project->id)
            ->with('user:id,name')
            ->latest()
            ->paginate(10);

        return response()->json(['data' => $reports]);
    }

    /**
     * POST /api/v1/projects/{project}/reports/generate
     * Génère un rapport PDF du projet.
     */
    public function generate(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('generate', Report::class);

        $validated = $request->validate([
            // Plan §6.4 — 'funder' est un rapport de redevabilité destiné au
            // bailleur : détail des dépenses ligne à ligne (avec pièces
            // jointes) et bailleur en en-tête, distinct de 'financial' (qui
            // reste au niveau des lignes budgétaires uniquement).
            'type'   => 'required|in:summary,financial,activities,full,funder',
            'format' => 'nullable|in:pdf,excel',
            'title'  => 'nullable|string|max:255',
            'due_date' => 'nullable|date',
        ]);

        try {
            $report = $this->reportGenerator->generate(
                $project,
                $validated['type'],
                $validated['format'] ?? 'pdf',
                $request->user()->id,
                $validated['title'] ?? null,
                $validated['due_date'] ?? null,
            );
        } catch (\Exception $e) {
            return response()->json(['message' => 'Erreur lors de la génération du rapport.', 'error' => $e->getMessage()], 500);
        }

        return response()->json([
            'message'     => 'Rapport généré avec succès',
            'data'        => $report,
            'download_url' => url("/api/v1/reports/{$report->id}/download"),
        ], 201);
    }

    /**
     * GET /api/v1/reports/{report}/download
     * Télécharger un rapport PDF.
     */
    public function download(Report $report): Response
    {
        $this->authorizeProject($report->project);
        $this->authorize('view', $report);

        if ($report->status !== 'generated' || !$report->file_path) {
            abort(404, 'Rapport non disponible');
        }

        if (!Storage::disk('public')->exists($report->file_path)) {
            abort(404, 'Fichier introuvable');
        }

        $contents = Storage::disk('public')->get($report->file_path);
        $filename = basename($report->file_path);

        $contentType = Str::endsWith($filename, '.xlsx') 
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' 
            : 'application/pdf';

        return response($contents, 200, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * DELETE /api/v1/reports/{report}
     * Supprimer un rapport.
     */
    public function destroy(Report $report): JsonResponse
    {
        $this->authorizeProject($report->project);
        $this->authorize('delete', $report);

        if ($report->file_path && Storage::disk('public')->exists($report->file_path)) {
            Storage::disk('public')->delete($report->file_path);
        }

        $report->delete();

        return response()->json(['message' => 'Rapport supprimé']);
    }

}
