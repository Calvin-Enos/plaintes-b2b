<?php

namespace App\Services;

use App\Contracts\KeyProvider;
use App\Support\PgBytea;
use App\Support\TenantRlsContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Chiffrement authentifié des contenus Éthique (AES-256-GCM).
 *
 * Format : 0x01 | key_version (uint32 BE) | nonce (12) | ciphertext | tag (16)
 * AAD    : tenant_id | ethics_case_id | table.champ
 *
 * Les DEK par tenant sont enveloppées dans app.tenant_keys. La clé maître
 * n'est jamais persistée. Les journaux ne reçoivent ni clair ni matériel de clé.
 */
class EthicsEncryptionService
{
    public const PURPOSE_ETHICS = 'ethics';

    public const PURPOSE_PII = 'pii';

    private const VERSION_BYTE = "\x01";

    /** @var list<string> */
    public const FIELDS = [
        'ethics_cases.title',
        'ethics_cases.narrative',
        'ethics_cases.contact',
        'ethics_messages.body',
    ];

    public function __construct(private readonly KeyProvider $keys) {}

    public function encrypt(string $plaintext, string $tenantId, string $caseId, string $field, int $keyVersion, string $dek): string
    {
        $this->assertField($field);
        $this->assertUuid($tenantId, 'tenant_id');
        $this->assertUuid($caseId, 'ethics_case_id');

        if (strlen($dek) !== 32 || $keyVersion < 1) {
            throw new RuntimeException('ethics_encrypt_failed');
        }

        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $dek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->aad($tenantId, $caseId, $field),
            16
        );

        if ($cipher === false) {
            throw new RuntimeException('ethics_encrypt_failed');
        }

