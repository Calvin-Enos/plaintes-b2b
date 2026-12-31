<?php

namespace App\Contracts;

interface KeyProvider
{
    public function wrap(string $dek, string $tenantId, string $purpose): string;

    public function unwrap(string $wrapped, string $tenantId, string $purpose): string;

    public function kekRef(string $tenantId, string $purpose): string;
}
