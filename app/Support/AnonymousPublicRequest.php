<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Détection et assainissement des routes publiques anonymes.
 */
final class AnonymousPublicRequest
{
    public const ATTRIBUTE = 'zero_ip_anonymous';

    /** @var list<string> */
    public const IP_HEADERS = [
        'X-Forwarded-For',
        'X-Real-IP',
        'Forwarded',
        'CF-Connecting-IP',
        'True-Client-IP',
        'X-Client-IP',
        'X-Forwarded',
        'Client-IP',
        'X-Cluster-Client-IP',
        'Fastly-Client-IP',
        'X-Azure-ClientIP',
        'X-Appengine-User-IP',
    ];

    /** @var list<string> */
    public const IDENTITY_HEADERS = [
        'User-Agent',
        'Referer',
    ];

    /** @var list<string> */
    private static array $strippedValues = [];

    public static function matches(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }

        if ($request->attributes->get(self::ATTRIBUTE) === true) {
            return true;
        }

        return $request->is('p')
            || $request->is('p/*')
            || $request->is('api/v1/public/anonymous')
            || $request->is('api/v1/public/anonymous/*');
    }

    public static function current(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }

    public static function active(): bool
    {
        return self::matches(self::current());
    }

    /**
     * @param  list<string>  $values
     */
    public static function rememberStripped(array $values): void
    {
        foreach ($values as $value) {
            $value = trim($value);
            if ($value !== '') {
                self::$strippedValues[] = $value;
            }
        }

        self::$strippedValues = array_values(array_unique(self::$strippedValues));
    }

    public static function flushStripped(): void
    {
        self::$strippedValues = [];
    }

    /**
     * @return list<string>
     */
    public static function strippedValues(): array
    {
        return self::$strippedValues;
    }

    public static function redact(string $value): string
    {
        foreach (self::$strippedValues as $secret) {
            if ($secret !== '') {
                $value = str_replace($secret, '[redacted]', $value);
            }
        }

        $value = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[redacted-ip]', $value) ?? $value;
        $value = preg_replace('/\b(?:[0-9a-f]{1,4}:){2,7}[0-9a-f]{1,4}\b/i', '[redacted-ip]', $value) ?? $value;

        return $value;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    public static function redactArray(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            $normalized = strtolower((string) $key);
            if (in_array($normalized, [
                'ip', 'ip_address', 'remote_addr', 'client_ip', 'x_forwarded_for',
                'x-forwarded-for', 'user_agent', 'user-agent',
            ], true)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::redactArray($value);
            } elseif (is_string($value)) {
                $clean[$key] = self::redact($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
