<?php

namespace App\Http\Middleware;

use App\Support\AnonymousPublicRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Purge toute adresse IP et tout identifiant réseau sur les routes publiques anonymes.
 * S'applique à /p/* et /api/v1/public/anonymous/*.
 */
class ZeroIpAnonymousMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AnonymousPublicRequest::matches($request)) {
            return $next($request);
        }

        AnonymousPublicRequest::flushStripped();
        $this->scrub($request);

        $response = $next($request);

        $this->scrub($request);
        $this->scrubSession($request);

        foreach (AnonymousPublicRequest::IP_HEADERS as $header) {
            $response->headers->remove($header);
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function scrub(Request $request): void
    {
        $captured = [];

        $remote = (string) $request->server->get('REMOTE_ADDR', '');
        if ($remote !== '') {
            $captured[] = $remote;
        }

        foreach (array_merge(AnonymousPublicRequest::IP_HEADERS, AnonymousPublicRequest::IDENTITY_HEADERS) as $header) {
            $value = $request->headers->get($header);
            if (is_string($value) && $value !== '') {
                $captured[] = $value;
                foreach (preg_split('/\s*,\s*/', $value) ?: [] as $part) {
                    if ($part !== '') {
                        $captured[] = $part;
                    }
                }
            }
            $request->headers->remove($header);
        }

        foreach ([
            'REMOTE_ADDR', 'REMOTE_HOST', 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP',
            'HTTP_TRUE_CLIENT_IP', 'HTTP_X_CLIENT_IP', 'HTTP_X_FORWARDED',
            'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_USER_AGENT', 'HTTP_REFERER',
        ] as $serverKey) {
            $value = $request->server->get($serverKey);
            if (is_string($value) && $value !== '') {
                $captured[] = $value;
            }
            $request->server->remove($serverKey);
        }

        $request->server->set('REMOTE_ADDR', '');
        $request->attributes->set(AnonymousPublicRequest::ATTRIBUTE, true);
        $request->setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        AnonymousPublicRequest::rememberStripped($captured);
    }

    private function scrubSession(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $session = $request->session();
        foreach (['ip', 'ip_address', 'remote_addr', 'user_agent'] as $key) {
            $session->forget($key);
        }
    }
}
