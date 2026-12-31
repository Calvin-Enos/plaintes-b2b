<?php

namespace Tests\Feature;

use App\Http\Controllers\Portal\PortalPageController;
use Database\Seeders\DatabaseSeeder;
use Tests\Support\TenantFixture;
use Tests\TestCase;

class UiFiveScreensTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_portal_depot_renders_with_locked_form_order_and_no_external_recourse(): void
    {
        $this->get('/p/gaz-cotonou')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Portal/Depot')
                ->where('externalRecourse', false)
                ->where('formOrder', PortalPageController::formOrder())
                ->where('formOrder.1', ['nature', 'company', 'place', 'place_free', 'event_date'])
                ->where('formOrder.2', ['voice_note', 'what', 'where', 'impact', 'proofs'])
                ->where('formOrder.3', ['mode', 'name', 'email', 'phone'])
                ->where('formOrder.4', ['summary'])
                ->where('portal.displayName', 'Gaz Cotonou')
                ->where('portal.trackingPinRequired', false)
                ->has('portal.branches'));
    }

    public function test_confirmation_and_suivi_screens_render_with_v1_defaults(): void
    {
        $this->get('/p/gaz-cotonou/confirmation')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Portal/Confirmation')
                ->where('externalRecourse', false)
                ->where('trackingKey', ''));

        $this->get('/p/gaz-cotonou/suivi')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Portal/Suivi')
                ->where('externalRecourse', false)
                ->where('contestationEnabled', true)
                ->where('trackingPinRequired', false));
    }

    public function test_unknown_portal_slug_returns_404(): void
    {
        $this->get('/p/tenant-inconnu-xyz')->assertNotFound();
    }

    public function test_sav_screen_renders_for_supervisor(): void
    {
        $this->loginDemo('gaz-cotonou', 'superviseur@gaz.demo');

        $this->get('/backoffice/sav')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Backoffice/Sav')
                ->where('tenant.displayName', 'Gaz Cotonou')
                ->where('viewer.role', 'supervisor'));
    }

    public function test_ethics_screen_renders_for_cleared_officer_with_mfa(): void
    {
        $this->loginDemo('gaz-cotonou', 'ethique@gaz.demo');

        $this->withSession(['mfa_verified' => true])
            ->get('/backoffice/ethique')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Ethics/Espace')
                ->where('viewer.role', 'ethics_officer')
                ->where('mfaVerified', true));
    }

    public function test_fixture_portal_exposes_branches_and_pin_off_by_default(): void
    {
        $tenant = TenantFixture::create('uiportail');

        $this->get('/p/'.$tenant->slug)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Portal/Depot')
                ->where('portal.trackingPinRequired', false)
                ->where('externalRecourse', false));
    }

    private function loginDemo(string $slug, string $email): void
    {
        $this->post('/login', [
            'slug' => $slug,
            'email' => $email,
            'password' => DatabaseSeeder::DEMO_PASSWORD,
        ])->assertRedirect();

        $this->assertAuthenticated();
    }
}
