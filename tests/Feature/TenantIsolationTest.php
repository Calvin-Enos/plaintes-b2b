<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Support\TenantRlsContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantFixture;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    public function test_supervisor_cannot_see_or_update_another_tenant_without_where_clause(): void
    {
        $a = TenantFixture::create('isola');
        $b = TenantFixture::create('isolb');

        TenantRlsContext::run([
            'tenant_id' => $b->tenantId,
            'role' => 'supervisor',
            'user_id' => $b->supervisorId,
        ], function () use ($a, $b): void {
            $visible = Complaint::query()->pluck('id')->all();

            $this->assertContains($b->complaintId, $visible);
            $this->assertNotContains($a->complaintId, $visible);
            $this->assertSame(1, Complaint::query()->count());

            $updated = Complaint::query()->whereKey($a->complaintId)->update(['title' => 'pirate']);
            $this->assertSame(0, $updated);
        });

        TenantRlsContext::run([
            'tenant_id' => $a->tenantId,
            'role' => 'supervisor',
            'user_id' => $a->supervisorId,
        ], function () use ($a): void {
            $this->assertSame('Plainte '.$a->slug, Complaint::query()->find($a->complaintId)?->title);
        });
    }

    public function test_missing_tenant_context_returns_zero_rows(): void
    {
        TenantFixture::create('isolc');

        TenantRlsContext::run([
            'tenant_id' => '',
            'role' => 'supervisor',
        ], function (): void {
            $this->assertSame(0, Complaint::query()->count());
            $this->assertSame(0, (int) DB::selectOne('SELECT count(*) AS c FROM app.users')->c);
        });
    }

    public function test_set_local_context_does_not_leak_after_transaction(): void
    {
        $a = TenantFixture::create('isold');

        TenantRlsContext::run([
            'tenant_id' => $a->tenantId,
            'role' => 'supervisor',
            'user_id' => $a->supervisorId,
        ], function () use ($a): void {
            $this->assertSame($a->tenantId, TenantRlsContext::currentTenantId());
            $this->assertGreaterThan(0, Complaint::query()->count());
        });

        $this->assertNull(TenantRlsContext::currentTenantId());
        $this->assertSame(0, Complaint::query()->count());
    }

    public function test_http_requests_do_not_leak_tenant_context_across_users(): void
    {
        $a = TenantFixture::create('isole');
        $b = TenantFixture::create('isolf');

        $userA = TenantRlsContext::run([
            'tenant_id' => $a->tenantId,
            'role' => 'supervisor',
            'user_id' => $a->supervisorId,
        ], fn () => \App\Models\User::query()->find($a->supervisorId));

        $userB = TenantRlsContext::run([
            'tenant_id' => $b->tenantId,
            'role' => 'supervisor',
            'user_id' => $b->supervisorId,
        ], fn () => \App\Models\User::query()->find($b->supervisorId));

        $this->actingAs($userA)
            ->withSession([
                TenantRlsContext::SESSION_TENANT_ID => $a->tenantId,
                TenantRlsContext::SESSION_ROLE => 'supervisor',
            ])
            ->get('/backoffice/sav')
            ->assertOk();

        $this->assertNull(TenantRlsContext::currentTenantId());

        $this->actingAs($userB)
            ->withSession([
                TenantRlsContext::SESSION_TENANT_ID => $b->tenantId,
                TenantRlsContext::SESSION_ROLE => 'supervisor',
            ])
            ->get('/backoffice/sav')
            ->assertOk();

        TenantRlsContext::run([
            'tenant_id' => $b->tenantId,
            'role' => 'supervisor',
            'user_id' => $b->supervisorId,
        ], function () use ($a, $b): void {
            $ids = Complaint::query()->pluck('id')->all();
            $this->assertContains($b->complaintId, $ids);
            $this->assertNotContains($a->complaintId, $ids);
        });
    }
}
