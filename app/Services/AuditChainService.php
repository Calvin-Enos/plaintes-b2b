<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Journal d'audit chaîné SHA-256.
 * L'ordre, l'horodatage et les hashes sont calculés en base par le trigger
 * app.audit_logs_chain(). L'application ne fournit que l'action et un payload sans PII ni IP.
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
     */
    public function append(
        string $scope,
        string $actorType,
        ?string $actorId,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        array $payload = [],
    ): void {
        if (! in_array($scope, ['auth', 'admin', 'complaint', 'ethics', 'export', 'security', 'platform'], true)) {
            throw new InvalidArgumentException('scope_audit_invalide');
        }

        $clean = $this->withoutSensitive($payload);

        DB::insert(
            'INSERT INTO app.audit_logs (scope, actor_type, actor_id, action, target_type, target_id, payload)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb)',
            [
                $scope,
                $actorType,
                $actorId,
                $action,
                $targetType,
                $targetId,
                json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * @return array{ok: bool, checked: int, first_broken_seq: int|null}
     */
    public function verify(?int $fromSeq = 1, ?int $toSeq = null): array
    {
        $row = DB::selectOne(
            'SELECT ok, checked, first_broken_seq FROM app.audit_verify_chain(?, ?)',
            [$fromSeq ?? 1, $toSeq]
        );

        return [
            'ok' => (bool) $row->ok,
            'checked' => (int) $row->checked,
            'first_broken_seq' => $row->first_broken_seq !== null ? (int) $row->first_broken_seq : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutSensitive(array $payload): array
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
}
