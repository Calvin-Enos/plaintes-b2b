<?php

namespace App\Session;

use App\Support\AnonymousPublicRequest;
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
        unset($payload['ip_address'], $payload['ip'], $payload['remote_addr']);

        if ($this->container !== null && $this->container->bound('request')) {
            if (AnonymousPublicRequest::matches($this->container->make('request'))) {
                unset($payload['user_agent']);

                return $this;
            }

            $payload['user_agent'] = $this->userAgent();
        }

        return $this;
    }

    /**
     * @return string|null
     */
    protected function ipAddress()
    {
        return null;
    }
}
