<?php

namespace Tests\Unit;

use App\Services\EthicsEncryptionService;
use App\Services\LocalMasterKeyProvider;
use RuntimeException;
use Tests\TestCase;

class EthicsEncryptionServiceTest extends TestCase
{
    private EthicsEncryptionService $crypto;

    private string $tenantA = '11111111-1111-1111-1111-111111111111';

    private string $tenantB = '22222222-2222-2222-2222-222222222222';

    private string $caseA = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    private string $caseB = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

    private string $dek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crypto = new EthicsEncryptionService(
            new LocalMasterKeyProvider(str_repeat('K', 32))
        );
        $this->dek = str_repeat('D', 32);
    }

    public function test_encrypt_then_decrypt_roundtrip(): void
    {
        $plain = 'Narratif confidentiel du signalement.';
        $blob = $this->crypto->encrypt($plain, $this->tenantA, $this->caseA, 'ethics_cases.narrative', 1, $this->dek);

        $this->assertNotSame($plain, $blob);
        $this->assertSame("\x01", $blob[0]);
        $this->assertSame(1, $this->crypto->keyVersionFromBlob($blob));
        $this->assertSame($plain, $this->crypto->decrypt($blob, $this->tenantA, $this->caseA, 'ethics_cases.narrative', $this->dek));
    }

    public function test_decrypt_refuses_aad_from_another_tenant(): void
    {
        $blob = $this->crypto->encrypt('secret-tenant', $this->tenantA, $this->caseA, 'ethics_cases.title', 1, $this->dek);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ethics_decrypt_failed');
        $this->crypto->decrypt($blob, $this->tenantB, $this->caseA, 'ethics_cases.title', $this->dek);
    }

    public function test_decrypt_refuses_aad_from_another_case(): void
    {
        $blob = $this->crypto->encrypt('secret-case', $this->tenantA, $this->caseA, 'ethics_cases.title', 1, $this->dek);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ethics_decrypt_failed');
        $this->crypto->decrypt($blob, $this->tenantA, $this->caseB, 'ethics_cases.title', $this->dek);
    }

    public function test_decrypt_refuses_aad_from_another_field(): void
    {
        $blob = $this->crypto->encrypt('secret-field', $this->tenantA, $this->caseA, 'ethics_cases.title', 1, $this->dek);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ethics_decrypt_failed');
        $this->crypto->decrypt($blob, $this->tenantA, $this->caseA, 'ethics_cases.narrative', $this->dek);
    }

    public function test_tampered_ciphertext_is_detected(): void
    {
        $blob = $this->crypto->encrypt('intégrité', $this->tenantA, $this->caseA, 'ethics_messages.body', 1, $this->dek);
        $blob[20] = $blob[20] === "\x00" ? "\x01" : "\x00";

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ethics_decrypt_failed');
        $this->crypto->decrypt($blob, $this->tenantA, $this->caseA, 'ethics_messages.body', $this->dek);
    }

    public function test_tampered_tag_is_detected(): void
    {
        $blob = $this->crypto->encrypt('intégrité-tag', $this->tenantA, $this->caseA, 'ethics_cases.contact', 1, $this->dek);
        $last = strlen($blob) - 1;
        $blob[$last] = $blob[$last] === "\x00" ? "\x01" : "\x00";

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ethics_decrypt_failed');
        $this->crypto->decrypt($blob, $this->tenantA, $this->caseA, 'ethics_cases.contact', $this->dek);
    }

    public function test_wrap_unwrap_is_bound_to_tenant_and_purpose(): void
    {
        $wrapped = $this->crypto->wrapDek($this->dek, $this->tenantA, 'ethics');

        $this->assertSame($this->dek, $this->crypto->unwrapDek($wrapped, $this->tenantA, 'ethics'));

        try {
            $this->crypto->unwrapDek($wrapped, $this->tenantB, 'ethics');
            $this->fail('Le déballage croisé de tenant aurait dû échouer.');
        } catch (RuntimeException $e) {
            $this->assertSame('dek_unwrap_failed', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dek_unwrap_failed');
        $this->crypto->unwrapDek($wrapped, $this->tenantA, 'pii');
    }
}
