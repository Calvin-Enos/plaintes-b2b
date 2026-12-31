<?php

namespace Tests\Feature;

use App\Services\EthicsEncryptionService;
use App\Support\PgBytea;
use App\Support\TenantRlsContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\TenantFixture;
use Tests\TestCase;

class EthicsCryptoPersistenceTest extends TestCase
{
    private EthicsEncryptionService $crypto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crypto = $this->app->make(EthicsEncryptionService::class);
    }

    public function test_ethics_plaintext_is_absent_from_database_and_logs(): void
    {
        $tenant = TenantFixture::create('cryptoa');
        $this->crypto->provisionTenantKeys($tenant->tenantId);

        $marker = 'ETHICS-PLAINTEXT-'.Str::upper(Str::random(12));
        $title = 'Titre '.$marker;
        $narrative = 'Narratif '.$marker;
        $logPath = storage_path('logs/laravel.log');
        @mkdir(dirname($logPath), 0775, true);
        file_put_contents($logPath, '');

        Log::info('ethics.crypto.persist', ['case_id' => $tenant->ethicsCaseId]);

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($tenant, $title, $narrative): void {
            $titleEnc = $this->crypto->encryptField($title, $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title');
            $narrativeEnc = $this->crypto->encryptField($narrative, $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.narrative');

            DB::update(
                'UPDATE app.ethics_cases SET title_enc = ?, narrative_enc = ?, key_version = ? WHERE id = ?',
                [
                    PgBytea::encode($titleEnc['blob']),
                    PgBytea::encode($narrativeEnc['blob']),
                    $titleEnc['key_version'],
                    $tenant->ethicsCaseId,
                ]
            );

            $row = DB::selectOne('SELECT title_enc, narrative_enc FROM app.ethics_cases WHERE id = ?', [$tenant->ethicsCaseId]);
            $this->assertSame($title, $this->crypto->decryptField(PgBytea::decode($row->title_enc), $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title'));
            $this->assertSame($narrative, $this->crypto->decryptField(PgBytea::decode($row->narrative_enc), $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.narrative'));
        });

        $admin = DB::connection('pgsql_admin');
        $dump = $admin->selectOne(
            "SELECT coalesce(string_agg(encode(title_enc, 'escape') || encode(narrative_enc, 'escape') || coalesce(encode(contact_enc, 'escape'), ''), ' '), '') AS payload
               FROM app.ethics_cases"
        );
        $keys = $admin->selectOne(
            "SELECT coalesce(string_agg(encode(wrapped_dek, 'escape') || kek_ref, ' '), '') AS payload FROM app.tenant_keys"
        );
        $messages = $admin->selectOne(
            "SELECT coalesce(string_agg(encode(body_enc, 'escape'), ' '), '') AS payload FROM app.ethics_messages"
        );

        $this->assertStringNotContainsString($marker, (string) $dump->payload);
        $this->assertStringNotContainsString($title, (string) $dump->payload);
        $this->assertStringNotContainsString($narrative, (string) $dump->payload);
        $this->assertStringNotContainsString($marker, (string) $keys->payload);
        $this->assertStringNotContainsString($marker, (string) $messages->payload);

        $master = base64_decode((string) config('ethics.master_key'), true);
        $this->assertNotFalse($master);
        $this->assertStringNotContainsString($master, (string) $keys->payload);
        $this->assertStringNotContainsString((string) config('ethics.master_key'), (string) $keys->payload);

        $this->assertFileExists($logPath);
        $logs = (string) file_get_contents($logPath);
        $this->assertStringNotContainsString($marker, $logs);
        $this->assertStringNotContainsString($title, $logs);
        $this->assertStringNotContainsString($narrative, $logs);
        $this->assertStringNotContainsString((string) config('ethics.master_key'), $logs);
    }

    public function test_cross_tenant_and_cross_case_decrypt_are_refused_after_persist(): void
    {
        $a = TenantFixture::create('cryptxa');
        $b = TenantFixture::create('cryptxb');
        $this->crypto->provisionTenantKeys($a->tenantId);
        $this->crypto->provisionTenantKeys($b->tenantId);

        $blob = null;
        TenantRlsContext::run([
            'tenant_id' => $a->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $a->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($a, &$blob): void {
            $enc = $this->crypto->encryptField('contenu-a', $a->tenantId, $a->ethicsCaseId, 'ethics_cases.narrative');
            $blob = $enc['blob'];
            DB::update(
                'UPDATE app.ethics_cases SET narrative_enc = ?, key_version = ? WHERE id = ?',
                [PgBytea::encode($enc['blob']), $enc['key_version'], $a->ethicsCaseId]
            );
        });

        try {
            $this->crypto->decryptField($blob, $b->tenantId, $a->ethicsCaseId, 'ethics_cases.narrative');
            $this->fail('Le déchiffrement avec un autre tenant aurait dû être refusé.');
        } catch (RuntimeException $e) {
            $this->assertContains($e->getMessage(), ['ethics_decrypt_failed', 'ethics_key_unavailable', 'ethics_tenant_mismatch', 'dek_unwrap_failed']);
        }

        $this->expectException(RuntimeException::class);
        $this->crypto->decryptField($blob, $a->tenantId, $b->ethicsCaseId, 'ethics_cases.narrative');
    }

    public function test_rotation_keeps_old_blobs_readable_and_writes_new_version(): void
    {
        $tenant = TenantFixture::create('cryptor');
        $this->crypto->provisionTenantKeys($tenant->tenantId);

        $original = 'avant-rotation-'.Str::random(8);
        $blobV1 = null;

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($tenant, $original, &$blobV1): void {
            $enc = $this->crypto->encryptField($original, $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title');
            $blobV1 = $enc['blob'];
            $narrative = $this->crypto->encryptField('narratif-rotation', $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.narrative');
            DB::update(
                'UPDATE app.ethics_cases SET title_enc = ?, narrative_enc = ?, key_version = ? WHERE id = ?',
                [PgBytea::encode($enc['blob']), PgBytea::encode($narrative['blob']), $enc['key_version'], $tenant->ethicsCaseId]
            );
        });

        $this->assertSame(1, $this->crypto->keyVersionFromBlob($blobV1));

        $next = $this->crypto->rotateTenantKey($tenant->tenantId);
        $this->assertSame(2, $next);

        $this->assertSame($original, $this->crypto->decryptField($blobV1, $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title'));

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($tenant): void {
            $fresh = $this->crypto->encryptField('apres-rotation', $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title');
            $this->assertSame(2, $fresh['key_version']);
            $this->assertSame('apres-rotation', $this->crypto->decryptField($fresh['blob'], $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title'));
        });

        $this->crypto->reencryptTenantEthics($tenant->tenantId);

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($tenant, $original): void {
            $row = DB::selectOne('SELECT title_enc, key_version FROM app.ethics_cases WHERE id = ?', [$tenant->ethicsCaseId]);
            $this->assertSame(2, (int) $row->key_version);
            $this->assertSame(2, $this->crypto->keyVersionFromBlob(PgBytea::decode($row->title_enc)));
            $this->assertSame($original, $this->crypto->decryptField(PgBytea::decode($row->title_enc), $tenant->tenantId, $tenant->ethicsCaseId, 'ethics_cases.title'));
        });

        $statuses = DB::connection('pgsql_admin')->select(
            'SELECT version, status FROM app.tenant_keys WHERE tenant_id = ?::uuid AND purpose = \'ethics\' ORDER BY version',
            [$tenant->tenantId]
        );
        $this->assertSame('decrypt_only', $statuses[0]->status);
        $this->assertSame('active', $statuses[1]->status);

        $wrapped = DB::connection('pgsql_admin')->select(
            'SELECT encode(wrapped_dek, \'hex\') AS dek FROM app.tenant_keys WHERE tenant_id = ?::uuid AND purpose = \'ethics\' ORDER BY version',
            [$tenant->tenantId]
        );
        $this->assertNotSame($wrapped[0]->dek, $wrapped[1]->dek);
        $this->assertStringNotContainsString(bin2hex(str_repeat('D', 32)), $wrapped[0]->dek.$wrapped[1]->dek);
    }
}
