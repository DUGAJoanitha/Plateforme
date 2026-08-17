<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OrganisationResource;
use App\Models\AuditLog;
use App\Models\Organisation;
use App\Models\ValidationRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * @group 🏢 Organisations
 *
 * Gestion multi-tenant des organisations (ONG/entreprise/institution). Réservé au super_admin.
 */
class OrganisationController extends \App\Http\Controllers\Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Organisation::class);

        $organisations = Organisation::query()
            ->withCount('users', 'projects')
            ->paginate($request->get('per_page', 15));

        return response()->json([
            'data' => OrganisationResource::collection($organisations),
            'meta' => [
                'total' => $organisations->total(),
                'per_page' => $organisations->perPage(),
                'current_page' => $organisations->currentPage(),
                'last_page' => $organisations->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Organisation::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:organisations,name',
            'type' => 'required|string|max:100',
            'country' => 'nullable|string|max:100',
            'settings_json' => 'nullable|array',
        ]);

        $organisation = Organisation::create($validated);

        return response()->json([
            'message' => 'Organisation créée avec succès',
            'data' => new OrganisationResource($organisation),
        ], 201);
    }

    public function show(Organisation $organisation): JsonResponse
    {
        $this->authorize('view', $organisation);

        return response()->json([
            'data' => new OrganisationResource($organisation->loadCount('users', 'projects')),
        ]);
    }

    public function update(Request $request, Organisation $organisation): JsonResponse
    {
        $this->authorize('update', $organisation);

        $validated = $request->validate([
            'name' => 'string|max:255|unique:organisations,name,'.$organisation->id,
            'type' => 'string|max:100',
            'sector' => ['nullable', Rule::in(array_keys(config('sectors.options')))],
            'country' => 'nullable|string|max:100',
            'settings_json' => 'nullable|array',
        ]);

        $organisation->update($validated);

        return response()->json([
            'message' => 'Organisation mise à jour',
            'data' => new OrganisationResource($organisation),
        ]);
    }

    public function destroy(Organisation $organisation): JsonResponse
    {
        $this->authorize('delete', $organisation);

        $organisation->delete();

        return response()->json([
            'message' => 'Organisation supprimée',
        ]);
    }

    /**
     * POST /api/v1/organisations/{organisation}/logo
     * Separate from update() to keep multipart file upload out of the plain
     * JSON PUT endpoint. Stored on the public disk, replacing any prior logo.
     */
    public function updateLogo(Request $request, Organisation $organisation): JsonResponse
    {
        $this->authorize('update', $organisation);

        $validated = $request->validate([
            'logo' => 'required|image|max:2048',
        ]);

        if ($organisation->logo_path && Storage::disk('public')->exists($organisation->logo_path)) {
            Storage::disk('public')->delete($organisation->logo_path);
        }

        $path = $request->file('logo')->store('organisation-logos', 'public');
        $organisation->update(['logo_path' => $path]);

        return response()->json([
            'message' => 'Logo mis à jour',
            'data' => new OrganisationResource($organisation),
        ]);
    }

    /**
     * Connection history for every user of this organisation (super_admin only).
     * Filterable by action, user, and/or a created_at date range (Settings Priority 8).
     */
    public function auditLogs(Request $request, Organisation $organisation): JsonResponse
    {
        $this->authorize('view', $organisation);

        $query = AuditLog::query()
            ->whereIn('user_id', $organisation->users()->pluck('id'))
            ->with('user:id,name,email');

        if ($request->filled('action')) {
            $query->where('action', $request->string('action'));
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }
        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->date('to'));
        }

        $logs = $query->orderByDesc('created_at')->paginate($request->get('per_page', 20));

        return response()->json([
            'data' => $logs->items(),
            'meta' => [
                'total' => $logs->total(),
                'per_page' => $logs->perPage(),
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }

    /**
     * GET /api/v1/organisations/{organisation}/validation-rules
     * The org's configurable, informational expense-validation threshold
     * (see Organisation::getExpenseValidationThreshold()). Readable by
     * anyone with access to the organisation (same rule as show()/auditLogs()).
     */
    public function validationRule(Organisation $organisation): JsonResponse
    {
        $this->authorize('view', $organisation);

        $rule = $organisation->validationRule;

        return response()->json([
            'data' => [
                'threshold_amount' => $rule?->threshold_amount ?? Organisation::DEFAULT_VALIDATION_THRESHOLD,
                // Plan §H — second, higher informational threshold (direction
                // heads-up). Null = disabled, unlike threshold_amount which
                // always has a default.
                'director_alert_threshold' => $rule?->director_alert_threshold,
                'active' => $rule?->active ?? true,
            ],
        ]);
    }

    /**
     * PUT /api/v1/organisations/{organisation}/validation-rules
     * Super_admin only (reuses OrganisationPolicy::update).
     */
    public function updateValidationRule(Request $request, Organisation $organisation): JsonResponse
    {
        $this->authorize('update', $organisation);

        $validated = $request->validate([
            'threshold_amount' => 'required|numeric|min:0',
            'director_alert_threshold' => 'nullable|numeric|min:0',
            'active' => 'boolean',
        ]);

        $rule = ValidationRule::updateOrCreate(
            ['organisation_id' => $organisation->id],
            $validated
        );

        return response()->json([
            'message' => 'Règle de validation mise à jour',
            'data' => $rule,
        ]);
    }
}
