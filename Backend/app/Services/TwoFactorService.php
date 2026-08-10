<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Email-based OTP 2FA. Codes are hashed at rest and expire via the cache TTL,
 * never persisted anywhere in plain text.
 */
class TwoFactorService
{
    private function cacheKey(User $user): string
    {
        return "2fa_otp_{$user->id}";
    }

    public function generateAndSend(User $user): void
    {
        $code = (string) random_int(100000, 999999);

        Cache::put($this->cacheKey($user), Hash::make($code), now()->addMinutes(10));

        $user->notify(new TwoFactorCodeNotification($code));
    }

    public function verify(User $user, string $code): bool
    {
        $hash = Cache::get($this->cacheKey($user));

        if (! $hash || ! Hash::check($code, $hash)) {
            return false;
        }

        Cache::forget($this->cacheKey($user));

        return true;
    }
}
