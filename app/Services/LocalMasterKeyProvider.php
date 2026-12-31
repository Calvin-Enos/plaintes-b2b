<?php

namespace App\Services;

use App\Contracts\KeyProvider;
use RuntimeException;

/**
 * Fournisseur local : KEK = HKDF-SHA256(ETHICS_MASTER_KEY, tenant|purpose).
 * La clé maître reste hors base et hors dépôt. Remplacé en production par un KMS
 * sans changer le format des blobs ni des DEK déballées.
 */
class LocalMasterKeyProvider implements KeyProvider
{
    private const WRAP_VERSION = "\x01";

    public function __construct(private readonly string $masterKey)
    {
        if (strlen($this->masterKey) !== 32) {
            throw new RuntimeException('ethics_master_key_must_be_32_bytes');
        }
    }

    public static function fromConfig(): self
    {
        $raw = (string) config('ethics.master_key', '');
        $decoded = base64_decode($raw, true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new RuntimeException('ethics_master_key_invalid');
        }

        return new self($decoded);
    }

    public function wrap(string $dek, string $tenantId, string $purpose): string
    {
        if (strlen($dek) !== 32) {
            throw new RuntimeException('dek_wrap_failed');
        }

        $kek = $this->kek($tenantId, $purpose);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            $dek,
            'aes-256-gcm',
            $kek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->aad($tenantId, $purpose),
            16
        );

        if ($cipher === false) {
            throw new RuntimeException('dek_wrap_failed');
        }

        return self::WRAP_VERSION.$nonce.$cipher.$tag;
    }

    public function unwrap(string $wrapped, string $tenantId, string $purpose): string
    {
        if (strlen($wrapped) < 1 + 12 + 16 || $wrapped[0] !== self::WRAP_VERSION) {
            throw new RuntimeException('dek_unwrap_failed');
        }

        $kek = $this->kek($tenantId, $purpose);
        $nonce = substr($wrapped, 1, 12);
        $tag = substr($wrapped, -16);
        $cipher = substr($wrapped, 13, -16);
        $dek = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $kek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->aad($tenantId, $purpose)
        );

        if ($dek === false || strlen($dek) !== 32) {
            throw new RuntimeException('dek_unwrap_failed');
        }

        return $dek;
    }

    public function kekRef(string $tenantId, string $purpose): string
    {
        return 'local:hkdf:ethics-master:'.$tenantId.':'.$purpose;
    }

    private function kek(string $tenantId, string $purpose): string
    {
        return hash_hkdf('sha256', $this->masterKey, 32, $tenantId.'|'.$purpose);
    }

    private function aad(string $tenantId, string $purpose): string
    {
        return $tenantId.'|'.$purpose;
    }
}
