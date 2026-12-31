<?php

namespace App\Services;

use RuntimeException;

/**
 * Chiffrement dédié Éthique, AES-256-GCM avec AAD.
 *
 * Format : 0x01 | key_version (uint32 BE) | nonce (12) | ciphertext | tag (16)
 * AAD    : tenant_id | ethics_case_id | table.champ
 *
 * MVP local : la KEK vient de ETHICS_MASTER_KEY (32 octets, base64) et enveloppe la DEK.
 * Production : KeyProvider KMS / Vault Transit, même format de blob, sans réécriture des données
 * tant que la DEK déballée reste identique.
 */
class EthicsEncryptionService
{
    private const VERSION_BYTE = "\x01";

    public function __construct(private readonly KeyProvider $keys)
    {
    }

    public function encrypt(string $plaintext, string $tenantId, string $caseId, string $field, int $keyVersion, string $dek): string
    {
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

        return self::VERSION_BYTE . pack('N', $keyVersion) . $nonce . $cipher . $tag;
    }

    public function decrypt(string $blob, string $tenantId, string $caseId, string $field, string $dek): string
    {
        if (strlen($blob) < 1 + 4 + 12 + 16 || $blob[0] !== self::VERSION_BYTE) {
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

    public function wrapDek(string $dek, string $tenantId, string $purpose): string
    {
        return $this->keys->wrap($dek, $tenantId, $purpose);
    }

    public function unwrapDek(string $wrapped, string $tenantId, string $purpose): string
    {
        return $this->keys->unwrap($wrapped, $tenantId, $purpose);
    }

    private function aad(string $tenantId, string $caseId, string $field): string
    {
        return $tenantId . '|' . $caseId . '|' . $field;
    }
}

interface KeyProvider
{
    public function wrap(string $dek, string $tenantId, string $purpose): string;

    public function unwrap(string $wrapped, string $tenantId, string $purpose): string;
}

/**
 * Fournisseur local : KEK = HKDF(ETHICS_MASTER_KEY, tenant|purpose).
 * Remplacé en production par KmsKeyProvider sans changer le format des blobs.
 */
class LocalMasterKeyProvider implements KeyProvider
{
    public function __construct(private readonly string $masterKey)
    {
        if (strlen($this->masterKey) !== 32) {
            throw new RuntimeException('ethics_master_key_must_be_32_bytes');
        }
    }

    public static function fromEnv(): self
    {
        $raw = (string) env('ETHICS_MASTER_KEY', '');
        $decoded = base64_decode($raw, true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new RuntimeException('ETHICS_MASTER_KEY doit être 32 octets encodés en base64');
        }

        return new self($decoded);
    }

    public function wrap(string $dek, string $tenantId, string $purpose): string
    {
        $kek = hash_hkdf('sha256', $this->masterKey, 32, $tenantId . '|' . $purpose);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($dek, 'aes-256-gcm', $kek, OPENSSL_RAW_DATA, $nonce, $tag, $tenantId . '|' . $purpose, 16);
        if ($cipher === false) {
            throw new RuntimeException('dek_wrap_failed');
        }

        return "\x01" . $nonce . $cipher . $tag;
    }

    public function unwrap(string $wrapped, string $tenantId, string $purpose): string
    {
        $kek = hash_hkdf('sha256', $this->masterKey, 32, $tenantId . '|' . $purpose);
        $nonce = substr($wrapped, 1, 12);
        $tag = substr($wrapped, -16);
        $cipher = substr($wrapped, 13, -16);
        $dek = openssl_decrypt($cipher, 'aes-256-gcm', $kek, OPENSSL_RAW_DATA, $nonce, $tag, $tenantId . '|' . $purpose);
        if ($dek === false) {
            throw new RuntimeException('dek_unwrap_failed');
        }

        return $dek;
    }
}
