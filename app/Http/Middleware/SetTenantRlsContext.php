<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pose le contexte RLS dans la transaction courante.
 * SET LOCAL via set_config(..., true) : le contexte disparaît à la fin de la transaction.
 * La connexion applicative doit être le rôle app_user (NOSUPERUSER, NOBYPASSRLS).
 */
class SetTenantRlsContext
{
    public function handle(Request $request, Closure $next): Response
    {
        return DB::transaction(function () use ($request, $next) {
            $ctx = $this->context($request);

            DB::select(
                'SELECT set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true)',
                [
                    'app.current_tenant_id', $ctx['tenant_id'],
                    'app.current_role', $ctx['role'],
                    'app.current_user_id', $ctx['user_id'],
                    'app.ethics_clearance', $ctx['ethics_clearance'],
                    'app.tracking_lookup_hash', $ctx['tracking_lookup_hash'],
                ]
            );

            return $next($request);
        });
    }

    /**
     * @return array{tenant_id: string, role: string, user_id: string, ethics_clearance: string, tracking_lookup_hash: string}
     */
    private function context(Request $request): array
    {
        $user = $request->user();
        $tracking = (string) $request->attributes->get('tracking_lookup_hash', '');

        if ($user === null) {
            return [
                'tenant_id' => (string) $request->attributes->get('tenant_id', ''),
                'role' => 'complainant',
                'user_id' => '',
                'ethics_clearance' => 'off',
                'tracking_lookup_hash' => $tracking,
            ];
        }

        $role = (string) $user->role;
        $mfaVerified = (bool) $request->session()->get('mfa_verified', false);
        $clearance = in_array($role, ['ethics_officer', 'executive_auditor'], true)
            && (bool) $user->ethics_clearance
            && $mfaVerified;

        return [
            'tenant_id' => (string) $user->tenant_id,
            'role' => $role,
            'user_id' => (string) $user->id,
            'ethics_clearance' => $clearance ? 'on' : 'off',
            'tracking_lookup_hash' => '',
        ];
    }
}
