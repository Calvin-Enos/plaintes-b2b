<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Journal d'audit chaîné SHA-256.
 * L'ordre, l'horodatage et les hashes sont calculés en base par le trigger
 * public.audit_logs_chain(). L'application ne fournit que l'action et un payload sans PII ni IP.
 */
class AuditChainService
{
    /** @var list<string> */
    private array $forbiddenKeys = [
        'ip', 'ip_address', 'remote_addr', 'x_forwarded_for', 'user_agent',
        'email', 'phone', 'name', 'contact', 'password', 'pin',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{seq: int, entry_hash: string}
     */
    public function append(
        string $scope,
        string $actorType,
        ?string $actorId,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        array $payload = [],
        ?string $tenantId = null,
    ): array {
        if (! in_array($scope, ['auth', 'admin', 'complaint', 'ethics', 'export', 'security', 'platform'], true)) {
            throw new InvalidArgumentException('scope_audit_invalide');
        }

        if (! in_array($actorType, ['user', 'complainant', 'system', 'platform'], true)) {
            throw new InvalidArgumentException('actor_type_audit_invalide');
        }

        $tenantId = $this->resolveTenantId($tenantId);
        $clean = $this->withoutSensitive($payload);

        return DB::transaction(function () use ($tenantId, $scope, $actorType, $actorId, $action, $targetType, $targetId, $clean) {
            $this->setTenantContext($tenantId);

            DB::insert(
                'INSERT INTO public.audit_logs (tenant_id, scope, actor_type, actor_id, action, target_type, target_id, payload)
                 VALUES (?::uuid, ?, ?, ?, ?, ?, ?, ?::jsonb)',
                [
                    $tenantId,
                    $scope,
                    $actorType,
                    $actorId,
                    $action,
                    $targetType,
                    $targetId,
                    json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]
            );

            $row = DB::selectOne(
                'SELECT seq, encode(entry_hash, \'hex\') AS entry_hash
                   FROM public.audit_logs
                  WHERE tenant_id = ?::uuid
                  ORDER BY seq DESC
                  LIMIT 1',
                [$tenantId]
            );

            if ($row === null) {
                throw new RuntimeException('audit_append_failed');
            }

            return [
                'seq' => (int) $row->seq,
                'entry_hash' => (string) $row->entry_hash,
            ];
        });
    }

    /**
     * @return array{ok: bool, checked: int, first_broken_seq: int|null}
     */
    public function verify(?string $tenantId = null, ?int $fromSeq = 1, ?int $toSeq = null): array
    {
        $tenantId = $this->resolveTenantId($tenantId);

        return DB::transaction(function () use ($tenantId, $fromSeq, $toSeq) {
            $this->setTenantContext($tenantId);

            $row = DB::selectOne(
                'SELECT ok, checked, first_broken_seq FROM public.audit_verify_chain(?::uuid, ?, ?)',
                [$tenantId, $fromSeq ?? 1, $toSeq]
            );

            return [
                'ok' => (bool) $row->ok,
                'checked' => (int) $row->checked,
                'first_broken_seq' => $row->first_broken_seq !== null ? (int) $row->first_broken_seq : null,
            ];
        });
    }

    /**
     * @return list<string>
     */
    public function tenantIds(): array
    {
        $connection = config('database.connections.pgsql_admin') ? 'pgsql_admin' : 'pgsql_owner';

        $rows = DB::connection($connection)->select(
            'SELECT DISTINCT tenant_id::text AS tenant_id FROM public.audit_logs ORDER BY 1'
        );

        return array_map(fn ($row) => (string) $row->tenant_id, $rows);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function withoutSensitive(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), $this->forbiddenKeys, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->withoutSensitive($value) : $value;
        }

        return $clean;
    }

    private function resolveTenantId(?string $tenantId): string
    {
        $tenantId = $tenantId ?: (string) (DB::selectOne(
            "SELECT NULLIF(current_setting('app.current_tenant_id', true), '') AS tenant_id"
        )->tenant_id ?? '');

        if ($tenantId === '' || ! preg_match('/^[0-9a-fA-F-]{36}$/', $tenantId)) {
            throw new InvalidArgumentException('tenant_audit_requis');
        }

        return $tenantId;
    }

    private function setTenantContext(string $tenantId): void
    {
        DB::select('SELECT set_config(?, ?, true)', ['app.current_tenant_id', $tenantId]);
    }
}
