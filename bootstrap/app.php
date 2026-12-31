<?php

use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTenantRlsContext;
use App\Http\Middleware\ZeroIpAnonymousMiddleware;
use App\Support\AnonymousPublicRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(ZeroIpAnonymousMiddleware::class);

        $middleware->web(append: [
            SetTenantRlsContext::class,
            HandleInertiaRequests::class,
        ]);

        // auth est priorisé par Laravel : sans cela, retrieveById s'exécute hors transaction
        // et SET LOCAL ne pose pas le tenant, donc la session back-office est perdue.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: SetTenantRlsContext::class,
        );

        $middleware->alias([
            'verified.mfa' => EnsureMfaVerified::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->context(function (): array {
            if (! AnonymousPublicRequest::active()) {
                return [];
            }

            return [
                'anonymous_public' => true,
            ];
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            $code = $e->getMessage();
            if ($code === '' || $code === 'This action is unauthorized.') {
                $code = 'FORBIDDEN';
            }

            return response()->json(['code' => $code], 403);
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ((! $request->expectsJson() && ! $request->is('api/*')) || $e->getStatusCode() !== 403) {
                return null;
            }

            $code = $e->getMessage() !== '' ? $e->getMessage() : 'FORBIDDEN';

            return response()->json(['code' => $code], 403);
        });
    })->create();
