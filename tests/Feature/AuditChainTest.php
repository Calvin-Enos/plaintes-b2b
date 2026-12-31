<?php

namespace Tests\Feature;

use App\Services\AuditChainService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditChainTest extends TestCase
{
    private AuditChainService $audit;

    private string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->audit = $this->app->make(AuditChainService::class);
        $this->tenantId = (string) Str::uuid();
    }

    public function test_chain_is_valid_after_appends(): void
    {
        $this->audit->append('security', 'system', null, 'audit.probe.one', payload: [
            'step' => 1,
            'ip' => '203.0.113.77',
            'email' => 'secret@example.test',
        ], tenantId: $this->tenantId);

        $this->audit->append('complaint', 'complainant', null, 'audit.probe.two', payload: [
            'step' => 2,
        ], tenantId: $this->tenantId);

        $result = $this->audit->verify($this->tenantId);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['checked']);
        $this->assertNull($result['first_broken_seq']);

        $payload = DB::transaction(function () {
            DB::select('SELECT set_config(?, ?, true)', ['app.current_tenant_id', $this->tenantId]);

            return DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('seq', 1)->value('payload');
        });
        $decoded = is_string($payload) ? json_decode($payload, true) : json_decode(json_encode($payload), true);
        $this->assertArrayNotHasKey('ip', $decoded);
        $this->assertArrayNotHasKey('email', $decoded);
        $this->assertSame(1, $decoded['step']);
    }

    public function test_tampering_an_entry_is_detected(): void
    {
        $this->audit->append('security', 'system', null, 'audit.probe.one', payload: ['n' => 1], tenantId: $this->tenantId);
        $this->audit->append('security', 'system', null, 'audit.probe.two', payload: ['n' => 2], tenantId: $this->tenantId);

        $owner = DB::connection('pgsql_owner');
        $owner->statement('SELECT set_config(?, ?, false)', ['app.current_tenant_id', $this->tenantId]);
        $owner->statement('ALTER TABLE public.audit_logs DISABLE TRIGGER audit_logs_worm');
        $owner->update(
            'UPDATE public.audit_logs SET payload_canonical = ? WHERE tenant_id = ?::uuid AND seq = 1',
            ['{"n":999}', $this->tenantId]
        );
        $owner->statement('ALTER TABLE public.audit_logs ENABLE TRIGGER audit_logs_worm');

        $result = $this->audit->verify($this->tenantId);

        $this->assertFalse($result['ok']);
        $this->assertSame(1, $result['first_broken_seq']);

        $exit = Artisan::call('audit:verify-chain', ['tenant' => $this->tenantId]);
        $this->assertSame(1, $exit);
    }

    public function test_update_and_delete_are_refused_for_application_role(): void
    {
        $this->audit->append('admin', 'user', null, 'audit.probe', payload: ['ok' => true], tenantId: $this->tenantId);

        DB::select('SELECT set_config(?, ?, true)', ['app.current_tenant_id', $this->tenantId]);

        try {
            DB::update('UPDATE public.audit_logs SET action = ? WHERE tenant_id = ?::uuid AND seq = 1', ['tamper', $this->tenantId]);
            $this->fail('UPDATE aurait dû être refusé.');
        } catch (QueryException $e) {
            $this->assertTrue($this->isWormOrPrivilegeError($e));
        }

        try {
            DB::delete('DELETE FROM public.audit_logs WHERE tenant_id = ?::uuid AND seq = 1', [$this->tenantId]);
            $this->fail('DELETE aurait dû être refusé.');
        } catch (QueryException $e) {
            $this->assertTrue($this->isWormOrPrivilegeError($e));
        }
    }

    public function test_update_and_delete_are_refused_even_for_table_owner(): void
    {
        $this->audit->append('admin', 'user', null, 'audit.probe', payload: ['ok' => true], tenantId: $this->tenantId);

        $owner = DB::connection('pgsql_owner');
        $owner->statement('SELECT set_config(?, ?, false)', ['app.current_tenant_id', $this->tenantId]);

        try {
            $owner->update('UPDATE public.audit_logs SET action = ? WHERE tenant_id = ?::uuid AND seq = 1', ['tamper', $this->tenantId]);
            $this->fail('UPDATE propriétaire aurait dû être bloqué par le trigger WORM.');
        } catch (QueryException $e) {
            $this->assertTrue($this->isWormOrPrivilegeError($e));
        }

        try {
            $owner->delete('DELETE FROM public.audit_logs WHERE tenant_id = ?::uuid AND seq = 1', [$this->tenantId]);
            $this->fail('DELETE propriétaire aurait dû être bloqué par le trigger WORM.');
        } catch (QueryException $e) {
            $this->assertTrue($this->isWormOrPrivilegeError($e));
        }
    }

    public function test_verify_command_succeeds_on_intact_chain(): void
    {
        $this->audit->append('platform', 'platform', null, 'audit.probe', payload: ['ok' => true], tenantId: $this->tenantId);

        $exit = Artisan::call('audit:verify-chain', ['tenant' => $this->tenantId]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Chaîne valide', Artisan::output());
    }

    private function isWormOrPrivilegeError(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? '';
        $message = $e->getMessage();

        return $sqlState === '42501'
            || str_contains($message, 'worm_violation')
            || str_contains($message, 'permission denied')
            || str_contains($message, 'droit');
    }
}
