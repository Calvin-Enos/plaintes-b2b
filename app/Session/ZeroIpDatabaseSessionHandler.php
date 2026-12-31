<?php

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * Sessions database sans jamais persister d'adresse IP.
 * La table public.sessions n'a pas de colonne ip_address.
 */
class ZeroIpDatabaseSessionHandler extends DatabaseSessionHandler
{
    /**
     * @param  array<string, mixed>  $payload
     * @return $this
     */
    protected function addRequestInformation(&$payload)
    {
        if ($this->container !== null && $this->container->bound('request')) {
            $payload['user_agent'] = $this->userAgent();
        }

        return $this;
    }
}
