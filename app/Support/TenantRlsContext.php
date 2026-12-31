<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Contexte PostgreSQL RLS : SET LOCAL via set_config(..., true).
 * Hors transaction, SET LOCAL ne survit pas à l'instruction suivante.
 */
final class TenantRlsContext
{
    public const SESSION_TENANT_ID = 'rls.tenant_id';

    public const SESSION_ROLE = 'rls.role';

    public const SESSION_ETHICS_CLEARANCE = 'rls.ethics_clearance';

    /**
     * @param  array{tenant_id?: string, role?: string, user_id?: string, ethics_clearance?: bool|string, tracking_lookup_hash?: string}  $context
     */
    public static function apply(array $context): void
    {
        $clearance = $context['ethics_clearance'] ?? false;
        $clearanceOn = $clearance === true || $clearance === 'on';

        DB::select(
            'SELECT set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true)',
            [
                'app.current_tenant_id', (string) ($context['tenant_id'] ?? ''),
                'app.current_role', (string) ($context['role'] ?? ''),
                'app.current_user_id', (string) ($context['user_id'] ?? ''),
                'app.ethics_clearance', $clearanceOn ? 'on' : 'off',
                'app.tracking_lookup_hash', (string) ($context['tracking_lookup_hash'] ?? ''),
            ]
        );
    }

    public static function clear(): void
    {
        self::apply([]);
    }

    public static function currentTenantId(): ?string
    {
        $row = DB::selectOne("SELECT NULLIF(current_setting('app.current_tenant_id', true), '') AS v");

        return $row->v ?? null;
    }

    public static function lookupLogin(string $slug, string $email): ?object
    {
        return DB::selectOne(
            'SELECT * FROM app.lookup_login(?, ?)',
            [strtolower($slug), strtolower($email)]
        );
    }

    public static function lookupTenantId(string $slug): ?string
    {
        $row = DB::selectOne('SELECT app.lookup_tenant_id(?) AS id', [strtolower($slug)]);

        return $row->id ?? null;
    }

    /**
     * @template T
     * @param  array{tenant_id?: string, role?: string, user_id?: string, ethics_clearance?: bool|string, tracking_lookup_hash?: string}  $context
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(array $context, callable $callback): mixed
    {
        return DB::transaction(function () use ($context, $callback) {
            self::apply($context);

            return $callback();
        });
    }
}
