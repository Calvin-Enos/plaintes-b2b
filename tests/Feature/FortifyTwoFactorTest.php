<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MfaSession;
use App\Support\TenantRlsContext;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TenantFixture;
use Tests\TestCase;

class FortifyTwoFactorTest extends TestCase
{
    public function test_login_with_totp_enabled_requires_challenge_then_sets_mfa_session(): void
    {
        $tenant = TenantFixture::create('mfaok');
        $secret = app(Google2FA::class)->generateSecretKey();
        $tenant->enableTwoFactor($tenant->adminId, $secret, ['recovery-code-one']);

        $this->post('/login', [
            'slug' => $tenant->slug,
            'email' => 'admin@'.$tenant->slug.'.test',
            'password' => $tenant->password,
        ])->assertRedirect('/two-factor-challenge');

        $this->assertGuest();

        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $this->post('/two-factor-challenge', [
            'code' => $code,
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertTrue((bool) session(MfaSession::VERIFIED));
        $this->assertSame($tenant->tenantId, session(TenantRlsContext::SESSION_TENANT_ID));
    }

    public function test_recovery_code_completes_two_factor_challenge(): void
    {
        $tenant = TenantFixture::create('mfarec');
        $secret = app(Google2FA::class)->generateSecretKey();
        $tenant->enableTwoFactor($tenant->ethicsOfficerId, $secret, ['offline-recovery-1']);

        $this->post('/login', [
            'slug' => $tenant->slug,
            'email' => 'ethique@'.$tenant->slug.'.test',
            'password' => $tenant->password,
        ])->assertRedirect('/two-factor-challenge');

        $this->post('/two-factor-challenge', [
            'recovery_code' => 'offline-recovery-1',
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertTrue((bool) session(MfaSession::VERIFIED));
    }

    public function test_admin_without_otp_cannot_open_backoffice(): void
    {
        $tenant = TenantFixture::create('mfako');

        $this->post('/login', [
            'slug' => $tenant->slug,
            'email' => 'admin@'.$tenant->slug.'.test',
            'password' => $tenant->password,
        ])->assertRedirect('/user/two-factor-setup');

        $this->assertAuthenticated();
        $this->assertFalse((bool) session(MfaSession::VERIFIED));

        $this->get('/user/two-factor-setup')->assertOk();
        $this->get('/backoffice/sav')->assertForbidden();
        $this->get('/backoffice/ethique')->assertForbidden();
    }

    public function test_database_session_keeps_authenticated_user_across_requests(): void
    {
        config(['session.driver' => 'database']);

        $tenant = TenantFixture::create('mfasess');

        $this->post('/login', [
            'slug' => $tenant->slug,
            'email' => 'superviseur@'.$tenant->slug.'.test',
            'password' => $tenant->password,
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->get('/backoffice/sav')->assertOk();
    }

    public function test_ethics_officer_without_verified_mfa_cannot_list_cases(): void
    {
        $tenant = TenantFixture::create('mfaeth');
        $user = TenantRlsContext::run([
            'tenant_id' => $tenant->tenantId,
            'role' => 'ethics_officer',
            'user_id' => $tenant->ethicsOfficerId,
            'ethics_clearance' => true,
        ], fn () => User::query()->find($tenant->ethicsOfficerId));

        $this->actingAs($user)->withSession([
            TenantRlsContext::SESSION_TENANT_ID => $tenant->tenantId,
            TenantRlsContext::SESSION_ROLE => 'ethics_officer',
            MfaSession::VERIFIED => false,
        ])->getJson('/api/v1/ethics/cases')
            ->assertForbidden()
            ->assertJsonPath('code', 'MFA_REQUIRED');
    }
}
