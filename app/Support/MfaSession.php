<?php

namespace App\Support;

use App\Models\User;

final class MfaSession
{
    public const VERIFIED = 'mfa_verified';

    public static function markVerified(): void
    {
        session([self::VERIFIED => true]);
    }

    public static function forget(): void
    {
        session()->forget(self::VERIFIED);
    }

    public static function verified(): bool
    {
        return (bool) session(self::VERIFIED, false);
    }

    public static function syncAfterLogin(User $user): void
    {
        if (! $user->mfa_required) {
            self::markVerified();

            return;
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            self::markVerified();

            return;
        }

        session([self::VERIFIED => false]);
    }
}
