<?php

namespace App\Auth;

use App\Support\TenantRlsContext;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Les comptes vivent dans app.users, masqués par RLS tant que le tenant n'est pas posé.
 * La connexion slug + e-mail passe par app.lookup_login (SECURITY DEFINER).
 * SET LOCAL n'est visible que dans la transaction courante : toute lecture hors
 * SetTenantRlsContext doit donc ouvrir sa propre transaction.
 */
class TenantEloquentUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier)
    {
        return $this->withTenantContext(fn () => parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        return $this->withTenantContext(fn () => parent::retrieveByToken($identifier, $token));
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $slug = (string) ($credentials['slug'] ?? request()->input('slug', ''));
        $email = (string) ($credentials['email'] ?? '');

        if ($email === '') {
            return null;
        }

        if ($slug === '') {
            return $this->withTenantContext(function () use ($email) {
                if (TenantRlsContext::currentTenantId() === null) {
                    return null;
                }

                return parent::retrieveByCredentials(['email' => strtolower($email)]);
            });
        }

        $row = TenantRlsContext::lookupLogin($slug, $email);

        if ($row === null || ($row->status ?? '') !== 'active') {
            return null;
        }

        return $this->withTenantContext(function () use ($row) {
            TenantRlsContext::apply([
                'tenant_id' => (string) $row->tenant_id,
                'role' => (string) $row->role,
                'user_id' => (string) $row->id,
                'ethics_clearance' => false,
            ]);

            return parent::retrieveById($row->id);
        }, restoreSession: false);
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

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withTenantContext(callable $callback, bool $restoreSession = true): mixed
    {
        $run = function () use ($callback, $restoreSession) {
            if ($restoreSession && TenantRlsContext::currentTenantId() === null) {
                $this->restoreContextFromSession();
            }

            if (TenantRlsContext::currentTenantId() === null) {
                return null;
            }

            return $callback();
        };

        if (DB::transactionLevel() > 0) {
            return $run();
        }

        return DB::transaction($run);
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
