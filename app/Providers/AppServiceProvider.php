<?php

namespace App\Providers;

use App\Auth\TenantEloquentUserProvider;
use App\Models\Complaint;
use App\Models\EthicsCase;
use App\Models\User;
use App\Policies\ComplaintPolicy;
use App\Policies\EthicsCasePolicy;
use App\Queue\ZeroIpQueue;
use App\Session\ZeroIpDatabaseSessionHandler;
use App\Support\MfaSession;
use App\Support\TenantRlsContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(Complaint::class, ComplaintPolicy::class);
        Gate::policy(EthicsCase::class, EthicsCasePolicy::class);

        Gate::define('manage-users', fn (User $user): bool => $user->role === 'tenant_admin');
        Gate::define('manage-features', fn (): bool => false);
        Gate::define('manage-webhooks', fn (User $user): bool => $user->role === 'tenant_admin');
        Gate::define('view-audit', function (User $user): bool {
            if ($user->role === 'tenant_admin' || $user->role === 'executive_auditor') {
                return true;
            }

            return $user->role === 'ethics_officer' && (bool) $user->ethics_clearance && MfaSession::verified();
        });

        Queue::createPayloadUsing(null);
        ZeroIpQueue::register();

        Auth::provider('tenant_eloquent', function ($app, array $config) {
            return new TenantEloquentUserProvider($app['hash'], $config['model']);
        });

        Event::listen(Login::class, function (Login $event): void {
            $user = $event->user;
            session([
                TenantRlsContext::SESSION_TENANT_ID => (string) $user->tenant_id,
                TenantRlsContext::SESSION_ROLE => (string) $user->role,
                TenantRlsContext::SESSION_ETHICS_CLEARANCE => (bool) $user->ethics_clearance,
            ]);

            if ($user instanceof User) {
                MfaSession::syncAfterLogin($user);
            }
        });

        Event::listen(TwoFactorAuthenticationConfirmed::class, function (): void {
            MfaSession::markVerified();
        });

        Event::listen(Logout::class, function (): void {
            session()->forget([
                TenantRlsContext::SESSION_TENANT_ID,
                TenantRlsContext::SESSION_ROLE,
                TenantRlsContext::SESSION_ETHICS_CLEARANCE,
            ]);
            MfaSession::forget();
        });

        Session::extend('database', function ($app) {
            $connection = $app['db']->connection($app['config']['session.connection']);

            return new ZeroIpDatabaseSessionHandler(
                $connection,
                $app['config']['session.table'],
                $app['config']['session.lifetime'],
                $app
            );
        });

        $this->app->afterResolving('migrator', function ($migrator): void {
            if (config('database.default') === 'pgsql' && config('database.connections.pgsql_owner')) {
                $migrator->setConnection('pgsql_owner');
            }
        });
    }
}
