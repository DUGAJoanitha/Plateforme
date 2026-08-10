<?php

namespace App\Http\Controllers\Auth;

use App\Services\TrustedDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group 🔐 Authentification
 *
 * Appareils de confiance : consultés/révoqués par l'utilisateur lui-même
 * uniquement (voir TrustedDeviceService pour la logique de 2FA adaptative).
 */
class TrustedDeviceController extends \App\Http\Controllers\Controller
{
    public function __construct(private readonly TrustedDeviceService $trustedDevices) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->trustedDevices->list($request->user()),
        ]);
    }

    public function destroy(Request $request, int $device): JsonResponse
    {
        $deleted = $this->trustedDevices->forget($request->user(), $device);

        if (! $deleted) {
            return response()->json(['message' => 'Appareil introuvable'], 404);
        }

        return response()->json(['message' => 'Appareil oublié — la 2FA sera de nouveau demandée à la prochaine connexion depuis cet appareil']);
    }
}
