<?php

namespace App\Console\Commands;

use App\Services\AuditChainService;
use Illuminate\Console\Command;

class VerifyAuditChainCommand extends Command
{
    protected $signature = 'audit:verify-chain {tenant? : UUID du tenant à vérifier}';

    protected $description = 'Vérifie la chaîne d\'audit SHA-256 et détecte toute altération';

    public function handle(AuditChainService $audit): int
    {
        $tenant = $this->argument('tenant');
        $tenants = is_string($tenant) && $tenant !== ''
            ? [$tenant]
            : $audit->tenantIds();

        if ($tenants === []) {
            $this->info('Aucune entrée d\'audit à vérifier.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($tenants as $tenantId) {
            $result = $audit->verify($tenantId);

            if ($result['ok']) {
                $this->info(sprintf(
                    'Chaîne valide pour %s (%d entrée(s)).',
                    $tenantId,
                    $result['checked']
                ));

                continue;
            }

            $failed = true;
            $this->error(sprintf(
                'Altération détectée pour %s à seq=%s (%d entrée(s) contrôlée(s)).',
                $tenantId,
                $result['first_broken_seq'] ?? '?',
                $result['checked']
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
