<?php

namespace App\Providers;

use App\Models\Complaint;
use App\Models\EthicsCase;
use App\Policies\ComplaintPolicy;
use App\Policies\EthicsCasePolicy;
use App\Queue\ZeroIpQueue;
use App\Session\ZeroIpDatabaseSessionHandler;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;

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

        Queue::createPayloadUsing(null);
        ZeroIpQueue::register();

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
