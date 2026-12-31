<?php

namespace Tests\Feature;

use App\Support\TenantRlsContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantFixture;
use Tests\TestCase;

class LookupLoginAndSeedTest extends TestCase
{
    public function test_lookup_login_finds_user_before_tenant_context_and_does_not_mix_tenants(): void
    {
        $a = TenantFixture::create('loga');
        $b = TenantFixture::create('logb');

        $this->assertNull(TenantRlsContext::currentTenantId());

        $found = TenantRlsContext::lookupLogin($a->slug, 'ethique@'.$a->slug.'.test');
        $this->assertNotNull($found);
        $this->assertSame($a->ethicsOfficerId, $found->id);
        $this->assertSame('ethics_officer', $found->role);

        $this->assertNull(TenantRlsContext::lookupLogin($a->slug, 'admin@'.$b->slug.'.test'));
        $this->assertNull(TenantRlsContext::lookupLogin($b->slug, 'admin@'.$a->slug.'.test'));
    }

    public function test_demo_seed_creates_two_tenants_with_distinct_admin_and_ethics_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $gazAdmin = TenantRlsContext::lookupLogin('gaz-cotonou', 'admin@gaz.demo');
        $gazEthics = TenantRlsContext::lookupLogin('gaz-cotonou', 'ethique@gaz.demo');
        $cliAdmin = TenantRlsContext::lookupLogin('clinique-abidjan', 'admin@clinique.demo');
        $cliEthics = TenantRlsContext::lookupLogin('clinique-abidjan', 'ethique@clinique.demo');

        $this->assertNotNull($gazAdmin);
        $this->assertNotNull($gazEthics);
        $this->assertNotNull($cliAdmin);
        $this->assertNotNull($cliEthics);

        $this->assertSame('tenant_admin', $gazAdmin->role);
        $this->assertSame('ethics_officer', $gazEthics->role);
        $this->assertFalse((bool) $gazAdmin->ethics_clearance);
        $this->assertTrue((bool) $gazEthics->ethics_clearance);
        $this->assertNotSame($gazAdmin->id, $gazEthics->id);
        $this->assertNotSame($gazAdmin->tenant_id, $cliAdmin->tenant_id);

        $this->assertNull(TenantRlsContext::lookupLogin('gaz-cotonou', 'admin@clinique.demo'));
    }

    public function test_login_with_slug_and_lookup_login_succeeds(): void
    {
        $tenant = TenantFixture::create('loginok');

        $this->post('/login', [
            'slug' => $tenant->slug,
            'email' => 'admin@'.$tenant->slug.'.test',
            'password' => $tenant->password,
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertSame($tenant->tenantId, session(TenantRlsContext::SESSION_TENANT_ID));
        $this->assertSame('tenant_admin', session(TenantRlsContext::SESSION_ROLE));
    }

    public function test_login_rejects_email_from_another_tenant_slug(): void
    {
        $a = TenantFixture::create('logina');
        $b = TenantFixture::create('loginb');

        $this->from('/login')->post('/login', [
            'slug' => $a->slug,
            'email' => 'admin@'.$b->slug.'.test',
            'password' => $b->password,
        ])->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_app_user_is_not_superuser_and_cannot_bypass_rls(): void
    {
        $row = DB::selectOne('SELECT current_user AS u, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');

        $this->assertSame('app_user', $row->u);
        $this->assertFalse((bool) $row->rolsuper);
        $this->assertFalse((bool) $row->rolbypassrls);
    }
}
