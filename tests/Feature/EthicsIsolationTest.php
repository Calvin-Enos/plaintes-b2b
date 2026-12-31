<?php

namespace Tests\Feature;

use App\Models\EthicsCase;
use App\Support\TenantRlsContext;
use Tests\Support\TenantFixture;
use Tests\TestCase;

class EthicsIsolationTest extends TestCase
{
    public function test_ethics_tables_are_hidden_outside_cleared_ethics_roles(): void
    {
        $tenant = TenantFixture::create('ethis');

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'tenant_admin',
            'user_id' => $tenant->adminId,
            'ethics_clearance' => true,
        ], function (): void {
            $this->assertSame(0, EthicsCase::query()->count());
        });

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'agent',
            'user_id' => $tenant->agentId,
        ], function (): void {
            $this->assertSame(0, EthicsCase::query()->count());
        });

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'supervisor',
            'user_id' => $tenant->supervisorId,
        ], function (): void {
            $this->assertSame(0, EthicsCase::query()->count());
        });

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => false,
        ], function (): void {
            $this->assertSame(0, EthicsCase::query()->count());
        });

        TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($tenant): void {
            $this->assertSame(1, EthicsCase::query()->count());
            $this->assertSame($tenant->ethicsCaseId, EthicsCase::query()->value('id'));
        });
    }

    public function test_ethics_officer_cannot_read_another_tenant_case(): void
    {
        $a = TenantFixture::create('ethia');
        $b = TenantFixture::create('ethib');

        TenantRlsContext::run([
            'tenant_id' => $b->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $b->ethicsOfficerId,
            'ethics_clearance' => true,
        ], function () use ($a, $b): void {
            $ids = EthicsCase::query()->pluck('id')->all();
            $this->assertContains($b->ethicsCaseId, $ids);
            $this->assertNotContains($a->ethicsCaseId, $ids);

            $updated = EthicsCase::query()->whereKey($a->ethicsCaseId)->update(['severity' => 'critical']);
            $this->assertSame(0, $updated);
        });
    }
}
