<?php

namespace App\Services;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Adaptive 2FA: once a user completes the OTP challenge with "remember this
 * device" checked, that device skips OTP on subsequent logins for 30 days.
 * The raw token is handed to the client once (see TwoFactorController::
 * verify2FACode) and never stored — only its sha256 digest is persisted, so
 * a stolen database dump can't be replayed as a device token.
 */
class TrustedDeviceService
{
    private const TRUST_DURATION_DAYS = 30;

    public function trust(User $user, Request $request, ?string $label = null): string
    {
        $rawToken = bin2hex(random_bytes(32));

        TrustedDevice::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $rawToken),
            'label' => $label,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'last_used_at' => now(),
        ]);

        return $rawToken;
    }

    public function isTrusted(User $user, ?string $rawToken): bool
    {
        if (! $rawToken) {
            return false;
        }

        $device = TrustedDevice::where('user_id', $user->id)
            ->where('token_hash', hash('sha256', $rawToken))
            ->where('created_at', '>=', now()->subDays(self::TRUST_DURATION_DAYS))
            ->first();

        if (! $device) {
            return false;
        }

        $device->update(['last_used_at' => now()]);

        return true;
    }

    public function list(User $user)
    {
        return TrustedDevice::where('user_id', $user->id)
            ->orderByDesc('last_used_at')
            ->get(['id', 'label', 'ip_address', 'user_agent', 'last_used_at', 'created_at']);
    }

    public function forget(User $user, int $deviceId): bool
    {
        return (bool) TrustedDevice::where('user_id', $user->id)
            ->where('id', $deviceId)
            ->delete();
    }
}
