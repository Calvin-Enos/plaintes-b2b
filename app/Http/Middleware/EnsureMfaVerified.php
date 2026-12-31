<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2FA obligatoire pour les rôles mfa_required (admin, référent, auditeur).
 * Le challenge Fortify et le pose de session mfa_verified sont branchés en W2.
 */
class EnsureMfaVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->guest('/login');
        }

        if ((bool) $user->mfa_required && ! $request->session()->get('mfa_verified')) {
            abort(403, 'MFA_REQUIRED');
        }

        return $next($request);
    }
}
