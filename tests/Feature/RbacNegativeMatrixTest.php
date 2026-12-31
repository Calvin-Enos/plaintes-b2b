<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MfaSession;
use App\Support\TenantRlsContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Matrice RBAC négative. Les cas marqués 403 doivent répondre 403.
 * RBAC-01 attend 404 pour ne pas révéler l'existence d'un dossier d'un autre tenant.
 */
class RbacNegativeMatrixTest extends TestCase
{
    private string $gazComplaintId;

    private string $gazEthicsCaseId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $gazAdmin = TenantRlsContext::lookupLogin('gaz-cotonou', 'admin@gaz.demo');
        $this->assertNotNull($gazAdmin);

        $this->gazComplaintId = (string) TenantRlsContext::run([
            'tenant_id' => (string) $gazAdmin->tenant_id,
            'role' => 'supervisor',
            'user_id' => (string) TenantRlsContext::lookupLogin('gaz-cotonou', 'superviseur@gaz.demo')->id,
        ], fn () => DB::selectOne('SELECT id FROM app.complaints LIMIT 1')->id);

        $ethics = TenantRlsContext::lookupLogin('gaz-cotonou', 'ethique@gaz.demo');
        $this->gazEthicsCaseId = (string) TenantRlsContext::run([
            'tenant_id' => (string) $ethics->tenant_id,
            'role' => 'ethics_officer',
            'user_id' => (string) $ethics->id,
            'ethics_clearance' => true,
        ], fn () => DB::selectOne('SELECT id FROM app.ethics_cases LIMIT 1')->id);
    }

    public function test_rbac_01_supervisor_other_tenant_gets_404(): void
    {
        $this->actingAsRole('supervisor', 'clinique-abidjan')
            ->getJson('/api/v1/complaints/'.$this->gazComplaintId)
            ->assertNotFound();
    }

    public function test_rbac_03_agent_cannot_list_ethics_cases(): void
    {
        $this->actingAsRole('agent', 'gaz-cotonou')
            ->getJson('/api/v1/ethics/cases')
            ->assertForbidden();
    }

    public function test_rbac_04_supervisor_cannot_open_ethics_space(): void
    {
        $this->actingAsRole('supervisor', 'gaz-cotonou')
            ->get('/backoffice/ethique')
            ->assertForbidden();
    }

    public function test_rbac_05_tenant_admin_cannot_read_ethics_case(): void
    {
        $this->actingAsRole('tenant_admin', 'gaz-cotonou', mfa: true)
            ->getJson('/api/v1/ethics/cases/'.$this->gazEthicsCaseId)
            ->assertForbidden()
            ->assertJsonPath('code', 'ETHICS_CLEARANCE_REQUIRED');
    }

    public function test_rbac_06_ethics_officer_without_otp_gets_403(): void
    {
        $this->actingAsRole('ethics_officer', 'gaz-cotonou', mfa: false)
            ->getJson('/api/v1/ethics/cases')
            ->assertForbidden()
            ->assertJsonPath('code', 'MFA_REQUIRED');
    }

    public function test_rbac_08_tenant_admin_without_mfa_cannot_manage_users(): void
    {
        $this->actingAsRole('tenant_admin', 'gaz-cotonou', mfa: false)
            ->get('/backoffice/sav')
            ->assertForbidden();
    }

    public function test_rbac_12_unassigned_agent_cannot_transition(): void
    {
        $this->actingAsRole('agent', 'gaz-cotonou')
            ->postJson('/api/v1/complaints/'.$this->gazComplaintId.'/transitions', [
                'to' => 'in_progress',
            ])
            ->assertNotFound();
    }

    public function test_rbac_13_agent_cannot_mark_resolved_for_complainant(): void
    {
        $this->actingAsRole('agent', 'gaz-cotonou', assigned: true)
            ->postJson('/api/v1/complaints/'.$this->gazComplaintId.'/transitions', [
                'to' => 'resolved',
            ])
            ->assertForbidden();
    }

    public function test_admin_cannot_open_ethics_space_even_with_mfa(): void
    {
        $this->actingAsRole('tenant_admin', 'gaz-cotonou', mfa: true)
            ->get('/backoffice/ethique')
            ->assertForbidden();
    }

    public function test_admin_and_ethics_officer_are_distinct_accounts(): void
    {
        $admin = TenantRlsContext::lookupLogin('gaz-cotonou', 'admin@gaz.demo');
        $officer = TenantRlsContext::lookupLogin('gaz-cotonou', 'ethique@gaz.demo');

        $this->assertNotNull($admin);
        $this->assertNotNull($officer);
        $this->assertNotSame($admin->id, $officer->id);
        $this->assertSame('tenant_admin', $admin->role);
        $this->assertSame('ethics_officer', $officer->role);
        $this->assertFalse((bool) $admin->ethics_clearance);
        $this->assertTrue((bool) $officer->ethics_clearance);
    }

    public function test_public_tracking_has_no_external_recourse_link(): void
    {
        $this->get('/p/gaz-cotonou/suivi')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Portal/Suivi')
                ->where('externalRecourse', false)
                ->where('contestationEnabled', true)
                ->where('trackingPinRequired', false));
    }

    public function test_anonymous_route_does_not_keep_forwarded_ip(): void
    {
        $response = $this->withHeaders([
            'X-Forwarded-For' => '203.0.113.77',
            'X-Real-IP' => '203.0.113.77',
        ])->get('/p/gaz-cotonou');

        $response->assertOk();
        $this->assertSame('', (string) request()->server('REMOTE_ADDR'));
        $this->assertFalse(request()->headers->has('X-Forwarded-For'));
        $this->assertFalse(request()->headers->has('X-Real-IP'));
    }

    private function actingAsRole(string $role, string $slug, bool $mfa = true, bool $assigned = false): self
    {
        $email = match ($role) {
            'tenant_admin' => $slug === 'gaz-cotonou' ? 'admin@gaz.demo' : 'admin@clinique.demo',
            'supervisor' => $slug === 'gaz-cotonou' ? 'superviseur@gaz.demo' : 'superviseur@clinique.demo',
            'agent' => $slug === 'gaz-cotonou' ? 'agent@gaz.demo' : 'agent@clinique.demo',
            'ethics_officer' => $slug === 'gaz-cotonou' ? 'ethique@gaz.demo' : 'ethique@clinique.demo',
            default => throw new \InvalidArgumentException('rôle inconnu'),
        };

        $row = TenantRlsContext::lookupLogin($slug, $email);
        $this->assertNotNull($row);

        $user = TenantRlsContext::run([
            'tenant_id' => (string) $row->tenant_id,
            'role' => (string) $row->role,
            'user_id' => (string) $row->id,
            'ethics_clearance' => (bool) $row->ethics_clearance,
        ], fn () => User::query()->find($row->id));

        $this->assertNotNull($user);

        if ($assigned && $role === 'agent' && $slug === 'gaz-cotonou') {
            TenantRlsContext::run([
                'tenant_id' => (string) $row->tenant_id,
                'role' => 'supervisor',
                'user_id' => (string) TenantRlsContext::lookupLogin($slug, 'superviseur@gaz.demo')->id,
            ], function () use ($row): void {
                DB::update(
                    'UPDATE app.complaints SET assigned_to = ? WHERE id = ?',
                    [$row->id, $this->gazComplaintId]
                );
            });
        }

        return $this->actingAs($user)->withSession([
            TenantRlsContext::SESSION_TENANT_ID => (string) $row->tenant_id,
            TenantRlsContext::SESSION_ROLE => (string) $row->role,
            TenantRlsContext::SESSION_ETHICS_CLEARANCE => (bool) $row->ethics_clearance,
            MfaSession::VERIFIED => $mfa,
        ]);
    }
}
