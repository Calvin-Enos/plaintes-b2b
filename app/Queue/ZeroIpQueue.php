<?php

namespace App\Queue;

use App\Support\AnonymousPublicRequest;
use Illuminate\Support\Facades\Queue;

/**
 * Empêche qu'un job dispatché depuis une route anonyme emporte une IP.
 */
final class ZeroIpQueue
{
    public static function register(): void
    {
        Queue::createPayloadUsing(function (?string $connection, ?string $queue, array $payload): array {
            if (! AnonymousPublicRequest::active() && AnonymousPublicRequest::strippedValues() === []) {
                return [];
            }

            return self::strip($payload);
        });
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private static function strip(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            $normalized = strtolower((string) $key);
            if (in_array($normalized, ['ip', 'ip_address', 'remote_addr', 'client_ip', 'x_forwarded_for'], true)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::strip($value);
            } elseif (is_string($value) && $normalized !== 'data' && $normalized !== 'command') {
                $clean[$key] = AnonymousPublicRequest::redact($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
