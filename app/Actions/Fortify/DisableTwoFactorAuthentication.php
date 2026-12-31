<?php

namespace App\Actions\Fortify;

use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;

class DisableTwoFactorAuthentication extends FortifyDisableTwoFactorAuthentication
{
    public function __invoke($user)
    {
        if ((bool) $user->mfa_required) {
            abort(403, 'MFA_REQUIRED');
        }

        parent::__invoke($user);
    }
}
