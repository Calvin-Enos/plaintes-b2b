<?php

namespace App\Providers;

use App\Contracts\KeyProvider;
use App\Services\EthicsEncryptionService;
use App\Services\LocalMasterKeyProvider;
use Illuminate\Support\ServiceProvider;

class EthicsCryptoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(KeyProvider::class, function () {
            return LocalMasterKeyProvider::fromConfig();
        });

        $this->app->singleton(EthicsEncryptionService::class, function ($app) {
            return new EthicsEncryptionService($app->make(KeyProvider::class));
        });
    }
}
