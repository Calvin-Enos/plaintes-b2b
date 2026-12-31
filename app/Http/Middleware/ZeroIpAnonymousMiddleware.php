<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Purge toute adresse IP et tout identifiant réseau sur les routes publiques anonymes.
 * S'applique à /p/* et /api/v1/public/anonymous/*.
 */
class ZeroIpAnonymousMiddleware
{
    /** @var list<string> */
    private array $headers = [
        'X-Forwarded-For',
        'X-Real-IP',
        'Forwarded',
        'CF-Connecting-IP',
        'True-Client-IP',
        'X-Client-IP',
        'X-Forwarded',
        'Client-IP',
        'User-Agent',
        'Referer',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isAnonymousPublic($request)) {
            return $next($request);
        }

        foreach ($this->headers as $header) {
            $request->headers->remove($header);
        }

        $request->server->set('REMOTE_ADDR', '');
        $request->server->remove('HTTP_X_FORWARDED_FOR');
        $request->server->remove('HTTP_X_REAL_IP');
        $request->server->remove('HTTP_FORWARDED');
        $request->server->remove('HTTP_CF_CONNECTING_IP');
        $request->server->remove('HTTP_TRUE_CLIENT_IP');
        $request->server->remove('HTTP_USER_AGENT');

        $response = $next($request);

        $response->headers->remove('X-Forwarded-For');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function isAnonymousPublic(Request $request): bool
    {
        return $request->is('p/*')
            || $request->is('api/v1/public/anonymous/*')
            || $request->is('api/v1/public/anonymous');
    }
}
