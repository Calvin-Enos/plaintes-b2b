<?php

use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTenantRlsContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SetTenantRlsContext::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'verified.mfa' => EnsureMfaVerified::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
