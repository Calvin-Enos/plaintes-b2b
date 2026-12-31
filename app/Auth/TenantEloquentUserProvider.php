<?php

namespace App\Auth;

use App\Support\TenantRlsContext;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Les comptes vivent dans app.users, masqués par RLS tant que le tenant n'est pas posé.
 * La connexion slug + e-mail passe par app.lookup_login (SECURITY DEFINER).
 */
class TenantEloquentUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier)
    {
        if (TenantRlsContext::currentTenantId() === null) {
            $this->restoreContextFromSession();
        }

        if (TenantRlsContext::currentTenantId() === null) {
            return null;
        }

        return parent::retrieveById($identifier);
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        if (TenantRlsContext::currentTenantId() === null) {
            $this->restoreContextFromSession();
        }

        if (TenantRlsContext::currentTenantId() === null) {
            return null;
        }

        return parent::retrieveByToken($identifier, $token);
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $slug = (string) ($credentials['slug'] ?? request()->input('slug', ''));
        $email = (string) ($credentials['email'] ?? '');

        if ($slug === '' || $email === '') {
            return null;
        }

        $row = TenantRlsContext::lookupLogin($slug, $email);

        if ($row === null || ($row->status ?? '') !== 'active') {
            return null;
        }

        TenantRlsContext::apply([
            'tenant_id' => (string) $row->tenant_id,
            'role' => (string) $row->role,
            'user_id' => (string) $row->id,
            'ethics_clearance' => false,
        ]);

        return parent::retrieveById($row->id);
    }

    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials)
    {
        if (($user->status ?? 'active') !== 'active') {
            return false;
        }

        if (! empty($user->locked_until) && now()->lt($user->locked_until)) {
            return false;
        }

        return parent::validateCredentials($user, $credentials);
    }

    private function restoreContextFromSession(): void
    {
        if (! app()->bound('session') || ! session()->isStarted()) {
            return;
        }

        $tenantId = (string) session(TenantRlsContext::SESSION_TENANT_ID, '');
        $role = (string) session(TenantRlsContext::SESSION_ROLE, '');

        if ($tenantId === '' || $role === '' || $role === 'complainant') {
            return;
        }

        TenantRlsContext::apply([
            'tenant_id' => $tenantId,
            'role' => $role,
            'user_id' => (string) (session()->get(auth()->guard()->getName()) ?? ''),
            'ethics_clearance' => false,
        ]);
    }
}
