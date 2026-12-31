<?php

namespace Tests\Feature;

use App\Support\AnonymousPublicRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ZeroIpAnonymousTest extends TestCase
{
    private string $probeIp = '203.0.113.77';

    protected function setUp(): void
    {
        parent::setUp();

        AnonymousPublicRequest::flushStripped();

        config([
            'session.driver' => 'database',
            'queue.default' => 'database',
            'cache.default' => 'database',
            'logging.default' => 'single',
            'logging.channels.single.path' => storage_path('logs/zero-ip-test.log'),
        ]);

        @unlink(storage_path('logs/zero-ip-test.log'));
        Log::forgetChannel('single');
        Log::forgetChannel('stack');

        Route::middleware(['web'])->group(function () {
            Route::get('/p/{slug}/__zero-ip-probe', function () {
                logger()->info('anonymous-probe', [
                    'ip' => request()->ip(),
                    'remote_addr' => request()->server('REMOTE_ADDR'),
                    'x_forwarded_for' => request()->headers->get('X-Forwarded-For'),
                    'seen' => '203.0.113.77',
                ]);

                session(['probe' => 'ok']);

                dispatch(function () {
                    // Job vide : le payload ne doit contenir aucune IP.
                });

                return response('ok');
            });

            Route::get('/p/{slug}/__zero-ip-boom', function () {
                throw new \RuntimeException('boom 203.0.113.77');
            });
        });
    }

    public function test_anonymous_portal_strips_forwarded_headers_and_remote_addr(): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => $this->probeIp])
            ->withHeaders([
                'X-Forwarded-For' => $this->probeIp,
                'X-Real-IP' => $this->probeIp,
                'Forwarded' => 'for='.$this->probeIp,
                'CF-Connecting-IP' => $this->probeIp,
                'True-Client-IP' => $this->probeIp,
                'User-Agent' => 'ZeroIpProbe/1.0',
            ])->get('/p/gaz-cotonou');

        $response->assertOk();
        $this->assertSame('', (string) request()->server('REMOTE_ADDR'));
        $this->assertFalse(request()->headers->has('X-Forwarded-For'));
        $this->assertFalse(request()->headers->has('X-Real-IP'));
        $this->assertFalse(request()->headers->has('Forwarded'));
        $this->assertFalse(request()->headers->has('CF-Connecting-IP'));
        $this->assertFalse(request()->headers->has('True-Client-IP'));
    }

    public function test_anonymous_api_route_strips_network_identifiers(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $this->probeIp])
            ->withHeaders(['X-Forwarded-For' => $this->probeIp])
            ->getJson('/api/v1/public/anonymous/portals/gaz-cotonou')
            ->assertStatus(501);

        $this->assertSame('', (string) request()->server('REMOTE_ADDR'));
        $this->assertFalse(request()->headers->has('X-Forwarded-For'));
    }

    public function test_anonymous_requests_do_not_persist_ip_in_sessions_logs_queues_or_cache(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $this->probeIp])
            ->withHeaders([
                'X-Forwarded-For' => $this->probeIp.', 198.51.100.10',
                'X-Real-IP' => $this->probeIp,
                'User-Agent' => 'ZeroIpProbe/1.0',
            ])->get('/p/gaz-cotonou/__zero-ip-probe')
            ->assertOk();

        $this->assertDatabaseHasNoIp('sessions');
        $this->assertDatabaseHasNoIp('jobs');
        $this->assertDatabaseHasNoIp('failed_jobs');
        $this->assertDatabaseHasNoIp('cache');
        $this->assertDatabaseHasNoIp('audit_logs');

        $session = DB::table('sessions')->orderByDesc('last_activity')->first();
        $this->assertNotNull($session);
        $payload = base64_decode((string) $session->payload, true) ?: (string) $session->payload;
        $this->assertStringNotContainsString($this->probeIp, $payload);
        $this->assertStringNotContainsString('198.51.100.10', $payload);
        $this->assertTrue(
            $session->user_agent === null || $session->user_agent === '',
            'Le user-agent anonyme ne doit pas être persisté.'
        );

        $log = @file_get_contents(storage_path('logs/zero-ip-test.log')) ?: '';
        $this->assertStringNotContainsString($this->probeIp, $log);
        $this->assertStringNotContainsString('198.51.100.10', $log);
        $this->assertStringNotContainsString('ZeroIpProbe/1.0', $log);
    }

    public function test_anonymous_exception_does_not_write_ip_to_logs_or_failed_jobs(): void
    {
        $this->withoutExceptionHandling();

        try {
            $this->withServerVariables(['REMOTE_ADDR' => $this->probeIp])
                ->withHeaders(['X-Forwarded-For' => $this->probeIp])
                ->get('/p/gaz-cotonou/__zero-ip-boom');
            $this->fail('Une exception était attendue.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        Log::channel('single')->error('post-exception '.$this->probeIp, [
            'ip' => $this->probeIp,
            'remote_addr' => $this->probeIp,
        ]);

        $log = @file_get_contents(storage_path('logs/zero-ip-test.log')) ?: '';
        $this->assertStringNotContainsString($this->probeIp, $log);

        $this->assertDatabaseHasNoIp('failed_jobs');
        $this->assertDatabaseHasNoIp('sessions');
    }

    public function test_non_anonymous_route_keeps_remote_addr(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $this->probeIp])
            ->get('/')
            ->assertOk();

        $this->assertSame($this->probeIp, (string) request()->server('REMOTE_ADDR'));
    }

    private function assertDatabaseHasNoIp(string $table): void
    {
        if (! DB::getSchemaBuilder()->hasTable($table)) {
            return;
        }

        $rows = DB::table($table)->get();
        foreach ($rows as $row) {
            $encoded = json_encode($row, JSON_UNESCAPED_UNICODE) ?: '';
            $this->assertStringNotContainsString($this->probeIp, $encoded, $table.' contient une IP');
            $this->assertStringNotContainsString('198.51.100.10', $encoded, $table.' contient une IP');
        }
    }
}
