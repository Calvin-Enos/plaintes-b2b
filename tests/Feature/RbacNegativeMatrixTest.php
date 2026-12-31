<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Matrice RBAC négative. Les cas marqués 403 doivent répondre 403.
 * RBAC-01 attend 404 pour ne pas révéler l'existence d'un dossier d'un autre tenant.
 */
class RbacNegativeMatrixTest extends TestCase
{
    public function test_rbac_01_supervisor_other_tenant_gets_404(): void
    {
        $this->actingAsRole('supervisor', 'clinique-abidjan')
            ->getJson('/api/v1/complaints/c0000000-0000-0000-0000-00000000000a')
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
            ->getJson('/api/v1/ethics/cases/e0000000-0000-0000-0000-00000000000a')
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
            ->postJson('/api/v1/complaints/c0000000-0000-0000-0000-00000000000a/transitions', [
                'to' => 'in_progress',
            ])
            ->assertNotFound();
    }

    public function test_rbac_13_agent_cannot_mark_resolved_for_complainant(): void
    {
        $this->actingAsRole('agent', 'gaz-cotonou', assigned: true)
            ->postJson('/api/v1/complaints/c0000000-0000-0000-0000-00000000000a/transitions', [
                'to' => 'resolved',
            ])
            ->assertForbidden();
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
        $this->markTestSkipped('Brancher les factories du dépôt applicatif : rôle '.$role.', tenant '.$slug);

        return $this;
    }
}
