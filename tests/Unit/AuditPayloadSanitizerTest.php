<?php

namespace Tests\Unit;

use App\Services\AuditChainService;
use Tests\TestCase;

class AuditPayloadSanitizerTest extends TestCase
{
    public function test_sensitive_keys_including_ip_are_removed_from_payload(): void
    {
        $clean = (new AuditChainService)->withoutSensitive([
            'step' => 1,
            'ip' => '203.0.113.77',
            'nested' => [
                'email' => 'a@b.test',
                'ok' => true,
            ],
        ]);

        $this->assertSame(['step' => 1, 'nested' => ['ok' => true]], $clean);
    }
}
