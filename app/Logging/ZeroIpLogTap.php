<?php

namespace App\Logging;

use Illuminate\Log\Logger;

class ZeroIpLogTap
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(new ZeroIpLogProcessor);
    }
}
