<?php

namespace App\Console\Commands;

use App\Services\EthicsEncryptionService;
use Illuminate\Console\Command;

class RotateEthicsKeysCommand extends Command
{
    protected $signature = 'ethics:rotate-keys {tenant : UUID du tenant} {--reencrypt : Rechiffre les champs Éthique avec la nouvelle DEK}';

    protected $description = 'Tourne la DEK Éthique du tenant ; l\'ancienne version reste disponible en decrypt_only';

    public function handle(EthicsEncryptionService $crypto): int
    {
        $tenantId = (string) $this->argument('tenant');
        $version = $crypto->rotateTenantKey($tenantId);

        $this->info(sprintf('DEK Éthique active : version %d.', $version));

        if ($this->option('reencrypt')) {
            $count = $crypto->reencryptTenantEthics($tenantId);
            $this->info(sprintf('%d champ(s) Éthique rechiffré(s).', $count));
        }

        return self::SUCCESS;
    }
}
