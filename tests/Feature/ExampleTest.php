<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_portal_depot_is_reachable(): void
    {
        $this->get('/p/gaz-cotonou')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Portal/Depot')
                ->where('externalRecourse', false));
    }
}
