<?php

namespace App\Http\Middleware;

use App\Support\MfaSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2FA obligatoire pour les rôles mfa_required (admin, référent, auditeur).
 */
class EnsureMfaVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['code' => 'UNAUTHENTICATED'], 401);
            }

            return redirect()->guest('/login');
        }

        if ((bool) $user->mfa_required && ! MfaSession::verified()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['code' => 'MFA_REQUIRED'], 403);
            }

            abort(403, 'MFA_REQUIRED');
        }

        return $next($request);
    }
}
