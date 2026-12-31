<?php

namespace App\Http\Middleware;

use App\Support\TenantRlsContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pose le contexte RLS dans la transaction de la requête.
 * SET LOCAL : le contexte disparaît à la fin de la transaction, sans fuite de pool.
 * La connexion applicative doit être le rôle app_user (NOSUPERUSER, NOBYPASSRLS).
 */
class SetTenantRlsContext
{
    public function handle(Request $request, Closure $next): Response
    {
        return DB::transaction(function () use ($request, $next) {
            TenantRlsContext::apply($this->bootstrapContext($request));

            $user = $request->user();
            if ($user !== null) {
                TenantRlsContext::apply($this->authenticatedContext($request, $user));
            }

            return $next($request);
        });
    }

    /**
     * @return array{tenant_id: string, role: string, user_id: string, ethics_clearance: bool, tracking_lookup_hash: string}
     */
    private function bootstrapContext(Request $request): array
    {
        $tracking = (string) $request->attributes->get('tracking_lookup_hash', '');
        $sessionTenant = (string) $request->session()->get(TenantRlsContext::SESSION_TENANT_ID, '');
        $sessionRole = (string) $request->session()->get(TenantRlsContext::SESSION_ROLE, '');
        $sessionUserId = (string) $request->session()->get(auth()->guard()->getName(), '');

        if ($sessionTenant !== '' && $sessionRole !== '' && $sessionRole !== 'complainant') {
            return [
                'tenant_id' => $sessionTenant,
                'role' => $sessionRole,
                'user_id' => $sessionUserId,
                'ethics_clearance' => false,
                'tracking_lookup_hash' => '',
            ];
        }

        $slug = (string) ($request->route('slug') ?? $request->attributes->get('tenant_slug', ''));
        $tenantId = (string) $request->attributes->get('tenant_id', '');

        if ($tenantId === '' && $slug !== '') {
            $tenantId = (string) (TenantRlsContext::lookupTenantId($slug) ?? '');
        }

        return [
            'tenant_id' => $tenantId,
            'role' => 'complainant',
            'user_id' => '',
            'ethics_clearance' => false,
            'tracking_lookup_hash' => $tracking,
        ];
    }

    /**
     * @return array{tenant_id: string, role: string, user_id: string, ethics_clearance: bool, tracking_lookup_hash: string}
     */
    private function authenticatedContext(Request $request, object $user): array
    {
        $role = (string) $user->role;
        $mfaVerified = (bool) $request->session()->get('mfa_verified', false);
        $clearance = in_array($role, ['ethics_officer', 'executive_auditor'], true)
            && (bool) $user->ethics_clearance
            && $mfaVerified;

        $request->session()->put(TenantRlsContext::SESSION_TENANT_ID, (string) $user->tenant_id);
        $request->session()->put(TenantRlsContext::SESSION_ROLE, $role);
        $request->session()->put(TenantRlsContext::SESSION_ETHICS_CLEARANCE, (bool) $user->ethics_clearance);

        return [
            'tenant_id' => (string) $user->tenant_id,
            'role' => $role,
            'user_id' => (string) $user->id,
            'ethics_clearance' => $clearance,
            'tracking_lookup_hash' => '',
        ];
    }
}