        return self::VERSION_BYTE.pack('N', $keyVersion).$nonce.$cipher.$tag;
    }

    public function decrypt(string $blob, string $tenantId, string $caseId, string $field, string $dek): string
    {
        $this->assertField($field);
        $this->assertUuid($tenantId, 'tenant_id');
        $this->assertUuid($caseId, 'ethics_case_id');

        if (strlen($blob) < 1 + 4 + 12 + 16 || $blob[0] !== self::VERSION_BYTE || strlen($dek) !== 32) {
            throw new RuntimeException('ethics_blob_invalid');
        }

        $nonce = substr($blob, 5, 12);
        $tag = substr($blob, -16);
        $cipher = substr($blob, 17, -16);
        $plain = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $dek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->aad($tenantId, $caseId, $field)
        );

        if ($plain === false) {
            throw new RuntimeException('ethics_decrypt_failed');
        }

        return $plain;
    }

    /**
     * @return array{blob: string, key_version: int}
     */
    public function encryptField(string $plaintext, string $tenantId, string $caseId, string $field): array
    {
        $active = $this->activeKey($tenantId, self::PURPOSE_ETHICS);
        $dek = $this->unwrapDek(PgBytea::decode($active->wrapped_dek), $tenantId, self::PURPOSE_ETHICS);

        try {
            $blob = $this->encrypt($plaintext, $tenantId, $caseId, $field, (int) $active->version, $dek);
        } finally {
            $this->wipe($dek);
        }

        return [
            'blob' => $blob,
            'key_version' => (int) $active->version,
        ];
    }

    public function decryptField(string $blob, string $tenantId, string $caseId, string $field): string
    {
        $version = $this->keyVersionFromBlob($blob);
        $row = $this->keyByVersion($tenantId, self::PURPOSE_ETHICS, $version);

        if ($row === null || $row->status === 'destroyed') {
            throw new RuntimeException('ethics_key_unavailable');
        }

        $dek = $this->unwrapDek(PgBytea::decode($row->wrapped_dek), $tenantId, self::PURPOSE_ETHICS);

        try {
            return $this->decrypt($blob, $tenantId, $caseId, $field, $dek);
        } finally {
            $this->wipe($dek);
        }
    }

    public function wrapDek(string $dek, string $tenantId, string $purpose): string
    {
        return $this->keys->wrap($dek, $tenantId, $purpose);
    }

    public function unwrapDek(string $wrapped, string $tenantId, string $purpose): string
    {
        return $this->keys->unwrap($wrapped, $tenantId, $purpose);
    }

    public function keyVersionFromBlob(string $blob): int
    {
        if (strlen($blob) < 5 || $blob[0] !== self::VERSION_BYTE) {
            throw new RuntimeException('ethics_blob_invalid');
        }

        $unpacked = unpack('N', substr($blob, 1, 4));

        return (int) ($unpacked[1] ?? 0);
    }

    /**
     * Crée les DEK initiales du tenant (ethics + pii) si elles n'existent pas.
     *
     * @return array{ethics: int, pii: int}
     */
    public function provisionTenantKeys(string $tenantId): array
    {
        $this->assertUuid($tenantId, 'tenant_id');

        return [
            'ethics' => $this->provisionPurpose($tenantId, self::PURPOSE_ETHICS),
            'pii' => $this->provisionPurpose($tenantId, self::PURPOSE_PII),
        ];
    }

    /**
     * Rotation de la DEK Éthique : l'ancienne passe en decrypt_only, une nouvelle version devient active.
     * Les blobs déjà écrits restent lisibles via key_version. Ré-enveloppe uniquement, sans changer le format.
     */
    public function rotateTenantKey(string $tenantId, string $purpose = self::PURPOSE_ETHICS): int
    {
        $this->assertUuid($tenantId, 'tenant_id');
        $this->assertPurpose($purpose);

        $worker = DB::connection('pgsql_worker');

        return $worker->transaction(function () use ($worker, $tenantId, $purpose) {
            $this->applyWorkerContext($worker, $tenantId);

            $current = $worker->selectOne(
                'SELECT version FROM app.tenant_keys WHERE tenant_id = ?::uuid AND purpose = ?::app.key_purpose AND status = \'active\'',
                [$tenantId, $purpose]
            );

            if ($current === null) {
                throw new RuntimeException('ethics_key_missing');
            }

            $next = ((int) $current->version) + 1;
            $dek = random_bytes(32);
            $wrapped = $this->wrapDek($dek, $tenantId, $purpose);
            $this->wipe($dek);

            $worker->update(
                'UPDATE app.tenant_keys SET status = \'decrypt_only\', rotated_at = now()
                  WHERE tenant_id = ?::uuid AND purpose = ?::app.key_purpose AND status = \'active\'',
                [$tenantId, $purpose]
            );

            $worker->insert(
                'INSERT INTO app.tenant_keys (tenant_id, purpose, version, wrapped_dek, kek_ref, status)
                 VALUES (?::uuid, ?::app.key_purpose, ?, ?, ?, \'active\')',
                [$tenantId, $purpose, $next, PgBytea::encode($wrapped), $this->keys->kekRef($tenantId, $purpose)]
            );

            return $next;
        });
    }

    /**
     * Rechiffre les champs Éthique du tenant avec la DEK active.
     */
    public function reencryptTenantEthics(string $tenantId): int
    {
        $this->assertUuid($tenantId, 'tenant_id');

        $worker = DB::connection('pgsql_worker');

        return $worker->transaction(function () use ($worker, $tenantId) {
            $this->applyWorkerContext($worker, $tenantId);

            $keys = $this->keysByVersion($worker, $tenantId);
            $active = $this->activeKeyFromMap($keys);
            $activeDek = $this->unwrapDek(PgBytea::decode($active->wrapped_dek), $tenantId, self::PURPOSE_ETHICS);

            $updated = 0;

            try {
                $cases = $worker->select(
                    'SELECT id, title_enc, narrative_enc, contact_enc FROM app.ethics_cases WHERE tenant_id = ?::uuid',
                    [$tenantId]
                );

                foreach ($cases as $case) {
                    $caseId = (string) $case->id;
                    $title = $this->reencryptBlob(
                        PgBytea::decode($case->title_enc),
                        $tenantId,
                        $caseId,
                        'ethics_cases.title',
                        $keys,
                        $active,
                        $activeDek
                    );
                    $narrative = $this->reencryptBlob(
                        PgBytea::decode($case->narrative_enc),
                        $tenantId,
                        $caseId,
                        'ethics_cases.narrative',
                        $keys,
                        $active,
                        $activeDek
                    );

                    $contactBlob = null;
                    if ($case->contact_enc !== null) {
                        $contact = $this->reencryptBlob(
                            PgBytea::decode($case->contact_enc),
                            $tenantId,
                            $caseId,
                            'ethics_cases.contact',
                            $keys,
                            $active,
                            $activeDek
                        );
                        $contactBlob = PgBytea::encode($contact);
                    }

                    $worker->update(
                        'UPDATE app.ethics_cases
                            SET title_enc = ?, narrative_enc = ?, contact_enc = ?, key_version = ?, updated_at = now()
                          WHERE tenant_id = ?::uuid AND id = ?::uuid',
                        [
                            PgBytea::encode($title),
                            PgBytea::encode($narrative),
                            $contactBlob,
                            (int) $active->version,
                            $tenantId,
                            $caseId,
                        ]
                    );
                    $updated++;
                }

                $messages = $worker->select(
                    'SELECT id, ethics_case_id, body_enc FROM app.ethics_messages WHERE tenant_id = ?::uuid',
                    [$tenantId]
                );

                foreach ($messages as $message) {
                    $caseId = (string) $message->ethics_case_id;
                    $body = $this->reencryptBlob(
                        PgBytea::decode($message->body_enc),
                        $tenantId,
                        $caseId,
                        'ethics_messages.body',
                        $keys,
                        $active,
                        $activeDek
                    );

                    $worker->update(
                        'UPDATE app.ethics_messages SET body_enc = ?, key_version = ? WHERE tenant_id = ?::uuid AND id = ?::uuid',
                        [PgBytea::encode($body), (int) $active->version, $tenantId, $message->id]
                    );
                    $updated++;
                }
            } finally {
                $this->wipe($activeDek);
            }

            return $updated;
        });
    }

    public function aad(string $tenantId, string $caseId, string $field): string
    {
        return $tenantId.'|'.$caseId.'|'.$field;
    }

    private function provisionPurpose(string $tenantId, string $purpose): int
    {
        $existing = $this->readKeys($tenantId, function () use ($tenantId, $purpose) {
            return DB::selectOne(
                'SELECT version FROM app.tenant_keys WHERE tenant_id = ?::uuid AND purpose = ?::app.key_purpose AND status = \'active\'',
                [$tenantId, $purpose]
            );
        });

        if ($existing !== null) {
            return (int) $existing->version;
        }

        $dek = random_bytes(32);
        $wrapped = $this->wrapDek($dek, $tenantId, $purpose);
        $this->wipe($dek);

        DB::connection('pgsql_platform')->insert(
            'INSERT INTO app.tenant_keys (tenant_id, purpose, version, wrapped_dek, kek_ref, status)
             VALUES (?::uuid, ?::app.key_purpose, 1, ?, ?, \'active\')',
            [$tenantId, $purpose, PgBytea::encode($wrapped), $this->keys->kekRef($tenantId, $purpose)]
        );

        return 1;
    }

    private function activeKey(string $tenantId, string $purpose): object
    {
        $row = $this->readKeys($tenantId, function () use ($tenantId, $purpose) {
            return DB::selectOne(
                'SELECT version, wrapped_dek, status FROM app.tenant_keys
                  WHERE tenant_id = ?::uuid AND purpose = ?::app.key_purpose AND status = \'active\'',
                [$tenantId, $purpose]
            );
        });

        if ($row === null) {
            throw new RuntimeException('ethics_key_missing');
        }

        return $row;
    }

    private function keyByVersion(string $tenantId, string $purpose, int $version): ?object
    {
        return $this->readKeys($tenantId, function () use ($tenantId, $purpose, $version) {
            return DB::selectOne(
                'SELECT version, wrapped_dek, status FROM app.tenant_keys
                  WHERE tenant_id = ?::uuid AND purpose = ?::app.key_purpose AND version = ?',
                [$tenantId, $purpose, $version]
            );
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function readKeys(string $tenantId, callable $callback): mixed
    {
        $current = TenantRlsContext::currentTenantId();
        if ($current !== null && $current !== '' && $current !== $tenantId) {
            throw new RuntimeException('ethics_tenant_mismatch');
        }

        if ($current === $tenantId && DB::transactionLevel() > 0) {
            return $callback();
        }

        return TenantRlsContext::run(['tenant_id' => $tenantId], $callback);
    }

    /**
     * @return array<int, object>
     */
    private function keysByVersion(Connection $connection, string $tenantId): array
    {
        $rows = $connection->select(
            'SELECT version, wrapped_dek, status FROM app.tenant_keys
              WHERE tenant_id = ?::uuid AND purpose = ?::app.key_purpose',
            [$tenantId, self::PURPOSE_ETHICS]
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->version] = $row;
        }

        return $map;
    }

    /**
     * @param  array<int, object>  $keys
     */
    private function activeKeyFromMap(array $keys): object
    {
        foreach ($keys as $row) {
            if ($row->status === 'active') {
                return $row;
            }
        }

        throw new RuntimeException('ethics_key_missing');
    }

    /**
     * @param  array<int, object>  $keys
     */
    private function reencryptBlob(
        string $blob,
        string $tenantId,
        string $caseId,
        string $field,
        array $keys,
        object $active,
        string $activeDek,
    ): string {
        $version = $this->keyVersionFromBlob($blob);
        $row = $keys[$version] ?? null;
        if ($row === null || $row->status === 'destroyed') {
            throw new RuntimeException('ethics_key_unavailable');
        }

        $dek = $this->unwrapDek(PgBytea::decode($row->wrapped_dek), $tenantId, self::PURPOSE_ETHICS);

        try {
            $plain = $this->decrypt($blob, $tenantId, $caseId, $field, $dek);
        } finally {
            $this->wipe($dek);
        }

        return $this->encrypt($plain, $tenantId, $caseId, $field, (int) $active->version, $activeDek);
    }

    private function applyWorkerContext(Connection $connection, string $tenantId): void
    {
        $connection->select(
            'SELECT set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true)',
            [
                'app.current_tenant_id', $tenantId,
                'app.current_role', 'system',
                'app.current_user_id', '',
                'app.ethics_clearance', 'off',
                'app.tracking_lookup_hash', '',
            ]
        );
    }

    private function assertField(string $field): void
    {
        if (! in_array($field, self::FIELDS, true)) {
            throw new InvalidArgumentException('ethics_field_invalid');
        }
    }

    private function assertPurpose(string $purpose): void
    {
        if (! in_array($purpose, [self::PURPOSE_ETHICS, self::PURPOSE_PII], true)) {
            throw new InvalidArgumentException('ethics_purpose_invalid');
        }
    }

    private function assertUuid(string $value, string $label): void
    {
        if (! preg_match('/^[0-9a-fA-F-]{36}$/', $value)) {
            throw new InvalidArgumentException($label.'_invalid');
        }
    }

    private function wipe(string &$secret): void
    {
        if (function_exists('sodium_memzero')) {
            sodium_memzero($secret);
        } else {
            $secret = str_repeat("\0", strlen($secret));
        }
    }
}
