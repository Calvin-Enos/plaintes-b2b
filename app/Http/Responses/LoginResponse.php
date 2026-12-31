<?php

namespace App\Http\Responses;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Fortify;

class LoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        $user = $request->user();

        if ($request->wantsJson()) {
            return new JsonResponse(['two_factor' => false], 200);
        }

        if ($user instanceof User && $user->mfa_required && ! $user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->route('two-factor.setup');
        }

        return redirect()->intended($this->homeFor($user));
    }

    private function homeFor(?User $user): string
    {
        if ($user?->role === 'ethics_officer') {
            return '/backoffice/ethique';
        }

        if (in_array($user?->role, ['agent', 'supervisor', 'executive_auditor'], true)) {
            return '/backoffice/sav';
        }

        return Fortify::redirects('login', '/');
    }
}
